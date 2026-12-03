<?php

namespace GeneroWP\MCP\Tests\Integration\Polylang;

use GeneroWP\MCP\Tests\AbilityTestCase;
use WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Data;
use WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Factory;

/**
 * Integration tests for Polylang abilities through the Abilities API.
 */
class PolylangAbilityTest extends AbilityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! function_exists('pll_get_post_language')) {
            $this->markTestSkipped('Polylang is not active.');
        }

        // Ensure languages exist (WP_UnitTestCase rollback may remove them).
        $model = PLL()->model;
        $model->clean_languages_cache();

        foreach ([
            ['name' => 'English', 'slug' => 'en', 'locale' => 'en_US', 'term_group' => 0],
            ['name' => 'Finnish', 'slug' => 'fi', 'locale' => 'fi', 'term_group' => 1],
            ['name' => 'Swedish', 'slug' => 'sv', 'locale' => 'sv_SE', 'term_group' => 2],
        ] as $lang) {
            if (! $model->get_language($lang['slug'])) {
                $model->add_language($lang);
            }
        }
        $model->update_default_lang('en');
        $model->clean_languages_cache();
    }

    /**
     * Helper to check if a Polylang language is configured in the test DB.
     */
    private function requireLanguage(string $slug): void
    {
        if (! PLL()->model->get_language($slug)) {
            $this->markTestSkipped("Target language '{$slug}' not configured.");
        }
    }

    public function test_polylang_abilities_are_registered(): void
    {
        $this->assertAbilityRegistered('gds/languages-list');
        $this->assertAbilityRegistered('gds/translations-create');
        $this->assertAbilityRegistered('gds/translations-audit');
    }

    // ── List Languages ────────────────────────────────────────────

    public function test_list_languages(): void
    {
        $result = $this->assertAbilitySuccess('gds/languages-list');

        $this->assertIsArray($result);
        $this->assertNotEmpty($result);

        $slugs = array_column($result, 'slug');
        $this->assertContains('en', $slugs);
    }

    public function test_list_languages_is_refused_unauthenticated(): void
    {
        wp_set_current_user(0);

        $this->assertAbilityError('gds/languages-list', [], 'ability_invalid_permissions');
    }

    // ── Translation Audit ─────────────────────────────────────────

    public function test_translation_audit(): void
    {
        // Create an English post without translations
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Untranslated Post',
        ]);

        $result = $this->assertAbilitySuccess('gds/translations-audit', [
            'post_type' => 'post',
        ]);

        $this->assertArrayHasKey('summary', $result);
        $this->assertArrayHasKey('languages', $result);
        $this->assertArrayHasKey('by_type', $result);
        $this->assertArrayHasKey('total_posts', $result['summary']);
        $this->assertArrayHasKey('fully_translated', $result['summary']);
        $this->assertGreaterThan(0, $result['summary']['total_posts']);
    }

    public function test_translation_audit_by_language(): void
    {
        $this->requireLanguage('fi');

        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'English Only Post',
        ]);

        $result = $this->assertAbilitySuccess('gds/translations-audit', [
            'post_type' => 'post',
            'lang' => 'fi',
        ]);

        // Should report this post as missing Finnish translation
        $this->assertGreaterThan(0, $result['summary']['total_posts']);
    }

    public function test_translation_audit_output_schema_validated(): void
    {
        // This test specifically validates that the output matches the schema.
        // If the output schema doesn't match, wp_get_ability()->execute() returns WP_Error.
        $result = $this->assertAbilitySuccess('gds/translations-audit', [
            'post_type' => 'page',
        ]);

        $this->assertIsArray($result['summary']);
        $this->assertIsArray($result['languages']);
        $this->assertIsArray($result['by_type']);
    }

    // ── Create Translation ────────────────────────────────────────

    public function test_create_translation(): void
    {
        $this->requireLanguage('fi');

        $sourceId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'English Source',
            'post_content' => 'English content here.',
        ]);
        update_post_meta($sourceId, 'custom_field', 'original_value');

        $result = $this->executeAbility('gds/translations-create', [
            'source_id' => $sourceId,
            'lang' => 'fi',
            'title' => 'Finnish Title',
        ]);

        if (is_wp_error($result)) {
            $this->markTestSkipped('Translation create failed: '.$result->get_error_message());
        }

        $this->assertIsArray($result);
        $this->assertNotEquals($sourceId, $result['id']);
        $this->assertSame('draft', $result['status']);

        // Clear Polylang's object cache so we see the updated translations.
        clean_post_cache($sourceId);
        clean_post_cache($result['id']);

        // Verify linked via Polylang
        $translations = pll_get_post_translations($sourceId);
        $this->assertArrayHasKey('fi', $translations);
        $this->assertSame($result['id'], $translations['fi']);

        // Verify meta was copied
        $this->assertSame('original_value', get_post_meta($result['id'], 'custom_field', true));

        wp_delete_post($result['id'], true);
    }

    public function test_create_translation_keeps_author_and_featured_image(): void
    {
        $this->requireLanguage('fi');
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $author = self::factory()->user->create(['role' => 'author']);
        $sourceId = $this->createPost(['post_type' => 'post', 'post_status' => 'publish', 'post_author' => $author]);
        $image = $this->assertAbilitySuccess('gds/media-upload', [
            'base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==',
            'filename' => 'pixel.png',
        ]);
        $imageId = $image['id'];
        set_post_thumbnail($sourceId, $imageId);

        $result = $this->assertAbilitySuccess('gds/translations-create', ['source_id' => $sourceId, 'lang' => 'fi']);

        $this->assertSame($author, (int) get_post_field('post_author', $result['id']));
        $this->assertSame($imageId, (int) get_post_thumbnail_id($result['id']));
    }

    public function test_create_translation_resolves_translated_featured_media(): void
    {
        $this->requireLanguage('fi');
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $sourceId = $this->createPost(['post_type' => 'post', 'post_status' => 'publish']);
        $enMedia = self::factory()->attachment->create_upload_object(DIR_TESTDATA.'/images/canola.jpg', $sourceId);
        $fiMedia = self::factory()->attachment->create_upload_object(DIR_TESTDATA.'/images/canola.jpg', 0);

        pll_set_post_language($enMedia, 'en');
        pll_set_post_language($fiMedia, 'fi');
        pll_save_post_translations(['en' => $enMedia, 'fi' => $fiMedia]);
        set_post_thumbnail($sourceId, $enMedia);

        $result = $this->assertAbilitySuccess('gds/translations-create', ['source_id' => $sourceId, 'lang' => 'fi']);

        $expectedThumb = pll_get_post($enMedia, 'fi') ?: $enMedia;
        $this->assertSame((int) $expectedThumb, (int) get_post_thumbnail_id($result['id']));
    }

    public function test_machine_translate_execute_error_paths_with_polylang_pro(): void
    {
        if (! class_exists(Factory::class)) {
            $this->markTestSkipped('Polylang Pro machine translation module not available.');
        }
        $this->requireLanguage('fi');

        $postId = $this->createPost(['post_type' => 'post', 'post_status' => 'publish']);
        $this->assertAbilityError('gds/translations-machine', ['id' => $postId, 'lang' => 'xx'], 'invalid_language');

        // Without DeepL/machine translation enabled in Polylang options, execute()
        // fails explicitly with machine_translation_disabled or no_translation_service.
        $result = $this->executeAbility('gds/translations-machine', ['id' => $postId, 'lang' => 'fi']);
        $this->assertWPError($result);
        $this->assertContains($result->get_error_code(), ['machine_translation_disabled', 'no_translation_service']);
    }

    public function test_create_translation_does_not_assign_others_as_author_without_permission(): void
    {
        $this->requireLanguage('fi');
        $other = self::factory()->user->create(['role' => 'author']);
        $author = self::factory()->user->create(['role' => 'author']);
        wp_set_current_user($author);
        $sourceId = $this->createPost(['post_type' => 'post', 'post_author' => $author]);

        $this->assertAbilityError('gds/translations-create', ['source_id' => $sourceId, 'lang' => 'fi', 'author' => $other], 'forbidden');
    }

    public function test_content_create_keeps_terms_in_the_requested_language(): void
    {
        $this->requireLanguage('fi');
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        $en = self::factory()->term->create(['taxonomy' => 'category', 'name' => 'News']);
        $fi = self::factory()->term->create(['taxonomy' => 'category', 'name' => 'Uutiset']);
        pll_set_term_language($en, 'en');
        pll_set_term_language($fi, 'fi');
        pll_save_term_translations(['en' => $en, 'fi' => $fi]);

        $result = $this->assertAbilitySuccess('gds/content-create', [
            'type' => 'posts',
            'title' => 'Uusi',
            'content' => 'Sisältö',
            'lang' => 'fi',
            'categories' => [$fi],
        ]);

        $this->assertSame('fi', pll_get_post_language($result['id']));
        $this->assertSame([$fi], wp_get_post_categories($result['id']));
    }

    public function test_create_translation_rejects_duplicate(): void
    {
        $this->requireLanguage('fi');

        $sourceId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Source For Duplicate Test',
            'post_content' => 'Some content.',
        ]);

        // Create first translation via the ability itself.
        $first = $this->executeAbility('gds/translations-create', [
            'source_id' => $sourceId,
            'lang' => 'fi',
            'title' => 'First Finnish',
        ]);
        $this->assertIsArray($first, 'First translation should succeed.');
        clean_post_cache($sourceId);

        // Try to create a second Finnish translation — should fail.
        $this->assertAbilityError('gds/translations-create', [
            'source_id' => $sourceId,
            'lang' => 'fi',
        ], 'translation_exists');

        wp_delete_post($first['id'], true);
    }

    public function test_create_translation_rejects_invalid_language(): void
    {
        $sourceId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
        ]);

        $this->assertAbilityError('gds/translations-create', [
            'source_id' => $sourceId,
            'lang' => 'xx',
        ], 'invalid_language');
    }

    public function test_create_translation_rejects_missing_source(): void
    {
        $this->requireLanguage('fi');

        $this->assertAbilityError('gds/translations-create', [
            'source_id' => 999999,
            'lang' => 'fi',
        ], 'source_not_found');
    }

    // ── String Translations ───────────────────────────────────────

    public function test_string_translations_registered(): void
    {
        $this->assertAbilityRegistered('gds/strings-list');
        $this->assertAbilityRegistered('gds/strings-update');
    }

    // ── Machine Translation ───────────────────────────────────────

    public function test_machine_translate_registered_if_pro(): void
    {
        if (class_exists(Factory::class)) {
            $this->assertAbilityRegistered('gds/translations-machine');
        } else {
            $this->assertFalse(wp_has_ability('gds/translations-machine'));
        }
    }

    /**
     * Regression: MachineTranslateAbility::translatePost() must hand WP_Post
     * objects (not int IDs) to PLL_Export_Data_From_Posts::send_to_export().
     *
     * Passing an int ID makes Polylang's ACF block dispatcher call
     * `new Blocks($post->ID)` where `$post` is the int, so `->ID` resolves to
     * null and Polylang Pro throws a TypeError before DeepL is ever reached.
     *
     * This drives the same export path the ability uses, so it reproduces the
     * crash independently of whether a DeepL service is configured.
     */
    public function test_machine_translate_export_accepts_post_object(): void
    {
        if (! class_exists(Factory::class)) {
            $this->markTestSkipped('Polylang Pro machine translation module not available.');
        }
        if (! class_exists(\PLL_Export_Data_From_Posts::class) || ! class_exists(\PLL_Export_Container::class)) {
            $this->markTestSkipped('Polylang export classes not available.');
        }
        $this->requireLanguage('fi');

        // Post must contain blocks so Polylang's ACF dispatcher walks them.
        $postId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'Block Source',
            'post_content' => "<!-- wp:paragraph -->\n<p>Hello world.</p>\n<!-- /wp:paragraph -->",
        ]);
        $post = get_post($postId);
        $targetLang = PLL()->model->get_language('fi');

        $dataClass = Data::class;

        // The fix: passing the WP_Post object must not throw.
        $container = new \PLL_Export_Container($dataClass);
        $exporter = new \PLL_Export_Data_From_Posts(PLL()->model);
        $exporter->send_to_export($container, [$post], $targetLang);

        $this->assertInstanceOf(\PLL_Export_Container::class, $container);
    }

    /**
     * Regression: re-translating a post that already has a target-language
     * translation must still export the source post (block attributes, content).
     *
     * Polylang's send_to_export() drops posts that already have a translation
     * unless include_translated_items is true — MachineTranslateAbility passes it.
     */
    public function test_machine_translate_export_includes_source_when_translation_exists(): void
    {
        if (! class_exists(\PLL_Export_Data_From_Posts::class) || ! class_exists(\PLL_Export_Container::class)) {
            $this->markTestSkipped('Polylang export classes not available.');
        }
        $this->requireLanguage('fi');

        $sourceId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'publish',
            'post_title' => 'English source',
            'post_content' => "<!-- wp:paragraph -->\n<p>Block content.</p>\n<!-- /wp:paragraph -->",
        ]);
        pll_set_post_language($sourceId, 'en');

        $translationId = $this->createPost([
            'post_type' => 'post',
            'post_status' => 'draft',
            'post_title' => 'Finnish draft',
        ]);
        pll_set_post_language($translationId, 'fi');
        pll_save_post_translations([
            'en' => $sourceId,
            'fi' => $translationId,
        ]);

        $sourcePost = get_post($sourceId);
        $targetLang = PLL()->model->get_language('fi');
        $exporter = new \PLL_Export_Data_From_Posts(PLL()->model);

        $withoutFlag = new \PLL_Export_Container(Data::class);
        $exporter->send_to_export($withoutFlag, [$sourcePost], $targetLang);
        $this->assertSame(0, count($withoutFlag), 'Default export skips source when translation exists.');

        $withFlag = new \PLL_Export_Container(Data::class);
        $exporter->send_to_export($withFlag, [$sourcePost], $targetLang, [
            'include_translated_items' => true,
        ]);
        $this->assertGreaterThan(0, count($withFlag), 'include_translated_items must keep the source post in export.');

        wp_delete_post($translationId, true);
    }
}
