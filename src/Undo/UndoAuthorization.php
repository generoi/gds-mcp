<?php

namespace GeneroWP\MCP\Undo;

use GeneroWP\MCP\Undo\Snapshots\TranslationLinkBeforeSnapshot;
use WP_Error;

/**
 * Capability gate for {@see RestoreSnapshot}.
 *
 * Undo replays writes through low-level WordPress / plugin APIs rather than
 * the ability callbacks, so it checks the current user's capabilities here
 * before mutating anything. Roles and per-object permissions can change
 * between the original write and the undo.
 */
final class UndoAuthorization
{
    private const MAX_BULK_DEPTH = 5;

    private const YOAST_ADVANCED_POST_META = [
        '_yoast_wpseo_meta-robots-noindex',
        '_yoast_wpseo_meta-robots-nofollow',
        '_yoast_wpseo_canonical',
    ];

    private const YOAST_ADVANCED_TERM_META = [
        'wpseo_noindex',
        'wpseo_canonical',
    ];

    /**
     * @param  array<string, mixed>  $data
     */
    public static function check(string $kind, array $data, int $depth = 0): ?WP_Error
    {
        if ($depth > self::MAX_BULK_DEPTH) {
            return new WP_Error('restore_failed', 'Nested bulk undo depth limit exceeded.');
        }

        return match ($kind) {
            'restore-post', 'restore-post-content', 'restore-post-partial' => self::authorizePostEdit($kind, $data),
            'untrash', 'trash', 'trash-translation', 'delete-attachment' => self::authorizePostDelete($kind, $data),
            'restore-menu-order', 'delete-menu-item', 'recreate-menu-item' => self::requireCap('edit_theme_options'),
            'restore-term', 'delete-term', 'recreate-term', 'restore-term-seo' => self::authorizeTerm($kind, $data),
            'restore-translation-link' => self::authorizeTranslationLink($data),
            'restore-form', 'delete-form', 'restore-feed', 'delete-feed', 'recreate-feed', 'restore-redirect', 'restore-string' => self::requireCap('manage_options'),
            'bulk' => self::authorizeBulk($data, $depth),
            default => self::requireCap('edit_posts'),
        };
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function authorizePostEdit(string $kind, array $data): ?WP_Error
    {
        $id = (int) ($data['id'] ?? 0);
        $post = $id > 0 ? get_post($id) : null;
        if (! $post) {
            return self::requireCap('edit_posts');
        }
        if (! current_user_can('edit_post', $id)) {
            return self::denied();
        }

        $typeObj = get_post_type_object($post->post_type);
        $targetStatus = $kind === 'restore-post'
            ? (string) ($data['post']['post_status'] ?? '')
            : (string) ($data['status'] ?? '');
        if (in_array($targetStatus, ['publish', 'private', 'future'], true) && $targetStatus !== $post->post_status) {
            $publishCap = $typeObj ? (string) $typeObj->cap->publish_posts : 'publish_posts';
            if (! current_user_can($publishCap)) {
                return self::denied();
            }
        }

        if ($kind === 'restore-post') {
            $othersCap = $typeObj ? (string) $typeObj->cap->edit_others_posts : 'edit_others_posts';
            if (array_key_exists('sticky', $data) && $data['sticky'] !== null && (bool) $data['sticky'] !== is_sticky($post->ID)) {
                if (! current_user_can($othersCap)) {
                    return self::denied();
                }
            }
            if (isset($data['post']['post_author']) && (int) $data['post']['post_author'] !== (int) $post->post_author) {
                if (! current_user_can($othersCap)) {
                    return self::denied();
                }
            }
            if (! self::canEditAdvancedYoast(array_keys((array) ($data['meta'] ?? [])), self::YOAST_ADVANCED_POST_META)) {
                return self::denied();
            }
        }

        $partialMetaKeys = array_keys((array) ($data['meta_prev'] ?? $data['metaPrev'] ?? []));
        if ($kind === 'restore-post-partial' && ! self::canEditAdvancedYoast($partialMetaKeys, self::YOAST_ADVANCED_POST_META)) {
            return self::denied();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function authorizePostDelete(string $kind, array $data): ?WP_Error
    {
        $id = (int) ($data['id'] ?? 0);
        $post = $id > 0 ? get_post($id) : null;
        if (! $post) {
            return self::requireCap('delete_posts');
        }

        if (! current_user_can('delete_post', $id)) {
            return self::denied();
        }

        if ($kind === 'untrash') {
            $readingOptions = array_intersect_key(
                (array) ($data['options'] ?? []),
                ['show_on_front' => true, 'page_on_front' => true, 'page_for_posts' => true]
            );
            if ($readingOptions !== [] && ! current_user_can('manage_options')) {
                return self::denied();
            }

            $typeObj = get_post_type_object($post->post_type);
            $targetStatus = (string) ($data['status'] ?? '');
            if ($targetStatus === '') {
                $targetStatus = (string) get_post_meta($id, '_wp_trash_meta_status', true);
            }
            if (in_array($targetStatus, ['publish', 'private', 'future'], true)) {
                $publishCap = $typeObj ? (string) $typeObj->cap->publish_posts : 'publish_posts';
                if (! current_user_can($publishCap)) {
                    return self::denied();
                }
            }

            if (isset($data['sticky_posts']) && ! is_sticky($id)) {
                $othersCap = $typeObj ? (string) $typeObj->cap->edit_others_posts : 'edit_others_posts';
                if (! current_user_can($othersCap)) {
                    return self::denied();
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function authorizeTerm(string $kind, array $data): ?WP_Error
    {
        $taxonomy = (string) ($data['taxonomy'] ?? '');
        if ($taxonomy === 'nav_menu') {
            return self::requireCap('edit_theme_options');
        }

        $termId = (int) ($data['term_id'] ?? $data['id'] ?? 0);
        $taxObj = $taxonomy !== '' ? get_taxonomy($taxonomy) : null;

        if ($kind === 'recreate-term') {
            if ($denied = self::requireCap($taxObj ? (string) $taxObj->cap->manage_terms : 'manage_categories')) {
                return $denied;
            }
            if (! empty($data['menu_items']) && ! current_user_can('edit_theme_options')) {
                return self::denied();
            }

            return null;
        }

        $metaCap = $kind === 'delete-term' ? 'delete_term' : 'edit_term';
        $fallbackCap = $taxObj
            ? (string) ($kind === 'delete-term' ? $taxObj->cap->delete_terms : $taxObj->cap->edit_terms)
            : 'manage_categories';

        $allowed = $termId > 0 && $taxonomy !== '' && term_exists($termId, $taxonomy)
            ? current_user_can($metaCap, $termId)
            : current_user_can($fallbackCap);
        if (! $allowed) {
            return self::denied();
        }

        if ($kind === 'restore-term-seo' && ! self::canEditAdvancedYoast(array_keys((array) ($data['prev'] ?? [])), self::YOAST_ADVANCED_TERM_META)) {
            return self::denied();
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function authorizeTranslationLink(array $data): ?WP_Error
    {
        if (! current_user_can('edit_posts')) {
            return self::denied();
        }

        $snapshot = TranslationLinkBeforeSnapshot::fromArray($data);
        $ids = [];
        foreach ($snapshot->before as $row) {
            if ($row->id > 0) {
                $ids[$row->id] = true;
            }
            foreach ($row->group as $groupPostId) {
                $groupPostId = (int) $groupPostId;
                if ($groupPostId > 0) {
                    $ids[$groupPostId] = true;
                }
            }
        }

        foreach (array_keys($ids) as $postId) {
            if (get_post($postId) && ! current_user_can('edit_post', $postId)) {
                return self::denied();
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private static function authorizeBulk(array $data, int $depth): ?WP_Error
    {
        $items = array_values(array_filter(
            (array) ($data['items'] ?? []),
            fn ($item) => is_array($item) && ! empty($item['kind'])
        ));
        if ($items === []) {
            return self::requireCap('edit_posts');
        }

        foreach ($items as $item) {
            if ($err = self::check((string) $item['kind'], (array) ($item['data'] ?? []), $depth + 1)) {
                return $err;
            }
        }

        return null;
    }

    /**
     * @param  list<int|string>  $touchedKeys
     * @param  list<string>  $advancedKeys
     */
    private static function canEditAdvancedYoast(array $touchedKeys, array $advancedKeys): bool
    {
        if (! class_exists(\WPSEO_Options::class) || ! \WPSEO_Options::get('disableadvanced_meta')) {
            return true;
        }

        if (array_intersect($touchedKeys, $advancedKeys) === []) {
            return true;
        }

        return current_user_can('wpseo_edit_advanced_metadata');
    }

    private static function requireCap(string $capability): ?WP_Error
    {
        return current_user_can($capability) ? null : self::denied();
    }

    private static function denied(): WP_Error
    {
        return new WP_Error('forbidden', 'You do not have permission to undo this change.', ['status' => 403]);
    }
}
