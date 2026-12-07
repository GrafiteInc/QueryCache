<?php

namespace Grafite\QueryCache\Test;

use Grafite\QueryCache\QueryCacheManager;

/**
 * Versioned invalidation is the default, so a model write is an O(1) version
 * bump instead of a tag flush whose cost grows with the cached queries.
 */
class DefaultInvalidationTest extends TestCase
{
    public function test_the_manager_defaults_to_versioned_invalidation()
    {
        $manager = new QueryCacheManager([]);

        $this->assertSame('versioned', $manager->config['invalidation']);
        $this->assertTrue($manager->versioned());
    }

    public function test_the_published_config_defaults_to_versioned_invalidation()
    {
        $previous = getenv('QUERY_CACHE_INVALIDATION');
        putenv('QUERY_CACHE_INVALIDATION');
        unset($_ENV['QUERY_CACHE_INVALIDATION'], $_SERVER['QUERY_CACHE_INVALIDATION']);

        try {
            $config = require __DIR__.'/../config/query-cache.php';
        } finally {
            if ($previous !== false) {
                putenv('QUERY_CACHE_INVALIDATION='.$previous);
            }
        }

        $this->assertSame('versioned', $config['invalidation']);
    }

    public function test_tags_mode_is_still_available_when_configured()
    {
        // On a store that supports tags (whatever store the suite runs on).
        $manager = new QueryCacheManager(['invalidation' => 'tags', 'cache_driver' => 'array']);

        $this->assertSame('tags', $manager->invalidationMode());
    }
}
