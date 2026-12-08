<?php

namespace GeneroWP\MCP\Integrations\Redirects;

use GeneroWP\MCP\Abilities\HelpAbility;
use GeneroWP\MCP\Integrations\Redirects\Providers\Redirection;
use GeneroWP\MCP\Integrations\Redirects\Providers\SafeRedirectManager;
use GeneroWP\MCP\Integrations\Redirects\Providers\YoastRedirects;
use GeneroWP\MCP\Undo\Reversible;
use WP_Error;

/**
 * Manages redirects via whichever plugin is available.
 * Priority: Safe Redirect Manager → Redirection → Yoast SEO (post meta).
 */
final class ManageRedirectsAbility
{
    use Reversible;

    public static function register(): void
    {
        HelpAbility::registerAbility('gds/redirects-manage', [
            'label' => 'Manage Redirects',
            'description' => 'List or create URL redirects. Auto-detects the available plugin: Safe Redirect Manager, Redirection, or Yoast SEO (per-post redirects only).',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'action' => [
                        'type' => 'string',
                        'description' => 'Action to perform.',
                        'enum' => ['list', 'create'],
                    ],
                    'from' => [
                        'type' => 'string',
                        'description' => 'URL path to redirect from (for create). E.g. /old-page. For Yoast provider, use a post ID or permalink.',
                    ],
                    'to' => [
                        'type' => 'string',
                        'description' => 'URL to redirect to (for create). E.g. /new-page or full URL.',
                    ],
                    'status_code' => [
                        'type' => 'integer',
                        'description' => 'HTTP status code (not supported by Yoast provider).',
                        'default' => 301,
                        'enum' => [301, 302, 307, 410],
                    ],
                    'notes' => [
                        'type' => 'string',
                        'description' => 'Notes/title for the redirect.',
                    ],
                    'per_page' => [
                        'type' => 'integer',
                        'description' => 'Redirects per page for list (default 50, 5–200).',
                        'default' => 50,
                    ],
                    'page' => [
                        'type' => 'integer',
                        'description' => 'Page number for list (1-based).',
                        'default' => 1,
                    ],
                ],
                'required' => ['action'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'provider' => ['type' => 'string'],
                    'redirects' => ['type' => 'array'],
                    'total' => ['type' => 'integer'],
                    'page' => ['type' => 'integer'],
                    'per_page' => ['type' => 'integer'],
                    'redirect' => ['type' => 'object'],
                ],
            ],
            'permission_callback' => '__return_true',
            'execute_callback' => [new self, 'execute'],
            'meta' => [
                'annotations' => [
                    'readonly' => false,
                    'destructive' => false,
                    'idempotent' => false,
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function execute(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        $action = $input['action'] ?? '';
        $provider = self::getProvider();

        if (! $provider) {
            return new WP_Error('no_redirect_plugin', 'No supported redirect plugin found.');
        }

        // Redirects are site-wide routing, an admin setting in every provider.
        if (! current_user_can('manage_options')) {
            return new WP_Error('forbidden', 'You do not have permission to manage redirects.', ['status' => 403]);
        }

        return match ($action) {
            'list' => self::handleList($provider, $input),
            'create' => $this->handleCreate($provider, $input),
            default => new WP_Error('invalid_action', 'Action must be list or create.'),
        };
    }

    /**
     * @return class-string<SafeRedirectManager|Redirection|YoastRedirects>|null
     */
    private static function getProvider(): ?string
    {
        if (SafeRedirectManager::isAvailable()) {
            return SafeRedirectManager::class;
        }

        if (Redirection::isAvailable()) {
            return Redirection::class;
        }

        if (YoastRedirects::isAvailable()) {
            return YoastRedirects::class;
        }

        return null;
    }

    /**
     * @param  class-string<SafeRedirectManager|Redirection|YoastRedirects>  $provider
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function handleList(string $provider, array $input): array
    {
        $perPage = max(5, min(200, (int) ($input['per_page'] ?? 50)));
        $page = max(1, (int) ($input['page'] ?? 1));

        return $provider::list($perPage, $page) + ['page' => $page, 'per_page' => $perPage];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function handleCreate(string $provider, array $input): array|WP_Error
    {
        $from = (string) ($input['from'] ?? '');
        $to = (string) ($input['to'] ?? '');
        $statusCode = (int) ($input['status_code'] ?? 301);
        $allowsEmptyTarget = $statusCode === 410 && $provider !== YoastRedirects::class;
        $isYoastPostId = $provider === YoastRedirects::class && ctype_digit($from);

        if ($from === '' || ($to === '' && ! $allowsEmptyTarget)) {
            return new WP_Error('missing_fields', 'Both "from" and "to" are required.');
        }

        if (self::hasControlChars($from) || ($to !== '' && self::hasControlChars($to))) {
            return new WP_Error('invalid_redirect', 'Redirect paths and URLs must not contain control characters.');
        }

        if (! $isYoastPostId && ! self::isSafeRelativePath($from)) {
            return new WP_Error('invalid_from', $provider === YoastRedirects::class
                ? '"from" must be a relative path (e.g. /old-page) or a post ID.'
                : '"from" must be a relative path (e.g. /old-page).');
        }

        if (! $isYoastPostId && str_contains($from, '*')) {
            return new WP_Error('invalid_from', 'Wildcard "*" is not allowed in redirect source paths.');
        }

        if (! $isYoastPostId && self::hasDotSegments($from)) {
            return new WP_Error('invalid_from', 'Dot segments ("." or "..") are not allowed in redirect source paths.');
        }

        if (! $isYoastPostId && self::isReservedSource($from)) {
            return new WP_Error('reserved_from', sprintf('Refusing to redirect reserved site path "%s".', $from));
        }

        if ($to !== '' && ! self::isSafeTarget($to)) {
            return new WP_Error('invalid_to', '"to" must be a relative path or an http/https URL.');
        }

        $result = $provider::create($from, $to, $input);
        if (is_wp_error($result)) {
            return $result;
        }

        // Each provider returns provider-aware undo data under `_undo_data`;
        // peel it off so it never reaches the LLM, then attach the undo envelope.
        $undo = $result['_undo_data'] ?? null;
        unset($result['_undo_data']);

        if (is_array($undo)) {
            return $this->reversible($result, 'restore-redirect', $undo, 'Remove the created redirect');
        }

        return $result;
    }

    /**
     * Accept a single-slash relative path or an http/https URL (rejecting
     * protocol-relative `//host`, backslashes, control chars, and non-http
     * schemes such as `javascript:` or `data:`).
     */
    public static function isSafeTarget(string $to): bool
    {
        if ($to === '' || self::hasControlChars($to) || str_contains($to, '\\')) {
            return false;
        }
        if (self::isSafeRelativePath($to)) {
            return true;
        }

        $scheme = strtolower((string) wp_parse_url($to, PHP_URL_SCHEME));
        $host = (string) wp_parse_url($to, PHP_URL_HOST);

        return in_array($scheme, ['http', 'https'], true)
            && $host !== ''
            && filter_var($to, FILTER_VALIDATE_URL) !== false;
    }

    private static function isSafeRelativePath(string $path): bool
    {
        return preg_match('#^/(?![/\\\\])#', $path) === 1 && ! str_contains($path, '\\');
    }

    private static function hasControlChars(string $value): bool
    {
        return preg_match('/[\x00-\x1F\x7F]/', $value) === 1;
    }

    private static function normalizeSourcePath(string $from): string
    {
        $path = wp_parse_url($from, PHP_URL_PATH);
        $path = is_string($path) ? $path : $from;
        for ($i = 0; $i < 3; $i++) {
            $decoded = rawurldecode($path);
            if ($decoded === $path) {
                break;
            }
            $path = $decoded;
        }
        $path = str_replace('\\', '/', $path);
        $path = preg_replace('#/+#', '/', $path) ?? $path;

        return strtolower(rtrim($path, '/'));
    }

    private static function hasDotSegments(string $from): bool
    {
        $normalized = self::normalizeSourcePath($from);

        return preg_match('#(^|/)\.\.?(/|$)#', $normalized) === 1;
    }

    private static function isReservedSource(string $from): bool
    {
        $normalized = self::normalizeSourcePath($from);
        if ($normalized === '') {
            return true;
        }

        $reserved = [
            '/wp-admin',
            '/wp-login.php',
            '/wp-json',
        ];

        // Dynamically include this site's admin, login, and REST paths so
        // Bedrock (/wp/wp-admin, /wp/wp-login.php) and custom REST prefixes
        // are protected too.
        foreach ([admin_url(), wp_login_url(), rest_url()] as $url) {
            $urlPath = wp_parse_url((string) $url, PHP_URL_PATH);
            if (is_string($urlPath) && $urlPath !== '') {
                $clean = strtolower(rtrim((string) preg_replace('#/+#', '/', $urlPath), '/'));
                if ($clean !== '') {
                    $reserved[] = $clean;
                }
            }
        }

        foreach (array_unique($reserved) as $prefix) {
            if ($normalized === $prefix || str_starts_with($normalized, $prefix.'/')) {
                return true;
            }
        }

        return false;
    }
}
