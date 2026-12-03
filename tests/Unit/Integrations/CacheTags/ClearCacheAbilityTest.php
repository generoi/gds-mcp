<?php

namespace GeneroWP\MCP\Tests\Unit\Integrations\CacheTags;

use GeneroWP\MCP\Integrations\CacheTags\ClearCacheAbility;
use WP_UnitTestCase;

class ClearCacheAbilityTest extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    public function test_flush_without_cachetags_says_no_page_cache_was_purged(): void
    {
        if (function_exists('app')) {
            $this->markTestSkipped('sage-cachetags may be bound here.');
        }
        wp_cache_set('probe', 'cached');

        $result = (new ClearCacheAbility)->execute(['type' => 'flush']);

        $this->assertTrue($result['success']);
        $this->assertStringContainsString('no page cache was purged', $result['message']);
        $this->assertFalse(wp_cache_get('probe'), 'On a single site the object cache is flushed.');
    }

    public function test_tags_without_cachetags_is_an_error(): void
    {
        if (function_exists('app')) {
            $this->markTestSkipped('sage-cachetags may be bound here.');
        }
        wp_cache_set('probe', 'cached');

        $result = (new ClearCacheAbility)->execute(['type' => 'tags', 'tags' => ['post:1']]);

        $this->assertWPError($result);
        $this->assertSame('page_cache_not_purged', $result->get_error_code());
        $this->assertSame('cached', wp_cache_get('probe'), 'The object cache is left alone.');
    }

    public function test_execute_tags_requires_tags(): void
    {
        if (! function_exists('app')) {
            $this->markTestSkipped('sage-cachetags is not active.');
        }

        $result = (new ClearCacheAbility)->execute(['type' => 'tags']);

        $this->assertWPError($result);
        $this->assertSame('missing_tags', $result->get_error_code());
    }

    public function test_validate_tags_accepts_safe_tags_and_rejects_malformed_or_excessive(): void
    {
        $validate = new \ReflectionMethod(ClearCacheAbility::class, 'validateTags');

        $valid = $validate->invoke(null, ['post:123', 'term:45', 'archive:post', 'site:1:post:123', 'custom_tag.v1-a'], false);
        $this->assertSame(['post:123', 'term:45', 'archive:post', 'site:1:post:123', 'custom_tag.v1-a'], $valid);

        foreach ([
            [''],
            ['post:123; rm -rf /'],
            ["post:123\nX-Injected: 1"],
            ['post:123 with spaces'],
            [str_repeat('a', 201)],
            [123],
        ] as $bad) {
            $err = $validate->invoke(null, $bad, false);
            $this->assertWPError($err, 'Should reject invalid tag: '.wp_json_encode($bad));
            $this->assertSame('invalid_cache_tag', $err->get_error_code());
        }

        $tooMany = array_map(fn (int $i) => "post:{$i}", range(1, 101));
        $err = $validate->invoke(null, $tooMany, false);
        $this->assertWPError($err);
        $this->assertSame('too_many_tags', $err->get_error_code());
    }
}
