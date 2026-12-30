<?php

namespace GeneroWP\MCP\Tests\Integration\OAuth;

use GeneroWP\MCP\Http\RemoteClient;
use GeneroWP\MCP\OAuth\Admin;
use GeneroWP\MCP\OAuth\Authorize;
use GeneroWP\MCP\OAuth\BearerAuth;
use GeneroWP\MCP\OAuth\Clients;
use GeneroWP\MCP\OAuth\Grants;
use GeneroWP\MCP\OAuth\Metadata;
use GeneroWP\MCP\OAuth\ResponseException;
use GeneroWP\MCP\OAuth\Server;
use GeneroWP\MCP\OAuth\Token;
use GeneroWP\MCP\Tests\TestCase;
use WP\MCP\Core\McpAdapter;
use WP_REST_Request;
use WP_REST_Response;

/**
 * The authorization code flow end to end, plus the ways it is supposed to
 * fail: a replayed code, a wrong PKCE verifier, a stale refresh token, a
 * revoked grant, and a token pointed at the wrong endpoint.
 */
class OAuthFlowTest extends TestCase
{
    private const REDIRECT_URI = 'https://claude.ai/api/mcp/auth_callback';

    private string $resource;

    private int $editor;

    protected function setUp(): void
    {
        parent::setUp();

        // Plain http is only allowed in local environments.
        $_SERVER['HTTPS'] = 'on';

        // Pretty permalinks, so rest_url() produces /wp-json/… paths like a
        // real site rather than an index.php query string.
        $this->set_permalink_structure('/%postname%/');

        $this->resource = untrailingslashit(rest_url('mcp/test-server'));
        add_filter('gds-mcp/oauth_resources', fn (): array => [$this->resource]);

        $this->editor = self::factory()->user->create(['role' => 'editor']);
        wp_set_current_user($this->editor);

        // The audience a bearer token proved is per-request state; tests share
        // a process, so clear it between them.
        $audience = new \ReflectionProperty(BearerAuth::class, 'audience');
        $audience->setAccessible(true);
        $audience->setValue(null, null);
    }

    protected function tearDown(): void
    {
        $_GET = $_POST = $_REQUEST = [];
        // Left in place rather than unset: WordPress reads REQUEST_URI on
        // shutdown (cron) and warns when it is missing entirely.
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        unset($_SERVER['HTTP_AUTHORIZATION'], $_SERVER['HTTPS']);
        // Not only before each test here: later test classes would otherwise
        // run as an OAuth-authenticated remote client.
        $audience = new \ReflectionProperty(BearerAuth::class, 'audience');
        $audience->setValue(null, null);

        parent::tearDown();
    }

    // ── Happy path ───────────────────────────────────────────────

    public function test_authorization_code_flow_issues_a_usable_bearer_token(): void
    {
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();

        $redirect = $this->authorize($client['client_id'], $this->challenge($verifier));
        $this->assertStringStartsWith(self::REDIRECT_URI, (string) $redirect->location());

        $query = $this->query($redirect->location());
        $this->assertArrayHasKey('code', $query);
        $this->assertSame('opaque-state', $query['state']);

        $tokens = $this->exchange($client['client_id'], $query['code'], $verifier);
        $this->assertSame('Bearer', $tokens['token_type']);
        $this->assertSame(Grants::ACCESS_TTL, $tokens['expires_in']);
        $this->assertNotEmpty($tokens['refresh_token']);

        $this->assertSame(
            $this->editor,
            $this->authenticate($tokens['access_token']),
            'The bearer token should resolve to the user who consented.'
        );
    }

    public function test_a_bearer_token_makes_the_request_a_remote_one(): void
    {
        $this->assertFalse(RemoteClient::isActive());

        $tokens = $this->connect();
        $this->authenticate($tokens['access_token']);

        // mail-send and web-fetch refuse or restrict themselves on this.
        $this->assertTrue(RemoteClient::isActive());
    }

    public function test_registration_with_a_callback_on_an_unlisted_host_is_refused(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $response = $this->capture(fn () => Clients::handleRegistration((string) wp_json_encode([
            'client_name' => 'Microsoft Copilot',
            'redirect_uris' => ['https://attacker.example/callback'],
        ])));

        $this->assertSame(400, $response->status);
        $this->assertSame('invalid_redirect_uri', $response->data()['error']);
        $this->assertStringContainsString('attacker.example', $response->data()['error_description']);
    }

    public function test_refresh_rotates_the_refresh_token(): void
    {
        $tokens = $this->connect($clientId);

        $_POST = [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => $clientId,
        ];
        $refreshed = $this->post([Token::class, 'handle'])->data();

        $this->assertNotSame($tokens['refresh_token'], $refreshed['refresh_token']);
        $this->assertSame($this->editor, $this->authenticate($refreshed['access_token']));

        // Replaying the spent refresh token must not mint anything.
        $_POST['refresh_token'] = $tokens['refresh_token'];
        $error = $this->post([Token::class, 'handle']);
        $this->assertSame(400, $error->status);
        $this->assertSame('invalid_grant', $error->data()['error']);
    }

    // ── Codes ────────────────────────────────────────────────────

    public function test_authorization_code_cannot_be_replayed(): void
    {
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();
        $code = $this->query($this->authorize($client['client_id'], $this->challenge($verifier))->location())['code'];

        $this->exchange($client['client_id'], $code, $verifier);

        $_POST = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT_URI,
        ];
        $error = $this->post([Token::class, 'handle']);

        $this->assertSame(400, $error->status);
        $this->assertSame('invalid_grant', $error->data()['error']);
    }

    public function test_wrong_pkce_verifier_is_rejected(): void
    {
        $client = $this->registerClient();
        $code = $this->query(
            $this->authorize($client['client_id'], $this->challenge('the-real-verifier'))->location()
        )['code'];

        $_POST = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => 'not-the-real-verifier',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT_URI,
        ];
        $error = $this->post([Token::class, 'handle']);

        $this->assertSame('invalid_grant', $error->data()['error']);
    }

    public function test_code_cannot_be_redeemed_by_another_client(): void
    {
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();
        $other = $this->registerClient();
        $code = $this->query($this->authorize($client['client_id'], $this->challenge($verifier))->location())['code'];

        $_POST = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => $other['client_id'],
            'redirect_uri' => self::REDIRECT_URI,
        ];
        $error = $this->post([Token::class, 'handle']);

        $this->assertSame('invalid_grant', $error->data()['error']);
    }

    public function test_redirect_uri_sent_at_authorization_is_required_at_the_token_endpoint(): void
    {
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();
        $code = $this->query($this->authorize($client['client_id'], $this->challenge($verifier))->location())['code'];

        $_POST = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => $client['client_id'],
        ];
        $error = $this->post([Token::class, 'handle']);

        $this->assertSame('invalid_grant', $error->data()['error']);
    }

    public function test_redirect_uri_may_be_omitted_when_it_was_omitted_at_authorization(): void
    {
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();
        $code = $this->query($this->authorize($client['client_id'], $this->challenge($verifier), ['redirect_uri' => ''])->location())['code'];

        $_POST = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => $client['client_id'],
        ];
        $response = $this->post([Token::class, 'handle']);

        $this->assertSame(200, $response->status, $response->body);
    }

    // ── Authorization endpoint ───────────────────────────────────

    public function test_pkce_is_required(): void
    {
        $client = $this->registerClient();
        $redirect = $this->authorize($client['client_id'], '', ['code_challenge_method' => '']);

        $this->assertSame('invalid_request', $this->query($redirect->location())['error']);
    }

    public function test_plain_pkce_is_refused(): void
    {
        $client = $this->registerClient();
        $redirect = $this->authorize($client['client_id'], 'a-plain-challenge', ['code_challenge_method' => 'plain']);

        $this->assertSame('invalid_request', $this->query($redirect->location())['error']);
    }

    public function test_unregistered_redirect_uri_is_not_redirected_to(): void
    {
        $client = $this->registerClient();
        $response = $this->authorize($client['client_id'], $this->challenge('v'), [
            'redirect_uri' => 'https://evil.example/callback',
        ]);

        // Never bounce to an address the client did not register — that would
        // hand the code to whoever asked.
        $this->assertNull($response->location());
        $this->assertSame(403, $response->status);
    }

    public function test_unknown_resource_is_refused(): void
    {
        $client = $this->registerClient();
        $redirect = $this->authorize($client['client_id'], $this->challenge('v'), [
            'resource' => 'https://example.org/wp-json/mcp/other-server',
        ]);

        $this->assertSame('invalid_target', $this->query($redirect->location())['error']);
    }

    public function test_denying_consent_reports_access_denied(): void
    {
        $client = $this->registerClient();
        $redirect = $this->authorize($client['client_id'], $this->challenge('v'), ['consent' => 'deny']);

        $this->assertSame('access_denied', $this->query($redirect->location())['error']);
        $this->assertSame('opaque-state', $this->query($redirect->location())['state']);
    }

    public function test_consent_form_requires_a_valid_nonce(): void
    {
        $client = $this->registerClient();
        $response = $this->authorize($client['client_id'], $this->challenge('v'), ['_wpnonce' => 'forged']);

        $this->assertSame(403, $response->status);
        $this->assertNull($response->location());
    }

    public function test_user_without_the_capability_cannot_authorize(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'subscriber']));

        $client = $this->registerClient();
        $response = $this->authorize($client['client_id'], $this->challenge('v'));

        $this->assertSame(403, $response->status);
        $this->assertStringContainsString('not allowed', $response->body);

        // Even with an invalid response_type, an unauthorized user must get an
        // on-site 403 rather than an off-site error redirect.
        $badType = $this->authorize($client['client_id'], $this->challenge('v'), ['response_type' => 'token']);
        $this->assertSame(403, $badType->status);
        $this->assertNull($badType->location());
    }

    public function test_connections_page_is_only_listed_for_users_who_can_connect(): void
    {
        $listed = function (string $role): bool {
            global $submenu;
            $submenu = [];
            wp_set_current_user(self::factory()->user->create(['role' => $role]));
            Admin::menu();

            return in_array('gds-mcp-connections', array_column(array_merge(...array_values($submenu)), 2), true);
        };

        $this->assertTrue($listed('editor'));
        $this->assertFalse($listed('subscriber'));
    }

    public function test_logged_out_visitor_is_sent_to_wp_login(): void
    {
        $client = $this->registerClient();
        wp_set_current_user(0);

        $response = $this->authorize($client['client_id'], $this->challenge('v'));

        $this->assertStringContainsString('wp-login.php', (string) $response->location());
    }

    public function test_logged_out_visitor_is_never_bounced_to_the_client(): void
    {
        // Anyone can register a client with any https callback, so an error
        // redirect fired before login would make this endpoint an open
        // redirector wearing the site's own domain.
        $client = $this->registerClient();
        wp_set_current_user(0);

        $response = $this->authorize($client['client_id'], '', ['code_challenge_method' => 'plain']);
        $location = (string) $response->location();

        // The visitor goes to this site's login screen. The callback appears
        // only as a parameter of the address they return to afterwards, which
        // is this site's own authorization endpoint.
        $this->assertStringContainsString('wp-login.php', $location);
        $this->assertSame(
            wp_parse_url(home_url(), PHP_URL_HOST),
            wp_parse_url($location, PHP_URL_HOST),
            'An anonymous visitor must never be redirected off-site'
        );
    }

    public function test_login_redirect_carries_the_request_but_not_the_consent(): void
    {
        $client = $this->registerClient();
        wp_set_current_user(0);

        $response = $this->authorize($client['client_id'], $this->challenge('v'));
        parse_str((string) wp_parse_url((string) $response->location(), PHP_URL_QUERY), $login);
        parse_str((string) wp_parse_url((string) ($login['redirect_to'] ?? ''), PHP_URL_QUERY), $back);

        // Everything needed to resume, so a consent POST with an expired
        // cookie is not stranded — but not the consent itself, or logging in
        // would authorize without ever showing the form.
        $this->assertSame($client['client_id'], $back['client_id'] ?? null);
        $this->assertSame($this->resource, $back['resource'] ?? null);
        $this->assertArrayHasKey('code_challenge', $back);
        $this->assertArrayNotHasKey('consent', $back);
    }

    public function test_consent_screen_refuses_to_be_framed(): void
    {
        $client = $this->registerClient();

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = [
            'response_type' => 'code',
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT_URI,
            'resource' => $this->resource,
            'code_challenge' => $this->challenge('v'),
            'code_challenge_method' => 'S256',
        ];
        $response = $this->capture(fn () => Authorize::handle());

        $this->assertStringContainsString('Authorize MCP access', $response->body);
        // The host is what tells a real client from one with a borrowed name.
        $this->assertStringContainsString('<span class="host">claude.ai</span>', $response->body);

        $this->assertSame('DENY', $response->headers['X-Frame-Options']);
        $this->assertSame("frame-ancestors 'none'", $response->headers['Content-Security-Policy']);
    }

    public function test_a_state_of_zero_still_comes_back(): void
    {
        $client = $this->registerClient();

        $redirect = $this->authorize($client['client_id'], $this->challenge('v'), ['state' => '0']);

        $this->assertSame('0', $this->query($redirect->location())['state']);
    }

    public function test_token_authenticates_on_a_site_in_a_subdirectory(): void
    {
        $token = $this->tokenFor('https://example.org/blog/wp-json/mcp/test-server');
        $this->moveSiteTo('https://example.org/blog');

        $this->assertSame('/blog/wp-json', Metadata::restBase());

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        $_SERVER['REQUEST_URI'] = '/blog/wp-json/mcp/test-server';

        $this->assertSame($this->editor, BearerAuth::authenticate(false));
    }

    public function test_token_authenticates_when_a_proxy_strips_the_site_path(): void
    {
        // WordPress removes the home path only when the request carries it, so
        // a proxy publishing the site under /blog can hand the origin a bare
        // /wp-json URI and WordPress still routes it to REST.
        $token = $this->tokenFor('https://example.org/blog/wp-json/mcp/test-server');
        $this->moveSiteTo('https://example.org/blog');

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        $_SERVER['REQUEST_URI'] = '/wp-json/mcp/test-server';

        $this->assertSame($this->editor, BearerAuth::authenticate(false));
    }

    public function test_token_does_not_cross_between_sites_sharing_an_origin(): void
    {
        // Sites on a subdirectory network share scheme, host and route; the
        // path is the only thing telling their grants apart.
        $token = $this->tokenFor('https://example.org/site-a/wp-json/mcp/test-server');
        $this->moveSiteTo('https://example.org/site-b');

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        $_SERVER['REQUEST_URI'] = '/site-a/wp-json/mcp/test-server';

        $this->assertFalse(BearerAuth::authenticate(false));
    }

    public function test_token_authenticates_through_the_rest_route_query_form(): void
    {
        // The front controller is the one place outside the REST base where
        // WordPress reads `rest_route` as a route, and it is how a
        // plain-permalink site addresses REST at all.
        $tokens = $this->connect();

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
        $_SERVER['REQUEST_URI'] = '/?rest_route='.Metadata::routeOf($this->resource);
        $_GET['rest_route'] = Metadata::routeOf($this->resource);

        $this->assertSame($this->editor, BearerAuth::authenticate(false));
    }

    public function test_query_variable_sites_advertise_a_document_per_server(): void
    {
        // Their REST URLs all share the path core gives them, /index.php, so
        // the path cannot tell two servers apart and the route has to.
        $one = home_url('/index.php?rest_route=/mcp/server-one');
        $two = home_url('/index.php?rest_route=/mcp/server-two');
        add_filter('gds-mcp/oauth_resources', fn (): array => [$one, $two]);

        $this->assertStringEndsWith('/mcp/server-one', Metadata::protectedResourceUrl($one));
        $this->assertStringEndsWith('/mcp/server-two', Metadata::protectedResourceUrl($two));

        // …and the document that URL points at has to resolve.
        $document = $this->capture(fn () => Metadata::serveProtectedResource('/mcp/server-two'))->data();
        $this->assertSame($two, $document['resource']);
    }

    public function test_a_rest_base_that_is_only_the_site_path_matches_nothing(): void
    {
        // A filtered-away prefix on a subdirectory install leaves a base of
        // /blog, which is a prefix of every path on the site — it must not be
        // treated as the REST API.
        $this->moveSiteTo('https://example.org/blog');
        add_filter('rest_url', fn (): string => 'https://example.org/blog/', 30);

        $this->assertNull(Metadata::restBase());
        $this->assertNull(Metadata::routeForPath('/blog/wp-admin/admin-ajax.php'));
    }

    public function test_plain_permalinks_have_no_rest_path_to_match(): void
    {
        $tokens = $this->connect();
        $this->set_permalink_structure('');

        $this->assertNull(Metadata::restBase());

        // With no rewrite rules, /wp-json/… is an ordinary front-end request
        // that WordPress never routes to REST, so it must not authenticate.
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
        $_SERVER['REQUEST_URI'] = '/wp-json/mcp/test-server';

        $this->assertFalse(BearerAuth::authenticate(false));
    }

    public function test_registration_that_is_still_being_used_is_not_pruned(): void
    {
        $stale = $this->registerClient();
        $live = $this->registerClient();

        // Backdate both past the pruning horizon, then use one of them.
        update_option('gds_mcp_oauth_clients', [
            $stale['client_id'] => time() - (400 * DAY_IN_SECONDS),
            $live['client_id'] => time() - (400 * DAY_IN_SECONDS),
        ]);
        Clients::touch($live['client_id']);

        $this->registerClient();

        $this->assertNull(Clients::get($stale['client_id']));
        $this->assertNotNull(Clients::get($live['client_id']), 'A client in use must survive pruning');
    }

    public function test_audience_check_is_not_skipped_by_an_earlier_successful_filter(): void
    {
        $tokens = $this->connect();
        $this->assertSame($this->editor, $this->authenticate($tokens['access_token']));

        // A third-party auth plugin returning `true` says "authenticated", not
        // "authorized for this route" — the audience still has to be enforced.
        $GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/users';

        $this->assertInstanceOf(\WP_Error::class, BearerAuth::enforceAudience(true));
    }

    public function test_opaque_state_survives_intact(): void
    {
        // sanitize_text_field() deletes percent-encoded sequences; a client
        // whose state is URL-encoded would get it back mangled and read that
        // as a CSRF failure.
        $state = 'a%2Fb%20c+d~e';
        $client = $this->registerClient();

        $redirect = $this->authorize($client['client_id'], $this->challenge('v'), ['state' => $state]);

        $this->assertSame($state, $this->query($redirect->location())['state']);
    }

    // ── Tokens in use ────────────────────────────────────────────

    public function test_token_only_works_against_the_endpoint_it_was_issued_for(): void
    {
        $tokens = $this->connect();

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
        $_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/users';

        $this->assertFalse(
            BearerAuth::authenticate(false),
            'A token scoped to the MCP endpoint must not authenticate elsewhere.'
        );
    }

    public function test_rest_route_parameter_cannot_redirect_a_token_to_another_endpoint(): void
    {
        $tokens = $this->connect();

        // WordPress dispatches REST requests by the `rest_route` query var,
        // which overrides the route the permalink rewrite derives from the
        // path — so a request addressed to the MCP endpoint can be served by
        // any other route. Reading the path alone would authenticate it.
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
        $_SERVER['REQUEST_URI'] = Metadata::pathOf($this->resource).'?rest_route=/wp/v2/users';
        $_GET['rest_route'] = '/wp/v2/users';

        $this->assertFalse(BearerAuth::authenticate(false));
    }

    public function test_rest_route_in_the_body_cannot_redirect_a_token_either(): void
    {
        $tokens = $this->connect();

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
        $_SERVER['REQUEST_URI'] = Metadata::pathOf($this->resource);
        $_POST['rest_route'] = '/wp/v2/users';

        $this->assertFalse(BearerAuth::authenticate(false));
    }

    public function test_token_does_not_authenticate_outside_the_rest_api(): void
    {
        $tokens = $this->connect();

        // admin-ajax.php and admin-post.php dispatch on is_user_logged_in()
        // without ever parsing the request, so `rest_authentication_errors`
        // never runs there — the route named in the query string has to count
        // for nothing.
        foreach (['/wp-admin/admin-ajax.php', '/wp-admin/admin-post.php', '/wp-comments-post.php'] as $entry) {
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
            $_SERVER['REQUEST_URI'] = $entry.'?action=whatever';
            $_GET = ['rest_route' => Metadata::routeOf($this->resource)];

            $this->assertFalse(BearerAuth::authenticate(false), $entry.' must not authenticate');
        }
    }

    public function test_a_host_smuggled_into_the_path_does_not_authenticate(): void
    {
        $tokens = $this->connect();

        // A URL parser reads `//evil.com/wp-json/…` as a host plus path;
        // WordPress reads the whole thing as a path and never routes it to
        // REST. Authenticating it would put the token's user on a request the
        // REST checks never see.
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
        $_SERVER['REQUEST_URI'] = '//evil.com'.Metadata::pathOf($this->resource);

        $this->assertFalse(BearerAuth::authenticate(false));
    }

    public function test_audience_is_re_checked_against_the_dispatched_route(): void
    {
        $tokens = $this->connect();
        $this->assertSame($this->editor, $this->authenticate($tokens['access_token']));

        // Whatever the token proved at authentication time, the route
        // WordPress ends up dispatching is the one that counts.
        $GLOBALS['wp']->query_vars['rest_route'] = '/wp/v2/users';
        $error = BearerAuth::enforceAudience(null);

        $this->assertInstanceOf(\WP_Error::class, $error);
        $this->assertSame(401, $error->get_error_data()['status']);

        $GLOBALS['wp']->query_vars['rest_route'] = Metadata::routeOf($this->resource);
        $this->assertNull(BearerAuth::enforceAudience(null));
    }

    public function test_revoking_an_access_token_ends_the_authorization(): void
    {
        $tokens = $this->connect();

        $_POST = ['token' => $tokens['access_token']];
        $this->post([Token::class, 'handleRevocation']);

        $this->assertFalse($this->authenticate($tokens['access_token']));
        $this->assertSame([], Grants::all($this->editor));
    }

    public function test_revoking_a_grant_invalidates_its_tokens(): void
    {
        $tokens = $this->connect();
        $this->assertSame($this->editor, $this->authenticate($tokens['access_token']));

        foreach (array_keys(Grants::all($this->editor)) as $grantId) {
            Grants::revoke($this->editor, (string) $grantId);
        }

        $this->assertFalse($this->authenticate($tokens['access_token']));

        $_POST = ['grant_type' => 'refresh_token', 'refresh_token' => $tokens['refresh_token']];
        $this->assertSame('invalid_grant', $this->post([Token::class, 'handle'])->data()['error']);
    }

    public function test_two_copies_of_one_client_do_not_log_each_other_out(): void
    {
        // A client that persists its registration — a second machine sharing a
        // config file, or a re-authorization while the first session is still
        // going — authorizes against the same grant. Minting for one copy must
        // not invalidate the other's refresh token.
        $clientId = null;
        $first = $this->connect($clientId);
        $second = $this->connectAs((string) $clientId);

        $this->assertCount(1, Grants::all($this->editor), 'Both copies share one connection');

        foreach ([$first['refresh_token'], $second['refresh_token']] as $refreshToken) {
            $_POST = [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => (string) $clientId,
            ];
            $response = $this->post([Token::class, 'handle']);
            $this->assertSame(200, $response->status, $response->body);
        }
    }

    public function test_replaying_a_spent_refresh_token_ends_the_connection(): void
    {
        $clientId = null;
        $tokens = $this->connect($clientId);

        $_POST = [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => (string) $clientId,
        ];
        $rotated = $this->post([Token::class, 'handle'])->data();

        // The spent token turning up again means a copy of it is loose, and
        // nothing here can tell that from a buggy client — so the whole
        // connection goes, the replacement included.
        $this->assertSame('invalid_grant', $this->post([Token::class, 'handle'])->data()['error']);
        $this->assertSame([], Grants::all($this->editor));

        $_POST['refresh_token'] = $rotated['refresh_token'];
        $this->assertSame('invalid_grant', $this->post([Token::class, 'handle'])->data()['error']);
    }

    public function test_concurrent_refresh_and_orphaned_refresh_token_cannot_be_reused(): void
    {
        $clientId = null;
        $tokens = $this->connect($clientId);
        $grantId = (string) array_key_first(Grants::all($this->editor));

        // First rotation succeeds and atomically spends the original token.
        $replacement = Grants::issueRefreshToken($this->editor, $grantId, $tokens['refresh_token']);
        $this->assertNotNull($replacement);

        // A racing caller that passed readRefreshToken() before the spend must
        // fail and revoke the grant instead of minting a second replacement.
        $this->assertNull(Grants::issueRefreshToken($this->editor, $grantId, $tokens['refresh_token']));
        $this->assertSame([], Grants::all($this->editor));
        $this->assertNull(Grants::readRefreshToken($replacement));

        // An orphaned refresh token option dropped from the grant's refresh
        // array must be rejected by readRefreshToken() rather than remaining
        // reusable without tombstoning.
        $second = $this->connect($clientId);
        $secondGrantId = (string) array_key_first(Grants::all($this->editor));
        $grant = Grants::all($this->editor)[$secondGrantId];
        $grant['refresh'] = [];
        update_user_meta($this->editor, Grants::metaPrefix().$secondGrantId, $grant);

        $this->assertNull(Grants::readRefreshToken($second['refresh_token']));
    }

    public function test_revoking_ends_every_copy_of_the_client(): void
    {
        $clientId = null;
        $first = $this->connect($clientId);
        $second = $this->connectAs((string) $clientId);

        Grants::revoke($this->editor, (string) array_key_first(Grants::all($this->editor)));

        foreach ([$first['refresh_token'], $second['refresh_token']] as $refreshToken) {
            $_POST = [
                'grant_type' => 'refresh_token',
                'refresh_token' => $refreshToken,
                'client_id' => (string) $clientId,
            ];
            $this->assertSame('invalid_grant', $this->post([Token::class, 'handle'])->data()['error']);
        }
    }

    public function test_a_revoked_grant_is_not_resurrected_by_a_refresh_in_flight(): void
    {
        // A refresh that read the grant before the revoke landed must not put
        // it back — the whole point of the revoke button.
        $tokens = $this->connect();
        $grantId = array_key_first(Grants::all($this->editor));

        Grants::revoke($this->editor, (string) $grantId);

        $this->assertNull(Grants::issueRefreshToken($this->editor, (string) $grantId));
        $this->assertSame([], Grants::all($this->editor));
        $this->assertFalse($this->authenticate($tokens['access_token']));
    }

    public function test_grants_are_independent_of_one_another(): void
    {
        $first = $this->connect();
        $second = $this->connect();
        $this->assertCount(2, Grants::all($this->editor));

        Grants::revoke($this->editor, (string) array_key_first(Grants::all($this->editor)));

        // Revoking one connection leaves the other working.
        $this->assertCount(1, Grants::all($this->editor));
        $this->assertSame(
            $this->editor,
            $this->authenticate($second['access_token']) ?: $this->authenticate($first['access_token'])
        );
    }

    public function test_losing_the_capability_stops_an_existing_token(): void
    {
        $tokens = $this->connect();
        $this->assertSame($this->editor, $this->authenticate($tokens['access_token']));

        // Someone who leaves is demoted rather than deleted, so their posts
        // keep an author. Their connection must not outlive the demotion.
        (new \WP_User($this->editor))->set_role('subscriber');

        $this->authenticate($tokens['access_token']);
        $GLOBALS['wp']->query_vars['rest_route'] = Metadata::routeOf($this->resource);
        $refused = BearerAuth::enforceAudience(null);

        $this->assertInstanceOf(\WP_Error::class, $refused);
        $this->assertSame(401, $refused->get_error_data()['status']);

        $_POST = [
            'grant_type' => 'refresh_token',
            'refresh_token' => $tokens['refresh_token'],
            'client_id' => 'gmc_whatever',
        ];
        $this->assertSame('invalid_grant', $this->post([Token::class, 'handle'])->data()['error']);
    }

    public function test_re_authorizing_reuses_the_same_connection(): void
    {
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();

        $this->authorize($client['client_id'], $this->challenge($verifier));
        $this->authorize($client['client_id'], $this->challenge($verifier));

        // Otherwise the connections screen fills with identically named rows
        // and revoking the one you recognise leaves the others live.
        $this->assertCount(1, Grants::all($this->editor));
    }

    public function test_re_authorizing_refreshes_the_name_and_scopes(): void
    {
        $grant = ['client_id' => 'gmc_same', 'client_name' => 'Old name', 'resource' => $this->resource, 'scopes' => ['mcp']];
        $grantId = Grants::create($this->editor, $grant);

        $this->assertSame($grantId, Grants::create($this->editor, ['client_name' => 'New name', 'scopes' => Metadata::SCOPES] + $grant));

        $stored = Grants::get($this->editor, $grantId);
        $this->assertSame('New name', $stored['client_name']);
        $this->assertSame(Metadata::SCOPES, $stored['scopes']);
    }

    public function test_a_code_another_exchange_already_removed_is_refused(): void
    {
        $code = Grants::issueCode(['user' => $this->editor, 'client_id' => 'gmc_x']);
        $key = 'gds_mcp_oauth_code_'.hash('sha256', $code);
        // A second exchange that read the code before the first deleted it.
        delete_transient($key);
        add_filter("pre_transient_{$key}", fn () => ['user' => $this->editor, 'client_id' => 'gmc_x']);

        $this->assertNull(Grants::consumeCode($code));
    }

    public function test_a_dead_connection_is_swept_up(): void
    {
        $tokens = $this->connect();
        $grantId = (string) array_key_first(Grants::all($this->editor));

        // Its refresh token is gone and nothing has used it since before one
        // could have lasted.
        $grant = Grants::all($this->editor)[$grantId];
        foreach ((array) $grant['refresh'] as $hash) {
            delete_option('gds_mcp_oauth_rt_'.$hash);
        }
        $this->setGrantLastUsed($grantId, time() - (Grants::REFRESH_TTL + DAY_IN_SECONDS));

        Grants::purgeExpired();

        $this->assertSame([], Grants::all($this->editor));
        $this->assertFalse($this->authenticate($tokens['access_token']));
    }

    public function test_the_main_site_keeps_its_existing_grant_key(): void
    {
        // Connections made before grants were scoped per site keep working.
        $this->assertSame('_gds_mcp_oauth_grant_', Grants::metaPrefix());
    }

    public function test_each_site_of_a_network_keeps_its_own_grants(): void
    {
        if (! is_multisite()) {
            $this->markTestSkipped('Multisite only.');
        }

        $this->tokenFor($this->resource);
        $other = self::factory()->blog->create();

        switch_to_blog($other);
        $this->assertSame([], Grants::all($this->editor), 'Another site does not see this site\'s grants.');
        Grants::create($this->editor, ['client_id' => 'gmc_other', 'client_name' => 'Other', 'resource' => rest_url('mcp/test-server'), 'scopes' => Metadata::SCOPES]);
        // What deactivating the plugin on that site does.
        Grants::revokeAll();
        restore_current_blog();

        $this->assertCount(1, Grants::all($this->editor), 'Revoking on another site leaves this site\'s grant.');
    }

    public function test_registration_is_throttled_per_network_in_a_fixed_window(): void
    {
        $window = intdiv(time(), HOUR_IN_SECONDS);
        // An IPv6 host throttles as its /56; this one is at the limit.
        set_transient('gds_mcp_oauth_reg_'.md5('2001:db8:1::/56').'_'.$window, 500, HOUR_IN_SECONDS);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        foreach (['2001:db8:1:2:aaaa::7', '2001:db8:1:ff::1'] as $address) {
            $_SERVER['REMOTE_ADDR'] = $address;
            $refused = $this->capture(fn () => Clients::handleRegistration((string) wp_json_encode(['redirect_uris' => [self::REDIRECT_URI]])));
            $this->assertSame(429, $refused->status, $address);
        }

        // Another network is unaffected, and below the limit a registration
        // goes through. An IPv4-mapped address counts as its IPv4 address.
        $_SERVER['REMOTE_ADDR'] = '2001:db8:2::7';
        $this->registerClient();
        $_SERVER['REMOTE_ADDR'] = '203.0.113.8';
        $this->registerClient();
        $_SERVER['REMOTE_ADDR'] = '::ffff:203.0.113.8';
        $this->registerClient();
        $this->assertSame(2, get_transient('gds_mcp_oauth_reg_'.md5('203.0.113.8').'_'.$window));
        unset($_SERVER['REMOTE_ADDR']);
    }

    public function test_a_full_client_store_never_evicts_a_recent_registration(): void
    {
        // Registered a minute ago, maybe still on the consent screen.
        $index = ['gmc_fresh' => time() - MINUTE_IN_SECONDS];
        add_option('gds_mcp_oauth_client_gmc_fresh', ['client_id' => 'gmc_fresh'], '', false);
        for ($i = 0; $i < 2000; $i++) {
            $index['gmc_old'.$i] = time() - DAY_IN_SECONDS + $i;
        }
        update_option('gds_mcp_oauth_clients', $index, false);

        $this->registerClient();

        $index = get_option('gds_mcp_oauth_clients');
        $this->assertArrayHasKey('gmc_fresh', $index);
        $this->assertArrayNotHasKey('gmc_old0', $index, 'The oldest one goes instead.');
    }

    public function test_a_store_twice_over_the_cap_refuses_new_registrations(): void
    {
        // 4000 registrations from the last few minutes: none may be evicted.
        $index = [];
        for ($i = 0; $i < 4000; $i++) {
            $index['gmc_fresh'.$i] = time() - 60;
        }
        update_option('gds_mcp_oauth_clients', $index, false);

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $refused = $this->capture(fn () => Clients::handleRegistration((string) wp_json_encode(['redirect_uris' => [self::REDIRECT_URI]])));

        $this->assertSame(503, $refused->status);
        $this->assertCount(4000, get_option('gds_mcp_oauth_clients'), 'The store does not grow past twice the cap.');
    }

    public function test_mismatched_get_and_post_rest_route_is_not_authenticated(): void
    {
        $tokens = $this->connect();
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
        $_GET['rest_route'] = '/wp/v2/users';
        $_POST['rest_route'] = '/mcp/test-server';

        try {
            $this->assertFalse(BearerAuth::authenticate(false));
        } finally {
            unset($_GET['rest_route'], $_POST['rest_route'], $_SERVER['HTTP_AUTHORIZATION']);
        }
    }

    public function test_revoking_refresh_token_succeeds_even_after_user_is_demoted(): void
    {
        $tokens = $this->connect();
        $user = new \WP_User($this->editor);
        $user->set_role('subscriber');

        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST['token'] = $tokens['refresh_token'];
        try {
            $res = $this->capture(fn () => Token::handleRevocation());
        } finally {
            unset($_POST['token']);
        }

        $this->assertSame(200, $res->status);
        $this->assertSame([], Grants::all($this->editor), 'Demoted user grant must still be revocable.');
    }

    public function test_a_full_client_store_never_evicts_the_client_just_registered(): void
    {
        $connected = null;
        $this->connect($connected);

        // Every other registration is live, so nothing may be evicted.
        $index = [$connected => time() - DAY_IN_SECONDS];
        for ($i = 0; $i < 2000; $i++) {
            $index['gmc_live'.$i] = time() - 3600 + $i;
        }
        update_option('gds_mcp_oauth_clients', $index, false);
        for ($i = 0; $i < 2000; $i++) {
            add_user_meta($this->editor, Grants::metaPrefix().'live'.$i, ['client_id' => 'gmc_live'.$i, 'resource' => $this->resource, 'last_used' => time(), 'refresh' => null], true);
        }

        $client = $this->registerClient();

        $this->assertArrayHasKey($client['client_id'], get_option('gds_mcp_oauth_clients'));
        $this->assertNotNull(Clients::get($client['client_id']));
    }

    public function test_a_full_client_store_never_evicts_a_connected_client(): void
    {
        $connected = null;
        $this->connect($connected);

        // Fill the store with registrations newer than the connected one.
        $index = get_option('gds_mcp_oauth_clients');
        $index[$connected] = time() - DAY_IN_SECONDS;
        for ($i = 0; $i < 2000; $i++) {
            $index['gmc_spam'.$i] = time() - 3600 + $i;
        }
        update_option('gds_mcp_oauth_clients', $index, false);

        $this->registerClient();

        $index = get_option('gds_mcp_oauth_clients');
        $this->assertArrayHasKey($connected, $index);
        $this->assertNotNull(Clients::get((string) $connected));
        $this->assertArrayNotHasKey('gmc_spam0', $index, 'The oldest registration without a connection goes instead.');
        $this->assertCount(2000, $index);
    }

    public function test_unknown_token_authenticates_nobody(): void
    {
        $this->assertFalse($this->authenticate('gmat_not-a-real-token'));
    }

    // ── Challenge and discovery ──────────────────────────────────

    public function test_unauthenticated_mcp_response_is_turned_into_a_challenge(): void
    {
        wp_set_current_user(0);

        $response = BearerAuth::challenge(
            new WP_REST_Response(null, 403),
            null,
            new WP_REST_Request('POST', '/mcp/test-server')
        );

        $this->assertSame(401, $response->get_status());
        $this->assertStringContainsString(
            'resource_metadata="'.Metadata::protectedResourceUrl($this->resource).'"',
            $response->get_headers()['WWW-Authenticate']
        );
    }

    public function test_other_endpoints_are_not_challenged(): void
    {
        wp_set_current_user(0);

        $response = BearerAuth::challenge(
            new WP_REST_Response(null, 401),
            null,
            new WP_REST_Request('GET', '/wp/v2/posts')
        );

        $this->assertArrayNotHasKey('WWW-Authenticate', $response->get_headers());
    }

    public function test_protected_resource_metadata_points_at_the_authorization_server(): void
    {
        $document = $this->capture(
            fn () => Metadata::serveProtectedResource(Metadata::pathOf($this->resource))
        )->data();

        $this->assertSame($this->resource, $document['resource']);
        $this->assertSame([untrailingslashit(home_url())], $document['authorization_servers']);
    }

    public function test_a_request_without_a_resource_gets_the_default_server(): void
    {
        $default = untrailingslashit(rest_url('mcp/mcp-adapter-default-server'));
        Metadata::resources();
        if (! class_exists(McpAdapter::class) || ! McpAdapter::instance()->get_server('mcp-adapter-default-server')) {
            $this->markTestSkipped('The adapter\'s default server is not registered.');
        }
        // Another plugin's server listed first, as Gravity Forms 3.1 adds one.
        add_filter('gds-mcp/oauth_resources', fn (): array => [untrailingslashit(rest_url('mcp/gravityforms')), $default], 20);

        $this->assertSame($default, Metadata::resolveResource(null));
    }

    public function test_the_root_document_names_the_origin(): void
    {
        $default = $this->offerDefaultServer();

        // RFC 9728 §3.3: the resource is the identifier the document's URL
        // was derived from, which for the bare document is the origin.
        foreach (['', '/'] as $suffix) {
            $document = $this->capture(fn () => Metadata::serveProtectedResource($suffix))->data();
            $this->assertSame(Server::origin(), $document['resource']);
            $this->assertSame([untrailingslashit(home_url())], $document['authorization_servers']);
        }

        // The path-suffixed document, which the 401 challenge points at, still
        // names the endpoint.
        $document = $this->capture(fn () => Metadata::serveProtectedResource(Metadata::pathOf($default)))->data();
        $this->assertSame($default, $document['resource']);
    }

    public function test_the_root_document_is_not_served_without_a_default_server(): void
    {
        // Only test-server is offered: the origin stands for nothing here.
        $response = $this->capture(fn () => Metadata::serveProtectedResource(''));

        $this->assertSame(404, $response->status);
    }

    public function test_authorizing_for_the_origin_binds_to_the_default_server(): void
    {
        $default = $this->offerDefaultServer();
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();

        $redirect = $this->authorize($client['client_id'], $this->challenge($verifier), [
            'resource' => Server::origin(),
        ]);
        $code = $this->query($redirect->location())['code'];
        $tokens = $this->exchange($client['client_id'], $code, $verifier, ['resource' => Server::origin()]);

        $grants = Grants::all($this->editor);
        $this->assertSame([$default], array_values(array_column($grants, 'resource')));

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$tokens['access_token'];
        $_SERVER['REQUEST_URI'] = Metadata::pathOf($default);
        $this->assertSame($this->editor, BearerAuth::authenticate(false));

        // …and nowhere else, the other server listed ahead of it included.
        $_SERVER['REQUEST_URI'] = Metadata::pathOf($this->resource);
        $this->assertFalse(BearerAuth::authenticate(false));
    }

    public function test_the_origin_is_refused_without_a_default_server(): void
    {
        // Not a fallback to whichever server is listed first.
        $client = $this->registerClient();
        $redirect = $this->authorize($client['client_id'], $this->challenge('v'), [
            'resource' => Server::origin(),
        ]);

        $this->assertSame('invalid_target', $this->query($redirect->location())['error']);
    }

    public function test_the_origin_cannot_redeem_a_code_for_another_server(): void
    {
        $this->offerDefaultServer();
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();

        $code = $this->query($this->authorize($client['client_id'], $this->challenge($verifier))->location())['code'];

        $_POST = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT_URI,
            'resource' => Server::origin(),
        ];
        $response = $this->post([Token::class, 'handle']);

        $this->assertSame(400, $response->status);
        $this->assertSame('invalid_target', $response->data()['error']);
    }

    public function test_the_origin_is_not_this_site_on_a_subdirectory_install(): void
    {
        $this->moveSiteTo('https://example.org/blog');
        $this->offerDefaultServer();

        $this->assertNull(Metadata::resolveResource(Server::origin()));
        $this->assertSame(404, $this->capture(fn () => Metadata::serveProtectedResource(''))->status);
    }

    public function test_a_slash_only_resource_is_refused_at_the_token_endpoint(): void
    {
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = $this->registerClient();
        $code = $this->query($this->authorize($client['client_id'], $this->challenge($verifier))->location())['code'];

        $_POST = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT_URI,
            'resource' => '/',
        ];
        $response = $this->post([Token::class, 'handle']);

        $this->assertSame(400, $response->status);
        $this->assertSame('invalid_target', $response->data()['error']);
    }

    public function test_authorization_server_metadata_advertises_pkce_and_registration(): void
    {
        $document = $this->capture(fn () => Metadata::serveAuthorizationServer())->data();

        $this->assertSame(['S256'], $document['code_challenge_methods_supported']);
        $this->assertSame(['authorization_code', 'refresh_token'], $document['grant_types_supported']);
        // The wire contract clients depend on, not merely "something is set".
        $this->assertSame(home_url('/mcp-oauth/register'), $document['registration_endpoint']);
        $this->assertSame(home_url('/mcp-oauth/token'), $document['token_endpoint']);
        $this->assertSame(home_url('/mcp-oauth/authorize'), $document['authorization_endpoint']);
    }

    // ── Helpers ──────────────────────────────────────────────────

    /**
     * Run a full connection and return the issued tokens.
     *
     * @param  string|null  $clientId  Receives the client that connected.
     * @return array<string, mixed>
     */
    private function connect(&$clientId = null): array
    {
        $client = $this->registerClient();
        $clientId = $client['client_id'];

        return $this->connectAs($client['client_id']);
    }

    /**
     * Connect through an already-registered client, as a second copy of it
     * would.
     *
     * @return array<string, mixed>
     */
    private function connectAs(string $registeredClientId): array
    {
        $verifier = 'verifier-'.wp_generate_password(43, false);
        $client = ['client_id' => $registeredClientId];
        $clientId = $client['client_id'];
        $code = $this->query($this->authorize($clientId, $this->challenge($verifier))->location())['code'];

        return $this->exchange($clientId, $code, $verifier);
    }

    /**
     * Mint an access token for a grant against an arbitrary resource, without
     * walking the flow — for the layouts the flow itself cannot reach here.
     */
    private function tokenFor(string $resource): string
    {
        $grantId = Grants::create($this->editor, [
            'client_id' => 'gmc_'.bin2hex(random_bytes(4)),
            'client_name' => 'Test client',
            'resource' => $resource,
            'scopes' => Metadata::SCOPES,
        ]);

        return Grants::issueAccessToken($this->editor, $grantId);
    }

    /**
     * Backdate a grant, which is otherwise only written through code paths
     * that stamp the current time.
     */
    private function setGrantLastUsed(string $grantId, int $timestamp): void
    {
        $grant = Grants::all($this->editor)[$grantId];
        $grant['last_used'] = $timestamp;
        update_user_meta($this->editor, Grants::metaPrefix().$grantId, $grant);
    }

    /**
     * Offer the adapter's default server behind test-server, as a site with
     * another plugin's server listed first would.
     */
    private function offerDefaultServer(): string
    {
        Metadata::resources();
        if (! class_exists(McpAdapter::class) || ! McpAdapter::instance()->get_server('mcp-adapter-default-server')) {
            $this->markTestSkipped('The adapter\'s default server is not registered.');
        }

        $default = untrailingslashit(rest_url('mcp/mcp-adapter-default-server'));
        add_filter('gds-mcp/oauth_resources', fn (array $resources): array => [...$resources, $default], 30);

        return $default;
    }

    /**
     * Pretend the site lives at another URL, path and all.
     */
    private function moveSiteTo(string $home): void
    {
        if (str_starts_with($home, 'https://')) {
            $_SERVER['HTTPS'] = 'on';
        }
        add_filter('gds-mcp/oauth_resources', fn (): array => [$home.'/wp-json/mcp/test-server']);
        add_filter('home_url', fn (string $url, string $path): string => $home.$path, 20, 2);
        add_filter('rest_url', fn (string $url, string $path): string => $home.'/wp-json'.$path, 20, 2);
    }

    public function test_bearer_token_is_rejected_over_plaintext_http_on_non_local_site(): void
    {
        if (in_array(wp_get_environment_type(), ['local', 'development'], true)) {
            $this->markTestSkipped('WP_ENVIRONMENT_TYPE is local/development, where OAuth exempts TLS.');
        }

        $token = $this->tokenFor('https://example.org/wp-json/mcp/test-server');
        $this->moveSiteTo('https://example.org');
        unset($_SERVER['HTTPS']);

        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        $_SERVER['REQUEST_URI'] = '/wp-json/mcp/test-server';

        $this->assertFalse(BearerAuth::authenticate(false));
    }

    public function test_registration_rejects_oversized_body_and_non_string_redirect_uris(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $tooBig = $this->capture(fn () => Clients::handleRegistration(str_repeat('a', 17000)));
        $this->assertSame(413, $tooBig->status);

        $badType = $this->capture(fn () => Clients::handleRegistration((string) wp_json_encode([
            'client_name' => ['not-a-string'],
            'redirect_uris' => [['nested']],
        ])));
        $this->assertSame(400, $badType->status);
        $this->assertSame('invalid_redirect_uri', $badType->data()['error']);
    }

    public function test_short_pkce_code_verifier_is_rejected(): void
    {
        $client = $this->registerClient();
        $shortVerifier = 'short-verifier';
        $code = $this->query($this->authorize($client['client_id'], $this->challenge($shortVerifier))->location())['code'];

        $_POST = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $shortVerifier,
            'client_id' => $client['client_id'],
            'redirect_uri' => self::REDIRECT_URI,
        ];
        $response = $this->post([Token::class, 'handle']);
        $this->assertSame(400, $response->status);
        $this->assertSame('invalid_grant', $response->data()['error']);
    }

    /**
     * @return array<string, mixed>
     */
    private function registerClient(): array
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        $response = $this->capture(fn () => Clients::handleRegistration((string) wp_json_encode([
            'client_name' => 'Claude',
            'redirect_uris' => [self::REDIRECT_URI],
        ])));

        $this->assertSame(201, $response->status);

        return $response->data();
    }

    /**
     * Submit the consent form as the current user.
     *
     * @param  array<string, string>  $overrides
     */
    private function authorize(string $clientId, string $challenge, array $overrides = []): ResponseException
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = array_merge([
            'response_type' => 'code',
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
            'state' => 'opaque-state',
            'resource' => $this->resource,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'consent' => 'allow',
            '_wpnonce' => wp_create_nonce('gds-mcp-oauth-consent'),
        ], $overrides);

        return $this->capture(fn () => Authorize::handle());
    }

    /**
     * @param  array<string, string>  $extra
     * @return array<string, mixed>
     */
    private function exchange(string $clientId, string $code, string $verifier, array $extra = []): array
    {
        $_POST = array_merge([
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'client_id' => $clientId,
            'redirect_uri' => self::REDIRECT_URI,
        ], $extra);

        $response = $this->post([Token::class, 'handle']);
        $this->assertSame(200, $response->status, $response->body);

        return $response->data();
    }

    /**
     * @param  callable  $handler
     */
    private function post($handler): ResponseException
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        return $this->capture(fn () => $handler());
    }

    /**
     * Resolve a bearer token the way a request to the MCP endpoint would.
     *
     * @return int|false
     */
    private function authenticate(string $token)
    {
        $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer '.$token;
        $_SERVER['REQUEST_URI'] = Metadata::pathOf($this->resource);

        return BearerAuth::authenticate(false);
    }

    /**
     * Every endpoint answers by throwing its response.
     */
    private function capture(callable $handler): ResponseException
    {
        try {
            $handler();
        } catch (ResponseException $response) {
            return $response;
        }

        $this->fail('The endpoint returned without sending a response.');
    }

    private function challenge(string $verifier): string
    {
        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }

    /**
     * @return array<string, string>
     */
    private function query(?string $url): array
    {
        parse_str((string) wp_parse_url((string) $url, PHP_URL_QUERY), $query);

        return $query;
    }
}
