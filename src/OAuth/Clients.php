<?php

namespace GeneroWP\MCP\OAuth;

/**
 * Dynamic client registration (RFC 7591).
 *
 * Claude registers a fresh client on every new connection, so registrations
 * are cheap records that get pruned rather than curated entries. Clients are
 * public — no secret is issued, and PKCE is what binds a code to the client
 * that requested it.
 */
final class Clients
{
    private const OPTION_PREFIX = 'gds_mcp_oauth_client_';

    private const INDEX_OPTION = 'gds_mcp_oauth_clients';

    /**
     * Registrations kept before the oldest are dropped. Generous, because a
     * client whose registration is evicted while someone is still connected
     * to it cannot re-authorize: it is told its client_id is unknown, which
     * is a dead end rather than an instruction to register again.
     */
    private const MAX_CLIENTS = 2000;

    /**
     * Age past which a registration nobody has authorized against is pruned.
     * Measured from last use, so a connection that keeps being re-authorized
     * is never swept up.
     */
    private const MAX_AGE = 60 * DAY_IN_SECONDS;

    /**
     * Registrations one network may make per clock hour. Generous: claude.ai
     * registers a client per connection from a shared pool of egress
     * addresses, so a tight limit would let anyone on that pool lock every
     * claude.ai user out. The real protection is that eviction never touches
     * a client with a live connection; this only bounds the churn.
     */
    private const REGISTRATIONS_PER_HOUR = 500;

    private const THROTTLE_PREFIX = 'gds_mcp_oauth_reg_';

    /**
     * Maximum registration JSON body size (bytes) and redirect_uris bounds.
     */
    private const MAX_BODY_BYTES = 16384;

    private const MAX_REDIRECT_URIS = 10;

    private const MAX_REDIRECT_URI_LENGTH = 2048;

    /**
     * How long a new registration is safe from eviction: long enough for
     * someone to get through the consent screen.
     */
    private const FRESH_FOR = 15 * MINUTE_IN_SECONDS;

    /**
     * @param  string|null  $rawBody  Registration body; read from the request when omitted.
     */
    public static function handleRegistration(?string $rawBody = null): void
    {
        Server::handlePreflight('POST');

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            throw Server::error('invalid_request', 'POST required.', 405);
        }

        if (! Server::isSecure()) {
            throw Server::error('invalid_request', 'Client registration requires HTTPS.', 400);
        }

        // Registration is open to anyone, so one network must not be able to
        // churn the store. A fixed window — the key names the clock hour — so
        // a client retrying does not keep pushing its own limit out.
        $throttleKey = self::THROTTLE_PREFIX.md5(self::network((string) ($_SERVER['REMOTE_ADDR'] ?? ''))).'_'.intdiv(time(), HOUR_IN_SECONDS);
        $recent = (int) get_transient($throttleKey);
        if ($recent >= self::REGISTRATIONS_PER_HOUR) {
            throw Server::error('too_many_requests', 'Too many client registrations from this network. Try again later.', 429);
        }
        set_transient($throttleKey, $recent + 1, HOUR_IN_SECONDS);

        // RFC 7591 §3.1: the registration request body is JSON. Cap body size
        // before decoding so unauthenticated POSTs cannot cause option bloat.
        $raw = $rawBody ?? (string) file_get_contents('php://input', false, null, 0, self::MAX_BODY_BYTES + 1);
        if (strlen($raw) > self::MAX_BODY_BYTES) {
            throw Server::error('invalid_client_metadata', 'Request body is too large.', 413);
        }

        $body = json_decode($raw, true);
        if (! is_array($body)) {
            throw Server::error('invalid_client_metadata', 'Request body must be a JSON object.');
        }

        $rawRedirectUris = $body['redirect_uris'] ?? null;
        if (! is_array($rawRedirectUris) || count($rawRedirectUris) > self::MAX_REDIRECT_URIS) {
            throw Server::error('invalid_redirect_uri', sprintf('redirect_uris must be an array of at most %d URI strings.', self::MAX_REDIRECT_URIS));
        }

        $requested = [];
        foreach ($rawRedirectUris as $uri) {
            if (! is_string($uri) || strlen($uri) > self::MAX_REDIRECT_URI_LENGTH) {
                throw Server::error('invalid_redirect_uri', 'Each redirect_uri must be a string of at most 2048 characters.');
            }
            $requested[] = $uri;
        }
        $redirectUris = array_values(array_filter($requested, [self::class, 'isAllowedRedirectUri']));

        if ($redirectUris === []) {
            // Name the refused hosts, so whoever sets up a new client can see
            // what to add to GDS_MCP_OAUTH_REDIRECT_HOSTS.
            $hosts = array_unique(array_filter(array_map(
                static fn (string $uri): string => strtolower((string) wp_parse_url($uri, PHP_URL_HOST)),
                $requested
            )));

            throw Server::error(
                'invalid_redirect_uri',
                'At least one redirect_uri must be loopback or https on a host this site allows'
                .($hosts ? ' (refused: '.implode(', ', $hosts).')' : '').'.'
            );
        }

        $rawName = $body['client_name'] ?? 'MCP client';
        $clientName = is_string($rawName) ? $rawName : 'MCP client';

        $client = [
            'client_id' => 'gmc_'.bin2hex(random_bytes(16)),
            // Shown on the consent screen, where a long name could crowd out
            // the callback URL a person is meant to read.
            'client_name' => mb_substr(
                sanitize_text_field($clientName),
                0,
                80
            ),
            'redirect_uris' => $redirectUris,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => implode(' ', Metadata::SCOPES),
            'client_id_issued_at' => time(),
        ];

        if (! self::save($client)) {
            throw Server::error('temporarily_unavailable', 'Too many client registrations are in use or in progress. Try again later.', 503);
        }

        throw ResponseException::json($client, 201);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $clientId): ?array
    {
        if (! str_starts_with($clientId, 'gmc_')) {
            return null;
        }

        $client = get_option(self::OPTION_PREFIX.$clientId);

        return is_array($client) ? $client : null;
    }

    /**
     * Does this redirect URI belong to the client?
     *
     * Loopback URIs match on everything but the port: a native client such as
     * Claude Code binds an ephemeral port per session (RFC 8252 §7.3).
     *
     * @param  array<string, mixed>  $client
     */
    public static function matchRedirectUri(array $client, string $redirectUri): bool
    {
        // Checked again here, so a client registered before its host was
        // taken off the list cannot be authorized any more.
        if (! self::isAllowedRedirectUri($redirectUri)) {
            return false;
        }

        foreach ($client['redirect_uris'] as $registered) {
            if (hash_equals($registered, $redirectUri)) {
                return true;
            }

            if (self::isLoopback($registered) && self::isLoopback($redirectUri)
                && self::withoutPort($registered) === self::withoutPort($redirectUri)) {
                return true;
            }
        }

        return false;
    }

    public static function isAllowedRedirectUri(string $uri): bool
    {
        // A registered URI is later used verbatim, including as a Location
        // header, so nothing that could break out of one is allowed in.
        // Backslashes are also refused: PHP parses `https://evil.com\@host` as
        // userinfo on `host`, while browsers normalise `\` to `/` and navigate
        // to `evil.com`. Fragments (including `#0` and trailing `#`) are
        // forbidden by RFC 6749 §3.1.2.
        if ($uri !== Server::clean($uri) || str_contains($uri, '\\') || str_contains($uri, '#')) {
            return false;
        }

        $parts = wp_parse_url($uri);
        if (! is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            return false;
        }

        // A loopback callback lands on the person's own machine, so it cannot
        // carry a code to anyone else.
        if (self::isLoopback($uri)) {
            return true;
        }

        return $parts['scheme'] === 'https' && self::isAllowedRedirectHost($parts['host']);
    }

    /**
     * Callback hosts of the MCP clients known to work with this server.
     * Registration is open to anyone, and the consent screen shows whatever
     * name a client picked, so without this list anyone could register as
     * "Microsoft Copilot" with their own callback and collect a token from
     * one consent click.
     */
    public const DEFAULT_REDIRECT_HOSTS = [
        // Claude: claude.ai, Desktop and mobile. Claude Code uses loopback.
        'claude.ai',
        'claude.com',
        // ChatGPT connectors.
        'chatgpt.com',
        // Microsoft Copilot Studio (global.consent.azure-apim.net and the
        // regional hosts).
        '*.consent.azure-apim.net',
        // Microsoft 365 Copilot agents.
        'teams.microsoft.com',
        // VS Code, GitHub Copilot's MCP client, when not on loopback.
        'vscode.dev',
    ];

    /**
     * The https hosts a client may register a callback on: the
     * GDS_MCP_OAUTH_REDIRECT_HOSTS constant (an array or a comma-separated
     * string) in place of the defaults, then the
     * `gds-mcp/oauth_redirect_hosts` filter. An entry is a host, or
     * `*.example.com` for its subdomains.
     *
     * @return list<string>
     */
    public static function redirectHosts(): array
    {
        $hosts = defined('GDS_MCP_OAUTH_REDIRECT_HOSTS') ? constant('GDS_MCP_OAUTH_REDIRECT_HOSTS') : self::DEFAULT_REDIRECT_HOSTS;
        if (is_string($hosts)) {
            $hosts = explode(',', $hosts);
        }

        /**
         * @param  string[]  $hosts
         */
        $hosts = (array) apply_filters('gds-mcp/oauth_redirect_hosts', (array) $hosts);

        return array_values(array_unique(array_filter(array_map(
            static fn ($host): string => strtolower(trim((string) $host)),
            $hosts
        ))));
    }

    private static function isAllowedRedirectHost(string $host): bool
    {
        $host = strtolower($host);
        foreach (self::redirectHosts() as $allowed) {
            if ($allowed === $host) {
                return true;
            }
            if (str_starts_with($allowed, '*.')) {
                $suffix = substr($allowed, 1);
                if (str_ends_with($host, $suffix)
                    && strlen($host) > strlen($suffix)
                    && ! str_starts_with($host, '.')
                    && ! str_contains($host, '..')) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function isLoopback(string $uri): bool
    {
        $parts = wp_parse_url($uri);

        return is_array($parts)
            && strtolower($parts['scheme'] ?? '') === 'http'
            && in_array(strtolower($parts['host'] ?? ''), ['localhost', '127.0.0.1', '[::1]', '::1'], true);
    }

    private static function withoutPort(string $uri): string
    {
        $parts = wp_parse_url($uri);

        return strtolower($parts['scheme'] ?? '')
            .'://'
            .strtolower($parts['host'] ?? '')
            .($parts['path'] ?? '')
            .(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    /**
     * Mark a registration as still in use, so pruning measures the age of the
     * connection rather than the age of the registration.
     */
    public static function touch(string $clientId): void
    {
        $index = self::index();
        if (! isset($index[$clientId])) {
            return;
        }

        $now = time();
        if ($now - $index[$clientId] < DAY_IN_SECONDS) {
            return;
        }

        $index[$clientId] = $now;
        update_option(self::INDEX_OPTION, $index, false);
    }

    /**
     * Registration ids mapped to when each was last used.
     *
     * @return array<string, int>
     */
    private static function index(): array
    {
        $index = get_option(self::INDEX_OPTION, []);

        return is_array($index) ? array_map('intval', $index) : [];
    }

    /**
     * Store a registration, evicting old ones. False when the store is too
     * full to take it.
     *
     * @param  array<string, mixed>  $client
     */
    private static function save(array $client): bool
    {
        add_option(self::OPTION_PREFIX.$client['client_id'], $client, '', false);

        $index = self::index();
        $index[$client['client_id']] = $client['client_id_issued_at'];

        $cutoff = time() - self::MAX_AGE;
        $stale = array_keys(array_filter($index, static fn ($issued): bool => $issued < $cutoff));

        // Only if age alone has not kept the store in check. A client somebody
        // is connected through is never evicted: it could not re-authorize.
        // Nor is one registered in the last few minutes, which may be partway
        // through consent. When nothing else is left the store goes over the
        // cap rather than break a connection — up to a limit, below.
        if (count($index) - count($stale) > self::MAX_CLIENTS) {
            $live = self::clientsWithLiveGrants();
            $recent = array_filter($index, static fn ($used): bool => $used >= time() - self::FRESH_FOR);
            $candidates = array_diff_key($index, $live, array_flip($stale), $recent);
            asort($candidates);
            $overflow = array_slice(array_keys($candidates), 0, max(0, count($index) - count($stale) - self::MAX_CLIENTS));
            $stale = array_merge($stale, $overflow);
        }

        foreach ($stale as $clientId) {
            delete_option(self::OPTION_PREFIX.$clientId);
            unset($index[$clientId]);
        }

        // Live and fresh clients may take the store past the cap, but not
        // without bound: past twice the cap, refuse the new one instead.
        $accepted = count($index) <= 2 * self::MAX_CLIENTS;
        if (! $accepted) {
            delete_option(self::OPTION_PREFIX.$client['client_id']);
            unset($index[$client['client_id']]);
        }

        update_option(self::INDEX_OPTION, $index, false);

        return $accepted;
    }

    /**
     * The network an address throttles as: itself for IPv4 (an IPv4-mapped
     * IPv6 address counts as its IPv4 address), its /56 for IPv6, the size
     * commonly handed to a single customer.
     */
    private static function network(string $address): string
    {
        $packed = @inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return $address;
        }
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return (string) inet_ntop(substr($packed, 0, 7).str_repeat("\0", 9)).'/56';
    }

    /**
     * Client ids a live grant was made through.
     *
     * @return array<string, true>
     */
    private static function clientsWithLiveGrants(): array
    {
        $live = [];
        foreach (Grants::users() as $user) {
            foreach (Grants::all($user->ID) as $grant) {
                if (Grants::isLive($grant)) {
                    $live[(string) $grant['client_id']] = true;
                }
            }
        }

        return $live;
    }
}
