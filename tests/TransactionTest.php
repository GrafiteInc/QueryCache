<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\Test\Models\Post;
use Illuminate\Support\Facades\DB;

class TransactionTest extends TestCase
{
    private const TAG = 'Grafite\QueryCache\Test\Models\Post';

    private function key(): string
    {
        return $this->queryKey('getselect * from "posts"');
    }

    protected function tearDown(): void
    {
        // A failed assertion mid-transaction would otherwise leave the SQLite
        // file locked and hang the next test.
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }

        parent::tearDown();
    }

    public function test_reads_inside_a_transaction_are_not_cached()
    {
        factory(Post::class)->create();

        DB::transaction(function () {
            Post::get();
        });

        $this->assertNull($this->getCacheWithTags($this->key(), [self::TAG]));

        Post::get();

        $this->assertNotNull($this->getCacheWithTags($this->key(), [self::TAG]));
    }

    public function test_reads_inside_a_transaction_are_cached_when_disabled()
    {
        config()->set('query-cache.skip_in_transactions', false);

        factory(Post::class)->create();

        DB::transaction(function () {
            Post::get();
        });

        $this->assertNotNull($this->getCacheWithTags($this->key(), [self::TAG]));
    }

    public function test_writes_inside_a_transaction_flush_on_commit()
    {
        factory(Post::class)->create();
        Post::get();

        DB::beginTransaction();

        factory(Post::class)->create();

        $this->assertNotNull($this->getCacheWithTags($this->key(), [self::TAG]));

        DB::commit();

        $this->assertNull($this->getCacheWithTags($this->key(), [self::TAG]));
        $this->assertCount(2, Post::get());
    }

    public function test_rolled_back_writes_do_not_flush()
    {
        factory(Post::class)->create();
        Post::get();

        DB::beginTransaction();
        factory(Post::class)->create();
        DB::rollBack();

        $this->assertNotNull($this->getCacheWithTags($this->key(), [self::TAG]));
        $this->assertCount(1, Post::get());
    }

    public function test_many_writes_in_a_transaction_share_a_single_flush()
    {
        $manager = $this->spyOnQueryCacheManager();
        $manager->shouldReceive('flushTags')->once()->passthru();

        DB::transaction(function () {
            factory(Post::class, 5)->create();
        });

        $this->assertCount(5, Post::get());
    }

    public function test_rolled_back_savepoint_keeps_the_outer_flush()
    {
        factory(Post::class)->create();
        Post::get();

        DB::beginTransaction();
        factory(Post::class)->create();

        DB::beginTransaction();
        factory(Post::class)->create();
        DB::rollBack();

        DB::commit();

        $this->assertNull($this->getCacheWithTags($this->key(), [self::TAG]));
        $this->assertCount(2, Post::get());
    }

    public function test_thousands_of_writes_register_a_single_after_commit_callback()
    {
        factory(Post::class)->create();
        Post::get();

        $manager = $this->spyOnQueryCacheManager();
        $manager->shouldReceive('flushTags')->once()->passthru();

        DB::beginTransaction();

        $before = $this->callbacksOnCurrentTransaction();

        factory(Post::class, 2000)->create();

        $this->assertSame(1, $this->callbacksOnCurrentTransaction() - $before);

        DB::commit();

        $this->assertNull($this->getCacheWithTags($this->key(), [self::TAG]));
        $this->assertCount(2001, Post::get());
    }

    public function test_outer_write_after_a_rolled_back_savepoint_still_flushes()
    {
        factory(Post::class)->create();
        Post::get();

        DB::beginTransaction();

        DB::beginTransaction();
        factory(Post::class)->create();
        DB::rollBack();

        factory(Post::class)->create();

        DB::commit();

        $this->assertNull($this->getCacheWithTags($this->key(), [self::TAG]));
        $this->assertCount(2, Post::get());
    }

    public function test_savepoint_writes_reuse_the_outer_callback()
    {
        factory(Post::class)->create();
        Post::get();

        $manager = $this->spyOnQueryCacheManager();
        $manager->shouldReceive('flushTags')->once()->passthru();

        DB::beginTransaction();
        factory(Post::class)->create();

        DB::beginTransaction();
        $before = $this->callbacksOnCurrentTransaction();
        factory(Post::class, 50)->create();
        $this->assertSame(0, $this->callbacksOnCurrentTransaction() - $before);
        DB::commit();

        DB::commit();

        $this->assertNull($this->getCacheWithTags($this->key(), [self::TAG]));
        $this->assertCount(52, Post::get());
    }

    public function test_outer_write_after_a_committed_savepoint_flushes_once()
    {
        factory(Post::class)->create();
        Post::get();

        $manager = $this->spyOnQueryCacheManager();
        $manager->shouldReceive('flushTags')->once()->passthru();

        DB::beginTransaction();

        DB::beginTransaction();
        factory(Post::class)->create();
        DB::commit();

        factory(Post::class)->create();

        DB::commit();

        $this->assertNull($this->getCacheWithTags($this->key(), [self::TAG]));
        $this->assertCount(3, Post::get());
    }

    public function test_a_new_transaction_registers_again_after_a_rollback()
    {
        factory(Post::class)->create();
        Post::get();

        DB::beginTransaction();
        factory(Post::class)->create();
        DB::rollBack();

        $this->assertNotNull($this->getCacheWithTags($this->key(), [self::TAG]));

        DB::beginTransaction();
        $before = $this->callbacksOnCurrentTransaction();
        factory(Post::class)->create();
        $this->assertSame(1, $this->callbacksOnCurrentTransaction() - $before);
        DB::commit();

        $this->assertNull($this->getCacheWithTags($this->key(), [self::TAG]));
        $this->assertCount(2, Post::get());
    }

    /**
     * Count the after-commit callbacks on the transaction new callbacks
     * attach to.
     */
    private function callbacksOnCurrentTransaction(): int
    {
        return count(app('db.transactions')->callbackApplicableTransactions()->last()->getCallbacks());
    }
}
