<?php

namespace Grafite\QueryCache;

use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use RuntimeException;

/**
 * Request-scoped state shared by every cacheable query: the resolved config,
 * the cache repository, the in-request memoization store and any flushes
 * deferred until a database transaction commits.
 *
 * Bound as a scoped instance so it is reset between requests/jobs (and per
 * request under Octane), mirroring how Laravel's own MemoizedStore is scoped.
 */
class QueryCacheManager
{
    /**
     * Resolved query-cache config.
     */
    public readonly array $config;

    /**
     * The resolved cache repository.
     *
     * @var Repository|null
     */
    protected $cache = null;

    /**
     * In-request memoized results keyed by cache key.
     *
     * @var array<string, mixed>
     */
    protected array $memo = [];

    /**
     * Memoized keys indexed by tag, so a flush only forgets the results it
     * actually invalidates. Untagged results live under the "*" bucket.
     *
     * @var array<string, array<string, true>>
     */
    protected array $memoTags = [];

    /**
     * The tags each memoized key was stored under, so eviction can keep the
     * tag index in step with the store.
     *
     * @var array<string, array<int, string>>
     */
    protected array $memoKeyTags = [];

    /**
     * Tag versions resolved during this request (versioned invalidation).
     *
     * @var array<string, string>
     */
    protected array $versions = [];

    /**
     * Tags waiting for a transaction commit, keyed by connection name.
     *
     * @var array<string, array<string, true>>
     */
    protected array $pending = [];

    public function __construct(array $config)
    {
        $this->config = $config + [
            'ttl' => 604800,
            'flush_on_update' => true,
            'cache_driver' => null,
            'cache_prefix' => 'qc',
            'plain_text_keys' => false,
            'prevent_stampede' => false,
            'memoize' => true,
            'memoize_limit' => 1000,
            'memoize_max_rows' => 500,
            'skip_in_transactions' => true,
            'invalidation' => 'tags',
        ];
    }

    /**
     * Determine whether invalidation uses versioned keys instead of cache tags.
     */
    public function versioned(): bool
    {
        return $this->config['invalidation'] === 'versioned';
    }

    /**
     * Get the cache repository for the configured driver.
     *
     * @return Repository
     */
    public function cache()
    {
        return $this->cache ??= app('cache')->driver($this->config['cache_driver']);
    }

    /**
     * Determine whether a query on the given connection should bypass the
     * cache because it runs inside an open transaction.
     */
    public function inTransaction(ConnectionInterface $connection): bool
    {
        return $this->config['skip_in_transactions'] && $connection->transactionLevel() > 0;
    }

    /**
     * Determine whether a result for the key has been memoized.
     */
    public function memoized(string $key): bool
    {
        return $this->config['memoize'] && array_key_exists($key, $this->memo);
    }

    /**
     * Get a memoized result.
     *
     * @return mixed
     */
    public function memoGet(string $key)
    {
        return $this->memo[$key];
    }

    /**
     * Memoize a result, evicting the oldest entry once the limit is reached
     * so long-running processes cannot grow the store without bound. Large
     * results (chunk() pages, for example) are not memoized at all.
     *
     * @param  mixed  $value
     */
    public function memoPut(string $key, $value, array $tags = []): void
    {
        if (! $this->config['memoize']) {
            return;
        }

        $maxRows = (int) $this->config['memoize_max_rows'];

        if ($maxRows > 0 && is_countable($value) && count($value) > $maxRows) {
            return;
        }

        $limit = (int) $this->config['memoize_limit'];

        if ($limit > 0 && count($this->memo) >= $limit && ! array_key_exists($key, $this->memo)) {
            $this->memoForget(array_key_first($this->memo));
        }

        $this->memo[$key] = $value;
        $this->memoKeyTags[$key] = $tags = $tags ?: ['*'];

        foreach ($tags as $tag) {
            $this->memoTags[$tag][$key] = true;
        }
    }

    /**
     * Forget a single memoized result and its tag index entries.
     */
    protected function memoForget(string $key): void
    {
        foreach ($this->memoKeyTags[$key] ?? [] as $tag) {
            unset($this->memoTags[$tag][$key]);
        }

        unset($this->memo[$key], $this->memoKeyTags[$key]);
    }

    /**
     * Forget memoized results. With tags, only results stored under those
     * tags (and untagged results) are forgotten; without, everything is.
     */
    public function memoFlush(array $tags = []): void
    {
        if (! $tags) {
            $this->memo = [];
            $this->memoTags = [];
            $this->memoKeyTags = [];

            return;
        }

        foreach ([...$tags, '*'] as $tag) {
            foreach (array_keys($this->memoTags[$tag] ?? []) as $key) {
                $this->memoForget((string) $key);
            }
        }
    }

    /**
     * Get the number of memoized results.
     */
    public function memoCount(): int
    {
        return count($this->memo);
    }

    /**
     * Flush every tag in a single cache operation. Stores that do not support
     * tagging cannot flush selectively, so the entire cache is flushed once.
     * In versioned mode each tag's version is bumped instead, which is O(1)
     * on every store and never touches unrelated cache entries.
     */
    public function flush(array $tags): bool
    {
        $tags = array_values(array_unique(array_map('strval', $tags)));

        if ($tags) {
            $cache = $this->cache();

            if ($this->versioned()) {
                foreach ($tags as $tag) {
                    $cache->forever($this->versionKey($tag), $this->versions[$tag] = $this->newVersion());
                }
            } elseif ($cache->supportsTags()) {
                $cache->tags($tags)->flush();
            } else {
                $cache->flush();
            }
        }

        $this->memoFlush($tags);

        return true;
    }

    /**
     * Get the current version of each tag, loading any not yet resolved in
     * this request with a single cache read. A tag with no stored version is
     * given a fresh random one, so an evicted version key can never revive
     * entries written under an older version.
     *
     * @return array<string, string>
     */
    public function tagVersions(array $tags): array
    {
        $missing = array_values(array_diff($tags, array_keys($this->versions)));

        if ($missing) {
            $cache = $this->cache();
            $stored = $cache->many(array_map(fn ($tag) => $this->versionKey($tag), $missing));

            foreach ($missing as $tag) {
                $version = $stored[$this->versionKey($tag)] ?? null;

                if (is_null($version)) {
                    $cache->forever($this->versionKey($tag), $version = $this->newVersion());
                }

                $this->versions[$tag] = (string) $version;
            }
        }

        return array_map(fn ($tag) => $this->versions[$tag], $tags);
    }

    /**
     * Get the cache key that holds a tag's version.
     */
    protected function versionKey(string $tag): string
    {
        return $this->config['cache_prefix'].':version:'.$tag;
    }

    /**
     * Generate a new, unique tag version.
     */
    protected function newVersion(): string
    {
        return str_replace('.', '', uniqid('', true));
    }

    /**
     * Defer a flush until the connection's outermost transaction commits, so
     * many writes in one transaction share a single flush and a rollback
     * flushes nothing.
     */
    public function flushAfterCommit(Connection $connection, array $tags): void
    {
        $this->memoFlush($tags);

        $name = $connection->getName();

        foreach ($tags as $tag) {
            $this->pending[$name][$tag] = true;
        }

        // Every write registers a callback so a rolled back savepoint cannot
        // drop the flush owed by the outer transaction; only the first one to
        // run after commit has any work left to do.
        try {
            $connection->afterCommit(fn () => $this->flushPending($name));
        } catch (RuntimeException $e) {
            // No transaction manager to defer to, so flush right away.
            $this->flushPending($name);
        }
    }

    /**
     * Flush the tags deferred for a connection.
     */
    public function flushPending(string $connection): void
    {
        $tags = array_map('strval', array_keys($this->pending[$connection] ?? []));

        unset($this->pending[$connection]);

        if ($tags) {
            $this->flush($tags);
        }
    }
}
