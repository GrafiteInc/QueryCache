<?php

namespace Grafite\QueryCache\Test\Models;

use Grafite\QueryCache\Traits\QueryCacheable;
use Illuminate\Database\Eloquent\Model;

class CustomBuilderPost extends Model
{
    use QueryCacheable;

    protected static string $builder = PostBuilder::class;

    protected $table = 'posts';

    protected $fillable = [
        'name',
    ];
}
