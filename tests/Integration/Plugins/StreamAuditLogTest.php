<?php

namespace GeneroWP\MCP\Tests\Integration\Plugins;

use GeneroWP\MCP\Integrations\Stream\AuditLog;
use GeneroWP\MCP\Integrations\Stream\McpAuditConnector;
use GeneroWP\MCP\Tests\AbilityTestCase;
use WP_Stream\Plugin;

/**
 * End-to-end integration tests verifying that executed Abilities / MCP tool
 * calls are recorded into WP Stream's real database via McpAuditConnector.
 */
class StreamAuditLogTest extends AbilityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists(Plugin::class) || ! function_exists('wp_stream_get_instance')) {
            $this->markTestSkipped('Stream is not active.');
        }

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    public function test_mcp_audit_connector_is_registered_in_stream(): void
    {
        $connectors = wp_stream_get_instance()->connectors->connectors;

        $this->assertArrayHasKey(AuditLog::CONNECTOR, $connectors);
        $this->assertInstanceOf(McpAuditConnector::class, $connectors[AuditLog::CONNECTOR]);
        $this->assertTrue($connectors[AuditLog::CONNECTOR]->is_registered());
    }

    public function test_write_ability_execution_is_logged_to_stream_without_leaking_values(): void
    {
        $secretToken = 'TOP-SECRET-PII-'.uniqid();
        $created = $this->assertAbilitySuccess('gds/content-create', [
            'post_type' => 'post',
            'title' => 'Stream Audit Write Test',
            'content' => sprintf('<!-- wp:paragraph --><p>%s</p><!-- /wp:paragraph -->', $secretToken),
            'status' => 'draft',
        ]);

        $postId = (int) ($created['id'] ?? 0);
        $this->assertGreaterThan(0, $postId);

        $records = wp_stream_get_instance()->db->get_records([
            'connector' => AuditLog::CONNECTOR,
            'action' => AuditLog::ACTION_WRITE,
            'object_id' => $postId,
            'records_per_page' => 10,
        ]);

        $this->assertNotEmpty($records, 'Expected a Stream audit record for gds/content-create');

        $record = $records[0];
        $this->assertSame(AuditLog::CONNECTOR, $record->connector);
        $this->assertSame(AuditLog::CONTEXT_LOCAL, $record->context);
        $this->assertSame(AuditLog::ACTION_WRITE, $record->action);
        $this->assertSame($postId, (int) $record->object_id);
        $this->assertSame(
            'Executed gds/content-create (args: content, post_type, status, title)',
            $record->summary
        );
        $this->assertStringNotContainsString($secretToken, $record->summary);

        $meta = wp_stream_get_instance()->db->get_meta($record->ID);
        $serializedMeta = wp_json_encode($meta);
        $this->assertStringNotContainsString($secretToken, (string) $serializedMeta);
    }

    public function test_readonly_ability_over_remote_route_is_logged_and_queryable(): void
    {
        $previousRoute = $GLOBALS['wp']->query_vars['rest_route'] ?? null;
        $GLOBALS['wp']->query_vars['rest_route'] = '/wp-abilities/v1/abilities/gds/help/run';

        try {
            $this->assertAbilitySuccess('gds/help', []);
        } finally {
            if ($previousRoute === null) {
                unset($GLOBALS['wp']->query_vars['rest_route']);
            } else {
                $GLOBALS['wp']->query_vars['rest_route'] = $previousRoute;
            }
        }

        $queried = $this->assertAbilitySuccess('gds/activity-query', [
            'connector' => AuditLog::CONNECTOR,
            'context' => AuditLog::CONTEXT_REMOTE,
            'action' => AuditLog::ACTION_READ,
            'per_page' => 10,
        ]);

        $this->assertNotEmpty($queried['entries']);
        $summaries = array_column($queried['entries'], 'summary');
        $this->assertContains('Executed gds/help', $summaries);
    }

    public function test_should_log_filter_prevents_stream_record_creation(): void
    {
        $before = wp_stream_get_instance()->db->get_records([
            'connector' => AuditLog::CONNECTOR,
            'records_per_page' => 100,
        ]);

        $skipHelp = static fn (bool $shouldLog, string $abilityName): bool => $abilityName !== 'gds/help';
        add_filter('gds-mcp/stream_audit_should_log', $skipHelp, 10, 2);

        try {
            $this->assertAbilitySuccess('gds/help', []);
        } finally {
            remove_filter('gds-mcp/stream_audit_should_log', $skipHelp, 10);
        }

        $after = wp_stream_get_instance()->db->get_records([
            'connector' => AuditLog::CONNECTOR,
            'records_per_page' => 100,
        ]);

        $this->assertCount(count($before), $after);
    }
}
