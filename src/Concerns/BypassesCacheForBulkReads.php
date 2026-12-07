<?php

namespace Grafite\QueryCache\Concerns;

use Closure;
use Grafite\QueryCache\Query\Builder;
use Illuminate\Support\LazyCollection;

/**
 * Skip the query cache while a builder iterates over its results in pages.
 *
 * chunk(), each(), lazy() and their by-id variants run one get() per page.
 * Each page has its own LIMIT/OFFSET (or "after id") key that is almost never
 * read again, so caching them only fills the shared store. Call
 * cacheBulkReads() on the query to cache the pages anyway.
 *
 * Laravel routes every bulk iterator through the four methods below:
 * chunk() (chunkMap, each), orderedChunkById() (chunkById, chunkByIdDesc,
 * eachById), lazy() and orderedLazyById() (lazyById, lazyByIdDesc).
 *
 * Add this trait to a custom Eloquent builder used by a cacheable model to
 * keep the behaviour.
 */
trait BypassesCacheForBulkReads
{
    /**
     * Chunk the results of the query without caching each page.
     *
     * @param  int  $count
     * @return bool
     */
    public function chunk($count, callable $callback)
    {
        return $this->withoutQueryCacheForBulkRead(fn () => parent::chunk($count, $callback));
    }

    /**
     * Chunk the results of a query by comparing IDs in a given order, without
     * caching each page.
     *
     * @param  int  $count
     * @param  string|null  $column
     * @param  string|null  $alias
     * @param  bool  $descending
     * @return bool
     */
    public function orderedChunkById($count, callable $callback, $column = null, $alias = null, $descending = false)
    {
        return $this->withoutQueryCacheForBulkRead(
            fn () => parent::orderedChunkById($count, $callback, $column, $alias, $descending)
        );
    }

    /**
     * Query lazily, by chunks of the given size, without caching each page.
     *
     * @param  int  $chunkSize
     * @return LazyCollection
     */
    public function lazy($chunkSize = 1000)
    {
        return $this->lazyWithoutQueryCacheForBulkRead(parent::lazy($chunkSize));
    }

    /**
     * Query lazily, by chunking the results of a query by comparing IDs in a
     * given order, without caching each page.
     *
     * @param  int  $chunkSize
     * @param  string|null  $column
     * @param  string|null  $alias
     * @param  bool  $descending
     * @return LazyCollection
     */
    protected function orderedLazyById($chunkSize = 1000, $column = null, $alias = null, $descending = false)
    {
        return $this->lazyWithoutQueryCacheForBulkRead(
            parent::orderedLazyById($chunkSize, $column, $alias, $descending)
        );
    }

    /**
     * The cacheable query builder whose cache flag bulk reads should toggle,
     * or null when there is none to toggle.
     */
    abstract protected function queryCacheBuilder(): ?Builder;

    /**
     * Get the query builder to bypass, or null when the pages should be cached.
     */
    protected function queryCacheBuilderToBypass(): ?Builder
    {
        $query = $this->queryCacheBuilder();

        return $query && ! $query->shouldCacheBulkReads() ? $query : null;
    }

    /**
     * Run a synchronous bulk read with the cache off, then restore the flag.
     *
     * @return mixed
     */
    protected function withoutQueryCacheForBulkRead(Closure $callback)
    {
        $query = $this->queryCacheBuilderToBypass();

        if (! $query) {
            return $callback();
        }

        $previous = $query->isCacheAvoided();
        $query->dontCache();

        try {
            return $callback();
        } finally {
            $query->dontCache($previous);
        }
    }

    /**
     * Wrap a lazy bulk read so the cache is off only while it is iterated.
     *
     * The pages are fetched as the collection is consumed, after lazy() has
     * returned, so the flag is set and restored inside the generator. Its
     * finally block also runs when iteration stops early.
     */
    protected function lazyWithoutQueryCacheForBulkRead(LazyCollection $results): LazyCollection
    {
        if (! $this->queryCacheBuilderToBypass()) {
            return $results;
        }

        return new LazyCollection(function () use ($results) {
            // Checked again here: the opt-in may change before iteration starts.
            $query = $this->queryCacheBuilderToBypass();

            if (! $query) {
                yield from $results;

                return;
            }

            $previous = $query->isCacheAvoided();
            $query->dontCache();

            try {
                yield from $results;
            } finally {
                $query->dontCache($previous);
            }
        });
    }
}
