<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\QueryCacheManager;
use Grafite\QueryCache\Test\Models\Page;
use Grafite\QueryCache\Test\Models\Post;
use Grafite\QueryCache\Test\Models\Role;
use Grafite\QueryCache\Test\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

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
}
