<?php

namespace Grafite\QueryCache\Eloquent;

use Grafite\QueryCache\Concerns\BypassesCacheForBulkReads;
use Grafite\QueryCache\Query\Builder as QueryBuilder;
use Illuminate\Database\Eloquent\Builder as IlluminateBuilder;

/**
 * The Eloquent builder for cacheable models: Laravel's own, except that bulk
 * reads (chunk, each, lazy and their by-id variants) skip the query cache.
 */
class Builder extends IlluminateBuilder
{
    use BypassesCacheForBulkReads;

    /**
     * {@inheritdoc}
     */
    protected function queryCacheBuilder(): ?QueryBuilder
    {
        return $this->query instanceof QueryBuilder ? $this->query : null;
    }
}
