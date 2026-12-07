<?php

/*
|--------------------------------------------------------------------------
| QueryCache Config
|--------------------------------------------------------------------------
*/

return [
    'ttl' => env('QUERY_CACHE_TTL', 604800), // 7 days
    'flush_on_update' => env('QUERY_CACHE_FLUSH_ON_UPDATE', true),
    'cache_driver' => env('QUERY_CACHE_DRIVER', 'redis'),
    'cache_prefix' => env('QUERY_CACHE_PREFIX', 'qc'),

    // For debugging only: use readable cache keys (connection, method and SQL
    // with "?" placeholders) instead of hashes. Binding values are never put
    // in a key in clear text; they are replaced by an HMAC digest keyed with
    // the application key.
    'plain_text_keys' => env('QUERY_CACHE_PLAIN_TEXT_KEYS', false),

    // Serialize concurrent cache misses for the same query through an atomic
    // lock, so only one worker runs it. Needs a store that supports locks
    // (redis, memcached, database, file, dynamodb, array); other stores run
    // the query without protection.
    'prevent_stampede' => env('QUERY_CACHE_PREVENT_STAMPEDE', true),

    // How long the lock lives. Set it above your slowest cached query, or the
    // lock expires mid-query and another worker runs it too.
    'stampede_lock_seconds' => env('QUERY_CACHE_STAMPEDE_LOCK_SECONDS', 30),

    // How long other workers wait for the result before giving up.
    'stampede_wait_seconds' => env('QUERY_CACHE_STAMPEDE_WAIT_SECONDS', 10),

    // What a waiter does when the wait runs out: "query" runs the query itself
    // (never fails a request); "exception" throws LockTimeoutException so the
    // app can shed load instead of piling more queries on the database.
    'stampede_timeout' => env('QUERY_CACHE_STAMPEDE_TIMEOUT', 'query'),

    // In-request memoization: serve repeated identical queries within a single
    // request from memory instead of hitting the cache backend each time.
    'memoize' => env('QUERY_CACHE_MEMOIZE', true),

    // Maximum number of memoized results held per request. The oldest entry
    // is evicted once reached so long-running processes stay bounded.
    'memoize_limit' => env('QUERY_CACHE_MEMOIZE_LIMIT', 1000),

    // Results with more rows than this are never memoized, so chunk()/lazy()
    // pages and other bulk reads do not pile up in memory. 0 disables the cap.
    'memoize_max_rows' => env('QUERY_CACHE_MEMOIZE_MAX_ROWS', 500),

    // Bypass the cache for queries run inside a database transaction (they
    // may see uncommitted data) and defer cache flushes until commit, so many
    // writes in one transaction share a single flush.
    'skip_in_transactions' => env('QUERY_CACHE_SKIP_IN_TRANSACTIONS', true),

    // How a model write invalidates its cached queries:
    //  - "versioned": (default) each tag has a version that is part of every
    //                 cache key, so a flush just bumps the version (O(1) on any
    //                 store). Old entries expire with their TTL; cacheForever()
    //                 is capped at "ttl" in this mode.
    //  - "tags":      cache tags. On Redis a flush deletes every cached query for
    //                 the tag, so each model write costs more as the cache grows.
    //                 Stores without tags (file, database, ...) use "versioned"
    //                 automatically.
    'invalidation' => env('QUERY_CACHE_INVALIDATION', 'versioned'),

    // NOT RECOMMENDED. In "tags" mode, make every model write on a store
    // without tags flush the ENTIRE cache store, including unrelated
    // application data such as rate limits and locks (the old behaviour).
    'flush_store_without_tags' => env('QUERY_CACHE_FLUSH_STORE_WITHOUT_TAGS', false),
];
