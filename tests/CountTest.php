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
        $tagKey = $this->tagKey('Grafite\QueryCache\Test\Models\Post');
        $cache = cache()->get($tagKey.':'.$this->queryKey('get'.$this->aggregateSql().'a:0:{}'));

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
        $tagKey = $this->tagKey('Grafite\QueryCache\Test\Models\Post');
        $cache = Cache::get($tagKey.':'.$this->queryKey('get'.$this->aggregateSql('count', 'name').'a:0:{}'));

        $this->assertNotNull($cache);

        $this->assertEquals(
            $cache->first()->aggregate,
            $postsCount
        );
    }
}
