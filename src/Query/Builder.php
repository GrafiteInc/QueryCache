<?php

namespace Grafite\QueryCache\Query;

use Illuminate\Database\Query\Builder as IlluminateBuilder;
use Illuminate\Support\Arr;

class Builder extends IlluminateBuilder
{
    use QueryCaching;

    public function get($columns = ['*'])
    {
        return $this->shouldAvoidCache()
            ? parent::get($columns)
            : $this->getFromQueryCache('get', Arr::wrap($columns));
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

        return $query;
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
