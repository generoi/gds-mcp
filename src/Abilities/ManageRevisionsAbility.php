<?php

namespace GeneroWP\MCP\Abilities;

use GeneroWP\MCP\Concerns\RestDelegation;
use GeneroWP\MCP\Undo\Reversible;
use GeneroWP\MCP\Undo\Snapshot;
use WP_Error;

/**
 * Revision management abilities.
 *
 * List and view delegate to REST API (/wp/v2/{type}/{id}/revisions).
 * Restore uses wp_restore_post_revision() (no REST equivalent).
 */
final class ManageRevisionsAbility
{
    use RestDelegation;
    use Reversible;

    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    public static function register(): void
    {
        $ability = self::instance();

        HelpAbility::registerAbility('gds/revisions-list', [
            'label' => 'List Revisions',
            'description' => 'List revisions for a post, newest first, without their content (use gds/revisions-read for one revision in full). Delegates to the WordPress REST API.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => ['type' => 'integer', 'description' => 'The post ID to list revisions for.'],
                    'per_page' => ['type' => 'integer', 'description' => 'Revisions per page (default 10, max 100).', 'default' => 10],
                    'page' => ['type' => 'integer', 'description' => 'Page number (1-based).', 'default' => 1],
                    'include_content' => ['type' => 'boolean', 'description' => 'Include each revision\'s full content. Default false.', 'default' => false],
                ],
                'required' => ['post_id'],
                'additionalProperties' => true,
            ],
            'output_schema' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
            'permission_callback' => '__return_true',
            'execute_callback' => [$ability, 'listRevisions'],
            'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/revisions-read', [
            'label' => 'Read Revision',
            'description' => 'Read a single revision with full content.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_id' => ['type' => 'integer', 'description' => 'The parent post ID.'],
                    'id' => ['type' => 'integer', 'description' => 'The revision ID.'],
                ],
                'required' => ['post_id', 'id'],
                'additionalProperties' => true,
            ],
            'output_schema' => ['type' => 'object', 'additionalProperties' => true],
            'permission_callback' => '__return_true',
            'execute_callback' => [$ability, 'readRevision'],
            'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/revisions-restore', [
            'label' => 'Restore Revision',
            'description' => 'Restore a post to a previous revision. No REST equivalent — uses wp_restore_post_revision().',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => 'The revision ID to restore.'],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            'output_schema' => ['type' => 'object', 'additionalProperties' => true],
            'permission_callback' => '__return_true',
            'execute_callback' => [$ability, 'restoreRevision'],
            'meta' => ['annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function listRevisions(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        $postId = (int) ($input['post_id'] ?? 0);
        $includeContent = ! empty($input['include_content']);
        unset($input['post_id'], $input['include_content']);
        // Without per_page the REST endpoint returns every revision.
        $input['per_page'] = max(1, min(100, (int) ($input['per_page'] ?? 10)));
        $input['page'] = max(1, (int) ($input['page'] ?? 1));

        $route = $this->getRevisionRoute($postId);
        if (is_wp_error($route)) {
            return $route;
        }

        if (! $includeContent && ! isset($input['_fields'])) {
            // Ask REST to skip rendering `content` (avoids running the_content
            // across up to 100 revisions only to discard it).
            $input['_fields'] = 'author,date,date_gmt,guid,id,modified,modified_gmt,parent,slug,title,excerpt,meta';
        }

        $result = self::restResponseOrError(self::restGet($route, $input));
        if (is_wp_error($result) || $includeContent) {
            return $result;
        }

        return array_map(static function (array $revision): array {
            unset($revision['content']);

            return $revision;
        }, $result);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function readRevision(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        $postId = (int) ($input['post_id'] ?? 0);
        $revisionId = (int) ($input['id'] ?? 0);
        unset($input['post_id'], $input['id']);

        $route = $this->getRevisionRoute($postId);
        if (is_wp_error($route)) {
            return $route;
        }

        $response = self::restGet("{$route}/{$revisionId}", $input);

        return self::restResponseOrError($response);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function restoreRevision(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        $revisionId = (int) ($input['id'] ?? 0);

        $revision = wp_get_post_revision($revisionId);
        if (! $revision) {
            return new WP_Error('revision_not_found', 'Revision not found.');
        }

        $parentId = (int) $revision->post_parent;
        $parent = get_post($parentId);
        if (! $parent) {
            return new WP_Error('post_not_found', 'Parent post not found.');
        }

        if (! ContentPostTypes::allows($parent->post_type)) {
            return new WP_Error('invalid_post_type', sprintf('Post type "%s" cannot be restored via revisions-restore.', $parent->post_type), ['status' => 403]);
        }

        if (! current_user_can('edit_post', $parentId)) {
            return new WP_Error('forbidden', 'You do not have permission to edit this post.', ['status' => 403]);
        }

        if (! function_exists('wp_restore_post_revision')) {
            require_once ABSPATH.'wp-admin/includes/post.php';
        }

        // Capture the parent post's full state before the revision overwrites it.
        $before = Snapshot::postFields($parentId);

        $restoredId = wp_restore_post_revision($revisionId);

        if (! $restoredId) {
            return new WP_Error('restore_failed', 'Failed to restore revision.');
        }

        $post = get_post($parentId);
        $label = "Undo the revision restore on \"{$post->post_title}\"";

        // Return the restored post via REST
        $route = self::getRestRoute($post->post_type);
        if ($route) {
            $response = self::restGet("{$route}/{$parentId}");
            if (! self::isRestError($response)) {
                $result = self::restResponseData($response);

                return $before ? $this->reversible($result, 'restore-post', $before, $label) : $result;
            }
        }

        $result = ['id' => $parentId, 'restored_from_revision' => $revisionId];

        return $before ? $this->reversible($result, 'restore-post', $before, $label) : $result;
    }

    private function getRevisionRoute(int $postId): string|WP_Error
    {
        $post = get_post($postId);
        if (! $post) {
            return new WP_Error('post_not_found', 'Post not found.');
        }

        if (! current_user_can('edit_post', $postId)) {
            return new WP_Error('forbidden', 'You do not have permission to access revisions for this post.', ['status' => 403]);
        }

        $route = self::getRestRoute($post->post_type);
        if (! $route) {
            return new WP_Error('invalid_post_type', "Post type '{$post->post_type}' is not available via REST API.");
        }

        return "{$route}/{$postId}/revisions";
    }
}
