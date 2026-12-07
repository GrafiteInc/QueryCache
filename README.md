![Grafite Cache](GrafiteQueryCache-banner.png)

**QueryCache** - A general query result caching system for Eloquent models.

[![Build Status](https://github.com/GrafiteInc/QueryCache/actions/workflows/php-package-tests.yml/badge.svg?branch=main)](https://github.com/GrafiteInc/QueryCache/actions/workflows/php-package-tests.yml)
[![Maintainability](https://qlty.sh/badges/66787aa9-2bf8-4d5a-8fef-f1d23511e787/maintainability.svg)](https://qlty.sh/gh/GrafiteInc/projects/QueryCache)
[![Packagist](https://img.shields.io/packagist/dt/grafite/query-cache.svg)](https://packagist.org/packages/grafite/query-cache)
[![license](https://img.shields.io/github/license/mashape/apistatus.svg)](https://packagist.org/packages/grafite/query-cache)

QueryCache is a general query result caching system for Eloquent models. It's optimized to be as automated as possible, and can work with Redis and SQLite as caching.

##### Author(s):
* [Matt Lantz](https://github.com/mlantz) ([@mattylantz](http://twitter.com/mattylantz), mattlantz at gmail dot com)

## Requirements

1. PHP 8.2+

## Compatibility and Support

| Laravel Version | Package Tag | Supported |
|-----------------|-------------|-----------|
| ^11.x - ^12.x | 1.x | yes |

### Installation

Start a new Laravel project:
```php
composer create-project laravel/laravel your-project-name
```

Then run the following to add Support
```php
composer require "grafite/query-cache"
```

## Documentation

[https://documentation.grafite.ca/docs/utilities-querycache](https://documentation.grafite.ca/docs/utilities-querycache)

### Transactions

Queries run inside a database transaction bypass the cache, since they may see uncommitted data. Cache flushes triggered by model writes inside a transaction are deferred until it commits, and all writes in that transaction share a single flush (a rollback flushes nothing). Set `skip_in_transactions` (`QUERY_CACHE_SKIP_IN_TRANSACTIONS`) to `false` to cache inside transactions, e.g. when your test suite wraps every test in one.

### Memoization limit

Repeated identical queries within a request are served from memory. `memoize_limit` (`QUERY_CACHE_MEMOIZE_LIMIT`, default `1000`) caps how many results are held, evicting the oldest first, so long-running commands stay bounded. Results with more than `memoize_max_rows` (`QUERY_CACHE_MEMOIZE_MAX_ROWS`, default `500`) rows are not memoized. A model write only forgets the memoized results for that model's tags.

### Cache stampede protection

When a popular query's cache entry expires or a model write invalidates it, many requests can miss at the same moment. By default, only the first one runs the query. It takes an atomic lock, runs the query and caches the result. The other requests check the cache every 100ms and return as soon as the result is there. If the lock is freed with nothing cached (for example, because the worker holding it crashed), the next waiter takes the lock and runs the query itself.

| Option | Env | Default | |
| --- | --- | --- | --- |
| `prevent_stampede` | `QUERY_CACHE_PREVENT_STAMPEDE` | `true` | Set to `false` to let concurrent misses all run the query. |
| `stampede_lock_seconds` | `QUERY_CACHE_STAMPEDE_LOCK_SECONDS` | `30` | How long the lock lives. Set it above your slowest cached query, or the lock expires mid-query and a second worker runs it too. |
| `stampede_wait_seconds` | `QUERY_CACHE_STAMPEDE_WAIT_SECONDS` | `10` | How long other requests wait for the result. Each waiting request holds a PHP worker. |
| `stampede_timeout` | `QUERY_CACHE_STAMPEDE_TIMEOUT` | `query` | What a waiter does when the wait runs out: `query` runs the query itself, `exception` throws `Illuminate\Contracts\Cache\LockTimeoutException`, so you can shed load instead of adding queries to a database that is already slow. |

The lock needs a cache store that implements `Illuminate\Contracts\Cache\LockProvider`. Laravel's `redis`, `memcached`, `database`, `file`, `dynamodb` and `array` stores all do. A store that doesn't, such as some custom stores, runs every miss without protection. Locks only coordinate processes that share the same store, so `array` protects a single process only.

Queries that return `null`, such as `first()` with no match, are never cached. Concurrent misses on them run one after another under the lock, not at the same time.

Waiters never get a stale result: a model write changes or removes the cache key, so the value from before the write is not available to serve.

### Bulk reads

`chunk()`, `chunkMap()`, `each()`, `chunkById()`, `chunkByIdDesc()`, `eachById()`, `lazy()`, `lazyById()` and `lazyByIdDesc()` run one query per page, and those pages are rarely read again, so they skip the cache. Queries run inside the callback are still cached. To cache the pages anyway:

```php
Post::cacheBulkReads()->chunk(1000, function ($posts) {
    // ...
});
```

Relations eager-loaded with `with()` are still cached for each page.

Cacheable models get an Eloquent builder that does this. A model with its own builder (`$builder` or `#[UseEloquentBuilder]`) keeps it; add the trait to that builder to skip the cache for bulk reads there too:

```php
use Grafite\QueryCache\Concerns\BypassesCacheForBulkReads;
use Grafite\QueryCache\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder;

class PostBuilder extends Builder
{
    use BypassesCacheForBulkReads;

    protected function queryCacheBuilder(): ?QueryBuilder
    {
        return $this->query instanceof QueryBuilder ? $this->query : null;
    }
}
```

`pluck()` and `exists()` / `doesntExist()` are cached like `get()`.

### Pivot events

`belongsToMany` and `morphToMany` relations fire `pivotAttaching`, `pivotAttached`, `pivotDetaching`, `pivotDetached`, `pivotUpdating` and `pivotUpdated` on the parent model. Listeners receive `($model, $relatedClass, $ids, $idsAttributes)`:

```php
User::pivotDetached(function ($user, $relatedClass, $ids) {
    // ...
});
```

`detach()` with no IDs runs a single `DELETE`. The detached IDs are read only when the parent model has a `pivotDetaching` or `pivotDetached` listener of its own, and that read loads every related ID into memory, so avoid those listeners on very large relationships. Without one, and for wildcard (`eloquent.*`) listeners, `$ids` is `[]`.

### Invalidation mode

By default (`'invalidation' => 'versioned'`), each cache tag has a version that is part of every cache key. A model write just bumps the version, which is O(1) on any store and never touches unrelated cache entries. Tradeoffs:

- The first query for a tag in each request does one extra cache read for its version.
- Superseded entries aren't deleted. They expire with their TTL, and `cacheForever()` is capped at `ttl` in this mode. On Redis, use an LRU `maxmemory-policy`.
- `Cache::tags([...])->flush()` has no effect on query cache entries. Use `Model::flushQueryCache()` instead.
- Queries cached without any tag (raw builder use) are not versioned and only expire with their TTL.

Set `QUERY_CACHE_INVALIDATION=tags` to use cache tags instead, so a model write deletes the stale entries right away. On Redis, that flush deletes every cached query for the model during the write, so each write costs more as the cache grows. Stores without tags (`file`, `database`, `dynamodb`) always use versioned invalidation, even in `tags` mode, so a model write never touches unrelated cache entries.

`QUERY_CACHE_FLUSH_STORE_WITHOUT_TAGS=true` restores the old behaviour for stores without tags in `tags` mode: every model write flushes the **entire** cache store. This is not recommended. It also wipes everything else your application keeps in that store, such as rate limiter counters and locks, so any user who can write a model can reset them.

### Multiple databases and tenants

Every cache key, cache tag and tag version carries a namespace for the data source the query actually ran against. The namespace is a hash of the connection's driver, host, port, database and schema (`search_path`), and never includes credentials. Two databases served through the same connection name, which is how most tenancy packages switch tenants, never share cached results. A model write only flushes the cache for its own database.

If tenants share one database (row-level scoping, or a schema switched with a raw `SET search_path` statement), register a resolver so each tenant gets its own namespace, for example in a service provider's `boot()` method:

```php
use Grafite\QueryCache\QueryCacheManager;

QueryCacheManager::resolveNamespaceUsing(fn ($connection) => tenant()?->getKey());
```

The resolver receives the query's connection and returns a stable, non-secret value, or `null` to add nothing. Its value is added to the connection's identity and never replaces it.

`Model::flushQueryCache()` flushes the current namespace only. Raw `Cache::tags([Post::class])->flush()` calls no longer match query cache entries, because their tags are namespaced. Use `Model::flushQueryCache()` instead.

### Plain-text cache keys

Cache keys are hashes by default. For debugging, `QUERY_CACHE_PLAIN_TEXT_KEYS=true` makes them readable: the connection, the method and the SQL with `?` placeholders. Binding values (emails, tokens, IDs and so on) are never written into a key in clear text, in either mode. In plain-text keys they are replaced by an HMAC-SHA256 digest keyed with `APP_KEY`, so they can't be confirmed by guessing and hashing a value. Plain-text keys are longer than hashed keys, so keep this option off in production.

### Upgrading

Plain-text cache keys (`QUERY_CACHE_PLAIN_TEXT_KEYS=true`) no longer contain binding values, so with that option on, existing cached queries will miss once after upgrading. Hashed keys are unchanged.

Hashed cache keys now use `xxh128` instead of `md5`, so existing cached queries will miss once after upgrading.

Cache keys, tags and tag versions are now namespaced by database (see [Multiple databases and tenants](#multiple-databases-and-tenants)), so existing cached queries will also miss once after upgrading. The old entries expire with their TTL.

On stores without tags (`file`, `database`, `dynamodb`), a model write no longer flushes the entire cache store. These stores now use versioned invalidation, so cached queries miss once after upgrading and `cacheForever()` entries expire at `ttl`. To keep the old behaviour, set `QUERY_CACHE_FLUSH_STORE_WITHOUT_TAGS=true` (not recommended).

The default invalidation mode is now `versioned` instead of `tags` (see [Invalidation mode](#invalidation-mode)). Cached queries miss once after upgrading, and `cacheForever()` entries expire at `ttl`. On Redis, use an LRU `maxmemory-policy` so superseded entries are evicted under memory pressure. If you published `config/query-cache.php`, it still defaults to `'tags'`: change that default to `'versioned'`, or set `QUERY_CACHE_INVALIDATION=versioned`. To keep the old behaviour, set `QUERY_CACHE_INVALIDATION=tags`.

Cache stampede protection is now on by default (see [Cache stampede protection](#cache-stampede-protection)). Each cache miss takes a lock, reads the cache again and releases the lock, so it costs three extra cache round-trips. Cache hits cost the same as before. Concurrent misses on the same query wait up to `stampede_wait_seconds` for the first one to finish. The lock now lives 30 seconds instead of 10, and waiters wait up to 10 seconds instead of 5. Both can be configured. If you published `config/query-cache.php`, it still defaults to `false`: copy the new `stampede_*` options from the package config and change the default, or set `QUERY_CACHE_PREVENT_STAMPEDE=true`. To keep the old behaviour, set `QUERY_CACHE_PREVENT_STAMPEDE=false`.

## License
Support is open-sourced software licensed under the [MIT license](http://opensource.org/licenses/MIT)

### Bug Reporting and Feature Requests
Please add as many details as possible regarding submission of issues and feature requests

### Disclaimer
THE SOFTWARE IS PROVIDED "AS IS", WITHOUT WARRANTY OF ANY KIND, EXPRESS OR IMPLIED, INCLUDING BUT NOT LIMITED TO THE WARRANTIES OF MERCHANTABILITY, FITNESS FOR A PARTICULAR PURPOSE AND NONINFRINGEMENT. IN NO EVENT SHALL THE AUTHORS OR COPYRIGHT HOLDERS BE LIABLE FOR ANY CLAIM, DAMAGES OR OTHER LIABILITY, WHETHER IN AN ACTION OF CONTRACT, TORT OR OTHERWISE, ARISING FROM, OUT OF OR IN CONNECTION WITH THE SOFTWARE OR THE USE OR OTHER DEALINGS IN THE SOFTWARE.
