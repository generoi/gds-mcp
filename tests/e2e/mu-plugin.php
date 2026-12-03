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
