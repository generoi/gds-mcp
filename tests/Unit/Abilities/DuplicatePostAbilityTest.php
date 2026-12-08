<?php

namespace GeneroWP\MCP\Tests\Unit\Abilities;

use GeneroWP\MCP\Abilities\DuplicatePostAbility;
use WP_UnitTestCase;

class DuplicatePostAbilityTest extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
    }

    public function test_duplicates_post(): void
    {
        $sourceId = self::factory()->post->create([
            'post_title' => 'Original',
            'post_content' => '<!-- wp:paragraph --><p>Hello</p><!-- /wp:paragraph -->',
            'post_status' => 'publish',
        ]);

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId]);

        $this->assertArrayHasKey('id', $result);
        $this->assertNotSame($sourceId, $result['id']);
        $this->assertSame('Original (Copy)', $result['title']['rendered']);
        $this->assertSame('draft', $result['status']);

        $duplicate = get_post($result['id']);
        $this->assertStringContainsString('Hello', $duplicate->post_content);
    }

    public function test_custom_title(): void
    {
        $sourceId = self::factory()->post->create(['title' => 'Original']);

        $result = (new DuplicatePostAbility)->execute([
            'id' => $sourceId,
            'title' => 'Custom Title',
        ]);

        $this->assertSame('Custom Title', $result['title']['rendered']);
    }

    public function test_custom_status(): void
    {
        $sourceId = self::factory()->post->create(['title' => 'Original']);

        $result = (new DuplicatePostAbility)->execute([
            'id' => $sourceId,
            'status' => 'publish',
        ]);

        $this->assertSame('publish', $result['status']);
    }

    public function test_published_duplicate_of_a_protected_post_stays_protected(): void
    {
        $sourceId = self::factory()->post->create(['post_status' => 'publish', 'post_password' => 'hunter2']);

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId, 'status' => 'publish']);

        $this->assertSame('hunter2', get_post($result['id'])->post_password);
    }

    public function test_copies_meta(): void
    {
        $sourceId = self::factory()->post->create(['title' => 'With Meta']);
        update_post_meta($sourceId, 'custom_field', 'custom_value');
        update_post_meta($sourceId, '_wp_page_template', 'template-wide.php');
        update_post_meta($sourceId, '_yoast_wpseo_title', 'SEO title');
        update_post_meta($sourceId, '_custom_acf_ref', 'field_abc123');
        update_post_meta($sourceId, '_edit_lock', '123:1');
        update_post_meta($sourceId, '_wp_old_slug', 'old-slug');
        update_post_meta($sourceId, '_pll_internal', 'x');
        update_post_meta($sourceId, '_wp_trash_meta_status', 'publish');

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId]);

        $this->assertSame('custom_value', get_post_meta($result['id'], 'custom_field', true));
        // Underscore meta that describes the content is copied…
        $this->assertSame('template-wide.php', get_post_meta($result['id'], '_wp_page_template', true));
        $this->assertSame('SEO title', get_post_meta($result['id'], '_yoast_wpseo_title', true));
        $this->assertSame('field_abc123', get_post_meta($result['id'], '_custom_acf_ref', true));
        // …per-post bookkeeping is not.
        foreach (['_edit_lock', '_wp_old_slug', '_pll_internal', '_wp_trash_meta_status'] as $key) {
            $this->assertSame('', get_post_meta($result['id'], $key, true), $key);
        }
    }

    public function test_does_not_copy_redirect_canonical_or_unique_product_ids(): void
    {
        $sourceId = self::factory()->post->create(['title' => 'Source']);
        $keys = ['_yoast_wpseo_redirect' => 'https://example.com/elsewhere', '_yoast_wpseo_canonical' => get_permalink($sourceId), '_sku' => 'SKU-1', '_global_unique_id' => '0123456789012', 'total_sales' => '12', '_wc_review_count' => '3'];
        foreach ($keys as $key => $value) {
            update_post_meta($sourceId, $key, $value);
        }

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId]);

        foreach (array_keys($keys) as $key) {
            $this->assertSame('', get_post_meta($result['id'], $key, true), $key);
        }
    }

    public function test_copies_taxonomy_terms(): void
    {
        register_taxonomy('test_tag', 'post');
        $sourceId = self::factory()->post->create(['title' => 'Tagged']);
        wp_set_object_terms($sourceId, ['alpha', 'beta'], 'test_tag');

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId]);

        $terms = get_the_terms($result['id'], 'test_tag');
        $slugs = array_column($terms, 'slug');
        sort($slugs);
        $this->assertSame(['alpha', 'beta'], $slugs);
    }

    public function test_copies_featured_image(): void
    {
        $sourceId = self::factory()->post->create(['title' => 'With Thumb']);
        $attachmentId = self::factory()->attachment->create_upload_object(
            DIR_TESTDATA.'/images/canola.jpg',
            $sourceId
        );
        set_post_thumbnail($sourceId, $attachmentId);

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId]);

        $this->assertSame($attachmentId, (int) get_post_thumbnail_id($result['id']));
    }

    public function test_preserves_backslashes_in_content_and_meta(): void
    {
        $content = '<!-- wp:paragraph {"placeholder":"say \"hi\" \u003cb\u003e"} --><p>C:\temp</p><!-- /wp:paragraph -->';
        $json = '{"label":"a \"quoted\" \u003cword\u003e"}';
        $sourceId = self::factory()->post->create(['post_content' => wp_slash($content)]);
        update_post_meta($sourceId, 'json_field', wp_slash($json));

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId]);

        $this->assertSame($content, get_post($result['id'])->post_content);
        $this->assertSame($json, get_post_meta($result['id'], 'json_field', true));
    }

    public function test_contributor_cannot_publish_a_duplicate(): void
    {
        $contributor = self::factory()->user->create(['role' => 'contributor']);
        wp_set_current_user($contributor);
        $sourceId = self::factory()->post->create(['post_author' => $contributor, 'post_status' => 'draft']);

        foreach (['publish', 'private'] as $status) {
            $result = (new DuplicatePostAbility)->execute(['id' => $sourceId, 'status' => $status]);
            $this->assertWPError($result, $status);
            $this->assertSame('forbidden', $result->get_error_code());
        }

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId, 'status' => 'pending']);
        $this->assertSame('pending', get_post_status($result['id']));
    }

    public function test_language_is_set_before_terms_are_copied(): void
    {
        if (! function_exists('pll_set_post_language')) {
            $this->markTestSkipped('Polylang is not active.');
        }
        $model = PLL()->model;
        $model->clean_languages_cache();
        if (! $model->get_language('en')) {
            $model->add_language(['name' => 'English', 'slug' => 'en', 'locale' => 'en_US', 'term_group' => 0]);
        }
        if (! $model->get_language('fi')) {
            $model->add_language(['name' => 'Finnish', 'slug' => 'fi', 'locale' => 'fi', 'term_group' => 1]);
        }
        $model->clean_languages_cache();

        $enTag = wp_insert_term('news', 'post_tag');
        $fiTag = wp_insert_term('uutiset', 'post_tag');
        pll_set_term_language($enTag['term_id'], 'en');
        pll_set_term_language($fiTag['term_id'], 'fi');
        pll_save_term_translations(['en' => $enTag['term_id'], 'fi' => $fiTag['term_id']]);

        $sourceId = self::factory()->post->create();
        pll_set_post_language($sourceId, 'en');
        wp_set_object_terms($sourceId, [$enTag['term_id']], 'post_tag');
        // Polylang picks terms in the language the post has at that moment.
        $languageWhenTagged = null;
        add_action('set_object_terms', function ($objectId, $terms, $ttIds, $taxonomy) use ($sourceId, &$languageWhenTagged) {
            if ($taxonomy === 'post_tag' && $objectId !== $sourceId) {
                $languageWhenTagged = pll_get_post_language($objectId);
            }
        }, 10, 4);

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId, 'lang' => 'fi']);

        $this->assertSame('fi', $languageWhenTagged);
        $this->assertSame([$fiTag['term_id']], wp_get_object_terms($result['id'], 'post_tag', ['fields' => 'ids']));
    }

    public function test_unknown_language_is_refused_before_anything_is_created(): void
    {
        if (! function_exists('pll_set_post_language')) {
            $this->markTestSkipped('Polylang is not active.');
        }
        $sourceId = self::factory()->post->create(['post_title' => 'Source']);

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId, 'lang' => 'xx']);

        $this->assertWPError($result);
        $this->assertSame('invalid_language', $result->get_error_code());
        $this->assertSame([], get_posts(['title' => 'Source (Copy)', 'post_status' => 'any']));
    }

    public function test_refuses_variable_products(): void
    {
        register_post_type('product');
        register_taxonomy('product_type', 'product');
        $sourceId = self::factory()->post->create(['post_type' => 'product']);
        wp_set_object_terms($sourceId, 'variable', 'product_type');

        $result = (new DuplicatePostAbility)->execute(['id' => $sourceId]);

        $this->assertWPError($result);
        $this->assertSame('variable_product', $result->get_error_code());
        unregister_taxonomy('product_type');
        unregister_post_type('product');
    }

    public function test_error_for_nonexistent_post(): void
    {
        $result = (new DuplicatePostAbility)->execute(['id' => 999999]);
        $this->assertWPError($result);
        $this->assertSame('post_not_found', $result->get_error_code());
    }
}
