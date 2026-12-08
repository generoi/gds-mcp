<?php

namespace GeneroWP\MCP\Tests\Unit\Integrations\Redirects;

use GeneroWP\MCP\Integrations\Redirects\ManageRedirectsAbility;
use WP_UnitTestCase;

class ManageRedirectsAbilityTest extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
    }

    public function test_execute_list_returns_provider(): void
    {
        if (! function_exists('srm_create_redirect') && ! class_exists('Red_Item') && ! defined('WPSEO_VERSION')) {
            $this->markTestSkipped('No redirect plugin active.');
        }

        $result = (new ManageRedirectsAbility)->execute(['action' => 'list']);

        $this->assertIsArray($result);
        $this->assertArrayHasKey('provider', $result);
        $this->assertArrayHasKey('redirects', $result);
    }

    public function test_execute_create_requires_from_and_to(): void
    {
        if (! function_exists('srm_create_redirect') && ! class_exists('Red_Item') && ! defined('WPSEO_VERSION')) {
            $this->markTestSkipped('No redirect plugin active.');
        }

        $result = (new ManageRedirectsAbility)->execute([
            'action' => 'create',
            'from' => '/old-page',
        ]);

        $this->assertWPError($result);
        $this->assertSame('missing_fields', $result->get_error_code());
    }

    public function test_execute_create_rejects_unsafe_schemes_protocol_relative_and_reserved_paths(): void
    {
        if (! function_exists('srm_create_redirect') && ! class_exists('Red_Item') && ! defined('WPSEO_VERSION')) {
            $this->markTestSkipped('No redirect plugin active.');
        }

        $ability = new ManageRedirectsAbility;

        foreach ([
            'javascript://evil.example/%0aalert(1)',
            'data:text/html,<script>alert(1)</script>',
            '//evil.example/phish',
            '/\\evil.example/phish',
        ] as $badTo) {
            $result = $ability->execute(['action' => 'create', 'from' => '/safe-old', 'to' => $badTo]);
            $this->assertWPError($result, "Should reject to={$badTo}");
            $this->assertSame('invalid_to', $result->get_error_code());
        }

        foreach (['/', '/?x=1', '/wp-admin', '/wp-admin/options.php', '/%77p-admin', '/wp-login.php', '/wp-json/mcp', '//wp-admin'] as $reservedFrom) {
            $result = $ability->execute(['action' => 'create', 'from' => $reservedFrom, 'to' => '/safe-new']);
            $this->assertWPError($result, "Should reject from={$reservedFrom}");
            $this->assertContains($result->get_error_code(), ['reserved_from', 'invalid_from']);
        }

        foreach (['/*', '/wp*', '/foo/../wp-admin', '/./wp-admin'] as $badFrom) {
            $result = $ability->execute(['action' => 'create', 'from' => $badFrom, 'to' => '/safe-new']);
            $this->assertWPError($result, "Should reject from={$badFrom}");
            $this->assertSame('invalid_from', $result->get_error_code());
        }

        $crlf = $ability->execute(['action' => 'create', 'from' => "/old\r\n", 'to' => '/new']);
        $this->assertWPError($crlf);
        $this->assertSame('invalid_redirect', $crlf->get_error_code());
    }
}
