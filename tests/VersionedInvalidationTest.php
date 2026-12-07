<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\QueryCacheManager;
use Grafite\QueryCache\Test\Models\Page;
use Grafite\QueryCache\Test\Models\Post;
use Grafite\QueryCache\Test\Models\Role;
use Grafite\QueryCache\Test\Models\User;
use Illuminate\Cache\ArrayStore;
use Illuminate\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Mockery;

class VersionedInvalidationTest extends TestCase
{
    public function getEnvironmentSetUp($app)
    {
        parent::getEnvironmentSetUp($app);

        $app['config']->set('query-cache.invalidation', 'versioned');
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    /**
     * Drop the request-scoped state (memo and resolved versions) so the next
     * read behaves like a fresh request and has to consult the cache backend.
     */
    private function newRequest(): void
    {
        $this->app->forgetScopedInstances();
    }

    private function countQueries(callable $callback): int
    {
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $callback();

        return count(DB::connection()->getQueryLog());
    }

    public function test_results_are_cached_across_requests()
    {
        factory(Post::class, 2)->create();
        Post::get();

        $this->newRequest();

        $this->assertSame(0, $this->countQueries(fn () => $this->assertCount(2, Post::get())));
    }

    public function test_create_update_and_delete_invalidate()
    {
        $page = factory(Page::class)->create(['name' => 'a']);
        $this->assertSame('a', Page::first()->name);

        $page->update(['name' => 'b']);
        $this->newRequest();
        $this->assertSame('b', Page::first()->name);

        factory(Page::class)->create();
        $this->newRequest();
        $this->assertCount(2, Page::get());

        $page->delete();
        $this->newRequest();
        $this->assertCount(1, Page::get());
    }

    public function test_a_write_bumps_the_version_seen_by_other_requests()
    {
        factory(Post::class)->create();
        Post::get();

        // Another request reads, then this one writes: the next request must
        // not be served the entry written under the old version.
        $this->newRequest();
        factory(Post::class)->create();

        $this->newRequest();
        $this->assertCount(2, Post::get());
    }

    public function test_writes_to_other_models_leave_the_cache_alone()
    {
        factory(Post::class)->create();
        Post::get();

        factory(User::class)->create();

        $this->newRequest();
        $this->assertSame(0, $this->countQueries(fn () => Post::get()));
    }

    public function test_pivot_changes_invalidate_the_relation()
    {
        $user = factory(User::class)->create();
        $role = factory(Role::class)->create();

        $this->assertCount(0, $user->roles()->get());

        $user->roles()->attach($role->id);
        $this->newRequest();
        $this->assertCount(1, $user->roles()->get());

        $user->roles()->sync([]);
        $this->newRequest();
        $this->assertCount(0, $user->roles()->get());

        $user->roles()->attach($role->id);
        $user->roles()->detach();
        $this->newRequest();
        $this->assertCount(0, $user->roles()->get());
    }

    public function test_writes_in_a_transaction_bump_the_version_on_commit()
    {
        factory(Post::class)->create();
        Post::get();

        DB::transaction(function () {
            factory(Post::class, 3)->create();
        });

        $this->newRequest();
        $this->assertCount(4, Post::get());
    }

    public function test_flushing_never_wipes_the_whole_store()
    {
        config()->set('cache.default', 'file');
        config()->set('query-cache.cache_driver', 'file');
        $this->newRequest();

        Cache::store('file')->put('unrelated', 'still here', 60);

        factory(Post::class)->create();
        Post::get();
        factory(Post::class)->create();

        $this->assertSame('still here', Cache::store('file')->get('unrelated'));

        $this->newRequest();
        $this->assertCount(2, Post::get());

        Cache::store('file')->flush();
    }

    public function test_versions_are_loaded_once_per_request()
    {
        factory(Post::class)->create();

        $manager = app(QueryCacheManager::class);

        $first = $manager->tagVersions([Post::class]);
        Cache::flush();

        $this->assertSame($first, $manager->tagVersions([Post::class]));
    }

    public function test_cache_forever_is_capped_at_the_ttl()
    {
        // travel() moves Laravel's clock, which Redis expiry does not follow.
        config()->set('query-cache.cache_driver', 'array');
        config()->set('query-cache.ttl', 60);

        factory(Post::class)->create();

        Post::cacheForever()->get();

        $this->travel(61)->seconds();
        $this->newRequest();

        $this->assertSame(1, $this->countQueries(fn () => Post::get()));
    }

    public function test_a_version_added_by_another_worker_wins_the_race()
    {
        $cache = Mockery::mock(Repository::class);
        $cache->shouldReceive('many')->once()->andReturn(['qc:version:a' => null]);
        $cache->shouldReceive('add')->once()->with('qc:version:a', Mockery::type('string'), QueryCacheManager::VERSION_TTL)->andReturn(false);
        $cache->shouldReceive('get')->once()->with('qc:version:a')->andReturn('winner');
        $cache->shouldNotReceive('forever');

        $manager = $this->managerWithCache($cache);

        $this->assertSame(['winner'], $manager->tagVersions(['a']));
        $this->assertSame(['winner'], $manager->tagVersions(['a']));
    }

    public function test_a_version_added_first_is_kept()
    {
        $added = null;

        $cache = Mockery::mock(Repository::class);
        $cache->shouldReceive('many')->once()->andReturn(['qc:version:a' => null]);
        $cache->shouldReceive('add')->once()->with('qc:version:a', Mockery::on(function ($version) use (&$added) {
            $added = $version;

            return is_string($version);
        }), QueryCacheManager::VERSION_TTL)->andReturn(true);
        $cache->shouldNotReceive('get');
        $cache->shouldNotReceive('forever');

        $versions = $this->managerWithCache($cache)->tagVersions(['a']);

        $this->assertNotNull($added);
        $this->assertSame([$added], $versions);
    }

    public function test_a_version_written_between_the_read_and_the_add_is_not_replaced()
    {
        $store = new Repository(new ArrayStore);

        // Another worker stores its version right after our read misses.
        $cache = Mockery::mock($store)->makePartial();
        $cache->shouldReceive('many')->once()->andReturnUsing(function ($keys) use ($store) {
            $store->forever('qc:version:a', 'winner');

            return array_fill_keys($keys, null);
        });

        $this->assertSame(['winner'], $this->managerWithCache($cache)->tagVersions(['a']));
        $this->assertSame('winner', $store->get('qc:version:a'));
    }

    public function test_a_version_gone_after_a_lost_race_is_replaced()
    {
        $written = null;

        $cache = Mockery::mock(Repository::class);
        $cache->shouldReceive('many')->once()->andReturn(['qc:version:a' => null]);
        $cache->shouldReceive('add')->once()->andReturn(false);
        $cache->shouldReceive('get')->once()->andReturn(null);
        $cache->shouldReceive('forever')->once()->with('qc:version:a', Mockery::on(function ($version) use (&$written) {
            $written = $version;

            return is_string($version);
        }))->andReturn(true);

        $versions = $this->managerWithCache($cache)->tagVersions(['a']);

        $this->assertSame([$written], $versions);
    }

    private function managerWithCache($cache): QueryCacheManager
    {
        $manager = Mockery::mock(QueryCacheManager::class, [[]])->makePartial();
        $manager->shouldReceive('cache')->andReturn($cache);

        return $manager;
    }
}
