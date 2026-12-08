<?php

namespace GeneroWP\MCP\Tests\Integration;

use GeneroWP\MCP\Tests\AbilityTestCase;
use GeneroWP\MCP\Tests\Fixtures\RedirectingTransport;

class MediaUploadAbilityTest extends AbilityTestCase
{
    /** 1x1 red PNG pixel, base64 encoded. */
    private const PIXEL_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8D4HwAFBQIAX8jx0gAAAABJRU5ErkJggg==';

    public function test_ability_is_registered(): void
    {
        $this->assertAbilityRegistered('gds/media-upload');
    }

    // ── Base64 uploads ────────────────────────────────────────────

    public function test_upload_base64_image(): void
    {
        $result = $this->assertAbilitySuccess('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
            'filename' => 'test-pixel.png',
        ]);

        $this->assertArrayHasKey('id', $result);
        $this->assertArrayHasKey('url', $result);
        $this->assertGreaterThan(0, $result['id']);
        $this->assertStringContainsString('test-pixel', $result['url']);
        $this->assertSame('image', $result['media_type']);
        $this->assertSame('image/png', $result['mime_type']);

        wp_delete_attachment($result['id'], true);
    }

    public function test_undoing_an_upload_deletes_the_attachment_and_its_file(): void
    {
        $result = $this->assertAbilitySuccess('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
            'filename' => 'undo-me.png',
        ]);
        $file = get_attached_file($result['id']);
        $this->assertFileExists($file);
        $this->assertSame('delete-attachment', $result['_undo']['kind']);

        $this->assertNotWPError(apply_filters('gds-mcp/restore_snapshot', null, $result['_undo']));

        $this->assertNull(get_post($result['id']));
        $this->assertFileDoesNotExist($file);
    }

    public function test_undoing_an_upload_keeps_a_file_that_is_now_in_use(): void
    {
        $featured = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'featured.png']);
        set_post_thumbnail($this->createPost(['post_type' => 'post']), $featured['id']);

        $embedded = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'embedded.png']);
        $this->createPost(['post_type' => 'post', 'post_content' => '<!-- wp:image {"id":'.$embedded['id'].'} --><figure class="wp-block-image"><img src="'.$embedded['url'].'" class="wp-image-'.$embedded['id'].'"/></figure><!-- /wp:image -->']);

        $gallery = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'gallery.png']);
        update_post_meta($this->createPost(['post_type' => 'post']), '_product_image_gallery', '7,'.$gallery['id'].',9');

        $acfGallery = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'acf-gallery.png']);
        update_post_meta($this->createPost(['post_type' => 'post']), 'gallery', [(string) $acfGallery['id'], '9']);

        $termThumb = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'term-thumb.png']);
        update_term_meta(self::factory()->category->create(), 'thumbnail_id', $termThumb['id']);

        $logo = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'logo.png']);
        update_option('site_logo', $logo['id']);

        foreach ([$featured, $embedded, $gallery, $acfGallery, $termThumb, $logo] as $upload) {
            $this->assertWPError(apply_filters('gds-mcp/restore_snapshot', null, $upload['_undo']), $upload['url']);
            $this->assertNotNull(get_post($upload['id']));
            wp_delete_attachment($upload['id'], true);
        }
    }

    public function test_an_id_list_blocks_the_undo_only_when_it_holds_the_id(): void
    {
        $first = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'first.png']);
        update_post_meta($this->createPost(['post_type' => 'post']), '_product_image_gallery', $first['id'].',9');
        $last = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'last.png']);
        update_post_meta($this->createPost(['post_type' => 'post']), '_product_image_gallery', '9,'.$last['id']);
        $unused = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'unused.png']);
        update_post_meta($this->createPost(['post_type' => 'post']), '_product_image_gallery', '1'.$unused['id'].','.$unused['id'].'1');

        foreach ([$first, $last] as $upload) {
            $this->assertWPError(apply_filters('gds-mcp/restore_snapshot', null, $upload['_undo']), $upload['url']);
            wp_delete_attachment($upload['id'], true);
        }
        $this->assertNotWPError(apply_filters('gds-mcp/restore_snapshot', null, $unused['_undo']));
    }

    public function test_undoing_an_upload_keeps_the_file_when_a_reference_lookup_fails(): void
    {
        global $wpdb;
        $upload = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'lookup-fails.png']);
        // Break only the term meta lookup.
        add_filter('query', fn (string $query) => str_contains($query, "DISTINCT term_id FROM {$wpdb->termmeta}") ? 'SELECT broken FROM' : $query);
        $suppressed = $wpdb->suppress_errors(true);

        try {
            $result = apply_filters('gds-mcp/restore_snapshot', null, $upload['_undo']);
        } finally {
            $wpdb->suppress_errors($suppressed);
        }

        $this->assertWPError($result);
        $this->assertNotNull(get_post($upload['id']), 'Not knowing is no reason to delete.');
        wp_delete_attachment($upload['id'], true);
    }

    public function test_undoing_an_upload_is_not_blocked_by_a_similarly_named_file(): void
    {
        $upload = $this->assertAbilitySuccess('gds/media-upload', ['base64' => self::PIXEL_PNG, 'filename' => 'photo.png']);
        $stem = preg_replace('/\.png$/', '', $upload['url']);
        // photo-2.png is another file; photo-300x200.png would be a size of this one.
        $this->createPost(['post_type' => 'post', 'post_content' => '<img src="'.$stem.'-2.png">']);

        $this->assertNotWPError(apply_filters('gds-mcp/restore_snapshot', null, $upload['_undo']));
        $this->assertNull(get_post($upload['id']));
    }

    public function test_upload_with_alt_text_and_title(): void
    {
        $result = $this->assertAbilitySuccess('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
            'filename' => 'hero-image.png',
            'alt_text' => 'A red pixel',
            'title' => 'Hero Image',
            'caption' => 'The smallest hero.',
        ]);

        $this->assertSame('Hero Image', $result['title']);
        $this->assertSame('A red pixel', $result['alt_text']);
        $this->assertSame('The smallest hero.', get_post($result['id'])->post_excerpt);

        wp_delete_attachment($result['id'], true);
    }

    public function test_upload_with_post_parent(): void
    {
        $postId = $this->createPost(['post_type' => 'post', 'post_status' => 'publish']);

        $result = $this->assertAbilitySuccess('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
            'filename' => 'attached.png',
            'post_parent' => $postId,
        ]);

        $this->assertSame($postId, get_post($result['id'])->post_parent);

        wp_delete_attachment($result['id'], true);
    }

    public function test_post_parent_requires_edit_post_on_it(): void
    {
        $author = self::factory()->user->create(['role' => 'author']);
        wp_set_current_user($author);
        $othersPost = $this->createPost(['post_type' => 'post', 'post_status' => 'publish', 'post_author' => self::factory()->user->create(['role' => 'editor'])]);

        $this->assertAbilityError('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
            'filename' => 'attached.png',
            'post_parent' => $othersPost,
        ], 'forbidden');
        $this->assertSame([], get_children(['post_parent' => $othersPost, 'post_type' => 'attachment']));
    }

    public function test_upload_strips_data_uri_prefix(): void
    {
        $result = $this->assertAbilitySuccess('gds/media-upload', [
            'base64' => 'data:image/png;base64,'.self::PIXEL_PNG,
            'filename' => 'data-uri.png',
        ]);

        $this->assertSame('image/png', $result['mime_type']);

        wp_delete_attachment($result['id'], true);
    }

    // ── Validation ────────────────────────────────────────────────

    public function test_requires_source(): void
    {
        $this->assertAbilityError('gds/media-upload', [
            'filename' => 'no-data.png',
        ], 'missing_source');
    }

    public function test_rejects_both_base64_and_url(): void
    {
        $this->assertAbilityError('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
            'url' => 'https://example.com/image.png',
            'filename' => 'both.png',
        ], 'ambiguous_source');
    }

    public function test_base64_requires_filename(): void
    {
        $this->assertAbilityError('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
        ], 'missing_filename');
    }

    public function test_rejects_invalid_base64(): void
    {
        $this->assertAbilityError('gds/media-upload', [
            'base64' => 'not-valid-base64!!!',
            'filename' => 'bad.png',
        ], 'invalid_base64');
    }

    public function test_rejects_non_http_url(): void
    {
        $this->assertAbilityError('gds/media-upload', [
            'url' => 'file:///etc/passwd',
            'filename' => 'exploit.txt',
        ], 'invalid_url');
    }

    public function test_rejects_plain_http_url(): void
    {
        $this->assertAbilityError('gds/media-upload', ['url' => 'http://example.com/a.png'], 'invalid_url');
    }

    public function test_refuses_a_download_that_redirects_to_a_non_public_address(): void
    {
        WebFetchAbilityTest::resolveLocalhostTo(['v4' => [], 'v6' => ['fe80::1'], 'v6_failed' => false]);
        RedirectingTransport::install('https://localhost/secret.png');

        try {
            $error = $this->assertAbilityError('gds/media-upload', ['url' => 'https://93.184.216.34/a.png']);
        } finally {
            RedirectingTransport::uninstall();
            WebFetchAbilityTest::setResolver(null);
        }

        $this->assertStringContainsString('only public https addresses', $error->get_error_message());
        $this->assertCount(1, RedirectingTransport::$requested, 'The redirect target is never requested.');
    }

    // ── Permissions ───────────────────────────────────────────────

    public function test_upload_blocked_for_subscriber(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));

        $this->assertAbilityError('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
            'filename' => 'blocked.png',
        ], 'ability_invalid_permissions');
    }

    // ── Filename sanitization ─────────────────────────────────────

    public function test_sanitizes_filename(): void
    {
        $result = $this->assertAbilitySuccess('gds/media-upload', [
            'base64' => self::PIXEL_PNG,
            'filename' => '../../../etc/passwd.png',
        ]);

        // sanitize_file_name strips path traversal
        $this->assertStringNotContainsString('..', $result['url']);

        wp_delete_attachment($result['id'], true);
    }

    public function test_url_without_extension_gets_one_from_the_file_type(): void
    {
        $pixel = base64_decode(self::PIXEL_PNG);
        $filter = static function ($pre, $args) use ($pixel) {
            if (! empty($args['filename'])) {
                file_put_contents($args['filename'], $pixel);
            }

            return ['headers' => ['content-type' => 'image/png'], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => $args['filename'] ?? null];
        };
        add_filter('pre_http_request', $filter, 10, 2);

        try {
            $result = $this->assertAbilitySuccess('gds/media-upload', ['url' => 'https://tools.example.com/a/AbCdEfGhIjKlMnOpQrStUv']);
        } finally {
            remove_filter('pre_http_request', $filter, 10);
        }

        $this->assertSame('image/png', $result['mime_type']);
        $this->assertStringEndsWith('.png', $result['url']);

        wp_delete_attachment($result['id'], true);
    }

    public function test_url_upload_from_remote_client_requires_host_allowlist_and_limits_response_size(): void
    {
        $capturedArgs = [];
        $pixel = base64_decode(self::PIXEL_PNG);
        $filter = static function ($pre, $args) use ($pixel, &$capturedArgs) {
            $capturedArgs = $args;
            if (! empty($args['filename'])) {
                file_put_contents($args['filename'], $pixel);
            }

            return ['headers' => ['content-type' => 'image/png'], 'body' => '', 'response' => ['code' => 200, 'message' => 'OK'], 'cookies' => [], 'filename' => $args['filename'] ?? null];
        };

        $GLOBALS['wp_rest_application_password_uuid'] = wp_generate_uuid4();
        add_filter('pre_http_request', $filter, 10, 2);

        try {
            $this->assertAbilityError('gds/media-upload', ['url' => 'https://cdn.example.com/a.png'], 'media_upload_url_not_configured');
            $this->assertSame([], $capturedArgs, 'No outbound request should be sent when remote URL upload is unconfigured.');

            add_filter('gds-mcp/media_upload_allowed_hosts', fn () => ['cdn.example.com']);
            $this->assertAbilityError('gds/media-upload', ['url' => 'https://evil.example.com/a.png'], 'host_not_allowed');
            $this->assertSame([], $capturedArgs, 'Unlisted hosts must be refused before fetching.');

            $result = $this->assertAbilitySuccess('gds/media-upload', ['url' => 'https://cdn.example.com/a.png']);
            $this->assertArrayHasKey('limit_response_size', $capturedArgs);
            $this->assertGreaterThan(0, $capturedArgs['limit_response_size']);
            $this->assertArrayNotHasKey('_undo', $result, 'Remote clients must not receive _undo.');
            wp_delete_attachment($result['id'], true);
        } finally {
            remove_all_filters('gds-mcp/media_upload_allowed_hosts');
            remove_filter('pre_http_request', $filter, 10);
            unset($GLOBALS['wp_rest_application_password_uuid']);
        }
    }

    public function test_refuses_active_web_mime_types_even_for_admins(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        foreach ([
            ['payload.html', base64_encode('<html><script>alert(1)</script></html>')],
            ['payload.js', base64_encode('alert(1);')],
            ['payload.svg', base64_encode('<svg onload="alert(1)"></svg>')],
        ] as [$filename, $encoded]) {
            $result = $this->executeAbility('gds/media-upload', [
                'base64' => $encoded,
                'filename' => $filename,
            ]);
            $this->assertWPError($result, "Active web file {$filename} must be rejected.");
        }
    }
}
