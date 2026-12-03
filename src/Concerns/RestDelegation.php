<?php

namespace GeneroWP\MCP\Concerns;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

trait RestDelegation
{
    /**
     * Make an internal GET request to the WordPress REST API.
     *
     * @param  array<string, mixed>  $params
     */
    protected static function restGet(string $route, array $params = []): WP_REST_Response
    {
        $request = new WP_REST_Request('GET', $route);
        foreach ($params as $key => $value) {
            $request->set_param($key, $value);
        }

        return rest_do_request($request);
    }

    /**
     * Make an internal POST request to the WordPress REST API.
     *
     * Gravity Forms (and several core endpoints) expect {@see WP_REST_Request::get_json_params()}
     * to be populated from a JSON document — use {@see WP_REST_Request::set_body()} with
     * {@see wp_json_encode()}, not {@see WP_REST_Request::set_body_params()} alone.
     *
     * @param  array<string, mixed>  $body
     */
    protected static function restPost(string $route, array $body = []): WP_REST_Response
    {
        $request = new WP_REST_Request('POST', $route);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($body));

        return rest_do_request($request);
    }

    /**
     * Make an internal PUT request to the WordPress REST API.
     *
     * Same JSON body semantics as {@see self::restPost()}.
     *
     * @param  array<string, mixed>  $body
     */
    protected static function restPut(string $route, array $body = []): WP_REST_Response
    {
        $request = new WP_REST_Request('PUT', $route);
        $request->set_header('Content-Type', 'application/json');
        $request->set_body(wp_json_encode($body));

        return rest_do_request($request);
    }

    /**
     * Get the REST API route for a post type (e.g. "/wp/v2/pages").
     */
    protected static function getRestRoute(string $postType): ?string
    {
        $typeObject = get_post_type_object($postType);
        if (! $typeObject || ! $typeObject->show_in_rest) {
            return null;
        }

        // rest_namespace is typed bool|string in WP core (bool only when REST
        // is disabled, already guarded above). `?:` covers an empty string
        // too — `??` was dead, the property is never null.
        $namespace = $typeObject->rest_namespace ?: 'wp/v2';
        $restBase = $typeObject->rest_base ?: $typeObject->name;

        return '/'.$namespace.'/'.$restBase;
    }

    /**
     * Check if a REST response indicates an error.
     */
    /**
     * Deep-convert REST response data to arrays (handles nested stdClass).
     *
     * @return array<string, mixed>
     */
    protected static function restResponseData(WP_REST_Response $response): array
    {
        $data = json_decode(json_encode($response->get_data()), true) ?? [];

        return self::stripBloatedFields($data);
    }

    /**
     * Remove fields that are large and useless for AI operations.
     * yoast_head alone can be 10-50k chars per item (full SEO meta HTML).
     *
     * @param  array<int|string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private static function stripBloatedFields(array $data): array
    {
        $strip = ['yoast_head', 'yoast_head_json'];

        // Single item
        foreach ($strip as $key) {
            unset($data[$key]);
        }

        // List of items (e.g. terms-list, content-list)
        if (array_is_list($data)) {
            foreach ($data as &$item) {
                if (is_array($item)) {
                    foreach ($strip as $key) {
                        unset($item[$key]);
                    }
                }
            }
        }

        // Nested posts array (content-list response)
        if (isset($data['posts']) && is_array($data['posts'])) {
            foreach ($data['posts'] as &$post) {
                if (is_array($post)) {
                    foreach ($strip as $key) {
                        unset($post[$key]);
                    }
                }
            }
        }

        return $data;
    }

    protected static function isRestError(WP_REST_Response $response): bool
    {
        return $response->get_status() >= 400;
    }

    /**
     * Convert a REST error response to a WP_Error.
     */
    protected static function restErrorToWpError(WP_REST_Response $response): WP_Error
    {
        $data = self::restResponseData($response);

        return new WP_Error(
            $data['code'] ?? 'rest_error',
            $data['message'] ?? 'REST API request failed.',
            ['status' => $response->get_status()],
        );
    }

    /**
     * Return REST response data or convert error to WP_Error.
     *
     * @return array<string, mixed>|WP_Error
     */
    protected static function restResponseOrError(WP_REST_Response $response): array|WP_Error
    {
        return self::isRestError($response)
            ? self::restErrorToWpError($response)
            : self::restResponseData($response);
    }

    /**
     * Get the output schema for a REST route's response.
     *
     * Pulls the item schema from the registered REST controller and wraps
     * it in a list response structure with total/pages.
     *
     * @param  string  $route  REST route (e.g. "/wp/v2/pages")
     * @param  array<string, mixed>  $extra  Additional item properties to merge in
     * @return array<string, mixed>
     */
    protected static function getRestListOutputSchema(string $route, array $extra = []): array
    {
        $server = self::restServerForSchema();
        $routes = $server->get_routes();
        $routeArgs = $routes[$route] ?? null;

        $itemSchema = ['type' => 'object', 'additionalProperties' => true];

        if ($routeArgs) {
            foreach ($routeArgs as $endpoint) {
                if (! empty($endpoint['schema']) && is_callable($endpoint['schema'])) {
                    $schema = call_user_func($endpoint['schema']);
                    if (! empty($schema['properties'])) {
                        $itemSchema = [
                            'type' => 'object',
                            'properties' => array_merge($schema['properties'], $extra),
                            'additionalProperties' => true,
                        ];
                    }

                    break;
                }
            }
        }

        return [
            'type' => 'object',
            'properties' => [
                'posts' => ['type' => 'array', 'items' => $itemSchema],
                'total' => ['type' => 'integer'],
                'pages' => ['type' => 'integer'],
            ],
        ];
    }

    /**
     * Get the input schema for a REST route endpoint.
     *
     * Pulls parameter definitions from the registered REST route and converts
     * them to a JSON Schema. Keeps only type, description, default, and enum.
     * Collects required fields into a proper JSON Schema required array.
     *
     * Results are cached in a transient to avoid recomputing on every request.
     *
     * @param  string  $route  REST route (e.g. "/wp/v2/pages")
     * @param  array<string, mixed>  $extra  Additional properties to merge in
     * @param  string  $method  HTTP method to pull args for (GET, POST, DELETE)
     * @return array<string, mixed>
     */
    protected static function getRestInputSchema(string $route, array $extra = [], string $method = 'GET'): array
    {
        $useCache = ! (defined('WP_DEBUG') && WP_DEBUG);
        $cacheVersion = (int) get_option('gds_mcp_schema_cache_version', 1);
        $cacheKey = 'gds_mcp_input_schema_'.md5($cacheVersion.'|'.$route.$method.serialize($extra));
        if ($useCache) {
            $cached = get_transient($cacheKey);
            if ($cached !== false) {
                return $cached;
            }
        }

        $server = self::restServerForSchema();
        $routes = $server->get_routes();
        $routeArgs = $routes[$route] ?? null;

        if (! $routeArgs) {
            return [
                'type' => 'object',
                'properties' => $extra,
                'additionalProperties' => true,
            ];
        }

        $args = [];
        foreach ($routeArgs as $endpoint) {
            $methods = $endpoint['methods'] ?? [];
            if (isset($methods[$method]) || (is_string($methods) && str_contains($methods, $method))) {
                $args = $endpoint['args'] ?? [];

                break;
            }
        }

        $properties = [];
        $required = [];
        $allowedKeys = ['type', 'description', 'enum', 'items', 'format'];

        foreach ($args as $name => $def) {
            $properties[$name] = array_intersect_key($def, array_flip($allowedKeys));
            // Ensure type is always present
            if (! isset($properties[$name]['type'])) {
                $properties[$name]['type'] = 'string';
            }
            if (! empty($def['required'])) {
                $required[] = $name;
            }
        }

        // Allow LLMs to send plain strings for title/content/excerpt.
        // The REST schema defines these as type:object ({raw, rendered}),
        // but GenericPostTypeAbility::normalizeInput() wraps strings before dispatch.
        foreach (['title', 'content', 'excerpt'] as $field) {
            if (isset($properties[$field]) && ($properties[$field]['type'] ?? '') === 'object') {
                $properties[$field]['type'] = ['string', 'object'];
                $properties[$field]['description'] = ($properties[$field]['description'] ?? '')
                    .' Accepts a plain string or {raw: "..."} object.';
            }
        }

        $merged = array_merge($properties, $extra);

        $schema = [
            'type' => 'object',
            'properties' => $merged,
            'additionalProperties' => true,
        ];

        if ($required) {
            $schema['required'] = $required;
        }

        if ($useCache) {
            set_transient($cacheKey, $schema, DAY_IN_SECONDS);
        }

        return $schema;
    }

    /**
     * Get the output schema for a single REST item response.
     *
     * @return array<string, mixed>
     */
    protected static function getRestItemOutputSchema(string $route): array
    {
        $server = self::restServerForSchema();
        $routes = $server->get_routes();
        $routeArgs = $routes[$route] ?? null;

        if (! $routeArgs) {
            return ['type' => 'object', 'additionalProperties' => true];
        }

        foreach ($routeArgs as $endpoint) {
            if (! empty($endpoint['schema']) && is_callable($endpoint['schema'])) {
                $schema = call_user_func($endpoint['schema']);
                if (! empty($schema['properties'])) {
                    return [
                        'type' => 'object',
                        'properties' => $schema['properties'],
                        'additionalProperties' => true,
                    ];
                }
            }
        }

        return ['type' => 'object', 'additionalProperties' => true];
    }

    /**
     * Boot the WP REST server for schema introspection without letting
     * McpAdapter::init() run mid-`wp_abilities_api_init` (before remaining
     * abilities and MCP resources finish registering).
     */
    private static function restServerForSchema(): \WP_REST_Server
    {
        $deferredMcpInit = null;
        $adapterClass = '\\WP\\MCP\\Core\\McpAdapter';
        if (doing_action('wp_abilities_api_init') && ! did_action('rest_api_init') && class_exists($adapterClass)) {
            $callback = [$adapterClass::instance(), 'init'];
            $priority = has_action('rest_api_init', $callback);
            if ($priority !== false) {
                remove_action('rest_api_init', $callback, (int) $priority);
                $deferredMcpInit = [$callback, (int) $priority];
            }
        }

        $server = rest_get_server();

        if ($deferredMcpInit !== null) {
            [$callback, $priority] = $deferredMcpInit;
            add_action('rest_api_init', $callback, $priority);
            add_action('wp_abilities_api_init', static function () use ($callback, $server): void {
                global $wp_filter;
                $before = array_keys($wp_filter['rest_api_init']->callbacks[16] ?? []);
                $callback();
                // HttpTransport::__construct() hooks register_routes() at
                // rest_api_init priority 16, which already ran during
                // rest_get_server() above; invoke any newly added callbacks now.
                foreach ($wp_filter['rest_api_init']->callbacks[16] ?? [] as $id => $hook) {
                    if (! in_array($id, $before, true) && is_callable($hook['function'])) {
                        $hook['function']($server);
                    }
                }
            }, 999);
        }

        return $server;
    }
}
