<?php

namespace Grafite\QueryCache;

use Closure;
use Illuminate\Cache\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\DatabaseTransactionRecord;
use Illuminate\Database\DatabaseTransactionsManager;
use RuntimeException;
use WeakMap;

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
     * Lifetime of a newly added tag version, in seconds (ten years, the same
     * as the database store's "forever"). Repository::add() only uses the
     * store's atomic add when given a TTL; without one it does a separate
     * get and put, which would let concurrent first reads race.
     */
    public const VERSION_TTL = 315360000;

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
     * The invalidation mode in effect for the resolved cache store.
     */
    protected ?string $mode = null;

    /**
     * Namespaced tags waiting for a transaction commit, keyed by connection name.
     *
     * @var array<string, array<string, true>>
     */
    protected array $pending = [];

    /**
     * Transactions that already hold a flush callback, mapped to the
     * connection names it flushes. Weak, so a marker goes away with its
     * transaction once that commits or rolls back.
     *
     * @var WeakMap<DatabaseTransactionRecord, array<string, true>>
     */
    protected WeakMap $registered;

    /**
     * The application's cache namespace resolver (the current tenant, for
     * example). Static so one registration at boot covers every request.
     *
     * @var Closure(ConnectionInterface): (string|int|null)|null
     */
    protected static ?Closure $namespaceResolver = null;

    public function __construct(array $config)
    {
        $this->config = $config + [
            'ttl' => 604800,
            'flush_on_update' => true,
            'cache_driver' => null,
            'cache_prefix' => 'qc',
            'plain_text_keys' => false,
            'prevent_stampede' => true,
            'stampede_lock_seconds' => 30,
            'stampede_wait_seconds' => 10,
            'stampede_timeout' => 'query',
            'memoize' => true,
            'memoize_limit' => 1000,
            'memoize_max_rows' => 500,
            'skip_in_transactions' => true,
            'invalidation' => 'versioned',
            'flush_store_without_tags' => false,
        ];

        $this->registered = new WeakMap;
    }

    /**
     * Register a resolver whose value is added to every cache namespace, so
     * tenants sharing one database (schemas, row scoping) stay isolated. It
     * receives the query's connection and returns a stable, non-secret value
     * such as the tenant key; null adds nothing. Pass null to remove it.
     *
     * @param  (callable(ConnectionInterface): (string|int|null))|null  $resolver
     */
    public static function resolveNamespaceUsing(?callable $resolver): void
    {
        static::$namespaceResolver = is_null($resolver) ? null : Closure::fromCallable($resolver);
    }

    /**
     * Get the cache namespace for a connection: a hash of the data source it
     * currently points at (driver, host, port, database and schema), plus the
     * application's namespace. Credentials are never part of it.
     *
     * Not memoized: tenancy packages switch the database of a connection
     * in the middle of a request.
     */
    public function namespaceFor(ConnectionInterface $connection): string
    {
        if ($connection instanceof Connection) {
            $identity = [
                $connection->getDriverName(),
                $connection->getConfig('host'),
                $connection->getConfig('port'),
                $connection->getDatabaseName(),
                $connection->getConfig('search_path') ?? $connection->getConfig('schema'),
            ];
        } else {
            $identity = [get_class($connection), $connection->getDatabaseName()];
        }

        $identity[] = static::$namespaceResolver
            ? (static::$namespaceResolver)($connection)
            : null;

        return hash('xxh128', serialize($identity));
    }

    /**
     * Get a digest of a query's binding values (and the looked-up ID, if
     * any), for plain-text cache keys. Bindings often hold emails, tokens or
     * IDs, so they never appear in a key in clear text. The digest is keyed
     * with the application key, so a guessed value can't be confirmed by
     * hashing it.
     */
    public function bindingsDigest(array $bindings, ?string $id = null): string
    {
        $material = serialize([$id, $bindings]);
        $secret = (string) config('app.key');

        return $secret !== ''
            ? hash_hmac('sha256', $material, $secret)
            : hash('sha256', $material);
    }

    /**
     * Namespace the tags for a connection.
     *
     * @return array<int, string>
     */
    public function scopeTags(array $tags, ConnectionInterface $connection): array
    {
        if (! $tags) {
            return [];
        }

        $namespace = $this->namespaceFor($connection);

        return array_map(fn ($tag) => $namespace.':'.$tag, $tags);
    }

    /**
     * Get the invalidation mode in effect for the cache store:
     *
     *  - "versioned": the default, and the fallback for stores without tags,
     *    so a flush is O(1) and never touches unrelated cache entries.
     *  - "tags":      explicitly configured, on a store that supports tags.
     *  - "flush":     a store without tags is flushed ENTIRELY. Only used when
     *    explicitly enabled with "flush_store_without_tags".
     */
    public function invalidationMode(): string
    {
        return $this->mode ??= match (true) {
            $this->config['invalidation'] === 'versioned' => 'versioned',
            $this->cache()->supportsTags() => 'tags',
            (bool) $this->config['flush_store_without_tags'] => 'flush',
            default => 'versioned',
        };
    }

    /**
     * Determine whether invalidation uses versioned keys instead of cache
     * tags, either by configuration or because the store has no tags.
     */
    public function versioned(): bool
    {
        return $this->invalidationMode() === 'versioned';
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
     * Flush every tag in a single cache operation. In versioned mode (also
     * the fallback for stores that do not support tags) each tag's version
     * is bumped instead, which is O(1) on every store and never touches
     * unrelated cache entries.
     *
     * Tags are namespaced for the connection (the default connection when
     * none is given), so only that database's / tenant's queries are flushed.
     */
    public function flush(array $tags, ?ConnectionInterface $connection = null): bool
    {
        $tags = array_values(array_unique(array_map('strval', $tags)));

        return $this->flushTags($this->scopeTags($tags, $connection ?? app('db')->connection()));
    }

    /**
     * Flush tags that are already namespaced.
     */
    protected function flushTags(array $tags): bool
    {
        $tags = array_values(array_unique(array_map('strval', $tags)));

        if ($tags) {
            $cache = $this->cache();

            $mode = $this->invalidationMode();

            if ($mode === 'versioned') {
                foreach ($tags as $tag) {
                    $cache->forever($this->versionKey($tag), $this->versions[$tag] = $this->newVersion());
                }
            } elseif ($mode === 'tags') {
                $cache->tags($tags)->flush();
            } else {
                // Opt-in only ("flush_store_without_tags"): wipes the whole store.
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
     * entries written under an older version. That version is added
     * atomically, so concurrent first reads agree on a single version.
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

                $this->versions[$tag] = is_null($version)
                    ? $this->initializeVersion($cache, $tag)
                    : (string) $version;
            }
        }

        return array_map(fn ($tag) => $this->versions[$tag], $tags);
    }

    /**
     * Store a fresh version for a tag that has none, unless another worker
     * stored one first, and return whichever version won. Concurrent cold
     * requests then share one version, so none of them caches results under
     * a version that is about to be replaced.
     *
     * @param  Repository  $cache
     */
    protected function initializeVersion($cache, string $tag): string
    {
        $key = $this->versionKey($tag);
        $version = $this->newVersion();

        if ($cache->add($key, $version, self::VERSION_TTL)) {
            return $version;
        }

        $winner = $cache->get($key);

        if (! is_null($winner)) {
            return (string) $winner;
        }

        // The winner's version is already gone (evicted or expired), so
        // store ours as before rather than retry.
        $cache->forever($key, $version);

        return $version;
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
        // Namespace now, so switching databases before the commit cannot move
        // the flush to another tenant.
        $tags = $this->scopeTags(array_values(array_unique(array_map('strval', $tags))), $connection);

        $this->memoFlush($tags);

        $name = $connection->getName();

        foreach ($tags as $tag) {
            $this->pending[$name][$tag] = true;
        }

        // A callback runs only when its transaction and every enclosing one
        // commit, and a rollback discards it. So a write is covered when its
        // transaction or an enclosing one already holds a callback: that one
        // either runs, or it rolls back along with the write. Registering
        // once per transaction keeps a large import from piling up a callback
        // per row, while a rolled back savepoint still cannot take the outer
        // transaction's flush with it.
        $transaction = $this->transactionsManager($connection)?->callbackApplicableTransactions()->last();

        for ($holder = $transaction; $holder; $holder = $holder->parent) {
            if (isset($this->registered[$holder][$name])) {
                return;
            }
        }

        try {
            $connection->afterCommit(fn () => $this->flushPending($name));
        } catch (RuntimeException $e) {
            // No transaction manager to defer to, so flush right away.
            $this->flushPending($name);

            return;
        }

        if ($transaction instanceof DatabaseTransactionRecord) {
            $this->registered[$transaction] = ($this->registered[$transaction] ?? []) + [$name => true];
        }
    }

    /**
     * The transactions manager the connection hands its after-commit
     * callbacks to. Laravel offers no getter for it.
     */
    protected function transactionsManager(Connection $connection): ?DatabaseTransactionsManager
    {
        $manager = (fn () => $this->transactionsManager ?? null)->call($connection);

        return $manager instanceof DatabaseTransactionsManager ? $manager : null;
    }

    /**
     * Flush the tags deferred for a connection.
     */
    public function flushPending(string $connection): void
    {
        $tags = array_map('strval', array_keys($this->pending[$connection] ?? []));

        unset($this->pending[$connection]);

        if ($tags) {
            $this->flushTags($tags);
        }
    }
}
