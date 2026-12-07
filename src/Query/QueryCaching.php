<?php

namespace Grafite\QueryCache\Query;

use Closure;
use DateTime;
use Grafite\QueryCache\QueryCacheManager;
use Illuminate\Cache\CacheManager;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Query\Builder;
use Rennokki\QueryCache\Traits\QueryCacheModule;

trait QueryCaching
{
    /**
     * The number of seconds or the DateTime instance
     * that specifies how long to cache the query.
     *
     * @var int|DateTime
     */
    protected $cacheFor;

    /**
     * The tags for the query cache that
     * will be present on all queries.
     *
     * @var null|array
     */
    protected $cacheBaseTags = null;

    /**
     * Set if the caching should be avoided.
     *
     * @var bool
     */
    protected $avoidCache = false;

    /**
     * Set if bulk reads (chunk, each, lazy and their by-id variants) should
     * cache each page.
     *
     * @var bool
     */
    protected $cacheBulkReads = false;

    /**
     * The request-scoped query cache manager.
     *
     * @var QueryCacheManager|null
     */
    protected $queryCacheManager = null;

    /**
     * Get the cache from the current query.
     *
     * @return array
     */
    public function getFromQueryCache(string $method = 'get', array $columns = ['*'], ?string $id = null)
    {
        if (is_null($this->columns)) {
            $this->columns = $columns;
        }

        return $this->rememberQuery($method, $this->getQueryCacheCallback($method, $columns, $id));
    }

    /**
     * Resolve a query result through the in-request memo, then the cache
     * backend, running the callback only on a miss.
     *
     * @param  string|null  $appends  Extra key material for methods whose SQL alone is ambiguous.
     * @return mixed
     */
    public function rememberQuery(string $method, Closure $callback, ?string $appends = null)
    {
        $key = $this->getCacheKey($method, null, $appends);

        // In-request L1 cache: collapse repeated identical queries within a
        // single request into a single backend round-trip.
        $manager = $this->queryCacheManager();

        if ($manager->memoized($key)) {
            return $manager->memoGet($key);
        }

        $value = $this->rememberInCache($this->getCache(), $key, $this->getCacheFor(), $callback);

        $manager->memoPut($key, $value, $this->getScopedCacheTags());

        return $value;
    }

    /**
     * Resolve the request-scoped query cache manager.
     */
    protected function queryCacheManager(): QueryCacheManager
    {
        return $this->queryCacheManager ??= app(QueryCacheManager::class);
    }

    /**
     * Store the callback result in the cache, guarding against cache
     * stampedes (the "thundering herd") with an atomic lock unless
     * "prevent_stampede" is off.
     *
     * @param  Repository  $cache
     * @param  int|DateTime  $time
     * @return mixed
     */
    protected function rememberInCache($cache, string $key, $time, Closure $callback)
    {
        $forever = ! ($time instanceof DateTime) && $time <= 0;

        // Versioned invalidation leaves superseded entries behind rather than
        // deleting them, so they must expire on their own.
        if ($forever && $this->queryCacheManager()->versioned()) {
            $forever = false;
            $time = $this->queryCacheManager()->config['ttl'];
        }

        if (! $this->queryCacheManager()->config['prevent_stampede']) {
            return $forever
                ? $cache->rememberForever($key, $callback)
                : $cache->remember($key, $time, $callback);
        }

        return $this->rememberWithLock($cache, $key, $time, $forever, $callback);
    }

    /**
     * Resolve a cached value while serializing concurrent misses through an
     * atomic lock so only one worker runs the underlying query.
     *
     * The lock lives for "stampede_lock_seconds". Other workers poll the
     * cache for up to "stampede_wait_seconds", returning as soon as the value
     * lands, and take over the lock (computing under it) if it is freed with
     * nothing cached. When the wait runs out, "stampede_timeout" decides
     * whether they run the query themselves or throw.
     *
     * @param  Repository  $cache
     * @param  int|DateTime  $time
     * @return mixed
     *
     * @throws LockTimeoutException
     */
    protected function rememberWithLock($cache, string $key, $time, bool $forever, Closure $callback)
    {
        $store = $cache->getStore();

        // If the store can't provide locks, fall back to the standard path.
        if (! $store instanceof LockProvider) {
            return $forever
                ? $cache->rememberForever($key, $callback)
                : $cache->remember($key, $time, $callback);
        }

        $value = $cache->get($key);

        if (! is_null($value)) {
            return $value;
        }

        $config = $this->queryCacheManager()->config;
        $lock = $store->lock('qc-lock:'.$key, (int) $config['stampede_lock_seconds']);
        $deadline = microtime(true) + (float) $config['stampede_wait_seconds'];

        while (true) {
            if ($lock->get()) {
                try {
                    // Another worker may have populated the cache while we waited.
                    $value = $cache->get($key);

                    if (is_null($value)) {
                        $value = $callback();

                        $forever
                            ? $cache->forever($key, $value)
                            : $cache->put($key, $value, $time);
                    }

                    return $value;
                } finally {
                    $lock->release();
                }
            }

            // Someone else holds the lock: poll for the value they will write.
            $value = $cache->get($key);

            if (! is_null($value)) {
                return $value;
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            usleep($this->stampedePollMicroseconds());
        }

        return $this->onStampedeTimeout($key, $callback);
    }

    /**
     * Handle a waiter that ran out of "stampede_wait_seconds" without the
     * value appearing in the cache.
     *
     * @return mixed
     *
     * @throws LockTimeoutException
     */
    protected function onStampedeTimeout(string $key, Closure $callback)
    {
        if ($this->queryCacheManager()->config['stampede_timeout'] === 'exception') {
            throw new LockTimeoutException("Timed out waiting for the query cache lock on [{$key}].");
        }

        return $callback();
    }

    /**
     * How long a waiter sleeps between checks for the cached value.
     */
    protected function stampedePollMicroseconds(): int
    {
        return 100000;
    }

    /**
     * Get the query cache callback.
     *
     * @param  array|string  $columns
     * @return Closure
     */
    public function getQueryCacheCallback(string $method = 'get', $columns = ['*'], ?string $id = null)
    {
        return function () use ($method, $columns, $id) {
            // Run this one call against the database, then restore the flag so
            // later calls on the same builder keep using the cache.
            $previous = $this->avoidCache;
            $this->avoidCache = true;

            try {
                if ($method === 'find') {
                    return $this->{$method}($id, $columns);
                }

                return $this->{$method}($columns);
            } finally {
                $this->avoidCache = $previous;
            }
        };
    }

    /**
     * Get a unique cache key for the complete query.
     */
    public function getCacheKey(string $method = 'get', ?string $id = null, ?string $appends = null): string
    {
        $key = $this->generateCacheKey($method, $id, $appends);
        $prefix = $this->getCachePrefix();

        return "{$prefix}:{$key}";
    }

    /**
     * Generate the unique cache key for the query.
     */
    public function generateCacheKey(string $method = 'get', ?string $id = null, ?string $appends = null): string
    {
        $plain = $this->shouldUsePlainKey();

        $key = $plain
            ? $this->generatePlainCacheKey($method, $id, $appends)
            : $this->cacheKeyMaterial($method, $id, $appends);

        if ($this->queryCacheManager()->versioned() && $tags = $this->getScopedCacheTags()) {
            $key .= '|v:'.implode(',', $this->queryCacheManager()->tagVersions($tags));
        }

        return $plain ? $key : hash('xxh128', $key);
    }

    /**
     * Generate the human-readable cache key for the query: the connection's
     * cache namespace, connection name, method and SQL. The binding values
     * and ID are replaced by a keyed digest, so they never appear in a cache
     * key in clear text.
     */
    public function generatePlainCacheKey(string $method = 'get', ?string $id = null, ?string $appends = null): string
    {
        $manager = $this->queryCacheManager();
        $namespace = $manager->namespaceFor($this->connection);
        $name = $this->connection->getName();
        $digest = $manager->bindingsDigest($this->getBindings(), $id);

        return $namespace.':'.$name.$method.$this->toSql().'|b:'.$digest.$appends;
    }

    /**
     * The raw material hashed into a cache key. It starts with the
     * connection's cache namespace, so identical SQL run against different
     * databases or tenants on the same connection name never shares a key.
     * It holds the binding values, so it must only ever be used hashed.
     */
    protected function cacheKeyMaterial(string $method = 'get', ?string $id = null, ?string $appends = null): string
    {
        $namespace = $this->queryCacheManager()->namespaceFor($this->connection);
        $name = $this->connection->getName();

        return $namespace.':'.$name.$method.$id.$this->toSql().serialize($this->getBindings()).$appends;
    }

    /**
     * Flush the cache that contains specific tags.
     */
    public function flushQueryCache(array $tags = []): bool
    {
        if (! $tags) {
            $tags = $this->getCacheBaseTags() ?: [];
        }

        return $this->queryCacheManager()->flush($tags, $this->connection);
    }

    /**
     * Flush the cache for a specific tag.
     *
     * @param  Repository|null  $cache  Unused; kept for backwards compatibility.
     */
    public function flushQueryCacheWithTag(string $tag, $cache = null): bool
    {
        return $this->queryCacheManager()->flush([$tag], $this->connection);
    }

    /**
     * Indicate that the query results should be cached.
     *
     * @param  DateTime|int|null  $time
     * @return QueryCacheModule
     */
    public function cacheFor($time)
    {
        $this->cacheFor = $time;

        return $this;
    }

    /**
     * Indicate that the query results should be cached forever.
     *
     * @return Builder|static
     */
    public function cacheForever()
    {
        return $this->cacheFor(-1);
    }

    /**
     * Indicate that the query should not be cached.
     *
     * @return Builder|static
     */
    public function dontCache(bool $avoidCache = true)
    {
        $this->avoidCache = $avoidCache;

        return $this;
    }

    /**
     * Alias for dontCache().
     *
     * @return Builder|static
     */
    public function doNotCache(bool $avoidCache = true)
    {
        return $this->dontCache($avoidCache);
    }

    /**
     * Indicate that bulk reads (chunk, each, lazy and their by-id variants)
     * should cache each page. They skip the cache by default.
     *
     * @return Builder|static
     */
    public function cacheBulkReads(bool $cacheBulkReads = true)
    {
        $this->cacheBulkReads = $cacheBulkReads;

        return $this;
    }

    /**
     * Check if bulk reads should cache each page.
     */
    public function shouldCacheBulkReads(): bool
    {
        return $this->cacheBulkReads;
    }

    /**
     * Check if caching was turned off on this query with dontCache(). Unlike
     * shouldAvoidCache(), this ignores open transactions.
     */
    public function isCacheAvoided(): bool
    {
        return $this->avoidCache;
    }

    /**
     * Get the cache driver.
     *
     * @return CacheManager
     */
    public function getCacheDriver()
    {
        return $this->queryCacheManager()->cache();
    }

    /**
     * Get the cache object with tags assigned, if applicable.
     *
     * @return CacheManager
     */
    public function getCache()
    {
        $cache = $this->getCacheDriver();

        // Versioned invalidation carries the tags in the key itself.
        if ($this->queryCacheManager()->versioned()) {
            return $cache;
        }

        $tags = $this->getScopedCacheTags();

        return $tags && $cache->supportsTags() ? $cache->tags($tags) : $cache;
    }

    /**
     * Check if the cache operation should be avoided.
     */
    public function shouldAvoidCache(): bool
    {
        return $this->avoidCache
            || $this->queryCacheManager()->inTransaction($this->connection);
    }

    /**
     * Check if the cache operation key should use a plain
     * query key.
     */
    public function shouldUsePlainKey(): bool
    {
        return (bool) $this->queryCacheManager()->config['plain_text_keys'];
    }

    /**
     * Get the cache time attribute.
     *
     * @return int|DateTime
     */
    public function getCacheFor()
    {
        return $this->cacheFor ?? $this->queryCacheManager()->config['ttl'];
    }

    public function cacheBaseTags($tags)
    {
        $this->cacheBaseTags = $tags;

        return $this;
    }

    /**
     * Get the base cache tags attribute.
     *
     * @return array|null
     */
    public function getCacheBaseTags()
    {
        return $this->cacheBaseTags;
    }

    /**
     * Get the cache prefix attribute.
     */
    public function getCachePrefix(): string
    {
        return $this->queryCacheManager()->config['cache_prefix'];
    }

    public function appendCacheTags($tags)
    {
        if (is_string($tags)) {
            $tags = [$tags];
        }

        if (is_array($this->cacheBaseTags)) {
            $this->cacheBaseTags = array_merge($this->cacheBaseTags, $tags);
        } else {
            $this->cacheBaseTags = $tags;
        }

        return $this;
    }

    /**
     * Get the cache tags for the query.
     *
     * @return array
     */
    public function getCacheTags()
    {
        return $this->cacheBaseTags ?: [];
    }

    /**
     * Get the cache tags for the query, namespaced for its connection. These
     * are the tags actually written to the cache, memo and version keys.
     *
     * @return array<int, string>
     */
    public function getScopedCacheTags(): array
    {
        return $this->queryCacheManager()->scopeTags($this->getCacheTags(), $this->connection);
    }
}
