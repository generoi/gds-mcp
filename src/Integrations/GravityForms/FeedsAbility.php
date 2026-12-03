<?php

namespace GeneroWP\MCP\Integrations\GravityForms;

use GeneroWP\MCP\Abilities\HelpAbility;
use GeneroWP\MCP\Http\PublicUrlGuard;
use GeneroWP\MCP\Undo\RestoreSnapshot;
use GeneroWP\MCP\Undo\Reversible;
use WP_Error;

/**
 * Abilities for managing Gravity Forms addon feeds (ActiveCampaign, Webhooks, etc.).
 *
 * All methods use GFAPI directly. Feeds live in {$wpdb->prefix}gf_addon_feed
 * with a single JSON `meta` column whose shape is addon-specific.
 */
final class FeedsAbility
{
    use Reversible;

    /**
     * What a secret feed setting reads as. Sent back unchanged to
     * feeds-create/update, it keeps the stored value.
     */
    public const MASK = '********';

    private const MASKED_SCHEMA = [
        'type' => 'array',
        'items' => ['type' => 'string'],
        'description' => 'Meta keys whose value is a secret (an API key or the like) and reads as "'.self::MASK.'". Send that mask back unchanged to keep the stored value.',
    ];

    public static function register(): void
    {
        $instance = new self;

        HelpAbility::registerAbility('gds/feeds-list', [
            'label' => 'List Form Feeds',
            'description' => 'List Gravity Forms addon feeds (e.g. ActiveCampaign, Webhooks). Optionally filter by form_id, addon_slug, or is_active.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'form_id' => ['type' => 'integer', 'description' => 'Limit to feeds belonging to this form.'],
                    'addon_slug' => ['type' => 'string', 'description' => 'Limit to feeds for this addon (e.g. gravityformsactivecampaign, gravityformswebhooks).'],
                    'is_active' => ['type' => ['boolean', 'null'], 'description' => 'Filter by active state. Omit or null to include both.'],
                ],
                'additionalProperties' => true,
            ],
            'output_schema' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['masked' => self::MASKED_SCHEMA], 'additionalProperties' => true]],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'listFeeds'],
            'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/feeds-read', [
            'label' => 'Read Form Feed',
            'description' => 'Read a single Gravity Forms feed by id.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => 'The feed ID.']],
                'required' => ['id'],
                'additionalProperties' => true,
            ],
            'output_schema' => ['type' => 'object', 'properties' => ['masked' => self::MASKED_SCHEMA], 'additionalProperties' => true],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'readFeed'],
            'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/feeds-create', [
            'label' => 'Create Form Feed',
            'description' => 'Create a new addon feed for a form. Supply form_id, addon_slug, and the addon-specific meta payload.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'form_id' => ['type' => 'integer', 'description' => 'The form this feed belongs to.'],
                    'addon_slug' => ['type' => 'string', 'description' => 'The addon slug (e.g. gravityformsactivecampaign, gravityformswebhooks).'],
                    'meta' => ['type' => 'object', 'description' => 'Addon-specific feed configuration. A secret setting given as "'.self::MASK.'" is left unset.', 'additionalProperties' => true],
                    'is_active' => ['type' => 'boolean', 'description' => 'Whether the feed is active. Defaults to true.'],
                    'feed_order' => ['type' => 'integer', 'description' => 'Execution order among feeds for the same form.'],
                ],
                'required' => ['form_id', 'addon_slug', 'meta'],
                'additionalProperties' => true,
            ],
            'output_schema' => ['type' => 'object', 'additionalProperties' => true],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'createFeed'],
            'meta' => ['annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false]],
        ]);

        HelpAbility::registerAbility('gds/feeds-update', [
            'label' => 'Update Form Feed',
            'description' => 'Update an existing addon feed. Supply id plus any of meta, is_active, feed_order, form_id. Meta keys you send replace those keys; the others keep their values.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => 'The feed ID to update.'],
                    'meta' => ['type' => 'object', 'description' => 'Meta keys to change, merged into the existing meta by top-level key. A secret setting sent back as "'.self::MASK.'" keeps its stored value.', 'additionalProperties' => true],
                    'is_active' => ['type' => 'boolean'],
                    'feed_order' => ['type' => 'integer'],
                    'form_id' => ['type' => 'integer', 'description' => 'Move the feed to a different form.'],
                ],
                'required' => ['id'],
                'additionalProperties' => true,
            ],
            'output_schema' => ['type' => 'object', 'additionalProperties' => true],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'updateFeed'],
            'meta' => ['annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/feeds-delete', [
            'label' => 'Delete Form Feed',
            'description' => 'Delete a Gravity Forms feed by id.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => ['id' => ['type' => 'integer', 'description' => 'The feed ID to delete.']],
                'required' => ['id'],
                'additionalProperties' => true,
            ],
            'output_schema' => ['type' => 'object', 'additionalProperties' => true],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'deleteFeed'],
            'meta' => ['annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/feeds-duplicate', [
            'label' => 'Duplicate Form Feed',
            'description' => 'Copy an existing feed onto one or more target forms. Preserves meta and addon_slug; generates a new feed id per target.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer', 'description' => 'The source feed ID.'],
                    'target_form_ids' => [
                        'type' => 'array',
                        'items' => ['type' => 'integer'],
                        'description' => 'One or more form IDs to copy the feed onto.',
                    ],
                ],
                'required' => ['id', 'target_form_ids'],
                'additionalProperties' => true,
            ],
            'output_schema' => ['type' => 'object', 'additionalProperties' => true],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'duplicateFeed'],
            'meta' => ['annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false]],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>|WP_Error
     */
    public function listFeeds(mixed $input = []): array|WP_Error
    {
        if (! class_exists('GFAPI')) {
            return new WP_Error('gf_not_available', 'Gravity Forms is not active.');
        }

        $input = (array) ($input ?? []);
        $formId = isset($input['form_id']) ? (int) $input['form_id'] : null;
        $addonSlug = $input['addon_slug'] ?? null;
        // is_active defaults to null (include both) instead of GFAPI's default of true.
        $isActive = array_key_exists('is_active', $input) ? $input['is_active'] : null;

        $feeds = \GFAPI::get_feeds(null, $formId, $addonSlug, $isActive);

        // get_feeds returns WP_Error('not_found') on empty result — treat that as [].
        if (is_wp_error($feeds)) {
            if ($feeds->get_error_code() === 'not_found') {
                return [];
            }

            return $feeds;
        }

        return array_map([self::class, 'masked'], json_decode(json_encode($feeds), true) ?: []);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function readFeed(mixed $input = []): array|WP_Error
    {
        if (! class_exists('GFAPI')) {
            return new WP_Error('gf_not_available', 'Gravity Forms is not active.');
        }

        $input = (array) ($input ?? []);
        $id = (int) ($input['id'] ?? 0);

        if (! $id) {
            return new WP_Error('missing_id', 'Feed id is required.');
        }

        $feed = \GFAPI::get_feed($id);
        if (is_wp_error($feed)) {
            return $feed;
        }
        if (! $feed) {
            return new WP_Error('feed_not_found', "Feed {$id} not found.");
        }

        return self::masked(json_decode(json_encode($feed), true) ?: []);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function createFeed(mixed $input = []): array|WP_Error
    {
        if (! class_exists('GFAPI')) {
            return new WP_Error('gf_not_available', 'Gravity Forms is not active.');
        }

        $input = json_decode(json_encode($input ?? []), true) ?: [];
        $formId = (int) ($input['form_id'] ?? 0);
        $addonSlug = (string) ($input['addon_slug'] ?? '');
        $meta = $input['meta'] ?? [];

        if (! $formId) {
            return new WP_Error('missing_form_id', 'form_id is required.');
        }
        if ($addonSlug === '') {
            return new WP_Error('missing_addon_slug', 'addon_slug is required.');
        }
        if (! is_array($meta)) {
            return new WP_Error('invalid_meta', 'meta must be an object/array.');
        }

        if ($error = self::validateFeedWrite($addonSlug, $meta)) {
            return $error;
        }

        $result = \GFAPI::add_feed($formId, self::withoutMask($meta), $addonSlug);
        if (is_wp_error($result)) {
            return $result;
        }

        $feedId = (int) $result;

        // Apply optional is_active/feed_order via update_feed_property.
        if (array_key_exists('is_active', $input)) {
            \GFAPI::update_feed_property($feedId, 'is_active', (bool) $input['is_active'] ? 1 : 0);
        }
        if (array_key_exists('feed_order', $input)) {
            \GFAPI::update_feed_property($feedId, 'feed_order', (int) $input['feed_order']);
        }

        $saved = \GFAPI::get_feed($feedId);
        if (is_wp_error($saved)) {
            return $saved;
        }

        $result = self::masked(json_decode(json_encode($saved), true) ?: []);

        return $this->reversible($result, 'delete-feed', ['feed_id' => $feedId], 'Delete the created feed');
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function updateFeed(mixed $input = []): array|WP_Error
    {
        if (! class_exists('GFAPI')) {
            return new WP_Error('gf_not_available', 'Gravity Forms is not active.');
        }

        $input = json_decode(json_encode($input ?? []), true) ?: [];
        $id = (int) ($input['id'] ?? 0);

        if (! $id) {
            return new WP_Error('missing_id', 'Feed id is required.');
        }

        $existing = \GFAPI::get_feed($id);
        if (is_wp_error($existing)) {
            return $existing;
        }
        if (! $existing) {
            return new WP_Error('feed_not_found', "Feed {$id} not found.");
        }

        // Capture the prior state before mutating so the change can be reverted.
        $undo = [
            'feed_id' => $id,
            'meta' => self::sealedMeta((array) $existing['meta'], (string) $existing['addon_slug']),
            'form_id' => (int) $existing['form_id'],
            'is_active' => (int) $existing['is_active'],
            'feed_order' => (int) $existing['feed_order'],
        ];

        if (array_key_exists('meta', $input)) {
            $meta = $input['meta'];
            if (! is_array($meta)) {
                return new WP_Error('invalid_meta', 'meta must be an object/array.');
            }
            $mergedMeta = self::mergeMeta((array) $existing['meta'], $meta);
            if ($error = self::validateFeedWrite((string) $existing['addon_slug'], $mergedMeta)) {
                return $error;
            }
            // GFAPI::update_feed's form_id arg is used to filter the lookup
            // ("feed X belonging to form Y") rather than as a new form_id —
            // passing the target form id to move a feed just makes the lookup
            // fail. Always update meta without form_id, then move separately.
            // update_feed() replaces the whole meta, so merge in what is kept.
            // A secret sent back as the mask keeps what is stored.
            $result = \GFAPI::update_feed($id, $mergedMeta);
            if (is_wp_error($result)) {
                return $result;
            }
        } elseif ($error = self::validateFeedWrite((string) $existing['addon_slug'], (array) $existing['meta'])) {
            return $error;
        }

        $properties = array_intersect_key([
            'form_id' => (int) ($input['form_id'] ?? 0),
            'is_active' => ! empty($input['is_active']) ? 1 : 0,
            'feed_order' => (int) ($input['feed_order'] ?? 0),
        ], $input);
        // A failed write puts back what was already changed, so the feed is
        // left as it was, or the error says it may not be.
        $failed = static function (WP_Error $error) use ($undo, $id): WP_Error {
            $restored = RestoreSnapshot::handle(null, ['kind' => 'restore-feed', 'data' => $undo]);
            $outcome = is_wp_error($restored)
                ? sprintf('Putting feed %d back also failed, so it may be partly changed: %s', $id, $restored->get_error_message())
                : 'Nothing was changed.';

            return new WP_Error($error->get_error_code(), $error->get_error_message().' '.$outcome, $error->get_error_data());
        };

        foreach ($properties as $property => $value) {
            $updated = \GFAPI::update_feed_property($id, $property, $value);
            if (is_wp_error($updated)) {
                return $failed($updated);
            }
        }

        $saved = \GFAPI::get_feed($id);
        if (is_wp_error($saved)) {
            return $saved;
        }
        // False from update_feed_property() is a failure before GF 3.0 and
        // an unchanged value since, so check what was stored.
        foreach ($properties as $property => $value) {
            if ((int) $saved[$property] !== $value) {
                return $failed(new WP_Error('update_failed', sprintf('Could not update %s of feed %d.', $property, $id)));
            }
        }

        $result = self::masked(json_decode(json_encode($saved), true) ?: []);

        return $this->reversible($result, 'restore-feed', $undo, 'Revert the feed changes');
    }

    /**
     * Feed meta for an undo snapshot, with the fields the add-on encrypts
     * (API keys and the like) encrypted again. GFAPI::get_feed() decrypts
     * them, and the snapshot is kept in gds-assistant's audit log. Restoring
     * goes through GFAPI::update_feed()/add_feed(), which leave a value that
     * is already encrypted as it is.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private static function sealedMeta(array $meta, string $addonSlug): array
    {
        return method_exists('GFAPI', 'encrypt_feed_meta')
            ? (array) \GFAPI::encrypt_feed_meta($meta, $addonSlug)
            : $meta;
    }

    /**
     * Meta keys of an add-on's secret settings: those Gravity Forms encrypts,
     * plus any the `gds-mcp/feed_secret_fields` filter adds.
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

    private const SECRET_HEADER_PATTERN = '/(authorization|api[-_]?key|token|secret|cookie|password|auth)/i';

    private const SECRET_QUERY_PATTERN = '/^(token|key|api[-_]?key|secret|password|auth|access_token)$/i';

    /**
     * Guard high-risk feed mutations:
     * - User Registration feeds can assign WordPress roles (including
     *   administrator) on anonymous form submission, so they are refused by
     *   default unless explicitly opted in via filter.
     * - Webhook `requestURL` targets must be public HTTPS URLs so a feed
     *   cannot be pointed at internal/cloud-metadata addresses (SSRF).
     *
     * @param  array<string, mixed>  $meta
     */
    private static function validateFeedWrite(string $addonSlug, array $meta): ?WP_Error
    {
        if (strtolower($addonSlug) === 'gravityformsuserregistration'
            && ! apply_filters('gds-mcp/allow_user_registration_feeds', false)) {
            return new WP_Error(
                'forbidden_addon',
                'Creating or modifying Gravity Forms User Registration feeds is disabled via MCP because they control WordPress user roles.',
                ['status' => 403]
            );
        }

        if (isset($meta['requestURL']) && is_string($meta['requestURL']) && trim($meta['requestURL']) !== '') {
            $url = trim($meta['requestURL']);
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
     * A feed as returned to the caller: secret settings that have a value
     * read as {@see self::MASK}, and `masked` lists their keys. The caller
     * may be a remote client; it has no use for an API key.
     *
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>
     */
    private static function masked(array $feed): array
    {
        $masked = [];
        if (isset($feed['meta']) && is_array($feed['meta'])) {
            foreach (self::secretFields((string) ($feed['addon_slug'] ?? '')) as $key) {
                if (isset($feed['meta'][$key]) && $feed['meta'][$key] !== '') {
                    $feed['meta'][$key] = self::MASK;
                    $masked[] = $key;
                }
            }

            // Gravity Forms Webhooks stores auth headers in nested rows
            // (`requestHeaders`) rather than top-level encrypted fields.
            if (isset($feed['meta']['requestHeaders']) && is_array($feed['meta']['requestHeaders'])) {
                $headerMasked = false;
                foreach ($feed['meta']['requestHeaders'] as $i => $row) {
                    if (! is_array($row) || ! isset($row['value']) || $row['value'] === '') {
                        continue;
                    }
                    if (self::isSecretHeaderRow($row)) {
                        $feed['meta']['requestHeaders'][$i]['value'] = self::MASK;
                        $headerMasked = true;
                    }
                }
                if ($headerMasked) {
                    $masked[] = 'requestHeaders';
                }
            }

            // Redact credentials or secret query parameters in webhook URLs.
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
     * Merge incoming update meta into existing stored meta while preserving
     * any top-level secrets, nested webhook auth headers, or redacted URL
     * secrets that the caller sent back masked.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $incoming
     * @return array<string, mixed>
     */
    private static function mergeMeta(array $existing, array $incoming): array
    {
        if (isset($incoming['requestHeaders']) && is_array($incoming['requestHeaders'])
            && isset($existing['requestHeaders']) && is_array($existing['requestHeaders'])) {
            foreach ($incoming['requestHeaders'] as $i => $row) {
                if (! is_array($row) || ($row['value'] ?? null) !== self::MASK) {
                    continue;
                }
                $prev = $existing['requestHeaders'][$i] ?? null;
                if (is_array($prev) && isset($prev['value'])
                    && self::headerRowName($prev) === self::headerRowName($row)) {
                    $incoming['requestHeaders'][$i]['value'] = $prev['value'];
                } else {
                    $incoming['requestHeaders'][$i]['value'] = '';
                }
            }
        }

        if (isset($incoming['requestURL']) && is_string($incoming['requestURL'])
            && str_contains($incoming['requestURL'], self::MASK)
            && isset($existing['requestURL']) && is_string($existing['requestURL'])
            && $incoming['requestURL'] === self::redactUrlSecrets($existing['requestURL'])) {
            $incoming['requestURL'] = $existing['requestURL'];
        }

        return array_merge($existing, self::withoutMask($incoming));
    }

    /**
     * Incoming meta without values that are the mask, so a secret read back
     * from feeds-read and sent unchanged is never written over.
     *
     * @param  array<string, mixed>  $meta
     * @return array<string, mixed>
     */
    private static function withoutMask(array $meta): array
    {
        $filtered = array_filter($meta, static fn ($value): bool => $value !== self::MASK);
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
     * @param  array<string, mixed>  $row
     */
    private static function headerRowName(array $row): string
    {
        $key = (string) ($row['key'] ?? '');
        if ($key === 'gf_custom') {
            return (string) ($row['custom_key'] ?? '');
        }

        return $key;
    }

    /**
     * @param  array<string, mixed>  $row
     */
    private static function isSecretHeaderRow(array $row): bool
    {
        $name = self::headerRowName($row);

        return $name !== '' && preg_match(self::SECRET_HEADER_PATTERN, $name) === 1;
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
                $query = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
                $changed = true;
            }
        }

        if (! $changed) {
            return $url;
        }

        $out = (isset($parts['scheme']) ? $parts['scheme'].'://' : '');
        if ($user !== null) {
            $out .= $user.($pass !== null ? ':'.$pass : '').'@';
        }
        $out .= ($parts['host'] ?? '')
            .(isset($parts['port']) ? ':'.$parts['port'] : '')
            .($parts['path'] ?? '')
            .(is_string($query) && $query !== '' ? '?'.$query : '')
            .(isset($parts['fragment']) ? '#'.$parts['fragment'] : '');

        return $out;
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function deleteFeed(mixed $input = []): array|WP_Error
    {
        if (! class_exists('GFAPI')) {
            return new WP_Error('gf_not_available', 'Gravity Forms is not active.');
        }

        $input = (array) ($input ?? []);
        $id = (int) ($input['id'] ?? 0);

        if (! $id) {
            return new WP_Error('missing_id', 'Feed id is required.');
        }

        // Capture the feed before deleting so it can be recreated. If the lookup
        // fails the delete still proceeds, but we won't attach an undo envelope.
        $feed = \GFAPI::get_feed($id);
        $undo = (! is_wp_error($feed) && is_array($feed)) ? [
            'feed_id' => $id,
            'form_id' => (int) $feed['form_id'],
            'addon_slug' => $feed['addon_slug'],
            'meta' => self::sealedMeta((array) $feed['meta'], (string) $feed['addon_slug']),
            'is_active' => (int) $feed['is_active'],
            'feed_order' => (int) $feed['feed_order'],
        ] : null;

        $result = \GFAPI::delete_feed($id);
        if (is_wp_error($result)) {
            return $result;
        }

        $output = ['deleted' => true, 'id' => $id];

        return $undo
            ? $this->reversible($output, 'recreate-feed', $undo, 'Restore the deleted feed')
            : $output;
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function duplicateFeed(mixed $input = []): array|WP_Error
    {
        if (! class_exists('GFAPI')) {
            return new WP_Error('gf_not_available', 'Gravity Forms is not active.');
        }

        $input = json_decode(json_encode($input ?? []), true) ?: [];
        $sourceId = (int) ($input['id'] ?? 0);
        $targetFormIds = $input['target_form_ids'] ?? [];

        if (! $sourceId) {
            return new WP_Error('missing_id', 'Source feed id is required.');
        }
        if (! is_array($targetFormIds) || empty($targetFormIds)) {
            return new WP_Error('missing_target_form_ids', 'target_form_ids must be a non-empty array.');
        }

        $source = \GFAPI::get_feed($sourceId);
        if (is_wp_error($source)) {
            return $source;
        }
        if (! $source) {
            return new WP_Error('feed_not_found', "Feed {$sourceId} not found.");
        }

        if ($error = self::validateFeedWrite((string) ($source['addon_slug'] ?? ''), (array) ($source['meta'] ?? []))) {
            return $error;
        }

        $created = [];
        foreach ($targetFormIds as $targetFormId) {
            $targetFormId = (int) $targetFormId;
            $newId = \GFAPI::add_feed($targetFormId, $source['meta'], $source['addon_slug']);
            if (is_wp_error($newId)) {
                // All or nothing: an error carries no undo, so remove the
                // copies already made.
                foreach ($created as $c) {
                    \GFAPI::delete_feed((int) $c['id']);
                }

                return new WP_Error(
                    $newId->get_error_code(),
                    sprintf('Nothing was duplicated: copying feed %d onto form %d failed: %s', $sourceId, $targetFormId, $newId->get_error_message()),
                );
            }

            // Preserve is_active / feed_order from source.
            if (isset($source['is_active'])) {
                \GFAPI::update_feed_property((int) $newId, 'is_active', (int) $source['is_active']);
            }
            if (isset($source['feed_order'])) {
                \GFAPI::update_feed_property((int) $newId, 'feed_order', (int) $source['feed_order']);
            }

            $saved = \GFAPI::get_feed((int) $newId);
            $created[] = (is_wp_error($saved) || ! is_array($saved))
                ? ['id' => (int) $newId, 'form_id' => $targetFormId]
                : self::masked(json_decode(json_encode($saved), true) ?: []);
        }

        $result = ['source_id' => $sourceId, 'created' => $created];

        // Full success: every created feed can be undone by deleting it.
        $items = [];
        foreach ($created as $c) {
            $items[] = ['kind' => 'delete-feed', 'data' => ['feed_id' => (int) $c['id']]];
        }

        return $this->reversible($result, 'bulk', ['items' => $items], 'Remove the duplicated feed(s)');
    }
}
