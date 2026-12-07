<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\Test\Models\Role;
use Grafite\QueryCache\Test\Models\User;
use Illuminate\Support\Facades\DB;

class FlushCacheOnUpdatePivotTest extends TestCase
{
    public function test_belongs_to_many()
    {
        $key = $this->queryKey('getselect "roles".*, "role_user"."user_id" as "pivot_user_id", "role_user"."role_id" as "pivot_role_id" from "roles" inner join "role_user" on "roles"."id" = "role_user"."role_id" where "role_user"."user_id" = ?a:1:{i:0;i:1;}');

        $user = factory(User::class)->create();
        $role = factory(Role::class)->create();

        $storedRoles = $user->roles()->get();

        $cache = $this->getCacheWithTags($key, [
            'Grafite\QueryCache\Test\Models\Role',
        ]);

        $this->assertNull($cache->first());
        $this->assertEquals(0, $storedRoles->count());
        $this->assertEquals(0, DB::table('role_user')->count());

        // This should flush the cache, but it doesn't because of some Laravel stuff I guess?
        $user->roles()->attach($role->id);

        // We can see there is an attached role
        $this->assertEquals(1, DB::table('role_user')->count());

        // This shouldnt be needed because the attach should flush the cache
        // Role::flushQueryCache();

        $storedRoles = $user->roles()->get();

        $this->assertEquals(
            $role->id,
            $storedRoles->first()->id
        );

        $user->roles()->detach($role->id);

        // There is no easy way around this, so we have to do it manually
        // Role::flushQueryCache();

        $storedRoles = $user->roles()->get();

        $this->assertEquals(0, $storedRoles->count());
    }

    public function test_belongs_to_many_with_sync()
    {
        $key = $this->queryKey('getselect "roles".*, "role_user"."user_id" as "pivot_user_id", "role_user"."role_id" as "pivot_role_id" from "roles" inner join "role_user" on "roles"."id" = "role_user"."role_id" where "role_user"."user_id" = ?a:1:{i:0;i:1;}');

        $user = factory(User::class)->create();
        $role = factory(Role::class)->create();

        $storedRoles = $user->roles()->get();

        $cache = $this->getCacheWithTags($key, [
            'Grafite\QueryCache\Test\Models\Role',
        ]);

        $this->assertNull($cache->first());
        $this->assertEquals(0, $storedRoles->count());
        $this->assertEquals(0, DB::table('role_user')->count());

        $user->roles()->sync($role->id);

        // We can see there is an attached role
        $this->assertEquals(1, DB::table('role_user')->count());

        $storedRoles = $user->roles()->get();

        $this->assertEquals(
            $role->id,
            $storedRoles->first()->id
        );

        $user->roles()->detach($role->id);

        $storedRoles = $user->roles()->get();

        $this->assertEquals(0, $storedRoles->count());
    }

    public function test_sync_reads_the_current_pivot_rows_not_a_cached_copy()
    {
        $user = factory(User::class)->create();
        [$first, $second] = factory(Role::class, 2)->create();

        foreach ([$first, $second, $first, $second] as $role) {
            $user->roles()->sync([$role->id]);

            $this->assertSame([$role->id], DB::table('role_user')->where('user_id', $user->id)->pluck('role_id')->map(fn ($id) => (int) $id)->all());
        }
    }

    public function test_sync_without_detaching_does_not_attach_a_role_twice()
    {
        $user = factory(User::class)->create();
        $role = factory(Role::class)->create();

        $user->roles()->syncWithoutDetaching([$role->id]);
        $user->roles()->syncWithoutDetaching([$role->id]);

        $this->assertSame(1, DB::table('role_user')->count());
    }

    public function test_toggle_reads_the_current_pivot_rows()
    {
        $user = factory(User::class)->create();
        $role = factory(Role::class)->create();

        $user->roles()->toggle([$role->id]);
        $user->roles()->toggle([$role->id]);
        $user->roles()->toggle([$role->id]);

        $this->assertSame(1, DB::table('role_user')->count());
    }

    public function test_pivot_statements_are_not_cached()
    {
        $this->assertTrue((new User)->roles()->newPivotStatement()->shouldAvoidCache());
    }
}
