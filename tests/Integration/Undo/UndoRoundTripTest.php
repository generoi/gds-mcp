<?php

namespace GeneroWP\MCP\Tests\Integration\Undo;

use GeneroWP\MCP\Integrations\Redirects\Providers\Redirection;
use GeneroWP\MCP\Tests\AbilityTestCase;
use GeneroWP\MCP\Undo\UndoGuard;

/**
 * End-to-end undo: drive the REAL abilities (through their REST-base inputs and
 * output validation), then replay the captured `_undo` through the
 * gds-mcp/restore_snapshot filter exactly as gds-assistant would, after the
 * JSON round trip of its audit log.
 *
 * The round trips compare the whole {@see WorldState} before the write and
 * after the undo: an undo that leaves anything behind fails, whatever it
 * reports. Where an exact undo is impossible the ability must not offer one,
 * or the undo must refuse.
 *
 * This is also the layer that catches bugs the RestoreSnapshotTest can't: that
 * one feeds restore handlers the real taxonomy slug directly, whereas abilities
 * receive a REST base (e.g. "categories", not "category").
 */
class UndoRoundTripTest extends AbilityTestCase
{
    /**
     * Writes that offer no undo, and why. Every other write ability must
     * have a round trip below.
     */
    private const NO_UNDO = [
        'gds/mail-send' => 'A sent email cannot be unsent.',
        'gds/cache-clear' => 'Purging a cache loses nothing; it refills.',
    ];

    /** Round trips that need a commercial plugin this suite may not have. */
    private const NOT_RUNNABLE_HERE = [
        'gds/translations-machine' => 'Needs Polylang Pro and a machine translation service.',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        register_nav_menus(['primary' => 'Primary', 'footer' => 'Footer']);
    }

    private function restore(array $result): mixed
    {
        $undo = $result['_undo'] ?? null;
        $this->assertIsArray($undo, 'Ability result must carry an _undo envelope.');
        $this->assertNotEmpty($undo['kind'], 'The _undo envelope must have a kind.');

        // gds-assistant stores the envelope as JSON on the audit log row.
        $undo = json_decode((string) wp_json_encode($undo), true);

        return apply_filters('gds-mcp/restore_snapshot', null, $undo);
    }

    /**
     * Run an ability, undo it, and assert the world is as it was.
     *
     * @param  callable(array<string, mixed>): list<int>|null  $created  The posts the undo moves to the trash, left out of the comparison.
     * @return array<string, mixed> The ability's result.
     */
    private function assertRoundTrip(string $ability, array $input, ?callable $created = null): array
    {
        $before = WorldState::capture();
        $result = $this->assertAbilitySuccess($ability, $input);
        $this->assertNotSame([], WorldState::diff($before, WorldState::capture()), "{$ability} changed nothing, so the round trip proves nothing.");

        $restored = $this->restore($result);
        $this->assertNotWPError($restored, "Undoing {$ability} failed: ".($restored instanceof \WP_Error ? $restored->get_error_message() : ''));
        $this->assertEmpty($restored['partial'] ?? null, "Undoing {$ability} was only partial.");
        $this->assertEmpty($restored['caveats'] ?? null, "Undoing {$ability} came with caveats: ".implode(' ', (array) ($restored['caveats'] ?? [])));

        $ignored = $created ? $created($result) : [];
        foreach ($ignored as $id) {
            $this->assertContains(get_post_status($id), ['trash', false], "Undoing {$ability} left post {$id} outside the trash.");
        }
        $this->assertSame(
            [],
            WorldState::diff(WorldState::without($before, $ignored), WorldState::without(WorldState::capture(), $ignored)),
            "Undoing {$ability} did not put everything back.",
        );

        return $result;
    }

    private function assertUndoRefused(array $result, string $message = ''): \WP_Error
    {
        $before = WorldState::capture();
        $restored = $this->restore($result);
        $this->assertWPError($restored, $message ?: 'The undo should have been refused.');
        $this->assertSame([], WorldState::diff($before, WorldState::capture()), 'A refused undo must change nothing.');

        return $restored;
    }

    /**
     * A small site: a category tree, a front page and posts page, a sticky
     * post, posts with meta, and a menu in a theme location linking pages,
     * categories and a URL, with a sub-item.
     *
     * @return array<string, int>
     */
    private function site(): array
    {
        $ids = [];
        $ids['parent'] = self::factory()->category->create(['name' => 'Parent']);
        $ids['child'] = self::factory()->category->create(['name' => 'Child', 'parent' => $ids['parent']]);
        $ids['grandchild'] = self::factory()->category->create(['name' => 'Grandchild', 'parent' => $ids['child']]);
        $ids['other'] = self::factory()->category->create(['name' => 'Other']);
        $ids['tag'] = self::factory()->tag->create(['name' => 'Tagged']);
        add_term_meta($ids['child'], 'colour', 'blue');

        $ids['front'] = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Home', 'post_status' => 'publish']);
        $ids['blog'] = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'Blog', 'post_status' => 'publish']);
        $ids['about'] = self::factory()->post->create(['post_type' => 'page', 'post_title' => 'About', 'post_status' => 'publish', 'post_parent' => $ids['front']]);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $ids['front']);
        update_option('page_for_posts', $ids['blog']);

        $ids['post'] = self::factory()->post->create([
            'post_title' => 'Original',
            'post_content' => "<!-- wp:paragraph -->\n<p>Hello world</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">Heading</h2>\n<!-- /wp:heading -->",
            'post_excerpt' => 'Excerpt',
            'post_status' => 'publish',
        ]);
        wp_set_object_terms($ids['post'], [$ids['child'], $ids['other']], 'category');
        wp_set_object_terms($ids['post'], [$ids['tag']], 'post_tag');
        add_post_meta($ids['post'], 'subtitle', 'Sub');
        add_post_meta($ids['post'], 'list', ['a' => 1]);

        // Its only category is the child: deleting that gives it the default.
        $ids['only_child'] = self::factory()->post->create(['post_title' => 'Only child', 'post_status' => 'publish']);
        wp_set_object_terms($ids['only_child'], [$ids['child']], 'category');

        $ids['sticky'] = self::factory()->post->create(['post_title' => 'Sticky', 'post_status' => 'publish']);
        stick_post($ids['sticky']);

        $ids['menu'] = wp_create_nav_menu('Main '.uniqid());
        $ids['footer_menu'] = wp_create_nav_menu('Footer '.uniqid());
        $ids['item_home'] = $this->menuItem($ids['menu'], ['menu-item-object-id' => $ids['front'], 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-position' => 1]);
        $ids['item_child'] = $this->menuItem($ids['menu'], ['menu-item-object-id' => $ids['child'], 'menu-item-object' => 'category', 'menu-item-type' => 'taxonomy', 'menu-item-position' => 2]);
        $ids['item_sub'] = $this->menuItem($ids['menu'], ['menu-item-object-id' => $ids['about'], 'menu-item-object' => 'page', 'menu-item-type' => 'post_type', 'menu-item-parent-id' => $ids['item_child'], 'menu-item-position' => 3]);
        $ids['item_url'] = $this->menuItem($ids['menu'], ['menu-item-title' => 'Docs', 'menu-item-url' => 'https://example.com/docs', 'menu-item-type' => 'custom', 'menu-item-position' => 4]);
        $ids['item_footer'] = $this->menuItem($ids['footer_menu'], ['menu-item-title' => 'Legal', 'menu-item-url' => 'https://example.com/legal', 'menu-item-type' => 'custom', 'menu-item-position' => 1]);
        set_theme_mod('nav_menu_locations', ['primary' => $ids['menu'], 'footer' => $ids['footer_menu']]);

        return $ids;
    }

    private function menuItem(int $menuId, array $args): int
    {
        $id = wp_update_nav_menu_item($menuId, 0, $args + ['menu-item-status' => 'publish']);
        $this->assertIsInt($id);

        return $id;
    }

    // ── Content ─────────────────────────────────────────────────────

    public function test_content_create_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/content-create', [
            'type' => 'posts',
            'title' => 'New post',
            'content' => '<p>Body</p>',
            'status' => 'publish',
            'categories' => [$site['child']],
            'tags' => [$site['tag']],
            'sticky' => true,
        ], fn ($result) => [(int) $result['id']]);
    }

    public function test_content_create_undo_is_refused_once_the_page_is_the_homepage(): void
    {
        $result = $this->assertAbilitySuccess('gds/content-create', ['type' => 'pages', 'title' => 'New home', 'status' => 'publish']);
        update_option('show_on_front', 'page');
        update_option('page_on_front', (int) $result['id']);

        $this->assertUndoRefused($result);
        $this->assertSame('publish', get_post_status((int) $result['id']));
    }

    public function test_content_update_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/content-update', [
            'type' => 'posts',
            'id' => $site['post'],
            'title' => 'Edited',
            'content' => '<p>Replaced</p>',
            'excerpt' => 'New excerpt',
            'slug' => 'edited-slug',
            'status' => 'draft',
            'sticky' => true,
            'categories' => [$site['parent']],
            'tags' => [],
            'comment_status' => 'closed',
            'ping_status' => 'closed',
        ]);
    }

    public function test_content_update_of_a_page_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/content-update', [
            'type' => 'pages',
            'id' => $site['about'],
            'title' => 'About us',
            'parent' => 0,
            'menu_order' => 5,
            'template' => '',
        ]);
    }

    public function test_content_update_undo_is_refused_when_the_post_changed_since(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/content-update', ['type' => 'posts', 'id' => $site['post'], 'title' => 'Edited']);

        wp_update_post(['ID' => $site['post'], 'post_content' => 'Someone else wrote this']);

        $error = $this->assertUndoRefused($result);
        $this->assertStringContainsString('changed', $error->get_error_message());
        $this->assertSame('Someone else wrote this', get_post($site['post'])->post_content);
    }

    public function test_content_update_undo_after_undoing_a_later_edit(): void
    {
        $site = $this->site();
        $before = WorldState::capture();
        $first = $this->assertAbilitySuccess('gds/content-update', ['type' => 'posts', 'id' => $site['post'], 'title' => 'First']);
        $second = $this->assertAbilitySuccess('gds/content-update', ['type' => 'posts', 'id' => $site['post'], 'title' => 'Second']);

        // Undone newest first, as the assistant lists them.
        $this->assertNotWPError($this->restore($second));
        $this->assertNotWPError($this->restore($first));
        $this->assertSame([], WorldState::diff($before, WorldState::capture()));
    }

    public function test_content_update_undo_refuses_a_slug_taken_since(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/content-update', ['type' => 'posts', 'id' => $site['post'], 'slug' => 'renamed']);
        self::factory()->post->create(['post_name' => 'original', 'post_status' => 'publish']);

        $error = $this->assertUndoRefused($result);
        $this->assertStringContainsString('original', $error->get_error_message());
    }

    public function test_content_update_lang_round_trip(): void
    {
        $this->requirePolylang();
        $site = $this->site();
        pll_set_post_language($site['post'], 'en');

        $this->assertRoundTrip('gds/content-update', ['type' => 'posts', 'id' => $site['post'], 'lang' => 'fi']);
    }

    public function test_content_delete_round_trip_for_a_sticky_post(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/content-delete', ['type' => 'posts', 'id' => $site['sticky']]);
    }

    public function test_content_delete_round_trip_for_the_front_page(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/content-delete', ['type' => 'pages', 'id' => $site['front']]);
    }

    public function test_content_delete_round_trip_for_the_posts_page(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/content-delete', ['type' => 'pages', 'id' => $site['blog']]);
    }

    public function test_content_delete_undo_is_refused_when_the_front_page_changed_since(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/content-delete', ['type' => 'pages', 'id' => $site['front']]);
        update_option('show_on_front', 'page');
        update_option('page_on_front', $site['about']);

        $error = $this->assertUndoRefused($result);
        $this->assertStringContainsString('homepage', $error->get_error_message());
        $this->assertSame('trash', get_post_status($site['front']));
    }

    public function test_content_delete_never_deletes_a_font_family_permanently(): void
    {
        $id = self::factory()->post->create(['post_type' => 'wp_font_family', 'post_title' => 'Inter', 'post_name' => 'inter', 'post_status' => 'publish', 'post_content' => wp_json_encode(['name' => 'Inter', 'slug' => 'inter', 'fontFamily' => 'Inter'])]);

        $this->assertAbilityError('gds/content-delete', ['type' => 'font-families', 'id' => $id], 'trash_not_supported');
        $this->assertNotNull(get_post($id), 'The font family is still there.');
    }

    public function test_posts_bulk_update_round_trip(): void
    {
        $site = $this->site();
        $draft = self::factory()->post->create(['post_status' => 'draft', 'post_title' => 'Draft one']);
        update_post_meta($site['post'], 'flag', 'old');

        $this->assertRoundTrip('gds/posts-bulk-update', [
            'post_ids' => [$site['post'], $draft],
            'set_status' => 'publish',
            'set_meta' => ['flag' => 'new', 'added' => 'x'],
            'delete_meta' => ['subtitle'],
        ]);
    }

    public function test_posts_bulk_update_trash_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/posts-bulk-update', [
            'post_ids' => [$site['front'], $site['blog'], $site['sticky']],
            'set_status' => 'trash',
        ]);
    }

    public function test_posts_bulk_update_undo_is_refused_when_one_post_changed_since(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/posts-bulk-update', [
            'post_ids' => [$site['post'], $site['sticky']],
            'set_meta' => ['flag' => 'new'],
        ]);
        update_post_meta($site['sticky'], 'flag', 'edited by hand');

        $error = $this->assertUndoRefused($result);
        $this->assertStringContainsString((string) $site['sticky'], $error->get_error_message());
    }

    public function test_posts_duplicate_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/posts-duplicate', ['id' => $site['post']], fn ($result) => [(int) $result['id']]);
    }

    /** WordPress moves the date of a draft to now on every save, also when a later edit is undone. */
    public function test_a_drafts_moving_date_is_not_a_later_change(): void
    {
        global $wpdb;

        $result = $this->assertAbilitySuccess('gds/posts-duplicate', ['id' => $this->site()['post']]);
        $id = (int) $result['id'];
        $this->assertSame('0000-00-00 00:00:00', get_post($id)->post_date_gmt);

        $wpdb->update($wpdb->posts, ['post_date' => '2020-01-01 00:00:00'], ['ID' => $id]);
        clean_post_cache($id);

        $this->assertNotWPError($this->restore($result));
    }

    public function test_revisions_restore_round_trip(): void
    {
        $site = $this->site();
        wp_update_post(['ID' => $site['post'], 'post_title' => 'Second version', 'post_content' => 'Second body']);
        $revisions = wp_get_post_revisions($site['post']);
        $oldest = end($revisions);
        $this->assertInstanceOf(\WP_Post::class, $oldest);
        wp_update_post(['ID' => $site['post'], 'post_title' => 'Third version', 'post_content' => 'Third body']);

        $this->assertRoundTrip('gds/revisions-restore', ['id' => $oldest->ID]);
    }

    public function test_blocks_patch_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/blocks-patch', ['id' => $site['post'], 'block_name' => 'core/heading', 'attrs' => ['level' => 3]]);
    }

    public function test_blocks_patch_undo_keeps_a_later_title_change(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/blocks-patch', ['id' => $site['post'], 'block_name' => 'core/heading', 'attrs' => ['level' => 3]]);
        wp_update_post(['ID' => $site['post'], 'post_title' => 'Retitled since']);

        $this->assertNotWPError($this->restore($result));
        $post = get_post($site['post']);
        $this->assertSame('Retitled since', $post->post_title, 'Undoing a block change touches only the content.');
        $this->assertStringNotContainsString('"level":3', $post->post_content);
    }

    public function test_blocks_patch_undo_is_refused_when_the_content_changed_since(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/blocks-patch', ['id' => $site['post'], 'block_name' => 'core/heading', 'attrs' => ['level' => 3]]);
        wp_update_post(['ID' => $site['post'], 'post_content' => 'Rewritten since']);

        $this->assertUndoRefused($result);
    }

    public function test_content_replace_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/content-replace', ['id' => $site['post'], 'search' => 'Hello', 'replace' => 'Goodbye']);
    }

    public function test_content_replace_across_posts_round_trip(): void
    {
        $site = $this->site();
        $other = self::factory()->post->create(['post_content' => '<p>Hello again</p>', 'post_status' => 'publish']);

        $this->assertRoundTrip('gds/content-replace', ['ids' => [$site['post'], $other], 'search' => 'Hello', 'replace' => 'Goodbye']);
    }

    public function test_media_upload_round_trip(): void
    {
        $this->assertRoundTrip('gds/media-upload', [
            'base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8D4HwAFBQIAX8jx0gAAAABJRU5ErkJggg==',
            'filename' => 'round-trip.png',
        ]);
    }

    // ── Terms ───────────────────────────────────────────────────────

    public function test_terms_create_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/terms-create', ['taxonomy' => 'categories', 'name' => 'Created', 'parent' => $site['parent'], 'description' => 'New']);
    }

    public function test_terms_create_undo_is_refused_once_the_term_is_used(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/terms-create', ['taxonomy' => 'categories', 'name' => 'Created']);
        wp_set_object_terms($site['post'], [(int) $result['id']], 'category', true);

        $this->assertUndoRefused($result);
    }

    public function test_terms_update_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/terms-update', [
            'taxonomy' => 'categories',
            'id' => $site['child'],
            'name' => 'Renamed',
            'slug' => 'renamed',
            'description' => 'Changed',
            'parent' => 0,
        ]);
    }

    public function test_terms_update_undo_is_refused_when_the_term_changed_since(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/terms-update', ['taxonomy' => 'categories', 'id' => $site['child'], 'name' => 'Renamed']);
        wp_update_term($site['child'], 'category', ['description' => 'Edited by hand']);

        $this->assertUndoRefused($result);
    }

    public function test_terms_create_round_trip_for_a_menu_in_a_theme_location(): void
    {
        $this->site();

        $this->assertRoundTrip('gds/terms-create', ['taxonomy' => 'menus', 'name' => 'New menu', 'locations' => ['primary']]);
    }

    public function test_terms_update_round_trip_for_a_menu(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/terms-update', ['taxonomy' => 'menus', 'id' => $site['footer_menu'], 'name' => 'Renamed menu', 'locations' => ['primary'], 'auto_add' => true]);
    }

    public function test_terms_delete_round_trip_for_a_category_in_use(): void
    {
        // Children, a menu item linking to it, a post whose only category
        // it was (it gets the default), a post with another category too.
        $site = $this->site();

        $this->assertRoundTrip('gds/terms-delete', ['taxonomy' => 'categories', 'id' => $site['child']]);
    }

    public function test_terms_delete_round_trip_for_a_tag(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/terms-delete', ['taxonomy' => 'tags', 'id' => $site['tag']]);
    }

    public function test_terms_delete_round_trip_for_a_menu(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/terms-delete', ['taxonomy' => 'menus', 'id' => $site['menu']]);
    }

    public function test_terms_delete_undo_after_a_later_term_took_the_id_is_not_offered_as_exact(): void
    {
        global $wpdb;
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/terms-delete', ['taxonomy' => 'categories', 'id' => $site['other']]);
        $wpdb->insert($wpdb->terms, ['term_id' => $site['other'], 'name' => 'Squatter', 'slug' => 'squatter']);

        $restored = $this->restore($result);
        $this->assertNotWPError($restored);
        $this->assertNotEmpty($restored['caveats'] ?? [], 'A term back under a new id says so.');
    }

    // ── Menus ───────────────────────────────────────────────────────

    public function test_nav_menu_items_create_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/nav-menu-items-create', [
            'menu_id' => $site['menu'],
            'title' => 'Blog link',
            'linked' => ['kind' => 'post', 'post_id' => $site['blog']],
            'position' => 2,
        ], fn ($result) => [(int) $result['id']]);
    }

    public function test_nav_menu_items_update_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/nav-menu-items-update', [
            'id' => $site['item_url'],
            'title' => 'Documentation',
            'linked' => ['kind' => 'url', 'url' => 'https://example.com/documentation'],
        ]);
    }

    public function test_nav_menu_items_delete_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/nav-menu-items-delete', ['id' => $site['item_child']]);
    }

    public function test_nav_menu_items_move_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/nav-menu-items-move', ['id' => $site['item_url'], 'menu_id' => $site['footer_menu'], 'position' => 1]);
    }

    public function test_nav_menu_items_move_undo_keeps_a_later_rename_of_another_item(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/nav-menu-items-move', ['id' => $site['item_url'], 'position' => 1]);
        wp_update_post(['ID' => $site['item_home'], 'post_title' => 'Start']);

        $this->assertNotWPError($this->restore($result));
        $this->assertSame('Start', get_post($site['item_home'])->post_title, 'Only the orders it shifted are put back.');
    }

    public function test_nav_menu_items_reorder_round_trip(): void
    {
        $site = $this->site();

        $this->assertRoundTrip('gds/nav-menu-items-reorder', [
            'menu_id' => $site['menu'],
            'parent_item_id' => 0,
            'item_ids_in_order' => [$site['item_url'], $site['item_child'], $site['item_home']],
        ]);
    }

    // ── Gravity Forms ───────────────────────────────────────────────

    private function requireGravityForms(): void
    {
        if (! class_exists('GFAPI')) {
            $this->markTestSkipped('Gravity Forms is not active.');
        }
    }

    private function form(): int
    {
        $id = \GFAPI::add_form(['title' => 'Contact '.uniqid(), 'fields' => [['id' => 1, 'type' => 'email', 'label' => 'Email']]]);
        $this->assertIsInt($id);

        return $id;
    }

    public function test_forms_create_round_trip(): void
    {
        $this->requireGravityForms();

        $this->assertRoundTrip('gds/forms-create', ['title' => 'Signup '.uniqid(), 'fields' => [['id' => 1, 'type' => 'text', 'label' => 'Name']]]);
    }

    public function test_forms_create_undo_is_refused_once_the_form_has_entries(): void
    {
        $this->requireGravityForms();
        $result = $this->assertAbilitySuccess('gds/forms-create', ['title' => 'Signup '.uniqid(), 'fields' => [['id' => 1, 'type' => 'text', 'label' => 'Name']]]);
        \GFAPI::add_entry(['form_id' => (int) $result['id'], '1' => 'Ada']);

        $error = $this->assertUndoRefused($result);
        $this->assertStringContainsString('entr', $error->get_error_message());
    }

    public function test_forms_update_round_trip(): void
    {
        $this->requireGravityForms();
        $id = $this->form();
        \GFAPI::add_entry(['form_id' => $id, '1' => 'a@example.com']);

        $this->assertRoundTrip('gds/forms-update', [
            'id' => $id,
            'title' => 'Renamed '.uniqid(),
            'fields' => [['id' => 1, 'type' => 'email', 'label' => 'Email'], ['id' => 2, 'type' => 'text', 'label' => 'Name']],
        ]);
    }

    public function test_forms_update_undo_is_refused_when_it_would_drop_a_field_with_entries(): void
    {
        $this->requireGravityForms();
        $id = $this->form();
        $result = $this->assertAbilitySuccess('gds/forms-update', [
            'id' => $id,
            'fields' => [['id' => 1, 'type' => 'email', 'label' => 'Email'], ['id' => 2, 'type' => 'text', 'label' => 'Name']],
        ]);
        \GFAPI::add_entry(['form_id' => $id, '1' => 'a@example.com', '2' => 'Ada']);

        $this->assertUndoRefused($result);
    }

    public function test_feeds_create_round_trip(): void
    {
        $this->requireGravityForms();
        $form = $this->form();

        $this->assertRoundTrip('gds/feeds-create', ['form_id' => $form, 'addon_slug' => 'test-addon', 'meta' => ['feed_name' => 'CRM']]);
    }

    public function test_feeds_update_round_trip(): void
    {
        $this->requireGravityForms();
        $form = $this->form();
        $other = $this->form();
        $feed = \GFAPI::add_feed($form, ['feed_name' => 'CRM', 'list' => 1], 'test-addon');

        $this->assertRoundTrip('gds/feeds-update', ['id' => (int) $feed, 'form_id' => $other, 'is_active' => false, 'meta' => ['feed_name' => 'Renamed']]);
    }

    public function test_feeds_delete_round_trip(): void
    {
        $this->requireGravityForms();
        $form = $this->form();
        $feed = \GFAPI::add_feed($form, ['feed_name' => 'CRM'], 'test-addon');
        \GFAPI::update_feed_property((int) $feed, 'feed_order', 3);

        $this->assertRoundTrip('gds/feeds-delete', ['id' => (int) $feed]);
    }

    public function test_feeds_duplicate_round_trip(): void
    {
        $this->requireGravityForms();
        $form = $this->form();
        $feed = \GFAPI::add_feed($form, ['feed_name' => 'CRM'], 'test-addon');

        $this->assertRoundTrip('gds/feeds-duplicate', ['id' => (int) $feed, 'target_form_ids' => [$this->form(), $this->form()]]);
    }

    public function test_forms_update_complex_confirmations_notifications_and_fields_round_trip(): void
    {
        $this->requireGravityForms();
        $id = \GFAPI::add_form([
            'title' => 'Complex Form '.uniqid(),
            'description' => 'Initial description',
            'button' => ['type' => 'text', 'text' => 'Submit'],
            'fields' => [
                ['id' => 1, 'type' => 'name', 'label' => 'Full Name', 'isRequired' => true],
                ['id' => 2, 'type' => 'email', 'label' => 'Email', 'isRequired' => true],
                ['id' => 3, 'type' => 'select', 'label' => 'Topic', 'choices' => [
                    ['text' => 'Sales', 'value' => 'sales'],
                    ['text' => 'Support', 'value' => 'support'],
                ]],
            ],
            'confirmations' => [
                'default' => ['id' => 'default', 'name' => 'Default Confirmation', 'type' => 'message', 'message' => 'Thanks!', 'isDefault' => true],
                'redirect1' => ['id' => 'redirect1', 'name' => 'Redirect', 'type' => 'redirect', 'url' => 'https://example.com/thanks', 'isDefault' => false],
            ],
            'notifications' => [
                'admin' => [
                    'id' => 'admin',
                    'name' => 'Admin Notification',
                    'to' => 'admin@example.com',
                    'subject' => 'New lead',
                    'message' => '{all_fields}',
                    'isActive' => true,
                ],
            ],
        ]);
        $this->assertIsInt($id);

        $this->assertRoundTrip('gds/forms-update', [
            'id' => $id,
            'title' => 'Updated Complex Form '.uniqid(),
            'description' => 'Updated description',
            'button' => ['type' => 'text', 'text' => 'Send Now'],
            'fields' => [
                ['id' => 1, 'type' => 'name', 'label' => 'Your Name', 'isRequired' => true],
                ['id' => 2, 'type' => 'email', 'label' => 'Work Email', 'isRequired' => true],
                ['id' => 3, 'type' => 'select', 'label' => 'Department', 'choices' => [
                    ['text' => 'Sales', 'value' => 'sales'],
                    ['text' => 'Billing', 'value' => 'billing'],
                ]],
                ['id' => 4, 'type' => 'textarea', 'label' => 'Message'],
            ],
            'confirmations' => [
                ['name' => 'Default Confirmation', 'type' => 'message', 'message' => 'Updated thank you!', 'isDefault' => true],
                ['name' => 'Redirect', 'type' => 'redirect', 'url' => '{embed_url}?sent=1', 'isDefault' => false],
            ],
            'notifications' => [
                [
                    'name' => 'Admin Notification',
                    'to' => 'leads@example.com',
                    'subject' => 'Updated lead',
                    'message' => 'Lead: {all_fields}',
                    'isActive' => false,
                ],
            ],
        ]);
    }

    public function test_forms_update_undo_is_refused_when_form_changed_since(): void
    {
        $this->requireGravityForms();
        $id = $this->form();
        $result = $this->assertAbilitySuccess('gds/forms-update', [
            'id' => $id,
            'title' => 'MCP Rename '.uniqid(),
        ]);

        // Someone edits the form in wp-admin after MCP touched it.
        $current = \GFAPI::get_form($id);
        $current['title'] = 'Admin Manual Edit';
        \GFAPI::update_form($current);

        $this->assertUndoRefused($result);
        $this->assertSame('Admin Manual Edit', \GFAPI::get_form($id)['title']);
    }

    public function test_webhook_feed_update_and_delete_round_trip_preserves_secrets(): void
    {
        $this->requireGravityForms();
        $form = $this->form();
        $created = $this->assertAbilitySuccess('gds/feeds-create', [
            'form_id' => $form,
            'addon_slug' => 'gravityformswebhooks',
            'feed_order' => 2,
            'meta' => [
                'feedName' => 'CRM Webhook',
                'requestURL' => 'https://93.184.216.34/hook?token=secret-url-token&keep=1',
                'requestMethod' => 'POST',
                'requestHeaders' => [
                    ['key' => 'Authorization', 'custom_key' => '', 'value' => 'Bearer secret-auth-header'],
                    ['key' => 'gf_custom', 'custom_key' => 'X-API-Key', 'value' => 'secret-custom-key'],
                    ['key' => 'Content-Type', 'custom_key' => '', 'value' => 'application/json'],
                ],
            ],
        ]);
        $feedId = (int) $created['id'];

        // Update feed (replacing secrets, disabling, changing order), then undo.
        $this->assertRoundTrip('gds/feeds-update', [
            'id' => $feedId,
            'is_active' => false,
            'feed_order' => 5,
            'meta' => [
                'feedName' => 'Changed Webhook',
                'requestURL' => 'https://93.184.216.34/other?token=new-token',
                'requestHeaders' => [
                    ['key' => 'Authorization', 'custom_key' => '', 'value' => 'Bearer rotated-token'],
                ],
            ],
        ]);
        $afterUpdateUndo = \GFAPI::get_feed($feedId);
        $this->assertSame('https://93.184.216.34/hook?token=secret-url-token&keep=1', $afterUpdateUndo['meta']['requestURL']);
        $this->assertSame('Bearer secret-auth-header', $afterUpdateUndo['meta']['requestHeaders'][0]['value']);
        $this->assertSame('secret-custom-key', $afterUpdateUndo['meta']['requestHeaders'][1]['value']);

        // Delete feed, then undo and verify original ID and secrets return intact.
        $this->assertRoundTrip('gds/feeds-delete', ['id' => $feedId]);
        $afterDeleteUndo = \GFAPI::get_feed($feedId);
        $this->assertIsArray($afterDeleteUndo);
        $this->assertSame(2, (int) $afterDeleteUndo['feed_order']);
        $this->assertSame('https://93.184.216.34/hook?token=secret-url-token&keep=1', $afterDeleteUndo['meta']['requestURL']);
        $this->assertSame('Bearer secret-auth-header', $afterDeleteUndo['meta']['requestHeaders'][0]['value']);
    }

    public function test_feeds_update_undo_is_refused_when_feed_changed_since(): void
    {
        $this->requireGravityForms();
        $form = $this->form();
        $feedId = (int) \GFAPI::add_feed($form, ['feedName' => 'Original'], 'gravityformswebhooks');
        $result = $this->assertAbilitySuccess('gds/feeds-update', [
            'id' => $feedId,
            'meta' => ['feedName' => 'MCP Update'],
        ]);

        // Someone edits the feed directly after MCP updated it.
        \GFAPI::update_feed($feedId, ['feedName' => 'Admin Edit']);

        $this->assertUndoRefused($result);
        $this->assertSame('Admin Edit', \GFAPI::get_feed($feedId)['meta']['feedName']);
    }

    public function test_forms_multi_step_workflow_lifo_undo(): void
    {
        $this->requireGravityForms();
        $before = WorldState::capture();

        // Step 1: Create form.
        $step1 = $this->assertAbilitySuccess('gds/forms-create', [
            'title' => 'Lead Capture '.uniqid(),
            'fields' => [
                ['id' => 1, 'type' => 'email', 'label' => 'Email', 'isRequired' => true],
                ['id' => 2, 'type' => 'text', 'label' => 'Company'],
            ],
        ]);
        $formId = (int) $step1['id'];

        // Step 2: Attach webhook feed with secrets.
        $step2 = $this->assertAbilitySuccess('gds/feeds-create', [
            'form_id' => $formId,
            'addon_slug' => 'gravityformswebhooks',
            'meta' => [
                'feedName' => 'CRM Push',
                'requestURL' => 'https://93.184.216.34/leads?token=wf-secret',
                'requestHeaders' => [
                    ['key' => 'Authorization', 'custom_key' => '', 'value' => 'Bearer wf-bearer'],
                ],
            ],
        ]);
        $feedId = (int) $step2['id'];

        // Step 3: Update form (add field, confirmation, notification).
        $step3 = $this->assertAbilitySuccess('gds/forms-update', [
            'id' => $formId,
            'fields' => [
                ['id' => 1, 'type' => 'email', 'label' => 'Work Email', 'isRequired' => true],
                ['id' => 2, 'type' => 'text', 'label' => 'Company'],
                ['id' => 3, 'type' => 'textarea', 'label' => 'Notes'],
            ],
            'confirmations' => [
                ['name' => 'Default', 'type' => 'message', 'message' => 'We got it!', 'isDefault' => true],
            ],
        ]);

        // Step 4: Update webhook feed sending masked values back unchanged.
        $step4 = $this->assertAbilitySuccess('gds/feeds-update', [
            'id' => $feedId,
            'meta' => ['feedName' => 'CRM Push v2'] + $step2['meta'],
        ]);

        // Out-of-order undos must be refused while later edits stand.
        $this->assertUndoRefused($step1, 'Deleting the form must be refused while Step 3 edits remain.');
        $this->assertUndoRefused($step2, 'Deleting the feed must be refused while Step 4 edits remain.');

        // Undo in LIFO order: 4 -> 3 -> 2 -> 1.
        foreach ([$step4, $step3, $step2, $step1] as $i => $step) {
            $restored = $this->restore($step);
            $this->assertNotWPError($restored, "LIFO undo step {$i} failed: ".($restored instanceof \WP_Error ? $restored->get_error_message() : ''));
            $this->assertEmpty($restored['caveats'] ?? null);
        }

        $this->assertSame([], WorldState::diff($before, WorldState::capture()), 'LIFO undo of multi-step form+feed workflow must restore exact DB state.');
    }

    // ── ACF Pro ─────────────────────────────────────────────────────

    public function test_content_update_acf_pro_repeater_and_flexible_content_round_trip(): void
    {
        if (! function_exists('acf_add_local_field_group') || ! defined('ACF_PRO')) {
            $this->markTestSkipped('ACF Pro is not active.');
        }

        acf_add_local_field_group([
            'key' => 'group_undo_acf_pro',
            'title' => 'Undo ACF Pro Complex',
            'fields' => [
                [
                    'key' => 'field_undo_items',
                    'label' => 'Items',
                    'name' => 'undo_items',
                    'type' => 'repeater',
                    'sub_fields' => [
                        ['key' => 'field_undo_item_title', 'label' => 'Title', 'name' => 'title', 'type' => 'text'],
                        ['key' => 'field_undo_item_body', 'label' => 'Body', 'name' => 'body', 'type' => 'wysiwyg'],
                    ],
                ],
                [
                    'key' => 'field_undo_sections',
                    'label' => 'Sections',
                    'name' => 'undo_sections',
                    'type' => 'flexible_content',
                    'layouts' => [
                        'layout_hero' => [
                            'key' => 'layout_undo_hero',
                            'name' => 'hero',
                            'label' => 'Hero',
                            'sub_fields' => [
                                ['key' => 'field_undo_hero_headline', 'label' => 'Headline', 'name' => 'headline', 'type' => 'text'],
                            ],
                        ],
                        'layout_cta' => [
                            'key' => 'layout_undo_cta',
                            'name' => 'cta',
                            'label' => 'CTA',
                            'sub_fields' => [
                                ['key' => 'field_undo_cta_label', 'label' => 'Label', 'name' => 'label', 'type' => 'text'],
                            ],
                        ],
                    ],
                ],
                [
                    'key' => 'field_undo_summary',
                    'label' => 'Summary',
                    'name' => 'undo_summary',
                    'type' => 'group',
                    'sub_fields' => [
                        ['key' => 'field_undo_kicker', 'label' => 'Kicker', 'name' => 'kicker', 'type' => 'text'],
                    ],
                ],
            ],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'active' => true,
        ]);

        $postId = self::factory()->post->create(['post_title' => 'ACF Pro Undo Post', 'post_status' => 'publish']);
        update_field('field_undo_items', [
            ['field_undo_item_title' => 'Row One', 'field_undo_item_body' => '<p>First row</p>'],
        ], $postId);
        update_field('field_undo_sections', [
            ['acf_fc_layout' => 'hero', 'field_undo_hero_headline' => 'Initial Hero'],
        ], $postId);
        update_field('field_undo_summary', ['field_undo_kicker' => 'Original kicker'], $postId);

        // Grow repeater rows, swap flexible content layouts, and mutate group — then undo.
        $this->assertRoundTrip('gds/content-update', [
            'type' => 'posts',
            'id' => $postId,
            'fields' => [
                'undo_items' => [
                    ['title' => 'Updated Row 1', 'body' => '<p>Changed</p>'],
                    ['title' => 'Added Row 2', 'body' => '<p>Extra row to clean up on undo</p>'],
                ],
                'undo_sections' => [
                    ['acf_fc_layout' => 'cta', 'label' => 'Buy Now'],
                    ['acf_fc_layout' => 'hero', 'headline' => 'Second Hero'],
                ],
                'undo_summary' => ['kicker' => 'Changed kicker'],
            ],
        ]);

        $items = get_field('undo_items', $postId);
        $this->assertCount(1, $items);
        $this->assertSame('Row One', $items[0]['title']);
        $sections = get_field('undo_sections', $postId);
        $this->assertCount(1, $sections);
        $this->assertSame('hero', $sections[0]['acf_fc_layout']);
        $this->assertSame('Initial Hero', $sections[0]['headline']);
        $this->assertSame(['kicker' => 'Original kicker'], get_field('undo_summary', $postId));
    }

    // ── Polylang ────────────────────────────────────────────────────

    private function requirePolylang(): void
    {
        if (! function_exists('pll_set_post_language')) {
            $this->markTestSkipped('Polylang is not active.');
        }
        // WP_UnitTestCase rollback removes language terms; Polylang's cache
        // may still list them.
        $model = PLL()->model;
        $model->clean_languages_cache();
        foreach ([['name' => 'English', 'slug' => 'en', 'locale' => 'en_US', 'term_group' => 0], ['name' => 'Finnish', 'slug' => 'fi', 'locale' => 'fi', 'term_group' => 1]] as $lang) {
            if (! $model->get_language($lang['slug'])) {
                $model->add_language($lang);
            }
        }
        $model->clean_languages_cache();
        // PLL_MO keeps string translations in a static cache by language
        // slug, which outlives the rolled-back rows of earlier tests.
        if (class_exists('PLL_MO')) {
            new \PLL_MO;
            $cache = (new \ReflectionProperty(\PLL_MO::class, 'cache'))->getValue();
            if (is_object($cache) && method_exists($cache, 'clean')) {
                $cache->clean();
            }
        }
    }

    /** strings-update takes only strings a theme or plugin registered. */
    private function requireReadMoreString(): void
    {
        $this->requirePolylang();
        if (! function_exists('pll_register_string') || ! class_exists('PLL_Admin_Strings')) {
            $this->markTestSkipped('Polylang string registration is not available.');
        }
        pll_register_string('gds_undo_read_more', 'Read more', 'GDS MCP Tests');
    }

    public function test_translations_create_round_trip(): void
    {
        $this->requirePolylang();
        $site = $this->site();
        pll_set_post_language($site['post'], 'en');

        $this->assertRoundTrip('gds/translations-create', ['source_id' => $site['post'], 'lang' => 'fi'], fn ($result) => [(int) $result['id']]);
    }

    public function test_translations_create_works_again_after_its_undo(): void
    {
        $this->requirePolylang();
        $site = $this->site();
        pll_set_post_language($site['post'], 'en');
        $first = $this->assertAbilitySuccess('gds/translations-create', ['source_id' => $site['post'], 'lang' => 'fi']);
        $this->assertStringNotContainsString('Delete', $first['_undo']['label'], 'The undo trashes the copy, so it does not say it deletes it.');
        $this->assertNotWPError($this->restore($first));

        $this->assertAbilitySuccess('gds/translations-create', ['source_id' => $site['post'], 'lang' => 'fi']);
    }

    public function test_translations_create_term_round_trip(): void
    {
        $this->requirePolylang();
        $site = $this->site();
        pll_set_term_language($site['other'], 'en');

        $this->assertRoundTrip('gds/translations-create-term', ['source_id' => $site['other'], 'taxonomy' => 'category', 'lang' => 'fi', 'name' => 'Muu']);
    }

    public function test_translations_link_round_trip(): void
    {
        $this->requirePolylang();
        $site = $this->site();
        pll_set_post_language($site['post'], 'en');
        $fi = self::factory()->post->create(['post_title' => 'Alkuperäinen']);
        pll_set_post_language($fi, 'fi');

        $this->assertRoundTrip('gds/translations-link', ['translations' => ['en' => $site['post'], 'fi' => $fi]]);
    }

    public function test_translations_relink_multi_language_group_round_trip(): void
    {
        $this->requirePolylang();
        $model = PLL()->model;
        if (! $model->get_language('sv')) {
            $model->add_language(['name' => 'Swedish', 'slug' => 'sv', 'locale' => 'sv_SE', 'term_group' => 2]);
            $model->clean_languages_cache();
        }

        $en = self::factory()->post->create(['post_title' => 'English', 'post_status' => 'publish']);
        $fi = self::factory()->post->create(['post_title' => 'Finnish Original', 'post_status' => 'publish']);
        $sv = self::factory()->post->create(['post_title' => 'Swedish Original', 'post_status' => 'publish']);
        $fiReplacement = self::factory()->post->create(['post_title' => 'Finnish Replacement', 'post_status' => 'publish']);
        pll_set_post_language($en, 'en');
        pll_set_post_language($fi, 'fi');
        pll_set_post_language($sv, 'sv');
        pll_set_post_language($fiReplacement, 'fi');
        pll_save_post_translations(['en' => $en, 'fi' => $fi, 'sv' => $sv]);

        $this->assertRoundTrip('gds/translations-link', [
            'translations' => ['en' => $en, 'fi' => $fiReplacement],
            'confirm_destructive' => true,
        ]);

        $restoredGroup = pll_get_post_translations($en);
        $this->assertSame($en, $restoredGroup['en'] ?? null);
        $this->assertSame($fi, $restoredGroup['fi'] ?? null);
        $this->assertSame($sv, $restoredGroup['sv'] ?? null);
        $this->assertSame(['fi' => $fiReplacement], pll_get_post_translations($fiReplacement));
    }

    public function test_strings_update_round_trip(): void
    {
        $this->requireReadMoreString();
        // The string table lives on the language term's meta.
        $this->assertRoundTrip('gds/strings-update', ['string' => 'Read more', 'lang' => 'fi', 'translation' => 'Lue lisää']);
    }

    public function test_strings_update_round_trip_over_an_existing_translation(): void
    {
        $this->requireReadMoreString();
        $this->assertAbilitySuccess('gds/strings-update', ['string' => 'Read more', 'lang' => 'fi', 'translation' => 'Lue lisää']);

        $this->assertRoundTrip('gds/strings-update', ['string' => 'Read more', 'lang' => 'fi', 'translation' => 'Lisää']);
    }

    public function test_strings_update_undo_is_refused_once_the_translation_changed_again(): void
    {
        $this->requireReadMoreString();
        $first = $this->assertAbilitySuccess('gds/strings-update', ['string' => 'Read more', 'lang' => 'fi', 'translation' => 'Lue lisää']);
        $this->assertAbilitySuccess('gds/strings-update', ['string' => 'Read more', 'lang' => 'fi', 'translation' => 'Lisää']);

        $this->assertUndoRefused($first);
    }

    // ── SEO and redirects ───────────────────────────────────────────

    public function test_seo_update_post_round_trip(): void
    {
        if (! defined('WPSEO_VERSION')) {
            $this->markTestSkipped('Yoast SEO is not active.');
        }
        $site = $this->site();
        update_post_meta($site['post'], '_yoast_wpseo_title', 'Old title');

        $this->assertRoundTrip('gds/seo-update', ['object_type' => 'post', 'id' => $site['post'], 'fields' => ['title' => 'New title', 'description' => 'New description']]);
    }

    public function test_seo_update_term_round_trip(): void
    {
        if (! defined('WPSEO_VERSION')) {
            $this->markTestSkipped('Yoast SEO is not active.');
        }
        $site = $this->site();

        $this->assertRoundTrip('gds/seo-update', ['object_type' => 'term', 'id' => $site['child'], 'fields' => ['title' => 'Category title']]);
    }

    public function test_redirects_manage_create_round_trip(): void
    {
        if (! wp_get_ability('gds/redirects-manage')) {
            $this->markTestSkipped('No redirect plugin is active.');
        }

        // A Safe Redirect Manager rule is a post; the undo trashes it.
        $this->assertRoundTrip('gds/redirects-manage', ['action' => 'create', 'from' => '/old-'.uniqid(), 'to' => '/new'], fn ($result) => array_filter([(int) ($result['_undo']['data']['post_id'] ?? 0)]));
    }

    public function test_redirection_plugin_redirect_round_trip(): void
    {
        if (! Redirection::isAvailable()) {
            $this->markTestSkipped('Redirection plugin is not active.');
        }

        $before = WorldState::capture();
        $created = Redirection::create('/redirection-undo-'.uniqid(), '/target', ['status_code' => 301]);
        $this->assertIsArray($created);
        $undoData = UndoGuard::seal('restore-redirect', (array) $created['_undo_data']);
        $this->assertNotSame([], WorldState::diff($before, WorldState::capture()));

        $restored = apply_filters('gds-mcp/restore_snapshot', null, [
            'kind' => 'restore-redirect',
            'data' => $undoData,
            'blog_id' => get_current_blog_id(),
        ]);
        $this->assertNotWPError($restored);
        $this->assertSame([], WorldState::diff($before, WorldState::capture()));
    }

    public function test_complex_editorial_workflow_lifo_undo(): void
    {
        $this->requirePolylang();
        if (! defined('WPSEO_VERSION') || ! wp_get_ability('gds/redirects-manage')) {
            $this->markTestSkipped('Yoast SEO and a redirect plugin are required.');
        }

        $site = $this->site();
        pll_set_post_language($site['post'], 'en');
        update_post_meta($site['post'], '_yoast_wpseo_title', 'Source SEO Title');

        $before = WorldState::capture();

        // Step 1: Duplicate the English post.
        $step1 = $this->assertAbilitySuccess('gds/posts-duplicate', ['id' => $site['post']]);
        $dupId = (int) $step1['id'];

        // Step 2: Patch a heading block on the duplicate.
        $step2 = $this->assertAbilitySuccess('gds/blocks-patch', [
            'id' => $dupId,
            'block_name' => 'core/heading',
            'attrs' => ['level' => 3],
        ]);

        // Step 3: Update Yoast SEO metadata on the duplicate.
        $step3 = $this->assertAbilitySuccess('gds/seo-update', [
            'object_type' => 'post',
            'id' => $dupId,
            'fields' => [
                'title' => 'Campaign SEO Title',
                'description' => 'Campaign meta description',
            ],
        ]);

        // Step 4: Create a Finnish translation with its own Yoast SEO fields.
        $step4 = $this->assertAbilitySuccess('gds/translations-create', [
            'source_id' => $dupId,
            'lang' => 'fi',
            'title' => 'Kampanja FI',
            'seo' => [
                'title' => 'Kampanja SEO',
                'description' => 'Suomenkielinen kuvaus',
            ],
        ]);
        $fiId = (int) $step4['id'];

        // Step 5: Create a 301 redirect pointing at the new post.
        $step5 = $this->assertAbilitySuccess('gds/redirects-manage', [
            'action' => 'create',
            'from' => '/campaign-promo-'.uniqid(),
            'to' => '/campaign-target',
            'status_code' => 301,
        ]);

        // Out-of-order undo of Step 1 must be refused because Steps 2 & 3 modified the duplicate.
        $this->assertUndoRefused($step1, 'Undoing posts-duplicate must be refused while later block/SEO edits exist.');

        // Undo in LIFO order: 5 -> 4 -> 3 -> 2 -> 1.
        foreach ([$step5, $step4, $step3, $step2, $step1] as $i => $step) {
            $restored = $this->restore($step);
            $this->assertNotWPError($restored, "Editorial LIFO undo step {$i} failed: ".($restored instanceof \WP_Error ? $restored->get_error_message() : ''));
            $this->assertEmpty($restored['caveats'] ?? null);
        }

        $trashed = array_values(array_filter([
            $dupId,
            $fiId,
            (int) ($step5['_undo']['data']['post_id'] ?? 0),
        ]));
        foreach ($trashed as $id) {
            $this->assertSame('trash', get_post_status($id));
        }

        $this->assertSame(
            [],
            WorldState::diff(WorldState::without($before, $trashed), WorldState::without(WorldState::capture(), $trashed)),
            'LIFO undo of multi-plugin editorial workflow must restore exact DB state.',
        );
    }

    // ── Review follow-ups ───────────────────────────────────────────

    public function test_posts_bulk_update_undo_is_refused_when_a_slug_it_restores_changed_since(): void
    {
        $draft = self::factory()->post->create(['post_status' => 'draft', 'post_title' => 'Draft one']);
        $result = $this->assertAbilitySuccess('gds/posts-bulk-update', ['post_ids' => [$draft], 'set_status' => 'publish']);
        wp_update_post(['ID' => $draft, 'post_name' => 'hand-picked']);

        $this->assertUndoRefused($result);
        $this->assertSame('hand-picked', get_post($draft)->post_name);
    }

    public function test_terms_delete_undo_of_a_menu_repoints_sub_items_at_a_parent_back_under_a_new_id(): void
    {
        global $wpdb;
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/terms-delete', ['taxonomy' => 'menus', 'id' => $site['menu']]);
        // The parent item's id is taken before the undo.
        $wpdb->insert($wpdb->posts, ['ID' => $site['item_child'], 'post_type' => 'post', 'post_status' => 'draft', 'post_title' => 'Squatter']);

        $this->assertNotWPError($this->restore($result));

        $parent = get_posts(['post_type' => 'nav_menu_item', 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_menu_item_object', 'meta_value' => 'category', 'tax_query' => [['taxonomy' => 'nav_menu', 'terms' => $site['menu']]]]);
        $this->assertNotEmpty($parent);
        $this->assertNotSame($site['item_child'], (int) $parent[0]);
        $this->assertSame((string) $parent[0], get_post_meta($site['item_sub'], '_menu_item_menu_item_parent', true));
    }

    public function test_translations_create_undo_refused_by_the_trash_leaves_the_translation_linked(): void
    {
        $this->requirePolylang();
        $site = $this->site();
        pll_set_post_language($site['about'], 'en');
        $result = $this->assertAbilitySuccess('gds/translations-create', ['source_id' => $site['about'], 'lang' => 'fi', 'status' => 'publish']);
        update_option('page_on_front', (int) $result['id']);

        $this->assertUndoRefused($result);
        $this->assertSame((int) $result['id'], (int) (pll_get_post_translations($site['about'])['fi'] ?? 0));
    }

    public function test_content_create_undo_is_refused_once_the_post_was_edited(): void
    {
        $result = $this->assertAbilitySuccess('gds/content-create', ['type' => 'posts', 'title' => 'New post', 'content' => '<p>Body</p>']);
        wp_update_post(['ID' => (int) $result['id'], 'post_content' => 'Written by hand since']);

        $this->assertUndoRefused($result);
    }

    public function test_nav_menu_items_create_undo_is_refused_once_the_item_was_edited(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/nav-menu-items-create', ['menu_id' => $site['menu'], 'title' => 'Blog link', 'linked' => ['kind' => 'post', 'post_id' => $site['blog']]]);
        wp_update_post(['ID' => (int) $result['id'], 'post_title' => 'Renamed by hand']);

        $this->assertUndoRefused($result);
    }

    public function test_feeds_create_undo_is_refused_once_the_feed_was_edited(): void
    {
        $this->requireGravityForms();
        $result = $this->assertAbilitySuccess('gds/feeds-create', ['form_id' => $this->form(), 'addon_slug' => 'test-addon', 'meta' => ['feed_name' => 'CRM']]);
        \GFAPI::update_feed((int) $result['id'], ['feed_name' => 'Configured by hand']);

        $this->assertUndoRefused($result);
    }

    public function test_terms_create_undo_is_refused_once_the_term_was_renamed(): void
    {
        $result = $this->assertAbilitySuccess('gds/terms-create', ['taxonomy' => 'categories', 'name' => 'Created']);
        wp_update_term((int) $result['id'], 'category', ['name' => 'Renamed by hand']);

        $this->assertUndoRefused($result);
    }

    public function test_content_delete_undo_is_refused_when_its_slug_was_taken_since(): void
    {
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/content-delete', ['type' => 'pages', 'id' => $site['about']]);
        self::factory()->post->create(['post_type' => 'page', 'post_name' => 'about', 'post_status' => 'publish', 'post_parent' => $site['front']]);

        $error = $this->assertUndoRefused($result);
        $this->assertStringContainsString('about', $error->get_error_message());
        $this->assertSame('trash', get_post_status($site['about']));
    }

    public function test_forms_update_undo_records_a_revision_when_it_changes_consent_wording(): void
    {
        global $wpdb;
        $this->requireGravityForms();
        $consent = ['id' => 1, 'type' => 'consent', 'label' => 'Consent', 'checkboxLabel' => 'I agree', 'description' => 'Old terms', 'inputs' => [['id' => '1.1', 'label' => 'Consent'], ['id' => '1.2', 'label' => 'Text', 'isHidden' => true], ['id' => '1.3', 'label' => 'Description', 'isHidden' => true]]];
        $id = \GFAPI::add_form(['title' => 'Consent '.uniqid(), 'fields' => [$consent]]);
        $result = $this->assertAbilitySuccess('gds/forms-update', ['id' => $id, 'fields' => [['description' => 'New terms'] + $consent]]);
        $revisions = fn () => (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->prefix}gf_form_revisions WHERE form_id = %d", $id));
        $before = $revisions();

        $this->assertNotWPError($this->restore($result));

        // As GFAPI::update_form() would: entries from now on point at the old wording.
        $this->assertSame($before + 1, $revisions());
    }

    public function test_terms_update_undo_of_a_menu_ignores_another_menu_taking_an_unrelated_location(): void
    {
        register_nav_menus(['sidebar' => 'Sidebar']);
        $site = $this->site();
        $result = $this->assertAbilitySuccess('gds/terms-update', ['taxonomy' => 'menus', 'id' => $site['footer_menu'], 'name' => 'Renamed menu']);
        set_theme_mod('nav_menu_locations', ['sidebar' => $site['menu']] + get_nav_menu_locations());

        $this->assertNotWPError($this->restore($result));
        $this->assertNotSame('Renamed menu', get_term($site['footer_menu'], 'nav_menu')->name);
    }

    public function test_terms_update_round_trip_for_a_menu_whose_auto_add_id_is_stored_as_a_string(): void
    {
        $site = $this->site();
        update_option('nav_menu_options', ['auto_add' => [(string) $site['footer_menu']]]);

        $this->assertRoundTrip('gds/terms-update', ['taxonomy' => 'menus', 'id' => $site['footer_menu'], 'name' => 'Renamed menu']);
    }

    // ── Coverage ────────────────────────────────────────────────────

    public function test_every_write_ability_has_a_round_trip_or_says_why_not(): void
    {
        preg_match_all("#assertRoundTrip\\('(gds/[a-z-]+)'#", (string) file_get_contents(__FILE__), $m);
        $tested = array_unique($m[1]);

        $missing = [];
        foreach (wp_get_abilities() as $ability) {
            $name = $ability->get_name();
            if (! str_starts_with($name, 'gds/') || ! empty($ability->get_meta()['annotations']['readonly'])) {
                continue;
            }
            if (! in_array($name, $tested, true) && ! isset(self::NO_UNDO[$name]) && ! isset(self::NOT_RUNNABLE_HERE[$name])) {
                $missing[] = $name;
            }
        }

        $this->assertSame([], $missing, 'Write abilities without an undo round trip here.');
    }
}
