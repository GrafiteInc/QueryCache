<?php

namespace Grafite\QueryCache\Query;

use Grafite\QueryCache\Concerns\BypassesCacheForBulkReads;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Query\Builder as IlluminateBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;

class Builder extends IlluminateBuilder
{
    use BypassesCacheForBulkReads;
    use QueryCaching;

    public function get($columns = ['*'])
    {
        return $this->shouldAvoidCache()
            ? parent::get($columns)
            : $this->getFromQueryCache('get', Arr::wrap($columns));
    }

    /**
     * Get a collection instance containing the values of a given column.
     *
     * Laravel's pluck() runs its select directly rather than through get(), so
     * it has to be cached here on its own.
     *
     * @param  Expression|string  $column
     * @param  string|null  $key
     * @return Collection
     */
    public function pluck($column, $key = null)
    {
        if ($this->shouldAvoidCache()) {
            return parent::pluck($column, $key);
        }

        // The SQL alone is "select *" for every pluck, so the plucked column
        // and key have to be part of the cache key.
        $appends = serialize([$this->grammar->getValue($column), $this->grammar->getValue($key)]);

        $value = $this->rememberQuery('pluck', fn () => parent::pluck($column, $key), $appends);

        // Hand back a copy so callers cannot mutate the memoized collection.
        return new Collection($value->all());
    }

    /**
     * Determine if any rows exist for the current query.
     *
     * Laravel's exists() runs its select directly rather than through get(),
     * so it has to be cached here on its own.
     *
     * @return bool
     */
    public function exists()
    {
        if ($this->shouldAvoidCache()) {
            return parent::exists();
        }

        return (bool) $this->rememberQuery('exists', fn () => parent::exists());
    }

    /**
     * Get a new instance of the query builder, keeping this query's cache settings.
     *
     * Without them a derived query (a relation's pivot statement, for example) is
     * cached with no tags, so no model event can ever flush it.
     *
     * @return static
     */
    public function newQuery()
    {
        $query = parent::newQuery();

        $query->cacheBaseTags = $this->cacheBaseTags;
        $query->cacheFor = $this->cacheFor;
        $query->avoidCache = $this->avoidCache;
        $query->cacheBulkReads = $this->cacheBulkReads;

        return $query;
    }

    /**
     * {@inheritdoc}
     */
    protected function queryCacheBuilder(): ?self
    {
        return $this;
    }

    /**
     * {@inheritdoc}
     */
    public function useWritePdo()
    {
        // Do not cache when using the write pdo for query.
        $this->dontCache();

        // Call parent method
        parent::useWritePdo();

        return $this;
    }

    /**
     * Add a subselect expression to the query.
     *
     * @param  \Closure|$this|string  $query
     * @param  string  $as
     * @return $this
     *
     * @throws \InvalidArgumentException
     */
    public function selectSub($query, $as)
    {
        if (! is_string($query) && get_class($query) == self::class) {
            $this->appendCacheTags($query->getCacheTags() ?? []);
        }

        return parent::selectSub($query, $as);
    }
}
