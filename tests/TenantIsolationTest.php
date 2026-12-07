<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\QueryCacheManager;
use Grafite\QueryCache\Test\Models\CentralUser;
use Grafite\QueryCache\Test\Models\Post;
use Grafite\QueryCache\Test\Models\TenantRole;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Two databases served through the same connection name, the way tenancy
 * packages switch tenants, must never share cached results.
 */
class TenantIsolationTest extends TestCase
{
    private string $tenantA;

    private string $tenantB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tenantA = config('database.connections.sqlite.database');
        $this->tenantB = __DIR__.'/database/tenant_b.sqlite';

        file_put_contents($this->tenantB, '');

        config()->set('database.connections.tenant', [
            'driver' => 'sqlite',
            'database' => $this->tenantB,
            'prefix' => '',
        ]);

        $this->artisan('migrate', [
            '--database' => 'tenant',
            '--path' => realpath(__DIR__.'/database/migrations'),
            '--realpath' => true,
        ])->run();

        // Tenant A: two posts. Tenant B: three.
        $this->useTenant($this->tenantA);
        Post::query()->insert([['name' => 'a1'], ['name' => 'a2']]);

        $this->useTenant($this->tenantB);
        Post::query()->insert([['name' => 'b1'], ['name' => 'b2'], ['name' => 'b3']]);

        $this->useTenant($this->tenantA);
        $this->newRequest();
    }

    protected function tearDown(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        $this->useTenant($this->tenantA);
        DB::purge('tenant');

        @unlink($this->tenantB);

        parent::tearDown();
    }

    /**
     * Point the "sqlite" connection at another database, keeping its name.
     */
    private function useTenant(string $database): void
    {
        config()->set('database.connections.sqlite.database', $database);
        DB::purge('sqlite');
    }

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

    /**
     * Run each read on tenant A then tenant B and collect both results.
     *
     * @return array{0: mixed, 1: mixed}
     */
    private function readBoth(callable $read, bool $betweenRequests = true): array
    {
        $this->useTenant($this->tenantA);
        $a = $read();

        if ($betweenRequests) {
            $this->newRequest();
        }

        $this->useTenant($this->tenantB);
        $b = $read();

        return [$a, $b];
    }

    public static function readProvider(): iterable
    {
        $reads = [
            'get' => [fn () => Post::get()->pluck('name')->all(), ['a1', 'a2'], ['b1', 'b2', 'b3']],
            'first' => [fn () => Post::first()->name, 'a1', 'b1'],
            'find' => [fn () => Post::find(1)->name, 'a1', 'b1'],
            'count' => [fn () => Post::count(), 2, 3],
            'pluck' => [fn () => Post::pluck('name')->all(), ['a1', 'a2'], ['b1', 'b2', 'b3']],
            'exists' => [fn () => Post::where('name', 'a1')->exists(), true, false],
            'paginate' => [fn () => Post::paginate(2)->total(), 2, 3],
        ];

        foreach (['memo', 'store', 'untagged store'] as $mode) {
            foreach ($reads as $name => $read) {
                yield "{$name}, {$mode}" => [...$read, $mode];
            }
        }
    }

    /**
     * Modes: "memo" reads both tenants in one request; "store" reads them in
     * separate requests; "untagged store" does so on a store without tags,
     * where the key alone keeps tenants apart.
     */
    #[DataProvider('readProvider')]
    public function test_reads_never_cross_databases_on_the_same_connection_name(callable $read, $expectedA, $expectedB, string $mode)
    {
        if ($mode === 'untagged store') {
            config()->set('query-cache.cache_driver', 'file');
            $this->newRequest();
        }

        try {
            [$a, $b] = $this->readBoth($read, $mode !== 'memo');
        } finally {
            if ($mode === 'untagged store') {
                app('cache')->store('file')->flush();
            }
        }

        $this->assertSame($expectedA, $a);
        $this->assertSame($expectedB, $b);
    }

    public function test_each_database_gets_its_own_namespace()
    {
        $manager = app(QueryCacheManager::class);

        $a = $manager->namespaceFor(DB::connection());
        $this->useTenant($this->tenantB);
        $b = $manager->namespaceFor(DB::connection());

        $this->assertNotSame($a, $b);
        $this->assertSame('sqlite', DB::connection()->getName());
    }

    public function test_a_write_only_invalidates_its_own_database()
    {
        $this->readBoth(fn () => Post::get());

        $this->useTenant($this->tenantA);
        Post::create(['name' => 'a3']);

        $this->newRequest();
        $this->assertCount(3, Post::get());

        // Stores without tags can only flush everything.
        if ($this->driverSupportsTags()) {
            $this->useTenant($this->tenantB);
            $this->assertSame(0, $this->countQueries(fn () => $this->assertCount(3, Post::get())));
        }
    }

    public function test_versioned_invalidation_is_isolated_per_database()
    {
        config()->set('query-cache.invalidation', 'versioned');
        $this->newRequest();

        $this->readBoth(fn () => Post::get());

        $this->useTenant($this->tenantA);
        Post::create(['name' => 'a3']);

        $this->newRequest();
        $this->assertCount(3, Post::get());

        $this->newRequest();
        $this->useTenant($this->tenantB);
        $this->assertSame(0, $this->countQueries(fn () => $this->assertCount(3, Post::get())));
    }

    public function test_a_flush_deferred_by_a_transaction_lands_in_its_own_database()
    {
        $this->readBoth(fn () => Post::get());

        $this->useTenant($this->tenantA);
        DB::transaction(fn () => Post::create(['name' => 'a3']));

        $this->newRequest();
        $this->assertCount(3, Post::get());

        if ($this->driverSupportsTags()) {
            $this->useTenant($this->tenantB);
            $this->assertSame(0, $this->countQueries(fn () => $this->assertCount(3, Post::get())));
        }
    }

    public function test_the_namespace_resolver_isolates_tenants_sharing_a_database()
    {
        $tenant = 't1';
        QueryCacheManager::resolveNamespaceUsing(function () use (&$tenant) {
            return $tenant;
        });

        $this->assertCount(2, Post::get());

        // Insert without model events, so nothing is flushed.
        DB::table('posts')->insert(['name' => 'a3']);

        $tenant = 't2';
        $this->assertCount(3, Post::get());

        $tenant = 't1';
        $this->assertCount(2, Post::get());
    }

    public function test_a_null_resolver_falls_back_to_the_connection_namespace()
    {
        $manager = app(QueryCacheManager::class);
        $without = $manager->namespaceFor(DB::connection());

        QueryCacheManager::resolveNamespaceUsing(fn () => null);
        $this->assertSame($without, $manager->namespaceFor(DB::connection()));

        QueryCacheManager::resolveNamespaceUsing(fn () => 't1');
        $this->assertNotSame($without, $manager->namespaceFor(DB::connection()));
    }

    public function test_pivot_changes_flush_a_related_model_on_another_connection()
    {
        $user = CentralUser::create(['name' => 'u', 'email' => 'u@example.com', 'password' => 'secret']);
        $role = TenantRole::create(['name' => 'r']);

        $this->assertCount(0, $user->roles()->get());

        $user->roles()->attach($role->id);
        $this->assertCount(1, $user->roles()->get());

        $this->newRequest();
        $this->assertCount(1, $user->roles()->get());

        $user->roles()->detach($role->id);
        $this->assertCount(0, $user->roles()->get());
    }
}
