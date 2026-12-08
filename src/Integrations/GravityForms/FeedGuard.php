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

    private const SECRET_QUERY_PATTERN = '/(?:^|[-_])(token|key|secret|password|passwd|pwd|auth|signature|sig|credential|bearer)(?:$|[-_])|api[-_]?key|access[-_]?token|auth[-_]?token|client[-_]?secret|private[-_]?key/i';

    private const SECRET_KEY_PATTERN = '/(?:^|[-_])(secret|token|password|passwd|pwd|api[-_]?key|private[-_]?key|access[-_]?key|client[-_]?secret|auth[-_]?token|bearer|credential|signature|signing[-_]?key)(?:$|[-_])|api[-_]?key|access[-_]?token|client[-_]?secret|private[-_]?key|secret[-_]?key/i';

    private const WEBHOOK_GUARD_MARKER = '_gds_mcp_guarded_webhook';

    private static bool $hooksRegistered = false;

    /**
     * Hook Gravity Forms Webhooks execution so every outbound webhook request
     * (including redirects and DNS resolution at fire time) passes through
     * PublicUrlGuard::guard().
     */
    public static function register(): void
    {
        if (self::$hooksRegistered) {
            return;
        }
        self::$hooksRegistered = true;

        add_filter('gform_webhooks_request_args', [self::class, 'tagWebhookRequest'], 10, 4);
        add_filter('pre_http_request', [self::class, 'guardWebhookHttpRequest'], 5, 3);
    }

    /**
     * Mark outbound GF Webhook HTTP requests so {@see guardWebhookHttpRequest()}
     * executes them inside PublicUrlGuard::guard().
     *
     * @param  array<string, mixed>  $requestArgs
     * @param  array<string, mixed>  $feed
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $form
     * @return array<string, mixed>
     */
    public static function tagWebhookRequest(array $requestArgs, array $feed = [], array $entry = [], array $form = []): array
    {
        if (! apply_filters('gds-mcp/guard_webhook_requests', true, $feed, $entry, $form)) {
            return $requestArgs;
        }

        $requestArgs[self::WEBHOOK_GUARD_MARKER] = true;

        return $requestArgs;
    }

    /**
     * Intercept marked GF Webhook requests and run them through
     * PublicUrlGuard::guard() + wp_safe_remote_request() so DNS rebinding or
     * open redirects on the target cannot reach internal addresses.
     *
     * @param  array<string, mixed>  $parsedArgs
     */
    public static function guardWebhookHttpRequest(mixed $pre, array $parsedArgs, string $url): mixed
    {
        if ($pre !== false || empty($parsedArgs[self::WEBHOOK_GUARD_MARKER])) {
            return $pre;
        }

        unset($parsedArgs[self::WEBHOOK_GUARD_MARKER]);
        $parsedArgs['redirection'] = min(3, max(0, (int) ($parsedArgs['redirection'] ?? 3)));

        $response = PublicUrlGuard::guard(
            static fn () => wp_safe_remote_request($url, $parsedArgs)
        );

        return is_wp_error($response) ? PublicUrlGuard::refusal($response) : $response;
    }

    /**
     * Guard high-risk feed writes before persisting via GFAPI.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function validateWrite(string $addonSlug, array $meta): ?WP_Error
    {
        $addonSlug = trim($addonSlug);
        if ($addonSlug === '' || preg_match('/^[a-z0-9_-]+$/i', $addonSlug) !== 1) {
            return new WP_Error(
                'invalid_addon_slug',
                'addon_slug must contain only letters, numbers, hyphens, and underscores.',
                ['status' => 400]
            );
        }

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
        $addonSlug = trim($addonSlug);

        return method_exists('GFAPI', 'encrypt_feed_meta')
            ? (array) \GFAPI::encrypt_feed_meta($meta, $addonSlug)
            : $meta;
    }

    /**
     * Redact top-level add-on secrets, nested webhook auth headers/body values,
     * heuristic secret keys, and URL credentials before returning a feed.
     *
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>
     */
    public static function mask(array $feed): array
    {
        $masked = [];
        if (isset($feed['meta']) && is_array($feed['meta'])) {
            $explicitKeys = array_flip(self::secretFields((string) ($feed['addon_slug'] ?? '')));

            foreach ($feed['meta'] as $key => $value) {
                $keyStr = (string) $key;

                if ($keyStr === 'requestHeaders' && is_array($value)) {
                    [$feed['meta'][$key], $headerMasked] = self::maskKeyValueRows($value);
                    if ($headerMasked) {
                        $masked[] = 'requestHeaders';
                    }

                    continue;
                }

                if ($keyStr === 'fieldValues' && is_array($value)) {
                    [$feed['meta'][$key], $fieldMasked] = self::maskKeyValueRows($value);
                    if ($fieldMasked) {
                        $masked[] = 'fieldValues';
                    }

                    continue;
                }

                if ($keyStr === 'requestURL' && is_string($value) && $value !== '') {
                    $redacted = self::redactUrlSecrets($value);
                    if ($redacted !== $value) {
                        $feed['meta'][$key] = $redacted;
                        $masked[] = 'requestURL';
                    }

                    continue;
                }

                if ((isset($explicitKeys[$keyStr]) || self::isHeuristicSecretKey($keyStr)) && $value !== '' && $value !== null && ! is_array($value)) {
                    $feed['meta'][$key] = self::MASK;
                    $masked[] = $keyStr;

                    continue;
                }

                if (is_array($value)) {
                    [$feed['meta'][$key], $nestedMasked] = self::maskNested($value);
                    if ($nestedMasked) {
                        $masked[] = $keyStr;
                    }
                }
            }
        }
        $feed['masked'] = array_values(array_unique($masked));

        return $feed;
    }

    /**
     * Merge incoming update meta into existing stored meta while preserving any
     * top-level secret, nested secret, webhook auth header/fieldValue, or
     * redacted URL sent back masked.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    public static function mergeMeta(array $existing, array $incoming, string $addonSlug = ''): array
    {
        $addonSlug = trim($addonSlug);

        foreach (['requestHeaders', 'fieldValues'] as $rowKey) {
            if (isset($incoming[$rowKey]) && is_array($incoming[$rowKey])
                && isset($existing[$rowKey]) && is_array($existing[$rowKey])) {
                $incoming[$rowKey] = self::restoreMaskedKeyValueRows($existing[$rowKey], $incoming[$rowKey]);
            }
        }

        if (isset($incoming['requestURL']) && is_string($incoming['requestURL'])
            && str_contains($incoming['requestURL'], self::MASK)
            && isset($existing['requestURL']) && is_string($existing['requestURL'])) {
            $incoming['requestURL'] = self::restoreUrlSecrets($existing['requestURL'], $incoming['requestURL']);
        }

        foreach ($incoming as $key => $value) {
            if (in_array((string) $key, ['requestHeaders', 'fieldValues'], true)) {
                continue;
            }
            if (is_array($value) && isset($existing[$key]) && is_array($existing[$key])) {
                $incoming[$key] = self::restoreNestedMasks($existing[$key], $value);
            }
        }

        return array_merge($existing, self::stripMasks($incoming, $addonSlug));
    }

    /**
     * Remove placeholder mask values from secret fields (and webhook auth
     * headers/fieldValues) so a masked secret is never stored verbatim, without
     * altering ordinary non-secret fields.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    public static function stripMasks(array $meta, string $addonSlug = ''): array
    {
        $addonSlug = trim($addonSlug);
        $secretKeys = $addonSlug !== '' ? array_flip(self::secretFields($addonSlug)) : null;
        $filtered = [];

        foreach ($meta as $key => $value) {
            $keyStr = (string) $key;
            $isSecretKey = $secretKeys === null || isset($secretKeys[$keyStr]) || self::isHeuristicSecretKey($keyStr);

            if ($isSecretKey && $value === self::MASK) {
                continue;
            }

            if (in_array($keyStr, ['requestHeaders', 'fieldValues'], true) && is_array($value)) {
                foreach ($value as $i => $row) {
                    if (is_array($row) && ($row['value'] ?? null) === self::MASK) {
                        $value[$i]['value'] = '';
                    }
                }
                $filtered[$key] = $value;

                continue;
            }

            if (is_array($value)) {
                $filtered[$key] = self::stripNestedMasks($value);

                continue;
            }

            $filtered[$key] = $value;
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
        $addonSlug = trim($addonSlug);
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

    private static function isHeuristicSecretKey(string $key): bool
    {
        return $key !== '' && preg_match(self::SECRET_KEY_PATTERN, $key) === 1;
    }

    /**
     * Recursively mask values whose associative key looks like a secret.
     *
     * @param  array<int|string, mixed>  $data
     * @return array{0: array<int|string, mixed>, 1: bool}
     */
    private static function maskNested(array $data): array
    {
        $changed = false;
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isHeuristicSecretKey($key) && $value !== '' && $value !== null && ! is_array($value)) {
                $data[$key] = self::MASK;
                $changed = true;

                continue;
            }
            if (is_array($value)) {
                [$data[$key], $childChanged] = self::maskNested($value);
                if ($childChanged) {
                    $changed = true;
                }
            }
        }

        return [$data, $changed];
    }

    /**
     * @param  array<int|string, mixed>  $existing
     * @param  array<int|string, mixed>  $incoming
     * @return array<int|string, mixed>
     */
    private static function restoreNestedMasks(array $existing, array $incoming): array
    {
        foreach ($incoming as $key => $value) {
            if ($value === self::MASK && is_string($key) && self::isHeuristicSecretKey($key) && array_key_exists($key, $existing)) {
                $incoming[$key] = $existing[$key];

                continue;
            }
            if (is_array($value) && isset($existing[$key]) && is_array($existing[$key])) {
                $incoming[$key] = self::restoreNestedMasks($existing[$key], $value);
            }
        }

        return $incoming;
    }

    /**
     * @param  array<int|string, mixed>  $data
     * @return array<int|string, mixed>
     */
    private static function stripNestedMasks(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && self::isHeuristicSecretKey($key) && $value === self::MASK) {
                continue;
            }
            $out[$key] = is_array($value) ? self::stripNestedMasks($value) : $value;
        }

        return $out;
    }

    /**
     * @param  array<int|string, mixed>  $rows
     * @return array{0: array<int|string, mixed>, 1: bool}
     */
    private static function maskKeyValueRows(array $rows): array
    {
        $changed = false;
        foreach ($rows as $i => $row) {
            if (! is_array($row) || ! isset($row['value']) || $row['value'] === '') {
                continue;
            }
            $name = self::headerName($row);
            if ($name !== '' && (preg_match(self::SECRET_HEADER_PATTERN, $name) === 1 || self::isHeuristicSecretKey($name))) {
                $rows[$i]['value'] = self::MASK;
                $changed = true;
            }
        }

        return [$rows, $changed];
    }

    /**
     * Match masked header/fieldValue rows by case-insensitive key name rather
     * than positional index so reordering or adding/removing rows never wipes
     * stored secrets.
     *
     * @param  array<int|string, mixed>  $existing
     * @param  array<int|string, mixed>  $incoming
     * @return array<int|string, mixed>
     */
    private static function restoreMaskedKeyValueRows(array $existing, array $incoming): array
    {
        $byName = [];
        foreach ($existing as $row) {
            if (! is_array($row) || ! isset($row['value'])) {
                continue;
            }
            $name = strtolower(trim(self::headerName($row)));
            if ($name !== '') {
                $byName[$name][] = $row['value'];
            }
        }

        foreach ($incoming as $i => $row) {
            if (! is_array($row) || ($row['value'] ?? null) !== self::MASK) {
                continue;
            }
            $name = strtolower(trim(self::headerName($row)));
            if ($name !== '' && ! empty($byName[$name])) {
                $incoming[$i]['value'] = array_shift($byName[$name]);
            } else {
                $incoming[$i]['value'] = '';
            }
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

    /**
     * Restore masked userinfo and query parameter secrets when a caller edits
     * part of a webhook requestURL without changing the masked secret pieces.
     */
    private static function restoreUrlSecrets(string $existingUrl, string $incomingUrl): string
    {
        if ($incomingUrl === self::redactUrlSecrets($existingUrl)) {
            return $existingUrl;
        }

        $old = wp_parse_url($existingUrl);
        $new = wp_parse_url($incomingUrl);
        if (! is_array($old) || ! is_array($new)) {
            return $incomingUrl;
        }

        $user = $new['user'] ?? null;
        $pass = $new['pass'] ?? null;
        if ($user === self::MASK) {
            $user = $old['user'] ?? null;
        }
        if ($pass === self::MASK) {
            $pass = $old['pass'] ?? null;
        }

        $query = $new['query'] ?? null;
        if (is_string($query) && $query !== '' && str_contains($query, self::MASK)) {
            parse_str((string) ($old['query'] ?? ''), $oldParams);
            parse_str($query, $newParams);
            foreach ($newParams as $k => $v) {
                if ($v === self::MASK) {
                    if (array_key_exists($k, $oldParams)) {
                        $newParams[$k] = $oldParams[$k];
                    } else {
                        unset($newParams[$k]);
                    }
                }
            }
            $query = http_build_query($newParams, '', '&', PHP_QUERY_RFC3986);
        }

        $out = isset($new['scheme']) ? $new['scheme'].'://' : '';
        if ($user !== null) {
            $out .= $user.($pass !== null ? ':'.$pass : '').'@';
        }

        return $out
            .($new['host'] ?? '')
            .(isset($new['port']) ? ':'.$new['port'] : '')
            .($new['path'] ?? '')
            .(is_string($query) && $query !== '' ? '?'.$query : '')
            .(isset($new['fragment']) ? '#'.$new['fragment'] : '');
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
