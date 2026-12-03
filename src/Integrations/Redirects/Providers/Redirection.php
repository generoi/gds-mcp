<?php

namespace GeneroWP\MCP\Integrations\Redirects\Providers;

use GeneroWP\MCP\Integrations\Redirects\ManageRedirectsAbility;
use Red_Item;
use WP_Error;

final class Redirection
{
    public static function isAvailable(): bool
    {
        return class_exists(Red_Item::class);
    }

    /**
     * @return array<string, mixed>
     */
    public static function list(int $perPage, int $page): array
    {
        // Redirection pages from 0 and clamps per_page to 5..200.
        $result = Red_Item::get_filtered([
            'per_page' => $perPage,
            'page' => $page - 1,
        ]);

        // get_filtered() returns items as plain arrays via to_json().
        $redirects = array_map(fn (array $item) => [
            'id' => (int) $item['id'],
            'from' => $item['url'] ?? '',
            'to' => $item['action_data'] ?? '',
            'status_code' => (int) ($item['action_code'] ?? 301),
            'notes' => $item['title'] ?? '',
            'hits' => (int) ($item['hits'] ?? 0),
            'enabled' => ! empty($item['enabled']),
        ], $result['items'] ?? []);

        return ['provider' => 'redirection', 'redirects' => $redirects, 'total' => (int) ($result['total'] ?? 0)];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    public static function create(string $from, string $to, array $input): array|WP_Error
    {
        $statusCode = (int) ($input['status_code'] ?? 301);
        $isGone = $statusCode === 410 && $to === '';

        if (preg_match('/[\x00-\x1F\x7F]/', $from) === 1 || (! $isGone && ! ManageRedirectsAbility::isSafeTarget($to))) {
            return new WP_Error('invalid_to', '"to" must be a relative path or an http/https URL.');
        }

        $groupId = 1;
        if (class_exists('Red_Group')) {
            $groups = \Red_Group::get_all();
            if (is_array($groups) && isset($groups[0]['id'])) {
                $groupId = (int) $groups[0]['id'];
            }
        }

        $redirect = Red_Item::create([
            'url' => $from,
            'action_data' => $isGone ? null : ['url' => $to],
            'action_code' => $statusCode,
            'action_type' => $isGone ? 'error' : 'url',
            'match_type' => 'url',
            'group_id' => $groupId,
            'title' => $input['notes'] ?? '',
        ]);

        if (is_wp_error($redirect)) {
            return $redirect;
        }

        return [
            'provider' => 'redirection',
            'redirect' => [
                'id' => $redirect->get_id(),
                'from' => $redirect->get_url(),
                'to' => $to,
                'status_code' => $redirect->get_action_code(),
            ],
            // Undo data for the ability to peel off; deletes the created item.
            '_undo_data' => ['provider' => 'redirection', 'item_id' => (int) $redirect->get_id()],
        ];
    }
}
