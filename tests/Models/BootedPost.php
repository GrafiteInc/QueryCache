<?php

namespace Grafite\QueryCache\Test\Models;

use Grafite\QueryCache\Traits\QueryCacheable;
use Illuminate\Database\Eloquent\Model;

/**
 * A model that defines its own booted() hook, which must not stop the
 * trait from registering cache invalidation.
 */
class BootedPost extends Model
{
    use QueryCacheable;

    public static bool $bootedRan = false;

    protected $table = 'posts';

    protected $fillable = [
        'name',
    ];

    protected static function booted()
    {
        static::$bootedRan = true;
    }
}
