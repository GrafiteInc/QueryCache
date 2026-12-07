<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\Eloquent\Builder as EloquentBuilder;
use Grafite\QueryCache\Test\Models\CustomBuilderPost;
use Grafite\QueryCache\Test\Models\Post;
use Grafite\QueryCache\Test\Models\PostBuilder;
use Illuminate\Cache\Events\KeyWritten;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

class BulkReadsTest extends TestCase
{
    /**
     * The query cache keys written since the last call to recordCacheWrites().
     *
     * @var array<int, string>
     */
    protected array $writes = [];

    protected function setUp(): void
    {
        parent::setUp();

        factory(Post::class, 5)->create();

        $this->recordCacheWrites();
    }

    protected function recordCacheWrites(): void
    {
        $this->writes = [];

        Event::listen(KeyWritten::class, function (KeyWritten $event) {
            if (str_contains($event->key, 'select')) {
                $this->writes[] = $event->key;
            }
        });
    }

    /**
     * @return array<string, array{0: \Closure}>
     */
    public static function bulkReadProvider(): array
    {
        $collect = function (iterable $models) {
            return collect($models)->pluck('id')->all();
        };

        return [
            'chunk' => [function ($query) {
                $ids = [];
                $query->orderBy('id')->chunk(2, function ($posts) use (&$ids) {
                    array_push($ids, ...$posts->pluck('id')->all());
                });

                return $ids;
            }],
            'chunkMap' => [fn ($query) => $query->orderBy('id')->chunkMap(fn ($post) => $post->id, 2)->all()],
            'each' => [function ($query) {
                $ids = [];
                $query->orderBy('id')->each(function ($post) use (&$ids) {
                    $ids[] = $post->id;
                }, 2);

                return $ids;
            }],
            'chunkById' => [function ($query) {
                $ids = [];
                $query->chunkById(2, function ($posts) use (&$ids) {
                    array_push($ids, ...$posts->pluck('id')->all());
                });

                return $ids;
            }],
            'chunkByIdDesc' => [function ($query) {
                $ids = [];
                $query->chunkByIdDesc(2, function ($posts) use (&$ids) {
                    array_push($ids, ...$posts->pluck('id')->all());
                });

                return array_reverse($ids);
            }],
            'eachById' => [function ($query) {
                $ids = [];
                $query->eachById(function ($post) use (&$ids) {
                    $ids[] = $post->id;
                }, 2);

                return $ids;
            }],
            'lazy' => [fn ($query) => $collect($query->orderBy('id')->lazy(2))],
            'lazyById' => [fn ($query) => $collect($query->lazyById(2))],
            'lazyByIdDesc' => [fn ($query) => array_reverse($collect($query->lazyByIdDesc(2)))],
        ];
    }

    #[DataProvider('bulkReadProvider')]
    public function test_bulk_reads_skip_the_cache(\Closure $read)
    {
        $this->assertSame(Post::dontCache()->orderBy('id')->pluck('id')->all(), $read(Post::query()));

        $this->assertSame([], $this->writes);
    }

    #[DataProvider('bulkReadProvider')]
    public function test_bulk_reads_on_the_base_query_skip_the_cache(\Closure $read)
    {
        $this->assertSame(Post::dontCache()->orderBy('id')->pluck('id')->all(), $read(Post::query()->toBase()));

        $this->assertSame([], $this->writes);
    }

    #[DataProvider('bulkReadProvider')]
    public function test_bulk_reads_cache_each_page_when_opted_in(\Closure $read)
    {
        $this->assertSame(Post::dontCache()->orderBy('id')->pluck('id')->all(), $read(Post::cacheBulkReads()));

        // Five rows in pages of two: three pages, plus an empty one where the
        // iterator cannot tell the last full page was the end.
        $this->assertGreaterThanOrEqual(3, count($this->writes));
    }

    public function test_cache_is_restored_after_chunk()
    {
        $query = Post::query();
        $query->orderBy('id')->chunk(2, fn () => null);

        $this->assertFalse($query->getQuery()->isCacheAvoided());
    }

    public function test_cache_is_restored_after_lazy_is_iterated()
    {
        $query = Post::query();
        $results = $query->orderBy('id')->lazy(2);

        // Nothing has run yet, so the flag is untouched.
        $this->assertFalse($query->getQuery()->isCacheAvoided());

        $results->all();

        $this->assertFalse($query->getQuery()->isCacheAvoided());
        $this->assertSame([], $this->writes);
    }

    public function test_cache_is_restored_when_lazy_stops_early()
    {
        $query = Post::query();
        $first = $query->orderBy('id')->lazy(2)->first();

        $this->assertNotNull($first);
        $this->assertFalse($query->getQuery()->isCacheAvoided());
        $this->assertSame([], $this->writes);
    }

    public function test_queries_after_a_bulk_read_are_still_cached()
    {
        Post::orderBy('id')->chunk(2, fn () => null);

        Post::get();

        $this->assertCount(1, $this->writes);
    }

    public function test_queries_inside_the_chunk_callback_are_still_cached()
    {
        Post::orderBy('id')->chunk(2, function () {
            Post::where('id', 1)->get();
        });

        $this->assertCount(1, array_unique($this->writes));
    }

    public function test_dont_cache_before_a_bulk_read_is_kept()
    {
        $query = Post::dontCache();
        $query->orderBy('id')->chunk(2, fn () => null);

        $this->assertTrue($query->getQuery()->isCacheAvoided());
    }

    public function test_bulk_read_inside_a_transaction_leaves_the_flag_alone()
    {
        $query = Post::query();

        DB::transaction(fn () => $query->orderBy('id')->chunk(2, fn () => null));

        $this->assertFalse($query->getQuery()->isCacheAvoided());
    }

    public function test_cacheable_models_get_the_bulk_aware_builder()
    {
        $this->assertInstanceOf(EloquentBuilder::class, Post::query());
    }

    public function test_custom_eloquent_builder_is_kept()
    {
        $query = CustomBuilderPost::query();

        $this->assertInstanceOf(PostBuilder::class, $query);

        $query->orderBy('id')->chunk(2, fn () => null);

        $this->assertSame([], $this->writes);
    }

    public function test_cache_bulk_reads_is_kept_on_derived_queries()
    {
        $query = Post::cacheBulkReads()->toBase();

        $this->assertTrue($query->newQuery()->shouldCacheBulkReads());
    }
}
