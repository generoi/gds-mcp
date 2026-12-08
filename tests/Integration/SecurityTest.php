<?php

namespace GeneroWP\MCP\Tests\Integration;

use Genero\Sage\CacheTags\CacheTags;
use GeneroWP\MCP\Tests\AbilityTestCase;
use WP_Stream\Plugin;

/**
 * Security tests verifying capability checks on write operations.
 *
 * Tests that subscribers and unauthenticated users cannot perform
 * privileged operations through the Abilities API.
 */
class SecurityTest extends AbilityTestCase
{
    private int $editorId;

    private int $subscriberId;

    protected function setUp(): void
    {
        parent::setUp();

        $this->editorId = self::factory()->user->create(['role' => 'editor']);
        $this->subscriberId = self::factory()->user->create(['role' => 'subscriber']);
    }

    // ── PatchBlockAbility ─────────────────────────────────────────

    public function test_patch_block_requires_edit_post_capability(): void
    {
        wp_set_current_user($this->editorId);
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
        ]);

        wp_set_current_user($this->subscriberId);

        $this->assertAbilityError('gds/blocks-patch', [
            'id' => $postId,
            'block_name' => 'core/paragraph',
            'inner_html' => '<p>Hacked</p>',
        ], 'ability_invalid_permissions');
    }

    // ── DuplicatePostAbility ──────────────────────────────────────

    public function test_duplicate_requires_edit_post_capability(): void
    {
        wp_set_current_user($this->editorId);
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Protected Post',
        ]);

        wp_set_current_user($this->subscriberId);

        $this->assertAbilityError('gds/posts-duplicate', [
            'id' => $postId,
        ], 'ability_invalid_permissions');
    }

    // ── ManageRevisionsAbility ─────────────────────────────────────

    public function test_restore_revision_requires_edit_post_capability(): void
    {
        add_filter('wp_revisions_to_keep', fn () => 10);

        wp_set_current_user($this->editorId);
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_content' => 'Original',
        ]);
        wp_update_post(['ID' => $postId, 'post_content' => 'Updated']);

        $revisions = wp_get_post_revisions($postId);
        if (empty($revisions)) {
            $this->markTestSkipped('No revisions created.');
        }
        $revisionId = array_key_first($revisions);

        wp_set_current_user($this->subscriberId);

        $this->assertAbilityError('gds/revisions-restore', [
            'id' => $revisionId,
        ], 'ability_invalid_permissions');
    }

    public function test_bulk_update_refused_for_subscriber_before_execute(): void
    {
        wp_set_current_user($this->subscriberId);

        $this->assertFalse(wp_get_ability('gds/posts-bulk-update')->check_permissions(['post_ids' => [1], 'set_status' => 'draft']));
    }

    // ── BulkUpdatePostsAbility ────────────────────────────────────

    public function test_bulk_update_skips_posts_user_cannot_edit(): void
    {
        wp_set_current_user($this->editorId);
        $ids = $this->createPosts(2, [
            'post_type' => 'post',
            'post_status' => 'draft',
        ]);

        // An author may use the ability but not edit an editor's posts.
        wp_set_current_user(self::factory()->user->create(['role' => 'author']));

        // The author can't edit these posts, so nothing is updated and the
        // call says so instead of reporting success.
        $this->assertAbilityError('gds/posts-bulk-update', [
            'post_ids' => $ids,
            'set_status' => 'pending',
        ], 'bulk_update_failed');

        // Posts should still be drafts
        foreach ($ids as $id) {
            $this->assertSame('draft', get_post_status($id));
        }
    }

    public function test_composite_id_subroute_injection_is_rejected(): void
    {
        wp_set_current_user($this->editorId);

        $this->assertAbilityError('gds/content-read', [
            'type' => 'posts',
            'id' => 'theme//slug',
        ], 'invalid_id');

        $this->assertAbilityError('gds/content-read', [
            'type' => 'templates',
            'id' => 'theme//slug/revisions/42',
        ], 'invalid_id');
    }

    public function test_bulk_update_blocks_protected_meta_keys(): void
    {
        wp_set_current_user($this->editorId);
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
        ]);

        $result = $this->assertAbilitySuccess('gds/posts-bulk-update', [
            'post_ids' => [$postId],
            'set_meta' => [
                '_wp_page_template' => 'hacked.php',
                'safe_key' => 'safe_value',
            ],
        ]);

        // Protected meta should NOT be set
        $this->assertEmpty(get_post_meta($postId, '_wp_page_template', true));
        // Public meta SHOULD be set
        $this->assertSame('safe_value', get_post_meta($postId, 'safe_key', true));
    }

    public function test_bulk_update_blocks_backslash_prefixed_protected_meta_keys(): void
    {
        wp_set_current_user($this->editorId);
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
        ]);
        update_post_meta($postId, '_wp_page_template', 'keep.php');

        // Backslash-prefixed keys used to pass is_protected_meta() before
        // update_metadata()/delete_metadata() called wp_unslash() on the key.
        $this->assertAbilityError('gds/posts-bulk-update', [
            'post_ids' => [$postId],
            'set_meta' => ['\_wp_page_template' => 'hacked.php'],
        ], 'bulk_update_failed');
        $this->assertSame('keep.php', get_post_meta($postId, '_wp_page_template', true));

        $this->assertAbilityError('gds/posts-bulk-update', [
            'post_ids' => [$postId],
            'delete_meta' => ['\_wp_page_template'],
        ], 'bulk_update_failed');
        $this->assertSame('keep.php', get_post_meta($postId, '_wp_page_template', true));
    }

    // ── Content CRUD (REST-delegated) ─────────────────────────────

    // A contributor passes the abilities' gate (edit_posts), so these reach
    // the REST controller's per-object checks.

    public function test_content_publish_blocked_for_contributor(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'contributor']));

        $error = $this->assertAbilityError('gds/content-create', [
            'type' => 'posts',
            'title' => 'Should Fail',
            'status' => 'publish',
        ]);
        $this->assertNotSame('ability_invalid_permissions', $error->get_error_code());
    }

    public function test_content_delete_of_anothers_post_blocked_for_contributor(): void
    {
        wp_set_current_user($this->editorId);
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
        ]);

        wp_set_current_user(self::factory()->user->create(['role' => 'contributor']));

        $error = $this->assertAbilityError('gds/content-delete', [
            'type' => 'posts',
            'id' => $postId,
        ]);
        $this->assertNotSame('ability_invalid_permissions', $error->get_error_code());
        $this->assertSame('publish', get_post_status($postId));
    }

    // ── Translation abilities ─────────────────────────────────────

    public function test_create_translation_requires_edit_capability(): void
    {
        if (! function_exists('pll_get_post_language')) {
            $this->markTestSkipped('Polylang not active.');
        }

        wp_set_current_user($this->editorId);
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_content' => 'Content.',
        ]);

        wp_set_current_user($this->subscriberId);

        $this->assertAbilityError('gds/translations-create', [
            'source_id' => $postId,
            'lang' => 'fi',
        ], 'ability_invalid_permissions');
    }

    // ── Redirect abilities ────────────────────────────────────────

    public function test_redirects_blocked_for_subscriber(): void
    {
        if (! function_exists('srm_create_redirect') && ! class_exists('Red_Item') && ! defined('WPSEO_VERSION')) {
            $this->markTestSkipped('No redirect plugin active.');
        }

        wp_set_current_user($this->subscriberId);

        // Both list and create should be blocked
        $this->assertAbilityError('gds/redirects-manage', [
            'action' => 'list',
        ], 'ability_invalid_permissions');

        $this->assertAbilityError('gds/redirects-manage', [
            'action' => 'create',
            'from' => '/test-redirect',
            'to' => '/destination',
        ], 'ability_invalid_permissions');
    }

    public function test_redirects_require_manage_options(): void
    {
        if (! function_exists('srm_create_redirect') && ! class_exists('Red_Item') && ! defined('WPSEO_VERSION')) {
            $this->markTestSkipped('No redirect plugin active.');
        }

        wp_set_current_user($this->editorId);

        // No error code: refused in execute today, or by the permission
        // callback once it carries the capability.
        $this->assertAbilityError('gds/redirects-manage', [
            'action' => 'create',
            'from' => '/test-redirect',
            'to' => '/destination',
        ]);
    }

    // ── Cache clearing ────────────────────────────────────────────

    public function test_cache_clear_requires_manage_options(): void
    {
        if (! class_exists(CacheTags::class)) {
            $this->markTestSkipped('sage-cachetags not active.');
        }

        wp_set_current_user($this->subscriberId);

        $this->assertAbilityError('gds/cache-clear', [
            'type' => 'flush',
        ], 'ability_invalid_permissions');
    }

    // ── Activity log ──────────────────────────────────────────────

    public function test_activity_log_requires_manage_options(): void
    {
        if (! class_exists(Plugin::class)) {
            $this->markTestSkipped('Stream not active.');
        }

        wp_set_current_user($this->subscriberId);

        $this->assertAbilityError('gds/activity-query', [
            'per_page' => 1,
        ], 'ability_invalid_permissions');
    }

    // ── String translations ───────────────────────────────────────

    public function test_update_string_translation_requires_manage_options(): void
    {
        if (! function_exists('pll_get_post_language')) {
            $this->markTestSkipped('Polylang not active.');
        }

        wp_set_current_user($this->subscriberId);

        $this->assertAbilityError('gds/strings-update', [
            'string' => 'test',
            'lang' => 'fi',
            'translation' => 'testi',
        ], 'ability_invalid_permissions');
    }

    // ── Reads need edit_posts too ─────────────────────────────────
    // Every ability is also on core's /wp-abilities/v1 run route, which
    // checks only the ability's own permission.

    public function test_subscriber_cannot_list_content_or_use_help(): void
    {
        wp_set_current_user($this->editorId);
        $this->createPost(['post_type' => 'post', 'post_status' => 'publish']);

        wp_set_current_user($this->subscriberId);

        $this->assertAbilityError('gds/content-list', ['type' => 'posts', 'per_page' => 1], 'ability_invalid_permissions');
        $this->assertAbilityError('gds/help', [], 'ability_invalid_permissions');
    }

    public function test_unauthenticated_cannot_list_published_content(): void
    {
        $this->createPost(['post_type' => 'post', 'post_status' => 'publish']);
        wp_set_current_user(0);

        $this->assertAbilityError('gds/content-list', ['type' => 'posts', 'per_page' => 1], 'ability_invalid_permissions');
    }

    public function test_rest_abilities_run_strips_undo_envelope(): void
    {
        wp_set_current_user($this->editorId);
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Before',
        ]);
        update_post_meta($postId, '_secret_internal_meta', 'top-secret');

        $request = new \WP_REST_Request('POST', '/wp-abilities/v1/abilities/gds/content-update/run');
        $request->set_header('Content-Type', 'application/json');
        $request->set_body((string) wp_json_encode([
            'input' => ['type' => 'posts', 'id' => $postId, 'title' => 'After'],
        ]));

        $response = rest_do_request($request);

        $this->assertSame(200, $response->get_status());
        $data = (array) $response->get_data();
        $this->assertArrayNotHasKey('_undo', $data, 'Raw _undo snapshots must never leak over /wp-abilities/v1 REST.');
        $this->assertStringNotContainsString('top-secret', (string) wp_json_encode($data));
    }
}
