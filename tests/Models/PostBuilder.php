<?php

namespace Grafite\QueryCache\Test\Models;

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
