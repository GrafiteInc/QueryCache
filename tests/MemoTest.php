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
        $cacheKey = $this->storedCacheKey($this->queryKey('getselect * from "posts"'), ['Grafite\QueryCache\Test\Models\Post']);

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
        $cacheKey = $this->storedCacheKey($this->queryKey('get'.$this->aggregateSql().''), ['Grafite\QueryCache\Test\Models\Post']);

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
        $cacheKey = $this->storedCacheKey($this->queryKey('getselect * from "posts" limit 1'), ['Grafite\QueryCache\Test\Models\Post']);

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
