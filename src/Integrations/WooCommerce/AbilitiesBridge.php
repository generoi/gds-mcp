<?php

namespace GeneroWP\MCP\Integrations\WooCommerce;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use ReflectionMethod;

/**
 * Bridge WooCommerce's MCP abilities into the WordPress-wide abilities registry.
 *
 * WooCommerce ships abilities for products and orders (woocommerce/products-list,
 * woocommerce/orders-get, …) but gates registration behind a URL match for
 * `/woocommerce/mcp`, so they're invisible to other MCP servers and to in-process
 * callers. This class re-runs WC's own configuration through its public factory
 * so the abilities are always registered when:
 *
 *   - The `mcp_integration` feature flag is enabled in WooCommerce.
 *   - WC's bridge hasn't already registered them on `/woocommerce/mcp`.
 *
 * It also marks woocommerce/* abilities as `mcp.public=true` and grants
 * permission for in-process callers based on the current user's WC capabilities.
 * WC's own transport hooks the same permission filter at priority 10 with API-key
 * scoping; we leave its result alone when it has already allowed the request.
 */
final class AbilitiesBridge
{
    public static function register(): void
    {
        if (! self::isWooCommerceMcpAvailable() || ! self::isFeatureEnabled()) {
            return;
        }

        add_action('wp_abilities_api_init', [self::class, 'registerAbilities'], 11);
        add_filter('wp_register_ability_args', [self::class, 'markWooCommerceAbilitiesPublic'], 10, 2);
        add_filter('woocommerce_check_rest_ability_permissions_for_method', [self::class, 'grantInProcessPermission'], 10, 3);
    }

    public static function registerAbilities(): void
    {
        if (! self::isFeatureEnabled()) {
            return;
        }
        // Skip if WC's own bridge already registered them on /woocommerce/mcp.
        if (function_exists('wp_get_ability') && wp_get_ability('woocommerce/products-list')) {
            return;
        }

        // WC (checked up to 11.2) has no public accessor for these: its own
        // register_abilities() bails unless the URL is /woocommerce/mcp.
        // Reflection reaches private methods without setAccessible() since
        // PHP 8.1, and calling it is deprecated in 8.5.
        try {
            $reflection = new ReflectionMethod(
                '\\Automattic\\WooCommerce\\Internal\\Abilities\\AbilitiesRestBridge',
                'get_configurations'
            );
            $factory = '\\Automattic\\WooCommerce\\Internal\\Abilities\\REST\\RestAbilityFactory';
            foreach ($reflection->invoke(null) as $config) {
                $factory::register_controller_abilities($config);
            }
        } catch (\Throwable $e) {
            if (function_exists('wc_get_logger')) {
                wc_get_logger()->error(
                    '[gds-mcp] Failed to register WooCommerce abilities: '.$e->getMessage(),
                    ['source' => 'woocommerce-mcp']
                );
            }
        }
    }

    /**
     * @param  array<string, mixed>  $args
     * @return array<string, mixed>
     */
    public static function markWooCommerceAbilitiesPublic(array $args, string $name): array
    {
        if (str_starts_with($name, 'woocommerce/')) {
            $args['meta']['mcp']['public'] = true;
        }

        return $args;
    }

    public static function grantInProcessPermission(bool $allowed, string $method, mixed $controller): bool
    {
        if ($allowed) {
            return true;
        }
        // Never widen a request on WooCommerce's own /woocommerce/mcp endpoint:
        // fail closed even if WC renames WooCommerceRestTransport in a future
        // release. Check both the URL path and rest_route query/body parameters
        // after URL-decoding and lowercasing so percent-encoding or mixed case
        // cannot bypass the guard.
        if (self::isWooCommerceMcpRequest()) {
            return $allowed;
        }

        // An API-key request on /woocommerce/mcp is scoped by the key's
        // read/write permission; never widen that. Both callbacks sit at
        // priority 10, so which runs last depends on load order — don't rely
        // on WC's running after this one. Skip on WC 11.3+, where the legacy
        // transport stub triggers wc_doing_it_wrong().
        $transport = '\\Automattic\\WooCommerce\\Internal\\MCP\\Transport\\WooCommerceRestTransport';
        if (! class_exists('\\Automattic\\WooCommerce\\Internal\\MCP\\McpEndpointRemoval')
            && class_exists($transport)
            && $transport::get_current_user_permissions() !== null) {
            return $allowed;
        }

        $verb = strtoupper($method);
        if (in_array($verb, ['PUT', 'PATCH', 'DELETE'], true) && ! is_user_logged_in()) {
            return false;
        }

        if (is_object($controller)) {
            $controllerAllowed = self::checkControllerPermission($controller, $verb);
            if ($controllerAllowed !== null) {
                return $controllerAllowed;
            }
        }

        $isRead = in_array($verb, ['GET', 'HEAD', 'OPTIONS'], true);

        return current_user_can($isRead ? 'edit_others_shop_orders' : 'manage_woocommerce');
    }

    private static function isWooCommerceMcpRequest(): bool
    {
        $candidates = [
            (string) ($_SERVER['REQUEST_URI'] ?? ''),
            isset($_GET['rest_route']) && is_string($_GET['rest_route']) ? $_GET['rest_route'] : '',
            isset($_POST['rest_route']) && is_string($_POST['rest_route']) ? $_POST['rest_route'] : '',
            isset($GLOBALS['wp']->query_vars['rest_route']) ? (string) $GLOBALS['wp']->query_vars['rest_route'] : '',
        ];

        foreach ($candidates as $candidate) {
            if ($candidate !== '' && str_contains(strtolower(rawurldecode($candidate)), '/woocommerce/mcp')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Delegate to the WooCommerce REST controller's own permission callback
     * when available, so per-resource capabilities (customers/PII, settings,
     * coupons, products, orders) are respected instead of a blanket role check.
     *
     * Never invokes update_item_permissions_check() or
     * delete_item_permissions_check() with an empty WP_REST_Request lacking an
     * ID — WooCommerce's CRUD/Posts controllers return true when get_object(0)
     * is falsy.
     */
    private static function checkControllerPermission(object $controller, string $verb): ?bool
    {
        if (in_array($verb, ['GET', 'HEAD', 'OPTIONS'], true)) {
            if (! method_exists($controller, 'get_items_permissions_check')) {
                return null;
            }

            return $controller->get_items_permissions_check(new \WP_REST_Request($verb)) === true;
        }

        if ($verb === 'POST') {
            if (! method_exists($controller, 'create_item_permissions_check')) {
                return null;
            }

            return $controller->create_item_permissions_check(new \WP_REST_Request($verb)) === true;
        }

        if (! in_array($verb, ['PUT', 'PATCH', 'DELETE'], true)) {
            return null;
        }

        if (! is_user_logged_in()) {
            return false;
        }

        $postType = self::controllerPostType($controller);
        if ($postType !== null && function_exists('wc_rest_check_post_permissions')) {
            return (bool) wc_rest_check_post_permissions($postType, $verb === 'DELETE' ? 'delete' : 'edit');
        }

        if (method_exists($controller, 'batch_items_permissions_check')) {
            $result = $controller->batch_items_permissions_check(new \WP_REST_Request($verb));
            if ($result === true) {
                return true;
            }
            if ($result === false || (is_wp_error($result) && $result->get_error_code() !== 'invalid-method')) {
                return false;
            }
        }

        if (method_exists($controller, 'create_item_permissions_check')) {
            return $controller->create_item_permissions_check(new \WP_REST_Request('POST')) === true;
        }

        return null;
    }

    private static function controllerPostType(object $controller): ?string
    {
        try {
            $reflection = new \ReflectionObject($controller);
            if ($reflection->hasProperty('post_type')) {
                $value = $reflection->getProperty('post_type')->getValue($controller);
                if (is_string($value) && $value !== '') {
                    return $value;
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private static function isWooCommerceMcpAvailable(): bool
    {
        return class_exists('\\Automattic\\WooCommerce\\Internal\\Abilities\\AbilitiesRestBridge')
            && class_exists('\\Automattic\\WooCommerce\\Internal\\Abilities\\REST\\RestAbilityFactory')
            && class_exists('\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil');
    }

    private static function isFeatureEnabled(): bool
    {
        // WooCommerce 11.3 registers its abilities itself (AbilitiesLoader) and
        // deprecated this flag, which is then always false and logs a notice on
        // every call. Nothing for the bridge to do there.
        if (class_exists('\\Automattic\\WooCommerce\\Internal\\Abilities\\AbilitiesLoader')) {
            return false;
        }

        return FeaturesUtil::feature_is_enabled('mcp_integration');
    }
}
