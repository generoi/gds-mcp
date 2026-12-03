<?php

/**
 * E2E test harness mu-plugin mounted into wp-env's development site.
 *
 * - Keeps the default MCP Adapter server active even when Gravity Forms 3.1+
 *   is mounted (GF hooks mcp_adapter_create_default_server to turn it off
 *   unless its own MCP setting is enabled).
 * - Enables GDS_MCP_OAUTH if not already defined in wp-config.php so the
 *   OAuth 2.1 browser consent, discovery, and revocation flows are active.
 */
if (! defined('GDS_MCP_OAUTH')) {
    define('GDS_MCP_OAUTH', true);
}

add_filter('mcp_adapter_create_default_server', '__return_true', 99);

// Register a deterministic ACF field group for live E2E discovery & write/read
// tests (includes a Pro repeater when ACF Pro is loaded).
add_action('acf/init', static function (): void {
    if (! function_exists('acf_add_local_field_group')) {
        return;
    }

    $fields = [
        [
            'key' => 'field_e2e_subtitle',
            'label' => 'E2E Subtitle',
            'name' => 'e2e_subtitle',
            'type' => 'text',
        ],
    ];
    if (defined('ACF_PRO')) {
        $fields[] = [
            'key' => 'field_e2e_notes',
            'label' => 'E2E Notes',
            'name' => 'e2e_notes',
            'type' => 'repeater',
            'sub_fields' => [
                [
                    'key' => 'field_e2e_note_text',
                    'label' => 'Text',
                    'name' => 'text',
                    'type' => 'text',
                ],
            ],
        ];
    }

    acf_add_local_field_group([
        'key' => 'group_e2e_post_fields',
        'title' => 'E2E Post Fields',
        'fields' => $fields,
        'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
        'active' => true,
        'show_in_rest' => 1,
    ]);
});
