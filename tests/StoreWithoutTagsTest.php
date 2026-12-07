<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\QueryCacheManager;
use Grafite\QueryCache\Test\Models\Page;
use Grafite\QueryCache\Test\Models\Post;
use Grafite\QueryCache\Test\Models\Role;
use Grafite\QueryCache\Test\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Stores without tags share their keyspace with the rest of the application
 * (rate limits, locks, ...), so automatic model invalidation must never wipe
 * them. Even in "tags" mode they fall back to versioned keys.
 */
class StoreWithoutTagsTest extends TestCase
{
    private ?string $store = null;

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        if ($this->store) {
            Cache::store($this->store)->flush();
        }

        parent::tearDown();
    }

    public static function storeProvider(): iterable
    {
        yield 'file' => ['file'];
        yield 'database' => ['database'];
    }

    private function useStore(string $store, array $config = []): void
    {
        config()->set('cache.stores.database.connection', 'sqlite');
        config()->set('query-cache.cache_driver', $store);

        // These tests cover the fallback from "tags" mode, so opt into it.
        foreach ($config + ['invalidation' => 'tags'] as $key => $value) {
            config()->set('query-cache.'.$key, $value);
        }

        $this->store = $store;
        $this->newRequest();

        Cache::store($store)->put('unrelated', 'still here', 600);
    }

    /**
     * Drop the request-scoped state so the next read has to consult the store.
     */
    private function newRequest(): void
    {
        $this->app->forgetScopedInstances();
    }

    /**
     * Count queries against the posts table; the database store runs its own
     * cache queries on the same connection.
     */
    private function countPostQueries(callable $callback): int
    {
        DB::connection()->flushQueryLog();
        DB::connection()->enableQueryLog();

        $callback();

        return count(array_filter(
            DB::connection()->getQueryLog(),
            fn ($query) => str_contains($query['query'], '"posts"')
        ));
    }

    private function assertUnrelatedEntrySurvives(): void
    {
        $this->assertSame('still here', Cache::store($this->store)->get('unrelated'));
    }

    #[DataProvider('storeProvider')]
    public function test_an_unrelated_entry_survives_automatic_invalidation(string $store)
    {
        $this->useStore($store);

        $manager = app(QueryCacheManager::class);
        $this->assertSame('tags', $manager->config['invalidation']);
        $this->assertFalse(Cache::store($store)->supportsTags());

        // create
        $page = factory(Page::class)->create(['name' => 'a']);
        $this->assertSame('a', Page::first()->name);
        $this->assertUnrelatedEntrySurvives();

        // update
        $page->update(['name' => 'b']);
        $this->newRequest();
        $this->assertSame('b', Page::first()->name);
        $this->assertUnrelatedEntrySurvives();

        // delete
        $page->delete();
        $this->newRequest();
        $this->assertCount(0, Page::get());
        $this->assertUnrelatedEntrySurvives();

        // pivot attach / detach
        $user = factory(User::class)->create();
        $role = factory(Role::class)->create();
        $this->assertCount(0, $user->roles()->get());

        $user->roles()->attach($role->id);
        $this->newRequest();
        $this->assertCount(1, $user->roles()->get());
        $this->assertUnrelatedEntrySurvives();

        $user->roles()->detach($role->id);
        $this->newRequest();
        $this->assertCount(0, $user->roles()->get());
        $this->assertUnrelatedEntrySurvives();

        // a write deferred until a transaction commits
        $this->assertCount(0, Post::get());
        DB::transaction(fn () => factory(Post::class, 2)->create());
        $this->newRequest();
        $this->assertCount(2, Post::get());
        $this->assertUnrelatedEntrySurvives();
    }

    #[DataProvider('storeProvider')]
    public function test_writes_to_other_models_leave_cached_queries_alone(string $store)
    {
        $this->useStore($store);

        factory(Post::class)->create();
        Post::get();

        factory(User::class)->create();

        $this->newRequest();
        $this->assertSame(0, $this->countPostQueries(fn () => $this->assertCount(1, Post::get())));
    }

    #[DataProvider('storeProvider')]
    public function test_the_whole_store_is_flushed_only_when_opted_in(string $store)
    {
        $this->useStore($store, ['flush_store_without_tags' => true]);

        factory(Post::class)->create();
        Post::get();
        factory(Post::class)->create();

        $this->assertNull(Cache::store($store)->get('unrelated'));

        $this->newRequest();
        $this->assertCount(2, Post::get());
    }
}
