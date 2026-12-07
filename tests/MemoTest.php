<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\Test\Models\Post;

class MemoTest extends TestCase
{
    /**
     * @dataProvider strictModeContextProvider
     */
    public function test_memo_cache_is_used()
    {
        if (! method_exists(cache(), 'memo')) {
            $this->markTestSkipped('Memo cache is not available.');
        }

        $post = factory(Post::class)->create();
        $storedPosts = Post::get();
        $tagKey = $this->tagKey('Grafite\QueryCache\Test\Models\Post');
        $cacheKey = $tagKey.':'.$this->queryKey('getselect * from "posts"a:0:{}');

        // Check that the memoized cache has the key
        $this->assertTrue(cache()->memo()->has($cacheKey));

        // Get the memoized value
        $memoizedValue = cache()->memo()->get($cacheKey);
        $this->assertNotNull($memoizedValue);

        $this->assertEquals(
            $memoizedValue->first()->id,
            $storedPosts->first()->id
        );

        $this->assertEquals(
            $memoizedValue->first()->id,
            $post->id
        );
    }

    /**
     * @dataProvider strictModeContextProvider
     */
    public function test_memo_cache_count()
    {
        if (! method_exists(cache(), 'memo')) {
            $this->markTestSkipped('Memo cache is not available.');
        }

        factory(Post::class, 5)->create();
        $postsCount = Post::query()->count();
        $tagKey = $this->tagKey('Grafite\QueryCache\Test\Models\Post');
        $cacheKey = $tagKey.':'.$this->queryKey('get'.$this->aggregateSql().'a:0:{}');

        // Check that the memoized cache has the key
        $this->assertTrue(cache()->memo()->has($cacheKey));

        // Get the memoized value and verify it matches
        $memoizedValue = cache()->memo()->get($cacheKey);
        $this->assertNotNull($memoizedValue);

        $this->assertEquals(
            $memoizedValue->first()->aggregate,
            $postsCount
        );
    }

    /**
     * @dataProvider strictModeContextProvider
     */
    public function test_memo_cache_first()
    {
        if (! method_exists(cache(), 'memo')) {
            $this->markTestSkipped('Memo cache is not available.');
        }

        $post = factory(Post::class)->create();
        $storedPost = Post::first();
        $tagKey = $this->tagKey('Grafite\QueryCache\Test\Models\Post');
        $cacheKey = $tagKey.':'.$this->queryKey('getselect * from "posts" limit 1a:0:{}');

        // Check that the memoized cache has the key
        $this->assertTrue(cache()->memo()->has($cacheKey));

        // Get the memoized value
        $memoizedValue = cache()->memo()->get($cacheKey);
        $this->assertNotNull($memoizedValue);

        $this->assertEquals(
            $memoizedValue->first()->id,
            $storedPost->id
        );

        $this->assertEquals(
            $memoizedValue->first()->id,
            $post->id
        );
    }
}
