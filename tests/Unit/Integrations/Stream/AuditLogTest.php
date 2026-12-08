<?php

namespace GeneroWP\MCP\Tests\Unit\Integrations\Stream;

use GeneroWP\MCP\Integrations\Stream\AuditLog;
use GeneroWP\MCP\Integrations\Stream\McpAuditConnector;
use GeneroWP\MCP\Tests\TestCase;
use WP_Stream\Connector;

class AuditLogTest extends TestCase
{
    public function test_build_entry_logs_only_sorted_arg_keys_never_values(): void
    {
        $ability = new class
        {
            public function get_meta_item(string $key): mixed
            {
                return $key === 'annotations' ? ['readonly' => false] : null;
            }
        };

        $entry = AuditLog::buildEntry(
            'gds/content-update',
            [
                'content' => 'Secret draft body with PII user@example.com',
                'id' => 42,
                'post_type' => 'page',
            ],
            ['id' => 42],
            $ability,
        );

        $this->assertNotNull($entry);
        $this->assertSame('Executed %1$s (args: %2$s)', $entry['message']);
        $this->assertSame('gds/content-update', $entry['args']['ability']);
        $this->assertSame('content, id, post_type', $entry['args']['arg_keys']);
        $this->assertSame(42, $entry['object_id']);
        $this->assertSame(AuditLog::ACTION_WRITE, $entry['action']);
        $this->assertSame(AuditLog::CONTEXT_LOCAL, $entry['context']);
        $this->assertStringNotContainsString('Secret draft body', implode(' ', $entry['args']));
        $this->assertStringNotContainsString('user@example.com', implode(' ', $entry['args']));
    }

    public function test_build_entry_classifies_readonly_ability_and_remote_context(): void
    {
        $ability = new class
        {
            public function get_meta_item(string $key): mixed
            {
                return $key === 'annotations' ? ['readonly' => true] : null;
            }
        };

        $previousRoute = $GLOBALS['wp']->query_vars['rest_route'] ?? null;
        $GLOBALS['wp']->query_vars['rest_route'] = '/wp-abilities/v1/abilities/gds/help/run';

        try {
            $entry = AuditLog::buildEntry('gds/help', [], ['topics' => []], $ability);
        } finally {
            if ($previousRoute === null) {
                unset($GLOBALS['wp']->query_vars['rest_route']);
            } else {
                $GLOBALS['wp']->query_vars['rest_route'] = $previousRoute;
            }
        }

        $this->assertNotNull($entry);
        $this->assertSame('Executed %1$s', $entry['message']);
        $this->assertSame('gds/help', $entry['args']['ability']);
        $this->assertArrayNotHasKey('arg_keys', $entry['args']);
        $this->assertNull($entry['object_id']);
        $this->assertSame(AuditLog::ACTION_READ, $entry['action']);
        $this->assertSame(AuditLog::CONTEXT_REMOTE, $entry['context']);
    }

    public function test_build_entry_extracts_object_id_from_result_when_missing_from_input(): void
    {
        $entry = AuditLog::buildEntry(
            'gds/content-create',
            ['title' => 'New Page', 'post_type' => 'page'],
            ['post_id' => 99],
        );

        $this->assertNotNull($entry);
        $this->assertSame(99, $entry['object_id']);
    }

    public function test_should_log_filter_can_skip_entries(): void
    {
        $filter = static fn (bool $shouldLog, string $abilityName): bool => $abilityName !== 'gds/help';
        add_filter('gds-mcp/stream_audit_should_log', $filter, 10, 2);

        try {
            $this->assertNull(AuditLog::buildEntry('gds/help'));
            $this->assertNotNull(AuditLog::buildEntry('gds/content-update', ['id' => 5]));
        } finally {
            remove_filter('gds-mcp/stream_audit_should_log', $filter, 10);
        }
    }

    public function test_register_connector_respects_stream_presence_and_enabled_filter(): void
    {
        $existing = ['dummy'];
        $registered = AuditLog::registerConnector($existing);

        if (class_exists(Connector::class)) {
            $this->assertCount(2, $registered);
            $this->assertInstanceOf(McpAuditConnector::class, $registered[1]);
        } else {
            $this->assertSame($existing, $registered);
        }

        add_filter('gds-mcp/stream_audit_enabled', '__return_false');
        try {
            $this->assertSame($existing, AuditLog::registerConnector($existing));
        } finally {
            remove_filter('gds-mcp/stream_audit_enabled', '__return_false');
        }
    }
}
