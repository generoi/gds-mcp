<?php

namespace GeneroWP\MCP\Integrations\GravityForms;

use GeneroWP\MCP\Http\PublicUrlGuard;
use WP_Error;

/**
 * Secret redaction and safety validation for Gravity Forms add-on feeds.
 *
 * Keeps API keys, webhook auth headers, and URL credentials out of tool
 * responses while preserving them when callers send read-back meta to
 * `gds/feeds-update`, and blocks high-risk feed configurations (User
 * Registration role escalation, internal webhook SSRF).
 */
final class FeedGuard
{
    public const MASK = '********';

    private const SECRET_HEADER_PATTERN = '/(authorization|api[-_]?key|token|secret|cookie|password|auth)/i';

    private const SECRET_QUERY_PATTERN = '/^(token|key|api[-_]?key|secret|password|auth|access_token)$/i';

    /**
     * Guard high-risk feed writes before persisting via GFAPI.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function validateWrite(string $addonSlug, array $meta): ?WP_Error
    {
        if (strtolower($addonSlug) === 'gravityformsuserregistration'
            && ! apply_filters('gds-mcp/allow_user_registration_feeds', false)) {
            return new WP_Error(
                'forbidden_addon',
                'Creating or modifying Gravity Forms User Registration feeds is disabled via MCP because they control WordPress user roles.',
                ['status' => 403]
            );
        }

        $url = isset($meta['requestURL']) && is_string($meta['requestURL']) ? trim($meta['requestURL']) : '';
        if ($url !== '') {
            if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https') {
                return new WP_Error('invalid_webhook_url', 'Webhook requestURL must use https.', ['status' => 400]);
            }
            if ($refusal = PublicUrlGuard::urlError($url)) {
                return new WP_Error('ssrf_blocked', $refusal, ['status' => 403]);
            }
        }

        return null;
    }

    /**
     * Re-encrypt secret settings before writing feed meta into an undo snapshot.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function sealMeta(array $meta, string $addonSlug): array
    {
        return method_exists('GFAPI', 'encrypt_feed_meta')
            ? (array) \GFAPI::encrypt_feed_meta($meta, $addonSlug)
            : $meta;
    }

    /**
     * Redact top-level add-on secrets, nested webhook auth headers, and URL
     * credentials before returning a feed to the caller.
     *
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>
     */
    public static function mask(array $feed): array
    {
        $masked = [];
        if (isset($feed['meta']) && is_array($feed['meta'])) {
            foreach (self::secretFields((string) ($feed['addon_slug'] ?? '')) as $key) {
                if (isset($feed['meta'][$key]) && $feed['meta'][$key] !== '') {
                    $feed['meta'][$key] = self::MASK;
                    $masked[] = $key;
                }
            }

            if (isset($feed['meta']['requestHeaders']) && is_array($feed['meta']['requestHeaders'])) {
                [$feed['meta']['requestHeaders'], $headerMasked] = self::maskHeaders($feed['meta']['requestHeaders']);
                if ($headerMasked) {
                    $masked[] = 'requestHeaders';
                }
            }

            if (isset($feed['meta']['requestURL']) && is_string($feed['meta']['requestURL']) && $feed['meta']['requestURL'] !== '') {
                $redacted = self::redactUrlSecrets($feed['meta']['requestURL']);
                if ($redacted !== $feed['meta']['requestURL']) {
                    $feed['meta']['requestURL'] = $redacted;
                    $masked[] = 'requestURL';
                }
            }
        }
        $feed['masked'] = array_values(array_unique($masked));

        return $feed;
    }

    /**
     * Merge incoming update meta into existing stored meta while preserving any
     * top-level secret, webhook auth header, or redacted URL sent back masked.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    public static function mergeMeta(array $existing, array $incoming, string $addonSlug = ''): array
    {
        if (isset($incoming['requestHeaders']) && is_array($incoming['requestHeaders'])
            && isset($existing['requestHeaders']) && is_array($existing['requestHeaders'])) {
            $incoming['requestHeaders'] = self::restoreMaskedHeaders($existing['requestHeaders'], $incoming['requestHeaders']);
        }

        if (isset($incoming['requestURL']) && is_string($incoming['requestURL'])
            && str_contains($incoming['requestURL'], self::MASK)
            && isset($existing['requestURL']) && is_string($existing['requestURL'])
            && $incoming['requestURL'] === self::redactUrlSecrets($existing['requestURL'])) {
            $incoming['requestURL'] = $existing['requestURL'];
        }

        return array_merge($existing, self::stripMasks($incoming, $addonSlug));
    }

    /**
     * Remove placeholder mask values from secret fields (and webhook auth
     * headers) so a masked secret is never stored verbatim, without altering
     * ordinary non-secret fields.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function stripMasks(array $meta, string $addonSlug = ''): array
    {
        $secretKeys = $addonSlug !== '' ? array_flip(self::secretFields($addonSlug)) : null;
        $filtered = [];
        foreach ($meta as $key => $value) {
            $isSecretKey = $secretKeys === null || isset($secretKeys[(string) $key]);
            if ($isSecretKey && $value === self::MASK) {
                continue;
            }
            $filtered[$key] = $value;
        }
        if (isset($filtered['requestHeaders']) && is_array($filtered['requestHeaders'])) {
            foreach ($filtered['requestHeaders'] as $i => $row) {
                if (is_array($row) && ($row['value'] ?? null) === self::MASK) {
                    $filtered['requestHeaders'][$i]['value'] = '';
                }
            }
        }

        return $filtered;
    }

    /**
     * Meta keys an add-on encrypts, plus any added by `gds-mcp/feed_secret_fields`.
     *
     * @return list<string>
     */
    private static function secretFields(string $addonSlug): array
    {
        $fields = [];
        if (! class_exists('GFAddOn') && class_exists('GFCommon')) {
            require_once \GFCommon::get_base_path().'/includes/addon/class-gf-addon.php';
        }
        if (class_exists('GFAddOn')) {
            $addon = \GFAddOn::get_addon_by_slug($addonSlug);
            if (is_object($addon) && method_exists($addon, 'get_fields_to_encrypt')) {
                $fields = (array) $addon->get_fields_to_encrypt();
            }
        }

        /**
         * @param  string[]  $fields
         * @param  string  $addonSlug
         */
        $fields = (array) apply_filters('gds-mcp/feed_secret_fields', $fields, $addonSlug);

        return array_values(array_unique(array_map('strval', $fields)));
    }

    /**
     * @param  array<int|string, mixed>  $headers
     * @return array{0: array<int|string, mixed>, 1: bool}
     */
    private static function maskHeaders(array $headers): array
    {
        $changed = false;
        foreach ($headers as $i => $row) {
            if (! is_array($row) || ! isset($row['value']) || $row['value'] === '') {
                continue;
            }
            $name = self::headerName($row);
            if ($name !== '' && preg_match(self::SECRET_HEADER_PATTERN, $name) === 1) {
                $headers[$i]['value'] = self::MASK;
                $changed = true;
            }
        }

        return [$headers, $changed];
    }

    /**
     * @param  array<int|string, mixed>  $existing
     * @param  array<int|string, mixed>  $incoming
     * @return array<int|string, mixed>
     */
    private static function restoreMaskedHeaders(array $existing, array $incoming): array
    {
        foreach ($incoming as $i => $row) {
            if (! is_array($row) || ($row['value'] ?? null) !== self::MASK) {
                continue;
            }
            $prev = $existing[$i] ?? null;
            $incoming[$i]['value'] = is_array($prev) && isset($prev['value']) && self::headerName($prev) === self::headerName($row)
                ? $prev['value']
                : '';
        }

        return $incoming;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function headerName(array $row): string
    {
        $key = (string) ($row['key'] ?? '');

        return $key === 'gf_custom' ? (string) ($row['custom_key'] ?? '') : $key;
    }

    private static function redactUrlSecrets(string $url): string
    {
        $parts = wp_parse_url($url);
        if (! is_array($parts)) {
            return $url;
        }

        $changed = false;
        $user = $parts['user'] ?? null;
        $pass = $parts['pass'] ?? null;
        if ($user !== null || $pass !== null) {
            $user = self::MASK;
            $pass = $pass !== null ? self::MASK : null;
            $changed = true;
        }

        $query = $parts['query'] ?? null;
        if (is_string($query) && $query !== '') {
            parse_str($query, $params);
            $queryChanged = false;
            foreach ($params as $k => $v) {
                if (is_string($k) && preg_match(self::SECRET_QUERY_PATTERN, $k) === 1 && $v !== '') {
                    $params[$k] = self::MASK;
                    $queryChanged = true;
                }
            }
            if ($queryChanged) {
                // Keep literal MASK characters unencoded so callers see `********`
                // and mergeMeta() detects masked URLs sent back unchanged.
                $query = str_replace(
                    rawurlencode(self::MASK),
                    self::MASK,
                    http_build_query($params, '', '&', PHP_QUERY_RFC3986)
                );
                $changed = true;
            }
        }

        if (! $changed) {
            return $url;
        }

        $out = isset($parts['scheme']) ? $parts['scheme'].'://' : '';
        if ($user !== null) {
            $out .= $user.($pass !== null ? ':'.$pass : '').'@';
        }

        return $out
            .($parts['host'] ?? '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '')
            .(is_string($query) && $query !== '' ? '?'.$query : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');
    }
}
