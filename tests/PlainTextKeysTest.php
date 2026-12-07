<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\Test\Models\Post;
use Illuminate\Support\Facades\DB;

class PlainTextKeysTest extends TestCase
{
    private const SECRET = 'secret-token-XYZ@example.com';

    private function usePlainKeys(bool $plain): void
    {
        config()->set('query-cache.plain_text_keys', $plain);
        $this->app->forgetScopedInstances();
    }

    private function keyFor(string $name): string
    {
        return Post::query()->where('name', $name)->getQuery()->getCacheKey();
    }

    public function test_plain_keys_never_contain_binding_values()
    {
        $this->usePlainKeys(true);

        $key = $this->keyFor(self::SECRET);

        $this->assertStringNotContainsString(self::SECRET, $key);
        $this->assertStringNotContainsString('XYZ', $key);
        $this->assertStringContainsString('select * from "posts" where "name" = ?', $key);
        $this->assertMatchesRegularExpression('/\|b:[0-9a-f]{64}/', $key);
    }

    public function test_plain_keys_still_tell_bindings_apart()
    {
        $this->usePlainKeys(true);

        $this->assertSame($this->keyFor(self::SECRET), $this->keyFor(self::SECRET));
        $this->assertNotSame($this->keyFor(self::SECRET), $this->keyFor('someone-else@example.com'));
    }

    public function test_plain_keys_still_cache_results()
    {
        $this->usePlainKeys(true);

        factory(Post::class)->create(['name' => self::SECRET]);
        factory(Post::class)->create(['name' => 'other']);

        $this->assertCount(1, Post::query()->where('name', self::SECRET)->get());

        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();

        $this->app->forgetScopedInstances();
        $posts = Post::query()->where('name', self::SECRET)->get();

        $this->assertCount(1, $posts);
        $this->assertSame(self::SECRET, $posts->first()->name);
        $this->assertCount(0, DB::connection()->getQueryLog());
    }

    public function test_plain_keys_never_contain_the_looked_up_id()
    {
        $this->usePlainKeys(true);

        $builder = Post::query()->getQuery();

        $this->assertStringNotContainsString('987654321', $builder->getCacheKey('find', '987654321'));
        $this->assertNotSame($builder->getCacheKey('find', '1'), $builder->getCacheKey('find', '2'));
    }

    public function test_hashed_keys_never_contain_binding_values()
    {
        $this->usePlainKeys(false);

        $key = $this->keyFor(self::SECRET);

        $this->assertStringNotContainsString(self::SECRET, $key);
        $this->assertStringNotContainsString('select', $key);
    }
}
