<?php

namespace Grafite\QueryCache\Traits;

use Grafite\QueryCache\Observers\FlushQueryCacheObserver;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

trait FiresPivotEventsTrait
{
    /**
     * Get a new plain query builder for the pivot table.
     *
     * Pivot statements back sync(), toggle(), syncWithoutDetaching(), detach() and
     * updateExistingPivot(), which read the current rows to decide what to write.
     * They always go to the database, so a cached copy never causes a duplicate
     * insert or a missed detach.
     *
     * @return Builder
     */
    public function newPivotStatement()
    {
        $query = parent::newPivotStatement();

        if (method_exists($query, 'dontCache')) {
            $query->dontCache();
        }

        return $query;
    }

    /**
     * Attach a model to the parent.
     *
     * @param  mixed  $id
     * @param  bool  $touch
     */
    public function attach($ids, array $attributes = [], $touch = true)
    {
        [$idsOnly, $idsAttributes] = $this->getIdsWithAttributes($ids, $attributes);

        if ($this->parent->fireModelEvent('pivotAttaching', true, get_class($this->getModel()), $idsOnly, $idsAttributes) === false) {
            return false;
        }

        $parentResult = parent::attach($ids, $attributes, $touch);
        $this->parent->fireModelEvent('pivotAttached', false, get_class($this->getModel()), $idsOnly, $idsAttributes);

        return $parentResult;
    }

    /**
     * Detach models from the relationship.
     *
     * Detaching everything (no IDs) runs Laravel's single DELETE. The related
     * IDs are read for the event payload only when a pivotDetaching or
     * pivotDetached listener other than QueryCache's own observer is
     * registered for the parent model, since that read loads every related ID
     * into memory. Otherwise, and for wildcard listeners, the IDs are [].
     *
     * @param  mixed  $ids
     * @param  bool  $touch
     * @return int|false
     */
    public function detach($ids = null, $touch = true)
    {
        if (is_null($ids)) {
            // Read the attached IDs from the pivot table alone: no join with
            // the related table, and never from the cache, since the pivot
            // statement always goes to the database.
            $idsOnly = $this->pivotDetachListenersNeedIds()
                ? array_values(array_unique($this->newPivotQuery()->pluck($this->relatedPivotKey)->all()))
                : [];
        } else {
            [$idsOnly] = $this->getIdsWithAttributes($ids);
        }

        if ($this->parent->fireModelEvent('pivotDetaching', true, get_class($this->getModel()), $idsOnly) === false) {
            return false;
        }

        $parentResult = parent::detach($ids, $touch);
        $this->parent->fireModelEvent('pivotDetached', false, get_class($this->getModel()), $idsOnly);

        return $parentResult;
    }

    /**
     * Whether a pivotDetaching or pivotDetached listener for the parent model
     * may use the detached IDs. QueryCache's own observer does not; any other
     * listener registered for those events might.
     */
    private function pivotDetachListenersNeedIds(): bool
    {
        $dispatcher = $this->parent::getEventDispatcher();

        if (! $dispatcher) {
            return false;
        }

        if (! method_exists($dispatcher, 'getRawListeners')) {
            return true;
        }

        $listeners = $dispatcher->getRawListeners();
        $parent = get_class($this->parent);

        foreach (['pivotDetaching', 'pivotDetached'] as $event) {
            foreach ($listeners["eloquent.{$event}: {$parent}"] ?? [] as $listener) {
                if ($listener !== FlushQueryCacheObserver::class.'@'.$event) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Update an existing pivot record on the table.
     *
     * @param  mixed  $id
     * @param  bool  $touch
     * @return int
     */
    public function updateExistingPivot($id, array $attributes, $touch = true)
    {
        [$idsOnly, $idsAttributes] = $this->getIdsWithAttributes($id, $attributes);

        if ($this->parent->fireModelEvent('pivotUpdating', true, get_class($this->getModel()), $idsOnly, $idsAttributes) === false) {
            return false;
        }

        $parentResult = parent::updateExistingPivot($id, $attributes, $touch);
        $this->parent->fireModelEvent('pivotUpdated', false, get_class($this->getModel()), $idsOnly, $idsAttributes);

        return $parentResult;
    }

    /**
     * Cleans the ids and ids with attributes
     * Returns an array with and array of ids and array of id => attributes.
     *
     * @param  mixed  $id
     * @param  array  $attributes
     * @return array
     */
    private function getIdsWithAttributes($id, $attributes = [])
    {
        $ids = [];

        if ($id instanceof Model) {
            $ids[$id->getKey()] = $attributes;
        } elseif ($id instanceof Collection) {
            foreach ($id as $model) {
                $ids[$model->getKey()] = $attributes;
            }
        } elseif (is_array($id)) {
            foreach ($id as $key => $attributesArray) {
                if (is_array($attributesArray)) {
                    $ids[$key] = array_merge($attributes, $attributesArray);
                } else {
                    $ids[$attributesArray] = $attributes;
                }
            }
        } elseif (is_int($id) || is_string($id)) {
            $ids[$id] = $attributes;
        }

        $idsOnly = array_keys($ids);

        return [$idsOnly, $ids];
    }
}
