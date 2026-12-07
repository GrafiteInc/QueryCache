<?php

namespace Grafite\QueryCache\Observers;

use Exception;
use Grafite\QueryCache\QueryCacheManager;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;

class FlushQueryCacheObserver
{
    /**
     * Handle the Model "created" event.
     *
     * @return void
     */
    public function created(Model $model)
    {
        $this->invalidateCache($model);
    }

    /**
     * Handle the Model "updated" event.
     *
     * @return void
     */
    public function updated(Model $model)
    {
        $this->invalidateCache($model);
    }

    /**
     * Handle the Model "deleted" event.
     *
     * @return void
     */
    public function deleted(Model $model)
    {
        $this->invalidateCache($model);
    }

    /**
     * Handle the Model "forceDeleted" event.
     *
     * @return void
     */
    public function forceDeleted(Model $model)
    {
        $this->invalidateCache($model);
    }

    /**
     * Handle the Model "restored" event.
     *
     * @return void
     */
    public function restored(Model $model)
    {
        $this->invalidateCache($model);
    }

    /**
     * Handle the Model "pivotAttached" event.
     *
     * @return void
     */
    public function pivotAttached(Model $model, $relation, $pivotedModels)
    {
        $this->invalidateCache($model, $relation, $pivotedModels);
    }

    /**
     * Handle the Model "pivotDetached" event.
     *
     * @return void
     */
    public function pivotDetached(Model $model, $relation, $pivotedModels)
    {
        $this->invalidateCache($model, $relation, $pivotedModels);
    }

    /**
     * Handle the Model "pivotUpdated" event.
     *
     * @return void
     */
    public function pivotUpdated(Model $model, $relation, $pivotedModels)
    {
        $this->invalidateCache($model, $relation, $pivotedModels);
    }

    /**
     * Invalidate the cache for a model.
     *
     * @param  string|null  $relation
     * @param  Collection|null  $pivotedModels
     *
     * @throws Exception
     */
    protected function invalidateCache(Model $model, $relation = null, $pivotedModels = null): void
    {
        $class = get_class($model);

        $tags = $model->getCacheTagsToInvalidateOnUpdate($relation);

        if (! $tags) {
            throw new Exception('Automatic invalidation for '.$class.' works only if at least one tag to be invalidated is specified.');
        }

        $manager = app(QueryCacheManager::class);
        $connection = $model->getConnection();

        $this->flushFor($manager, $connection, $tags);

        // Tags are namespaced per connection. When the related model of a
        // pivot event lives on another connection, its cached queries are
        // stored under that connection's namespace, so flush them there too.
        if (is_string($relation) && is_subclass_of($relation, Model::class)) {
            $relatedConnection = (new $relation)->getConnection();

            if ($manager->namespaceFor($relatedConnection) !== $manager->namespaceFor($connection)) {
                $this->flushFor($manager, $relatedConnection, [$relation]);
            }
        }
    }

    /**
     * Flush tags in a connection's namespace. Inside a transaction, defer to
     * a single flush on commit. Reads in the transaction bypass the cache, so
     * nothing stale can be served.
     */
    protected function flushFor(QueryCacheManager $manager, Connection $connection, array $tags): void
    {
        if ($manager->inTransaction($connection)) {
            $manager->flushAfterCommit($connection, $tags);

            return;
        }

        $manager->flush($tags, $connection);
    }
}
