<?php

namespace GeneroWP\MCP\Tests\Integration\Plugins;

use GeneroWP\MCP\Tests\AbilityTestCase;
use WP_Stream\Plugin;

/**
 * Integration tests for gds/activity-query through the Abilities API.
 */
class StreamAbilityTest extends AbilityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(Plugin::class)) {
            $this->markTestSkipped('Stream is not active.');
        }

        // Activity log requires manage_options (admin).
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    public function test_activity_query_registered(): void
    {
        $this->assertAbilityRegistered('gds/activity-query');
    }

    public function test_query_activity_log(): void
    {
        $result = $this->assertAbilitySuccess('gds/activity-query', [
            'per_page' => 5,
        ]);

        $this->assertArrayHasKey('entries', $result);
        $this->assertArrayHasKey('total', $result);
        $this->assertIsArray($result['entries']);
    }

    public function test_query_with_connector_filter(): void
    {
        $result = $this->assertAbilitySuccess('gds/activity-query', [
            'connector' => 'posts',
            'per_page' => 5,
        ]);

        $this->assertArrayHasKey('entries', $result);
    }

    public function test_query_returns_logged_post_creation_event(): void
    {
        $title = 'Stream Audited Post '.uniqid();
        $postId = self::factory()->post->create([
            'post_title' => $title,
            'post_status' => 'publish',
        ]);

        $result = $this->assertAbilitySuccess('gds/activity-query', [
            'connector' => 'posts',
            'search' => $title,
            'per_page' => 10,
        ]);

        $this->assertGreaterThanOrEqual(1, (int) $result['total'], 'Stream should have recorded the created post.');
        $summaries = array_column($result['entries'], 'summary');
        $this->assertNotEmpty(array_filter($summaries, fn ($s) => str_contains((string) $s, $title)));
        wp_delete_post($postId, true);
    }
}
