<?php

namespace GeneroWP\MCP\OAuth;

use WP\MCP\Core\McpAdapter;

/**
 * Discovery documents, and the arithmetic that decides which MCP endpoint a
 * URL or route belongs to. A client that cannot read these documents never
 * starts the flow, so both are public and served uncached.
 */
final class Metadata
{
    public const SCOPES = ['mcp', 'offline_access'];

    /**
     * Every MCP endpoint this site exposes, as absolute URLs.
     *
     * These are the protected resources: a token is bound to one of them and
     * is rejected anywhere else.
     *
     * @return string[]
     */
    public static function resources(): array
    {
        $resources = [];

        if (class_exists(McpAdapter::class)) {
            self::bootAdapter();

            foreach (McpAdapter::instance()->get_servers() as $server) {
                $resources[] = untrailingslashit(
                    rest_url($server->get_server_route_namespace().'/'.$server->get_server_route())
                );
            }
        }

        /**
         * Endpoints a token may be issued for. Sites fronting the MCP endpoint
         * with a different URL add it here, or the client's `resource` will
         * not match anything this site admits to serving.
         *
         * @param  string[]  $resources
         */
        $resources = (array) apply_filters('gds-mcp/oauth_resources', $resources);

        // Normalised here rather than at each comparison: a filtered value with
        // a trailing slash would otherwise match nothing a client sends, and
        // the client would be told `invalid_target` with no way to see why.
        $resources = array_values(array_unique(array_map('untrailingslashit', $resources)));

        // A resource a token could never be used against is worse than no
        // resource: the flow completes, the client stores a token, and every
        // call it makes 401s in a loop with nothing logged. Refuse it here,
        // where the site's author can see why.
        return array_values(array_filter($resources, static function (string $resource): bool {
            if (self::routeOf($resource) !== null
                && str_starts_with($resource, untrailingslashit(home_url()).'/')) {
                return true;
            }

            _doing_it_wrong(
                __METHOD__,
                sprintf(
                    'The MCP resource %s is not under this site\'s REST API, so no token issued for it could '
                    .'ever authenticate. Front the endpoint with a rewrite rather than the '
                    .'gds-mcp/oauth_resources filter.',
                    esc_html($resource)
                ),
                '1.0.0'
            );

            return false;
        }));
    }

    /**
     * Resolve a resource URL the client asked about, or the site's default.
     */
    public static function resolveResource(?string $resource): ?string
    {
        $resources = self::resources();
        if ($resources === []) {
            return null;
        }

        // A client that names no resource means the site's MCP endpoint, which
        // is the adapter's default server — not whichever server registered
        // first (Gravity Forms 3.1 adds its own).
        if ($resource === null || $resource === '') {
            $default = self::defaultResource();

            return in_array($default, $resources, true) ? $default : $resources[0];
        }

        $resource = untrailingslashit($resource);

        if ($resource === Server::origin()) {
            return self::originResource($resources);
        }

        return in_array($resource, $resources, true) ? $resource : null;
    }

    /**
     * The MCP endpoint the site's origin stands for, as the `resource` of the
     * root protected resource document.
     *
     * RFC 9728 §3.3 has that document name the origin, so a client that found
     * only it asks for a token for the origin. That is taken to mean the
     * adapter's default server and nothing else: never another server, and
     * never a fallback when the default one is not offered, which would let
     * the same request bind to a different endpoint depending on what else is
     * installed. A grant made this way records the endpoint, not the origin,
     * so the token's audience is exactly that of a client that named it.
     *
     * Null on a site in a subdirectory: the origin there is shared with
     * whatever else is served from it — the other sites of a network, among
     * them — and does not identify this site.
     *
     * @param  string[]|null  $resources
     */
    private static function originResource(?array $resources = null): ?string
    {
        if (Server::homePath() !== '') {
            return null;
        }

        $resources ??= self::resources();
        $default = self::defaultResource();

        return $default !== null && in_array($default, $resources, true) ? $default : null;
    }

    private static function defaultResource(): ?string
    {
        if (! class_exists(McpAdapter::class)) {
            return null;
        }

        self::bootAdapter();

        $server = McpAdapter::instance()->get_server('mcp-adapter-default-server');

        return $server
            ? untrailingslashit(rest_url($server->get_server_route_namespace().'/'.$server->get_server_route()))
            : null;
    }

    /**
     * Ensure the adapter has registered its servers.
     *
     * Outside REST and WP-CLI the adapter defers server registration to
     * `rest_api_init`, which never fires for the OAuth endpoints — those are
     * ordinary front-end requests. `init()` guards against repeats.
     */
    private static function bootAdapter(): void
    {
        if (! class_exists(McpAdapter::class)) {
            return;
        }

        $adapter = McpAdapter::instance();
        if ($adapter->get_servers() === []) {
            $adapter->init();
        }
    }

    /**
     * The MCP endpoint a REST route belongs to, or null for any other route.
     *
     * Resolving by route rather than by rebuilding the URL is what makes this
     * work for a site that advertises a fronting URL through the
     * `gds-mcp/oauth_resources` filter, where the route is all the two have in
     * common.
     */
    public static function resourceForRoute(string $route): ?string
    {
        $route = strtolower(untrailingslashit($route));
        if ($route === '') {
            return null;
        }

        foreach (self::resources() as $resource) {
            $resourceRoute = self::routeOf($resource);
            if ($resourceRoute !== null && strtolower(untrailingslashit($resourceRoute)) === $route) {
                return $resource;
            }
        }

        return null;
    }

    /**
     * Path the site's REST API is served from, e.g. `/wp-json` or
     * `/blog/index.php/wp-json`. Null on a site with plain permalinks, which
     * has no REST path at all — only the `rest_route` query variable.
     */
    public static function restBase(): ?string
    {
        // `determine_current_user` can fire before the rewrite rules are set
        // up, and rest_url() reads them — so make the same decision it does,
        // from the option it is derived from.
        if (! isset($GLOBALS['wp_rewrite'])) {
            $structure = (string) get_option('permalink_structure');
            if ($structure === '') {
                return null;
            }

            return Server::homePath()
                .(str_starts_with($structure, '/index.php') ? '/index.php' : '')
                .'/'.rest_get_url_prefix();
        }

        $url = rest_url('/');

        parse_str((string) wp_parse_url($url, PHP_URL_QUERY), $query);
        if (! empty($query['rest_route'])) {
            return null;
        }

        // An empty base is the same as none: it would otherwise be a prefix of
        // every path on the site, and so make every path look like the REST
        // API. A filtered-away `rest_url_prefix` gets here.
        $base = untrailingslashit((string) wp_parse_url($url, PHP_URL_PATH));

        // A base that adds nothing to the site's own path is not a base: it
        // would be a prefix of every path on the site, and so make every path
        // look like the REST API.
        return $base === '' || $base === Server::homePath() ? null : $base;
    }

    /**
     * The REST route a request path resolves to, or null when the path is not
     * under the REST base at all.
     *
     * The base is also matched with the site's own directory removed, because
     * WordPress strips the home path only when the request actually carries it
     * (`WP::parse_request()`): a proxy publishing the site under a path can
     * hand the origin a URI without it, and WordPress still routes that to
     * REST.
     */
    public static function routeForPath(string $path): ?string
    {
        $base = self::restBase();
        if ($base === null || $base === '') {
            return null;
        }

        $home = Server::homePath();
        $bases = [$base];
        if ($home !== '' && str_starts_with($base, $home)) {
            $bases[] = substr($base, strlen($home));
        }

        foreach (array_unique($bases) as $candidate) {
            if ($candidate !== '' && str_starts_with($path, $candidate.'/')) {
                return untrailingslashit(substr($path, strlen($candidate)));
            }
        }

        return null;
    }

    public static function pathOf(string $resource): string
    {
        return untrailingslashit((string) wp_parse_url($resource, PHP_URL_PATH));
    }

    /**
     * The REST route a resource URL resolves to, e.g. `/mcp/my-server`.
     *
     * WordPress dispatches REST requests by the `rest_route` query variable,
     * not by URL path, so this — and not the path — is what a token's audience
     * has to be checked against. Null when the URL is not a REST URL.
     */
    public static function routeOf(string $resource): ?string
    {
        // Plain-permalink sites address REST as /index.php?rest_route=/…
        parse_str((string) wp_parse_url($resource, PHP_URL_QUERY), $query);
        if (! empty($query['rest_route']) && is_string($query['rest_route'])) {
            return untrailingslashit($query['rest_route']);
        }

        // …every other site carries it in the path, under a base that also
        // includes the site's own directory and any index.php in the way.
        return self::routeForPath(self::pathOf($resource));
    }

    /**
     * URL of the protected resource metadata document for one resource.
     *
     * Claude is told about this document in the WWW-Authenticate challenge, so
     * it does not have to guess the location.
     */
    public static function protectedResourceUrl(string $resource): string
    {
        // RFC 9728 §3.1 puts the document at the origin root with the
        // resource's path appended — not under the site's own path, which for
        // a subdirectory install would repeat that prefix and point at a URL
        // WordPress never sees.
        //
        // A site addressing REST by query variable has no path to tell its
        // servers apart — every one of them is `/index.php`, which core spells
        // out rather than leaving empty — so the route stands in for it.
        // Without that, all but the first server would advertise a document
        // naming somebody else's endpoint.
        parse_str((string) wp_parse_url($resource, PHP_URL_QUERY), $query);
        $suffix = empty($query['rest_route'])
            ? self::pathOf($resource)
            : (string) self::routeOf($resource);

        return Server::origin().'/.well-known/oauth-protected-resource'.$suffix;
    }

    /**
     * @param  string  $suffix  Path following /.well-known/oauth-protected-resource,
     *                          naming the resource being asked about.
     */
    public static function serveProtectedResource(string $suffix): void
    {
        Server::handlePreflight('GET');

        // RFC 9728 §3.3: the document's `resource` must be the identifier its
        // URL was derived from, which for the bare document is the origin.
        // Clients reaching the MCP endpoint are pointed at the path-suffixed
        // one by its 401 challenge instead.
        if (untrailingslashit($suffix) === '') {
            if (self::originResource() === null) {
                throw Server::error('not_found', 'Unknown protected resource.', 404);
            }

            self::sendProtectedResource(Server::origin());
        }

        $resource = self::resolveResource(Server::origin().$suffix);

        // The suffix may be a route rather than a path — see
        // protectedResourceUrl() for the sites where it is.
        if ($resource === null) {
            foreach (self::resources() as $candidate) {
                if (self::routeOf($candidate) === untrailingslashit($suffix)) {
                    $resource = $candidate;

                    break;
                }
            }
        }

        if ($resource === null) {
            throw Server::error('not_found', 'Unknown protected resource.', 404);
        }

        self::sendProtectedResource($resource);
    }

    /**
     * @return never
     */
    private static function sendProtectedResource(string $resource): void
    {
        throw ResponseException::json([
            'resource' => $resource,
            'authorization_servers' => [Server::issuer()],
            'scopes_supported' => self::SCOPES,
            'bearer_methods_supported' => ['header'],
            'resource_name' => get_bloginfo('name').' MCP',
            'resource_documentation' => 'https://github.com/generoi/gds-mcp',
        ]);
    }

    public static function serveAuthorizationServer(): void
    {
        Server::handlePreflight('GET');

        throw ResponseException::json([
            'issuer' => Server::issuer(),
            'authorization_endpoint' => Server::endpoint('authorize'),
            'token_endpoint' => Server::endpoint('token'),
            'registration_endpoint' => Server::endpoint('register'),
            'revocation_endpoint' => Server::endpoint('revoke'),
            'scopes_supported' => self::SCOPES,
            'response_types_supported' => ['code'],
            'grant_types_supported' => ['authorization_code', 'refresh_token'],
            // Clients are public: they hold no secret, PKCE binds the code to
            // the client instead.
            'token_endpoint_auth_methods_supported' => ['none'],
            'revocation_endpoint_auth_methods_supported' => ['none'],
            'code_challenge_methods_supported' => ['S256'],
            'service_documentation' => 'https://github.com/generoi/gds-mcp',
        ]);
    }
}
