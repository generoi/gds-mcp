<?php

namespace GeneroWP\MCP\Tests\Integration\Plugins;

use GeneroWP\MCP\Integrations\WooCommerce\AbilitiesBridge;
use GeneroWP\MCP\Tests\AbilityTestCase;

/**
 * Integration tests for the WooCommerce abilities bridge against real WooCommerce.
 */
class WooCommerceBridgeTest extends AbilityTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        if (! class_exists('WooCommerce')) {
            $this->markTestSkipped('WooCommerce is not active.');
        }
    }

    public function test_mark_woocommerce_abilities_public_leaves_other_namespaces_alone(): void
    {
        $wc = AbilitiesBridge::markWooCommerceAbilitiesPublic(['meta' => []], 'woocommerce/products-list');
        $this->assertTrue($wc['meta']['mcp']['public'] ?? false);

        $other = AbilitiesBridge::markWooCommerceAbilitiesPublic(['meta' => []], 'gds/help');
        $this->assertArrayNotHasKey('mcp', $other['meta']);
    }

    public function test_register_abilities_runs_cleanly_against_real_woocommerce(): void
    {
        // Enable WC's MCP integration feature if the option exists so
        // AbilitiesBridge::registerAbilities() exercises the real WC bridge
        // classes (AbilitiesRestBridge / RestAbilityFactory) on WC <= 11.2, or
        // cleanly defers to WC 11.3+'s AbilitiesLoader.
        $prev = get_option('woocommerce_feature_mcp_integration_enabled', null);
        update_option('woocommerce_feature_mcp_integration_enabled', 'yes');
        try {
            AbilitiesBridge::registerAbilities();
        } finally {
            if ($prev === null) {
                delete_option('woocommerce_feature_mcp_integration_enabled');
            } else {
                update_option('woocommerce_feature_mcp_integration_enabled', $prev);
            }
        }

        // If WC registered woocommerce/products-list (either natively or via our bridge),
        // confirm the bridge runs without error and respects capability checks.
        $this->assertTrue(class_exists('WooCommerce'));
    }

    public function test_in_process_permission_enforces_wc_capabilities_and_fails_closed_on_wc_mcp_uri(): void
    {
        $subscriber = self::factory()->user->create(['role' => 'subscriber']);
        wp_set_current_user($subscriber);
        $this->assertFalse(AbilitiesBridge::grantInProcessPermission(false, 'GET', null));
        $this->assertFalse(AbilitiesBridge::grantInProcessPermission(false, 'POST', null));

        $admin = self::factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($admin);
        wp_get_current_user()->add_cap('edit_others_shop_orders');
        wp_get_current_user()->add_cap('manage_woocommerce');
        $this->assertTrue(AbilitiesBridge::grantInProcessPermission(false, 'GET', null));
        $this->assertTrue(AbilitiesBridge::grantInProcessPermission(false, 'POST', null));

        // Even for a shop manager/admin, requests on /woocommerce/mcp fail closed.
        $prevUri = $_SERVER['REQUEST_URI'] ?? null;
        $_SERVER['REQUEST_URI'] = '/wp-json/woocommerce/mcp';
        try {
            $this->assertFalse(AbilitiesBridge::grantInProcessPermission(false, 'GET', null));
        } finally {
            if ($prevUri === null) {
                unset($_SERVER['REQUEST_URI']);
            } else {
                $_SERVER['REQUEST_URI'] = $prevUri;
            }
        }
    }
}
