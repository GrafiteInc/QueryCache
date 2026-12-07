<?php

namespace Grafite\QueryCache\Traits;

use Grafite\QueryCache\Eloquent\Builder as EloquentBuilder;
use Grafite\QueryCache\Observers\FlushQueryCacheObserver;
use Grafite\QueryCache\Query\Builder;
use Illuminate\Database\Eloquent\Builder as IlluminateEloquentBuilder;
use Illuminate\Database\Eloquent\Collection;

/**
 * @method static bool flushQueryCache(array $tags = [])
 * @method static bool flushQueryCacheWithTag(string $string)
 * @method static \Illuminate\Database\Query\Builder|static cacheFor(\DateTime|int|null $time)
 * @method static \Illuminate\Database\Query\Builder|static cacheForever()
 * @method static \Illuminate\Database\Query\Builder|static dontCache()
 * @method static \Illuminate\Database\Query\Builder|static doNotCache()
 * @method static \Illuminate\Database\Query\Builder|static cacheDriver(string $cacheDriver)
 * @method static \Illuminate\Database\Query\Builder|static cacheBaseTags(array $tags = [])
 * @method static \Illuminate\Database\Query\Builder|static cacheBulkReads(bool $cacheBulkReads = true)
 */
trait QueryCacheable
{
    use PivotEventTrait;

    /**
     * Boot the trait. Named for Laravel's trait-boot convention so a model's
     * own booted() method cannot silently replace it.
     *
     * Model::observe() instantiates the model, which is not allowed while it
     * is booting, so the observer's handlers are registered directly instead.
     *
     * @return void
     */
    public static function bootQueryCacheable()
    {
        if (! config('query-cache.flush_on_update')) {
            return;
        }

        $observer = static::getFlushQueryCacheObserver();

        foreach (static::queryCacheObservableEvents() as $event) {
            if (method_exists($observer, $event)) {
                static::registerModelEvent($event, $observer.'@'.$event);
            }
        }
    }

    /**
     * Every model event an invalidation observer may handle.
     *
     * @return array<int, string>
     */
    protected static function queryCacheObservableEvents(): array
    {
        return [
            'retrieved', 'creating', 'created', 'updating', 'updated',
            'saving', 'saved', 'deleting', 'deleted', 'trashed',
            'forceDeleting', 'forceDeleted', 'restoring', 'restored', 'replicating',
            'pivotAttaching', 'pivotAttached', 'pivotDetaching', 'pivotDetached',
            'pivotUpdating', 'pivotUpdated',
        ];
    }

    /**
     * Get the observer class name that will
     * observe the changes and will invalidate the cache
     * upon database change.
     *
     * @return string
     */
    protected static function getFlushQueryCacheObserver()
    {
        return FlushQueryCacheObserver::class;
    }

    /**
     * Set the base cache tags that will be present
     * on all queries.
     */
    protected function getCacheBaseTags(): array
    {
        return [
            (string) static::class,
        ];
    }

    /**
     * When invalidating automatically on update, you can specify
     * which tags to invalidate.
     *
     * @param  string|null  $relation
     * @param  Collection|null  $pivotedModels
     */
    public function getCacheTagsToInvalidateOnUpdate($relation = null, $pivotedModels = null): array
    {
        $baseTags = $this->getCacheBaseTags();

        if (is_null($relation)) {
            return $baseTags;
        }

        return array_merge($baseTags, [$relation]);
    }

    /**
     * Create a new Eloquent query builder for the model.
     *
     * Laravel's own builder is swapped for one that skips the cache during
     * bulk reads. A custom builder (static::$builder or #[UseEloquentBuilder])
     * is kept as is; it can use BypassesCacheForBulkReads to do the same.
     *
     * @param  \Illuminate\Database\Query\Builder  $query
     * @return IlluminateEloquentBuilder
     */
    public function newEloquentBuilder($query)
    {
        $builder = parent::newEloquentBuilder($query);

        return get_class($builder) === IlluminateEloquentBuilder::class
            ? new EloquentBuilder($query)
            : $builder;
    }

    /**
     * {@inheritdoc}
     */
    protected function newBaseQueryBuilder()
    {
        $connection = $this->getConnection();

        $builder = new Builder(
            $connection,
            $connection->getQueryGrammar(),
            $connection->getPostProcessor()
        );

        if (property_exists($this, 'cacheFor')) {
            $builder->cacheFor($this->cacheFor);
        }

        return $builder->cacheBaseTags($this->getCacheBaseTags());
    }
}
