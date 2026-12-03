<?php

namespace GeneroWP\MCP\Tests\Unit;

use WP_UnitTestCase;

class UninstallTest extends WP_UnitTestCase
{
    public function test_uninstall_removes_the_oauth_credentials(): void
    {
        update_option('gds_mcp_oauth_rt_abc', ['user' => 1]);
        update_option('gds_mcp_oauth_client_xyz', ['name' => 'Claude']);
        update_option('gds_mcp_oauth_clients', ['xyz']);
        $userId = self::factory()->user->create();
        update_user_meta($userId, 'wp_gds_mcp_oauth_grant_xyz', ['scope' => 'mcp']);
        update_user_meta($userId, '_gds_mcp_mail_sent_today_2026-12-03', 5);
        update_user_option($userId, 'gds_mcp_trusted_hosts', ['a.example']);
        update_option('gds_mcp_trusted_hosts', ['b.example']);
        set_transient('gds_mcp_input_schema_test', ['type' => 'object'], HOUR_IN_SECONDS);
        set_transient('gds_mcp_oauth_reg_test', 3, HOUR_IN_SECONDS);
        // Prime the user_meta object cache before uninstall runs.
        $this->assertNotEmpty(get_user_meta($userId, 'wp_gds_mcp_oauth_grant_xyz', true));

        if (! defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'gds-mcp/gds-mcp.php');
        }
        require dirname(__DIR__, 2).'/uninstall.php';

        $this->assertFalse(get_option('gds_mcp_oauth_rt_abc'));
        $this->assertFalse(get_option('gds_mcp_oauth_client_xyz'));
        $this->assertFalse(get_option('gds_mcp_oauth_clients'));
        $this->assertFalse(get_transient('gds_mcp_input_schema_test'));
        $this->assertFalse(get_transient('gds_mcp_oauth_reg_test'));
        $this->assertSame('', get_user_meta($userId, 'wp_gds_mcp_oauth_grant_xyz', true), 'Object cache must not serve stale deleted grant.');
        $this->assertSame('', get_user_meta($userId, '_gds_mcp_mail_sent_today_2026-12-03', true));
        global $wpdb;
        $this->assertSame('0', $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE '%gds\\_mcp\\_oauth\\_grant\\_%'"));
        $this->assertSame('0', $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key LIKE '%gds\\_mcp\\_trusted\\_hosts'"));
        $this->assertFalse(get_option('gds_mcp_trusted_hosts'));
    }
}
