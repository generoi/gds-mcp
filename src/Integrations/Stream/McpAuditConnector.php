<?php

namespace GeneroWP\MCP\Integrations\Stream;

use WP_Stream\Connector;

/**
 * WP Stream connector recording WordPress Abilities / MCP tool calls.
 *
 * Loaded only when WP_Stream\Connector exists (via AuditLog::registerConnector).
 */
final class McpAuditConnector extends Connector
{
    public string $name = AuditLog::CONNECTOR;

    /**
     * @var string[]
     */
    public array $actions = [
        'wp_after_execute_ability',
    ];

    public function get_label(): string
    {
        return __('MCP', 'gds-mcp');
    }

    /**
     * @return array<string, string>
     */
    public function get_context_labels(): array
    {
        return [
            AuditLog::CONTEXT_REMOTE => __('Remote MCP', 'gds-mcp'),
            AuditLog::CONTEXT_LOCAL => __('Assistant', 'gds-mcp'),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function get_action_labels(): array
    {
        return [
            AuditLog::ACTION_READ => __('Read', 'gds-mcp'),
            AuditLog::ACTION_WRITE => __('Write', 'gds-mcp'),
        ];
    }

    public function callback_wp_after_execute_ability(
        string $abilityName,
        mixed $input = null,
        mixed $result = null,
        mixed $ability = null,
    ): void {
        $entry = AuditLog::buildEntry($abilityName, $input, $result, $ability);
        if ($entry === null) {
            return;
        }

        $this->log(
            $entry['message'],
            $entry['args'],
            $entry['object_id'],
            $entry['context'],
            $entry['action'],
        );
    }
}
