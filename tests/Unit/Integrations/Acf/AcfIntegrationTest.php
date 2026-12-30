<?php

namespace GeneroWP\MCP\Tests\Unit\Integrations\Acf;

use GeneroWP\MCP\Abilities\AcfFieldsResource;
use GeneroWP\MCP\Abilities\GenericPostTypeAbility;
use WP_UnitTestCase;

/**
 * Tests ACF integration with real ACF plugin.
 */
class AcfIntegrationTest extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));

        if (! function_exists('acf_get_field_groups') || ! function_exists('acf_add_local_field_group')) {
            $this->markTestSkipped('ACF is not active.');
        }
    }

    public function test_acf_fields_resource_returns_field_groups(): void
    {
        // Register a test field group.
        acf_add_local_field_group([
            'key' => 'group_test_mcp',
            'title' => 'MCP Test Fields',
            'fields' => [
                [
                    'key' => 'field_test_text',
                    'label' => 'Test Text',
                    'name' => 'test_text',
                    'type' => 'text',
                ],
                [
                    'key' => 'field_test_select',
                    'label' => 'Test Select',
                    'name' => 'test_select',
                    'type' => 'select',
                    'choices' => ['a' => 'Option A', 'b' => 'Option B'],
                ],
            ],
            'location' => [
                [['param' => 'post_type', 'operator' => '==', 'value' => 'post']],
            ],
            'active' => true,
        ]);

        $result = (new AcfFieldsResource)->execute([]);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('field_groups', $result);

        // Find our test group.
        $testGroup = null;
        foreach ($result['field_groups'] as $group) {
            if ($group['key'] === 'group_test_mcp') {
                $testGroup = $group;
                break;
            }
        }

        $this->assertNotNull($testGroup, 'Test field group should be in results');
        $this->assertSame('MCP Test Fields', $testGroup['title']);
        $this->assertContains('post', $testGroup['post_types']);
        $this->assertCount(2, $testGroup['fields']);

        // Check field structure.
        $textField = $testGroup['fields'][0];
        $this->assertSame('test_text', $textField['name']);
        $this->assertSame('text', $textField['type']);
        $this->assertSame('Test Text', $textField['label']);

        $selectField = $testGroup['fields'][1];
        $this->assertSame('select', $selectField['type']);
        $this->assertArrayHasKey('choices', $selectField);
    }

    public function test_read_post_includes_acf_fields(): void
    {
        // Register a test field group for posts.
        acf_add_local_field_group([
            'key' => 'group_test_read',
            'title' => 'Read Test',
            'fields' => [
                [
                    'key' => 'field_read_test',
                    'label' => 'Read Test Field',
                    'name' => 'read_test_field',
                    'type' => 'text',
                ],
            ],
            'location' => [
                [['param' => 'post_type', 'operator' => '==', 'value' => 'post']],
            ],
            'active' => true,
        ]);

        $postId = self::factory()->post->create(['post_status' => 'publish']);
        update_field('read_test_field', 'hello from acf', $postId);

        $result = (new GenericPostTypeAbility)->executeRead(['type' => 'posts', 'id' => $postId]);

        $this->assertIsArray($result);
        // ACF fields are exposed via the REST API's acf field
        $this->assertArrayHasKey('acf', $result);
    }

    public function test_update_acf_fields_via_update_field(): void
    {
        acf_add_local_field_group([
            'key' => 'group_test_update',
            'title' => 'Update Test',
            'fields' => [
                [
                    'key' => 'field_update_test',
                    'label' => 'Update Field',
                    'name' => 'update_test_field',
                    'type' => 'text',
                ],
            ],
            'location' => [
                [['param' => 'post_type', 'operator' => '==', 'value' => 'post']],
            ],
            'active' => true,
        ]);

        $postId = self::factory()->post->create(['post_status' => 'publish']);

        // Update via ACF API (as our AcfAware trait does).
        update_field('update_test_field', 'updated value', $postId);

        // Verify via get_field.
        $this->assertSame('updated value', get_field('update_test_field', $postId));
    }

    public function test_content_update_reports_fields_it_did_not_save(): void
    {
        acf_add_local_field_group([
            'key' => 'group_test_report',
            'title' => 'Report Test',
            'fields' => [['key' => 'field_report_test', 'label' => 'Report', 'name' => 'report_test_field', 'type' => 'text']],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'active' => true,
        ]);
        $postId = self::factory()->post->create(['post_status' => 'publish']);

        $result = (new GenericPostTypeAbility)->executeUpdate([
            'type' => 'posts',
            'id' => $postId,
            'fields' => ['report_test_field' => 'saved', 'not_a_field' => 'x'],
        ]);

        $this->assertSame('saved', get_field('report_test_field', $postId));
        $this->assertSame(['not_a_field'], array_keys($result['fields_errors']));
        $this->assertSame('', get_post_meta($postId, 'not_a_field', true));
    }

    public function test_content_update_reports_a_refused_write_and_keeps_backslashes(): void
    {
        acf_add_local_field_group([
            'key' => 'group_test_refused',
            'title' => 'Refused Test',
            'fields' => [
                ['key' => 'field_refused', 'label' => 'Refused', 'name' => 'refused_field', 'type' => 'text'],
                ['key' => 'field_path', 'label' => 'Path', 'name' => 'path_field', 'type' => 'text'],
                ['key' => 'field_box', 'label' => 'Box', 'name' => 'box_field', 'type' => 'group', 'sub_fields' => [
                    ['key' => 'field_box_inner', 'label' => 'Inner', 'name' => 'inner', 'type' => 'text'],
                ]],
            ],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'active' => true,
        ]);
        $postId = self::factory()->post->create(['post_status' => 'publish']);
        update_field('field_box', ['field_box_inner' => 'same'], $postId);
        // Something refuses this one write.
        add_filter('acf/pre_update_value', fn ($check, $value, $id, $field) => $field['key'] === 'field_refused' ? false : $check, 10, 4);

        $result = (new GenericPostTypeAbility)->executeUpdate([
            'type' => 'posts',
            'id' => $postId,
            'fields' => ['refused_field' => 'nope', 'path_field' => 'C:\Temp', 'box_field' => ['inner' => 'same']],
        ]);

        $this->assertSame(['refused_field'], array_keys($result['fields_errors'] ?? []), 'Only the refused plain field is reported, not the unchanged group.');
        $this->assertSame('C:\Temp', get_field('path_field', $postId));
    }

    public function test_content_update_filters_html_for_users_without_unfiltered_html(): void
    {
        acf_add_local_field_group([
            'key' => 'group_test_kses',
            'title' => 'Kses Test',
            'fields' => [['key' => 'field_kses', 'label' => 'Kses', 'name' => 'kses_field', 'type' => 'wysiwyg']],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'active' => true,
        ]);
        $author = self::factory()->user->create(['role' => 'author']);
        wp_set_current_user($author);
        $this->assertFalse(current_user_can('unfiltered_html'));
        $postId = self::factory()->post->create(['post_status' => 'publish', 'post_author' => $author]);

        (new GenericPostTypeAbility)->executeUpdate([
            'type' => 'posts',
            'id' => $postId,
            'fields' => ['kses_field' => '<p>Hi</p><script>alert(1)</script>'],
        ]);

        // WordPress before 7.2 leaves the script's text.
        $this->assertSame(wp_kses_post('<p>Hi</p><script>alert(1)</script>'), get_post_meta($postId, 'kses_field', true));

        // null still deletes the value.
        (new GenericPostTypeAbility)->executeUpdate(['type' => 'posts', 'id' => $postId, 'fields' => ['kses_field' => null]]);

        $this->assertSame([], get_post_meta($postId, 'kses_field'));
    }

    public function test_content_update_enforces_acf_location_rules_role_and_active_status(): void
    {
        acf_add_local_field_group([
            'key' => 'group_post_allowed',
            'title' => 'Post Allowed',
            'fields' => [['key' => 'field_post_allowed', 'label' => 'Allowed', 'name' => 'allowed_post_field', 'type' => 'text']],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'active' => true,
        ]);
        acf_add_local_field_group([
            'key' => 'group_page_only',
            'title' => 'Page Only',
            'fields' => [['key' => 'field_page_only', 'label' => 'Page Only', 'name' => 'page_only_field', 'type' => 'text']],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'page']]],
            'active' => true,
        ]);
        acf_add_local_field_group([
            'key' => 'group_admin_only',
            'title' => 'Admin Only',
            'fields' => [['key' => 'field_admin_only', 'label' => 'Admin Only', 'name' => 'admin_only_field', 'type' => 'text']],
            'location' => [[
                ['param' => 'post_type', 'operator' => '==', 'value' => 'post'],
                ['param' => 'current_user_role', 'operator' => '==', 'value' => 'administrator'],
            ]],
            'active' => true,
        ]);
        acf_add_local_field_group([
            'key' => 'group_inactive',
            'title' => 'Inactive',
            'fields' => [['key' => 'field_inactive', 'label' => 'Inactive', 'name' => 'inactive_field', 'type' => 'text']],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'active' => false,
        ]);

        // setUp() runs as editor (not administrator).
        $postId = self::factory()->post->create(['post_status' => 'publish']);

        $result = (new GenericPostTypeAbility)->executeUpdate([
            'type' => 'posts',
            'id' => $postId,
            'fields' => [
                'allowed_post_field' => 'ok',
                'page_only_field' => 'nope',
                'admin_only_field' => 'escalated',
                'inactive_field' => 'dead',
            ],
        ]);

        $this->assertSame('ok', get_field('allowed_post_field', $postId));
        $this->assertSame(['page_only_field', 'admin_only_field', 'inactive_field'], array_keys($result['fields_errors'] ?? []));
        $this->assertSame('', get_post_meta($postId, 'page_only_field', true));
        $this->assertSame('', get_post_meta($postId, 'admin_only_field', true));
        $this->assertSame('', get_post_meta($postId, 'inactive_field', true));
    }

    public function test_acf_fields_resource_formats_repeater_flexible_content_and_gallery(): void
    {
        if (! defined('ACF_PRO')) {
            $this->markTestSkipped('ACF Pro is not active.');
        }

        acf_add_local_field_group([
            'key' => 'group_acf_pro_types',
            'title' => 'ACF Pro Types',
            'fields' => [
                [
                    'key' => 'field_pro_repeater',
                    'label' => 'Slides',
                    'name' => 'slides',
                    'type' => 'repeater',
                    'min' => 1,
                    'max' => 5,
                    'sub_fields' => [
                        ['key' => 'field_pro_slide_heading', 'label' => 'Heading', 'name' => 'heading', 'type' => 'text'],
                    ],
                ],
                [
                    'key' => 'field_pro_flex',
                    'label' => 'Blocks',
                    'name' => 'flex_blocks',
                    'type' => 'flexible_content',
                    'layouts' => [
                        'layout_banner' => [
                            'key' => 'layout_pro_banner',
                            'name' => 'banner',
                            'label' => 'Banner',
                            'sub_fields' => [
                                ['key' => 'field_pro_banner_copy', 'label' => 'Copy', 'name' => 'copy', 'type' => 'wysiwyg'],
                            ],
                        ],
                    ],
                ],
                [
                    'key' => 'field_pro_gallery',
                    'label' => 'Photos',
                    'name' => 'photos',
                    'type' => 'gallery',
                    'return_format' => 'id',
                ],
            ],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'active' => true,
        ]);

        $result = (new AcfFieldsResource)->execute([]);
        $groups = array_column($result['field_groups'], null, 'key');
        $this->assertArrayHasKey('group_acf_pro_types', $groups);

        $fields = array_column($groups['group_acf_pro_types']['fields'], null, 'name');
        $this->assertSame(1, $fields['slides']['min']);
        $this->assertSame(5, $fields['slides']['max']);
        $this->assertSame('heading', $fields['slides']['sub_fields'][0]['name']);

        $this->assertSame('banner', $fields['flex_blocks']['layouts'][0]['name']);
        $this->assertSame('copy', $fields['flex_blocks']['layouts'][0]['sub_fields'][0]['name']);

        $this->assertSame('gallery', $fields['photos']['type']);
        $this->assertSame('id', $fields['photos']['return_format']);
    }

    public function test_content_update_sanitizes_nested_repeater_and_flexible_content_html_for_authors(): void
    {
        if (! defined('ACF_PRO')) {
            $this->markTestSkipped('ACF Pro is not active.');
        }

        acf_add_local_field_group([
            'key' => 'group_pro_kses',
            'title' => 'ACF Pro Kses',
            'fields' => [
                [
                    'key' => 'field_pro_kses_rep',
                    'label' => 'Rows',
                    'name' => 'kses_rows',
                    'type' => 'repeater',
                    'sub_fields' => [
                        ['key' => 'field_pro_kses_body', 'label' => 'Body', 'name' => 'body', 'type' => 'wysiwyg'],
                    ],
                ],
                [
                    'key' => 'field_pro_kses_flex',
                    'label' => 'Sections',
                    'name' => 'kses_sections',
                    'type' => 'flexible_content',
                    'layouts' => [
                        'layout_text' => [
                            'key' => 'layout_pro_kses_text',
                            'name' => 'text_section',
                            'label' => 'Text',
                            'sub_fields' => [
                                ['key' => 'field_pro_kses_content', 'label' => 'Content', 'name' => 'content', 'type' => 'wysiwyg'],
                            ],
                        ],
                    ],
                ],
            ],
            'location' => [[['param' => 'post_type', 'operator' => '==', 'value' => 'post']]],
            'active' => true,
        ]);

        $author = self::factory()->user->create(['role' => 'author']);
        wp_set_current_user($author);
        $this->assertFalse(current_user_can('unfiltered_html'));
        $postId = self::factory()->post->create(['post_status' => 'publish', 'post_author' => $author]);

        (new GenericPostTypeAbility)->executeUpdate([
            'type' => 'posts',
            'id' => $postId,
            'fields' => [
                'kses_rows' => [['body' => '<p>Safe</p><script>alert(1)</script>']],
                'kses_sections' => [['acf_fc_layout' => 'text_section', 'content' => '<p>OK</p><img src=x onerror=alert(2)>']],
            ],
        ]);

        $rows = get_field('kses_rows', $postId);
        $this->assertStringNotContainsString('<script>', (string) ($rows[0]['body'] ?? ''));
        $this->assertStringContainsString('<p>Safe</p>', (string) ($rows[0]['body'] ?? ''));

        $sections = get_field('kses_sections', $postId);
        $this->assertStringNotContainsString('onerror', (string) ($sections[0]['content'] ?? ''));
        $this->assertStringContainsString('<p>OK</p>', (string) ($sections[0]['content'] ?? ''));
    }
}
