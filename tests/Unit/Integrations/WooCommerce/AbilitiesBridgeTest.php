<?php

namespace GeneroWP\MCP\Tests\Unit\Integrations\WooCommerce;

use Automattic\WooCommerce\Internal\MCP\Transport\WooCommerceRestTransport;
use GeneroWP\MCP\Integrations\WooCommerce\AbilitiesBridge;
use WP_UnitTestCase;

class AbilitiesBridgeTest extends WP_UnitTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (class_exists(WooCommerceRestTransport::class) && ! property_exists(WooCommerceRestTransport::class, 'permissions')) {
            $this->markTestSkipped('Real WooCommerce is loaded; the API-key state cannot be faked.');
        }
        require_once dirname(__DIR__, 3).'/Fixtures/WooCommerceRestTransport.php';

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        wp_get_current_user()->add_cap('manage_woocommerce');
    }

    protected function tearDown(): void
    {
        WooCommerceRestTransport::$permissions = null;
        parent::tearDown();
    }

    public function test_grants_in_process_callers_by_capability(): void
    {
        $this->assertTrue(AbilitiesBridge::grantInProcessPermission(false, 'POST', null));
    }

    public function test_never_widens_an_api_key_denial(): void
    {
        WooCommerceRestTransport::$permissions = 'read';

        $this->assertFalse(AbilitiesBridge::grantInProcessPermission(false, 'POST', null), 'A read-only key stays read-only.');
        $this->assertTrue(AbilitiesBridge::grantInProcessPermission(true, 'GET', null));
    }

    public function test_delegates_to_controller_permission_callback_and_fails_closed_on_wc_mcp_uri(): void
    {
        $denyingController = new class
        {
            public function get_items_permissions_check(\WP_REST_Request $request): \WP_Error
            {
                return new \WP_Error('woocommerce_rest_cannot_view', 'Denied', ['status' => 403]);
            }
        };
        $allowingController = new class
        {
            public function get_items_permissions_check(\WP_REST_Request $request): bool
            {
                return true;
            }
        };

        $this->assertFalse(AbilitiesBridge::grantInProcessPermission(false, 'GET', $denyingController));
        $this->assertTrue(AbilitiesBridge::grantInProcessPermission(false, 'GET', $allowingController));

        $prevUri = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/wp-json/woocommerce/mcp';
        try {
            $this->assertFalse(AbilitiesBridge::grantInProcessPermission(false, 'GET', $allowingController));
        } finally {
            if ($prevUri === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $prevUri;
            }
        }
    }
}
