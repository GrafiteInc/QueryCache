<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\Test\Models\Post;
use Illuminate\Support\Facades\Cache;

class CountTest extends TestCase
{
    /**
     * @dataProvider strictModeContextProvider
     */
    public function test_count()
    {
        factory(Post::class, 5)->create();
        $postsCount = Post::query()->count();
        $cache = cache()->get($this->storedCacheKey($this->queryKey('get'.$this->aggregateSql().''), ['Grafite\QueryCache\Test\Models\Post']));

        $this->assertNotNull($cache);

        $this->assertEquals(
            $cache->first()->aggregate,
            $postsCount
        );
    }

    public function test_count_with_columns()
    {
        factory(Post::class, 5)->create();
        $postsCount = Post::query()->count('name');
        $cache = Cache::get($this->storedCacheKey($this->queryKey('get'.$this->aggregateSql('count', 'name').''), ['Grafite\QueryCache\Test\Models\Post']));

        $this->assertNotNull($cache);

        $this->assertEquals(
            $cache->first()->aggregate,
            $postsCount
        );
    }
}
