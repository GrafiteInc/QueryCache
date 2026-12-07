<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\QueryCacheManager;
use Grafite\QueryCache\Test\Models\BootedPost;
use Grafite\QueryCache\Test\Models\Post;
use Grafite\QueryCache\Test\Models\Role;
use Grafite\QueryCache\Test\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

class PerformanceTest extends TestCase
{
    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    private function countQueries(callable $callback): int
    {
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $callback();

        $count = count(DB::connection()->getQueryLog());

        DB::connection()->disableQueryLog();

        return $count;
    }

    public function test_a_reused_builder_keeps_using_the_cache_after_a_miss()
    {
        factory(Post::class, 2)->create();

        $query = Post::query();

        $this->assertSame(1, $this->countQueries(function () use ($query) {
            $query->get();
            $query->get();
            $query->get();
        }));

        $this->assertFalse($query->getQuery()->shouldAvoidCache());
    }

    public function test_results_above_the_row_cap_are_not_memoized()
    {
        config()->set('query-cache.memoize_max_rows', 2);

        factory(Post::class, 3)->create();

        Post::get();
        Post::limit(2)->get();

        // Only the two-row result fits under the cap.
        $this->assertSame(1, app(QueryCacheManager::class)->memoCount());

        // The large result is still cached in the backend.
        $this->assertSame(0, $this->countQueries(fn () => Post::get()));
    }

    public function test_a_write_only_forgets_memoized_results_for_its_own_tags()
    {
        factory(User::class)->create();
        factory(Post::class)->create();

        User::get();
        Post::get();

        // Wipe the backend so only memoized results can avoid the database.
        Cache::flush();

        factory(Post::class)->create();

        $this->assertSame(0, $this->countQueries(fn () => User::get()));
        $this->assertSame(1, $this->countQueries(fn () => $this->assertCount(2, Post::get())));
    }

    public function test_memo_eviction_keeps_the_tag_index_in_step()
    {
        config()->set('query-cache.memoize_limit', 1);

        factory(Post::class, 2)->create();

        Post::where('id', 1)->get();
        Post::where('id', 2)->get();

        $manager = app(QueryCacheManager::class);
        $this->assertSame(1, $manager->memoCount());

        $manager->flush([Post::class]);
        $this->assertSame(0, $manager->memoCount());
    }

    public function test_pluck_is_cached()
    {
        factory(Post::class, 3)->create();

        $first = Post::pluck('name', 'id');

        $this->assertSame(0, $this->countQueries(function () use ($first) {
            $this->assertEquals($first, Post::pluck('name', 'id'));
        }));

        // A write that bypasses model events leaves the cached copy in place.
        DB::table('posts')->update(['name' => 'changed']);
        $this->assertEquals($first, Post::pluck('name', 'id'));
    }

    public function test_plucks_of_different_columns_do_not_share_a_key()
    {
        $post = factory(Post::class)->create();

        $this->assertEquals([$post->name], Post::pluck('name')->all());
        $this->assertEquals([$post->id], Post::pluck('id')->all());
        $this->assertEquals([$post->id => $post->name], Post::pluck('name', 'id')->all());
    }

    public function test_pluck_is_flushed_by_a_model_write()
    {
        factory(Post::class, 2)->create();

        $this->assertCount(2, Post::pluck('id'));

        factory(Post::class)->create();

        $this->assertCount(3, Post::pluck('id'));
    }

    public function test_pluck_returns_a_copy_of_the_memoized_collection()
    {
        factory(Post::class, 2)->create();

        Post::pluck('id')->push(99);

        $this->assertCount(2, Post::pluck('id'));
    }

    public function test_pluck_inside_a_transaction_is_not_cached()
    {
        factory(Post::class)->create();

        DB::beginTransaction();
        Post::pluck('id');
        DB::commit();

        $this->assertSame(1, $this->countQueries(fn () => Post::pluck('id')));
    }

    public function test_exists_is_cached_and_flushed()
    {
        $this->assertFalse(Post::where('name', 'x')->exists());
        $this->assertSame(0, $this->countQueries(fn () => $this->assertFalse(Post::where('name', 'x')->exists())));
        $this->assertTrue(Post::where('name', 'x')->doesntExist());

        Post::create(['name' => 'x']);

        $this->assertTrue(Post::where('name', 'x')->exists());
    }

    public function test_detaching_everything_reads_the_pivot_table_not_the_cache()
    {
        $user = factory(User::class)->create();
        $roles = factory(Role::class, 3)->create();

        $user->roles()->attach($roles->pluck('id')->all());
        $user->roles()->pluck('roles.id');

        // Attach behind the cache's back, so a cached read would miss it.
        DB::table('role_user')->insert(['user_id' => $user->id, 'role_id' => 99]);

        $detached = [];
        User::pivotDetached(function ($model, $relation, $ids) use (&$detached) {
            $detached = $ids;
        });

        $this->assertSame(4, $user->roles()->detach());
        $this->assertSame(0, DB::table('role_user')->count());
        $this->assertEqualsCanonicalizing([...$roles->pluck('id')->all(), 99], $detached);
    }

    public function test_detaching_everything_without_id_listeners_runs_a_single_delete()
    {
        $user = factory(User::class)->create();
        $user->roles()->attach(factory(Role::class, 3)->create()->pluck('id')->all());

        $queries = $this->queryLog(fn () => $this->assertSame(3, $user->roles()->detach()));

        $this->assertCount(1, $queries);
        $this->assertStringStartsWith('delete', strtolower($queries[0]['query']));
        $this->assertSame(0, DB::table('role_user')->count());
    }

    public function test_wildcard_listeners_do_not_force_loading_detach_ids()
    {
        $user = factory(User::class)->create();
        $user->roles()->attach(factory(Role::class, 3)->create()->pluck('id')->all());

        $detached = null;
        Event::listen('eloquent.*', function ($event, $payload) use (&$detached) {
            if ($event === 'eloquent.pivotDetached: '.User::class) {
                $detached = $payload[2];
            }
        });

        $this->assertSame(1, $this->countQueries(fn () => $user->roles()->detach()));
        $this->assertSame([], $detached);
        $this->assertSame(0, DB::table('role_user')->count());
    }

    public function test_a_pivot_detaching_listener_can_halt_detaching_everything()
    {
        $user = factory(User::class)->create();
        $roles = factory(Role::class, 3)->create();
        $user->roles()->attach($roles->pluck('id')->all());

        $detaching = null;
        User::pivotDetaching(function ($model, $relation, $ids) use (&$detaching) {
            $detaching = $ids;

            return false;
        });

        $this->assertFalse($user->roles()->detach());
        $this->assertEqualsCanonicalizing($roles->pluck('id')->all(), $detaching);
        $this->assertSame(3, DB::table('role_user')->count());
    }

    private function queryLog(callable $callback): array
    {
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $callback();

        $log = DB::connection()->getQueryLog();

        DB::connection()->disableQueryLog();

        return $log;
    }

    public function test_a_model_with_its_own_booted_hook_still_invalidates()
    {
        BootedPost::create(['name' => 'one']);

        $this->assertCount(1, BootedPost::get());

        BootedPost::create(['name' => 'two']);

        $this->assertTrue(BootedPost::$bootedRan);
        $this->assertCount(2, BootedPost::get());
    }
}
