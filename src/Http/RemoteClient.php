<?php

namespace GeneroWP\MCP\Http;

use GeneroWP\MCP\OAuth\BearerAuth;
use GeneroWP\MCP\Undo\McpRequest;

/**
 * Whether an ability is being run by a remote agent rather than through
 * gds-assistant.
 *
 * gds-assistant asks the person before every mail-send and every web-fetch to
 * an untrusted host (`gds-assistant/tool_requires_approval`). A remote client
 * has no such step: whatever its model decides runs, so a prompt injection in
 * content it reads (a form entry, a fetched page) could mail data out or put
 * it in a URL. The abilities refuse those calls here instead.
 *
 * Remote means any of: an MCP adapter route or the STDIO transport, a bearer
 * token from the OAuth module, or an application password, which reaches
 * core's `/wp-abilities/v1` routes as well as the MCP endpoint.
 */
final class RemoteClient
{
    /**
     * Nesting depth of active `/wp-abilities/` REST dispatches. Tracks calls
     * routed through `rest_do_request()` as well as HTTP requests (where
     * `$GLOBALS['wp']->query_vars['rest_route']` is also set).
     */
    private static int $abilitiesRestDepth = 0;

    public static function register(): void
    {
        add_filter('rest_request_before_callbacks', [self::class, 'enterRestDispatch'], 1, 3);
        add_filter('rest_request_after_callbacks', [self::class, 'leaveRestDispatch'], 999, 3);
    }

    public static function enterRestDispatch(mixed $response, mixed $handler, mixed $request): mixed
    {
        if (! is_wp_error($response) && $request instanceof \WP_REST_Request && self::isAbilitiesRoute($request->get_route())) {
            self::$abilitiesRestDepth++;
        }

        return $response;
    }

    public static function leaveRestDispatch(mixed $response, mixed $handler, mixed $request): mixed
    {
        if ($request instanceof \WP_REST_Request && self::isAbilitiesRoute($request->get_route()) && self::$abilitiesRestDepth > 0) {
            self::$abilitiesRestDepth--;
        }

        return $response;
    }

    public static function isActive(): bool
    {
        if (McpRequest::isActive() || BearerAuth::authenticated() || self::$abilitiesRestDepth > 0) {
            return true;
        }

        $route = isset($GLOBALS['wp']->query_vars['rest_route'])
            ? untrailingslashit((string) $GLOBALS['wp']->query_vars['rest_route'])
            : '';
        if (self::isAbilitiesRoute($route)) {
            return true;
        }

        return function_exists('rest_get_authenticated_app_password')
            && rest_get_authenticated_app_password() !== null;
    }

    private static function isAbilitiesRoute(string $route): bool
    {
        $route = strtolower(untrailingslashit($route));

        return $route === '/wp-abilities' || str_starts_with($route, '/wp-abilities/');
    }
}
