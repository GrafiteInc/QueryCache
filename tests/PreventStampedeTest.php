<?php

namespace Grafite\QueryCache\Test;

use Closure;
use Grafite\QueryCache\QueryCacheManager;
use Grafite\QueryCache\Test\Models\Post;
use Illuminate\Cache\Events\CacheMissed;
use Illuminate\Cache\Repository;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Cache\Store;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Mockery;
use ReflectionMethod;

class PreventStampedeTest extends TestCase
{
    /**
     * @dataProvider strictModeContextProvider
     */
    public function test_query_is_cached_when_stampede_protection_is_enabled()
    {
        config()->set('query-cache.prevent_stampede', true);

        $post = factory(Post::class)->create();

        $storedPosts = Post::get();
        $tagKey = 'Grafite\QueryCache\Test\Models\Post';
        $cache = $this->getCacheWithTags($this->queryKey('getselect * from "posts"'), [$tagKey]);

        $this->assertNotNull($cache);

        $this->assertEquals(
            $cache->first()->id,
            $post->id
        );
    }

    /**
     * @dataProvider strictModeContextProvider
     */
    public function test_cached_value_is_reused_on_second_call_with_stampede_protection()
    {
        config()->set('query-cache.prevent_stampede', true);

        factory(Post::class)->create();

        $first = Post::get();
        $second = Post::get();

        $this->assertEquals($first->first()->id, $second->first()->id);

        // A brand new post written directly (bypassing the model events) must
        // not appear until the cache is flushed, proving the second read came
        // from the cache rather than the database.
        DB::table('posts')->insert(['name' => 'uncached', 'created_at' => now(), 'updated_at' => now()]);

        $third = Post::get();
        $this->assertCount($first->count(), $third);
    }

    /**
     * @dataProvider strictModeContextProvider
     */
    public function test_count_is_cached_when_stampede_protection_is_enabled()
    {
        config()->set('query-cache.prevent_stampede', true);

        factory(Post::class, 5)->create();

        $this->assertEquals(5, Post::query()->count());

        $tagKey = 'Grafite\QueryCache\Test\Models\Post';
        $cache = $this->getCacheWithTags($this->queryKey('get'.$this->aggregateSql().''), [$tagKey]);

        $this->assertNotNull($cache);
        $this->assertEquals(5, $cache->first()->aggregate);
    }

    public function test_stampede_protection_is_on_by_default()
    {
        $config = app(QueryCacheManager::class)->config;

        $this->assertTrue($config['prevent_stampede']);
        $this->assertSame(30, $config['stampede_lock_seconds']);
        $this->assertSame(10, $config['stampede_wait_seconds']);
        $this->assertSame('query', $config['stampede_timeout']);
    }

    public function test_waiter_returns_the_value_written_by_the_lock_holder()
    {
        factory(Post::class)->create();

        $query = Post::query()->getQuery();
        $key = $query->getCacheKey('get');

        // Another worker holds the lock and writes the result just after our
        // first read misses, so we can only see it by polling the cache.
        $this->holdLock($key);

        $written = false;
        Event::listen(CacheMissed::class, function () use (&$written, $query, $key) {
            if (! $written) {
                $written = true;
                $query->getCache()->put($key, collect([(object) ['id' => 999, 'name' => 'from cache']]), 60);
            }
        });

        DB::enableQueryLog();
        $start = microtime(true);

        $posts = Post::get();

        $this->assertTrue($written);
        $this->assertSame(999, $posts->first()->id);
        $this->assertCount(0, DB::getQueryLog());

        // One poll interval, not a wait for the lock (10s here).
        $this->assertLessThan(2, microtime(true) - $start);
    }

    public function test_waiter_runs_the_query_when_the_wait_times_out()
    {
        config()->set('query-cache.stampede_wait_seconds', 0);

        factory(Post::class, 2)->create();

        $this->holdLock(Post::query()->getQuery()->getCacheKey('get'));

        $this->assertCount(2, Post::get());
    }

    public function test_waiter_throws_when_configured_to_on_timeout()
    {
        config()->set('query-cache.stampede_wait_seconds', 0);
        config()->set('query-cache.stampede_timeout', 'exception');

        factory(Post::class)->create();

        $this->holdLock(Post::query()->getQuery()->getCacheKey('get'));

        DB::enableQueryLog();

        try {
            Post::get();
            $this->fail('Expected a LockTimeoutException.');
        } catch (LockTimeoutException $e) {
            $this->assertCount(0, DB::getQueryLog());
        }
    }

    public function test_lock_lifetime_comes_from_config()
    {
        config()->set('query-cache.stampede_lock_seconds', 45);

        $lock = Mockery::mock(Lock::class);
        $lock->shouldReceive('get')->once()->andReturn(true);
        $lock->shouldReceive('release')->once()->andReturn(true);

        $store = Mockery::mock(Store::class, LockProvider::class);
        $store->shouldReceive('lock')->once()->with('qc-lock:key', 45)->andReturn($lock);

        $cache = Mockery::mock(Repository::class);
        $cache->shouldReceive('getStore')->andReturn($store);
        $cache->shouldReceive('get')->with('key')->twice()->andReturn(null);
        $cache->shouldReceive('put')->once()->with('key', 'computed', 60);

        $this->assertSame('computed', $this->rememberWithLock($cache, 'key', 60, fn () => 'computed'));
    }

    public function test_lock_is_released_after_a_miss()
    {
        factory(Post::class)->create();

        Post::get();

        $lock = Cache::lock('qc-lock:'.Post::query()->getQuery()->getCacheKey('get'), 10);

        $this->assertTrue($lock->get());
        $lock->release();
    }

    public function test_store_without_locks_falls_back_to_remember()
    {
        $cache = Mockery::mock(Repository::class);
        $cache->shouldReceive('getStore')->andReturn(Mockery::mock(Store::class));
        $cache->shouldReceive('remember')->once()->with('key', 60, Mockery::type('Closure'))->andReturn('value');

        $this->assertSame('value', $this->rememberWithLock($cache, 'key', 60, fn () => 'computed'));
    }

    /**
     * Take the query lock as another worker would, releasing it when the
     * test ends (Redis keeps locks outside the store cache:clear flushes).
     */
    protected function holdLock(string $key): void
    {
        $lock = Cache::lock('qc-lock:'.$key, 10);

        $this->assertTrue($lock->get());
        $this->beforeApplicationDestroyed(fn () => $lock->release());
    }

    /**
     * Call the protected rememberWithLock() on a fresh query.
     *
     * @return mixed
     */
    protected function rememberWithLock(Repository $cache, string $key, int $time, Closure $callback)
    {
        $query = Post::query()->getQuery();

        return (new ReflectionMethod($query, 'rememberWithLock'))->invoke($query, $cache, $key, $time, false, $callback);
    }
}
