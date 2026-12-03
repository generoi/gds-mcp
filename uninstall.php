<?php

/**
 * Remove everything the OAuth module stores.
 *
 * Deleting the plugin must not leave live credentials behind: grants live in
 * user meta and refresh tokens and client registrations in options, none of
 * which WordPress cleans up on its own. Written as direct queries rather than
 * through the module's own classes, since uninstall runs without the plugin
 * loaded.
 */
if (! defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

// Remove per-user OAuth grants, trusted web-fetch hosts, and daily mail
// counters, then clear each affected user's meta object cache so persistent
// object caches (Redis/Memcached) never serve stale credentials.
$userMetaPatterns = [
    '%'.$wpdb->esc_like('_gds_mcp_oauth_grant_').'%',
    '%'.$wpdb->esc_like('gds_mcp_trusted_hosts'),
    $wpdb->esc_like('_gds_mcp_mail_sent_today_').'%',
];

$affectedUsers = [];
foreach ($userMetaPatterns as $pattern) {
    $ids = $wpdb->get_col(
        $wpdb->prepare(
            "SELECT DISTINCT user_id FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
            $pattern
        )
    );
    foreach ($ids as $uid) {
        $affectedUsers[(int) $uid] = true;
    }
    $wpdb->query(
        $wpdb->prepare(
            "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE %s",
            $pattern
        )
    );
}
foreach (array_keys($affectedUsers) as $uid) {
    wp_cache_delete($uid, 'user_meta');
}

$removeSiteOptions = static function (): void {
    global $wpdb;

    foreach (['gds_mcp_oauth_rt_', 'gds_mcp_oauth_client_'] as $prefix) {
        $names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like($prefix).'%'
            )
        );

        foreach ($names as $name) {
            delete_option($name);
        }
    }

    // Clear OAuth DCR throttle and REST input-schema transients via WP's API so
    // external object caches drop them too.
    foreach (['gds_mcp_oauth_reg_', 'gds_mcp_input_schema_'] as $transientPrefix) {
        $names = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                $wpdb->esc_like('_transient_'.$transientPrefix).'%'
            )
        );

        foreach ($names as $name) {
            delete_transient(substr($name, strlen('_transient_')));
        }
    }

    delete_option('gds_mcp_oauth_clients');
    delete_option('gds_mcp_schema_cache_version');
    wp_clear_scheduled_hook('gds_mcp_oauth_cleanup');

    // Polylang strings remembered from wp-admin (Integrations\Polylang\RegisteredStrings).
    delete_option('gds_mcp_pll_registered_strings');

    // Hosts trusted for web-fetch, now and as 0.8 kept them.
    delete_option('gds_mcp_trusted_hosts');
    delete_option('gds_mcp_trusted_web_hosts');
};

// Each site of a network keeps its own refresh tokens and clients.
if (is_multisite()) {
    foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
        switch_to_blog((int) $siteId);
        $removeSiteOptions();
        restore_current_blog();
    }
} else {
    $removeSiteOptions();
}
