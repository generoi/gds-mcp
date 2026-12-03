<?php

namespace GeneroWP\MCP\Integrations\Redirects\Providers;

use WP_Error;

final class YoastRedirects
{
    public static function isAvailable(): bool
    {
        return defined('WPSEO_PREMIUM_FILE') || class_exists('WPSEO_Redirect_Manager');
    }

    /**
     * @return array<string, mixed>
     */
    public static function list(int $perPage, int $page): array
    {
        global $wpdb;

        // phpcs:disable WordPress.DB.DirectDatabaseQuery
        $results = $wpdb->get_results($wpdb->prepare(
            "SELECT p.ID, p.post_title, pm.meta_value as redirect_to
             FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s
             AND pm.meta_value != ''
             ORDER BY p.post_date DESC
             LIMIT %d OFFSET %d",
            '_yoast_wpseo_redirect',
            $perPage,
            ($page - 1) * $perPage
        ));
        $total = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT COUNT(*) FROM {$wpdb->postmeta} pm
             JOIN {$wpdb->posts} p ON p.ID = pm.post_id
             WHERE pm.meta_key = %s AND pm.meta_value != ''",
            '_yoast_wpseo_redirect'
        ));
        // phpcs:enable WordPress.DB.DirectDatabaseQuery

        $redirects = array_map(fn ($row) => [
            'id' => (int) $row->ID,
            'from' => get_permalink($row->ID),
            'to' => $row->redirect_to,
            'status_code' => 301,
            'notes' => $row->post_title,
        ], $results ?: []);

        return ['provider' => 'yoast', 'redirects' => $redirects, 'total' => $total];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function create(string $from, string $to, array $input): array|WP_Error
    {
        // For Yoast, "from" must be a post ID or permalink (resolve relative paths against home_url).
        $lookupUrl = str_starts_with($from, '/') ? home_url($from) : $from;
        $postId = is_numeric($from) ? (int) $from : url_to_postid($lookupUrl);

        if (! $postId || ! get_post($postId)) {
            return new WP_Error('invalid_post', 'Yoast redirects require a valid post ID or URL that maps to a post.');
        }

        // Capture the prior redirect meta before overwriting so it can be reverted.
        $prev = get_post_meta($postId, '_yoast_wpseo_redirect', true);

        update_post_meta($postId, '_yoast_wpseo_redirect', esc_url_raw($to));

        return [
            'provider' => 'yoast',
            'redirect' => [
                'id' => $postId,
                'from' => get_permalink($postId),
                'to' => $to,
                'status_code' => 301,
            ],
            // Undo data for the ability to peel off; restores the prior meta.
            '_undo_data' => ['provider' => 'yoast', 'post_id' => (int) $postId, 'prev_meta' => $prev],
        ];
    }
}
