<?php

namespace GeneroWP\MCP\Abilities;

use GeneroWP\MCP\Blocks\MarkupLint;
use GeneroWP\MCP\Concerns\AcfAware;
use GeneroWP\MCP\Concerns\RestDelegation;
use GeneroWP\MCP\Undo\Reversible;
use GeneroWP\MCP\Undo\Snapshot;
use WP_Error;

/**
 * Generic CRUD abilities for all post types.
 *
 * Instead of registering 5 tools per post type (150+ tools), registers 5 generic
 * tools with a `type` parameter: content-list, content-read, content-create,
 * content-update, content-delete.
 */
final class GenericPostTypeAbility
{
    use AcfAware;
    use RestDelegation;
    use Reversible;

    /**
     * Post types whose REST controller never trashes, whatever the site's
     * trash settings, so content-delete refuses them. (Templates and
     * template parts are trashed by core.)
     */
    private const TRASHLESS_TYPES = ['wp_font_family', 'wp_font_face'];

    /**
     * Register the 5 generic content abilities.
     */
    public static function register(): void
    {
        $types = self::getAvailableTypes();
        $typeEnum = array_keys($types);
        $typeDescriptions = array_map(
            fn ($slug, $label) => "{$slug} ({$label})",
            array_keys($types),
            array_values($types),
        );
        $typeDesc = implode(', ', $typeDescriptions);

        $instance = new self;

        HelpAbility::registerAbility('gds/content-list', [
            'label' => 'List Content',
            'description' => "List, search, and filter all content — posts, pages, custom post types, templates, template parts, and reusable blocks (synced patterns). Always prefer this over calling /wp/v2/* REST endpoints directly. Available types: {$typeDesc}. Use _fields to limit response size (e.g. \"id,title,slug,status\"). Use per_page (max 100), orderby, order, search, status params to filter. For wp_template / wp_template_part, the response `id` is a composite \"{theme}//{slug}\" string — pass it as-is to gds/blocks-patch (which accepts both composite and numeric ids), or use the numeric `wp_id` field also returned in each item.",
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => $typeEnum, 'description' => 'Post type to list'],
                    'per_page' => ['type' => 'integer', 'description' => 'Results per page (max 100)'],
                    'page' => ['type' => 'integer'],
                    'search' => ['type' => 'string', 'description' => 'Search term'],
                    'orderby' => ['type' => 'string', 'description' => 'Sort field: date, modified, title, slug, id'],
                    'order' => ['type' => 'string', 'enum' => ['asc', 'desc']],
                    'status' => ['type' => 'string', 'description' => 'Filter by status: publish, draft, any'],
                    '_fields' => ['type' => 'string', 'description' => 'Comma-separated fields to include in response'],
                    'lang' => ['type' => 'string', 'description' => 'Language code (if Polylang active)'],
                ],
                'required' => ['type'],
            ],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'executeList'],
            'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/content-read', [
            'label' => 'Read Content',
            'description' => "Read a single post/page/CPT by ID with full content. Returns the raw block markup in content.raw when you can edit the post — edit that, not rendered HTML. Pass rendered=true to also get content.rendered. Available types: {$typeDesc}. For wp_template / wp_template_part, the id is a composite \"{theme}//{slug}\" string (as returned by content-list) — pass it as-is.",
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => $typeEnum, 'description' => 'Post type'],
                    'id' => [
                        'type' => ['integer', 'string'],
                        'description' => 'Numeric post ID, or composite template id "{theme}//{slug}" for wp_template / wp_template_part.',
                    ],
                    'rendered' => ['type' => 'boolean', 'description' => 'Also return content.rendered, the HTML WordPress outputs. Default: false.'],
                    '_fields' => ['type' => 'string', 'description' => 'Comma-separated fields to include in response'],
                ],
                'required' => ['type', 'id'],
            ],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'executeRead'],
            'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/content-create', [
            'label' => 'Create Content',
            'description' => "Create a new post/page/CPT. Available types: {$typeDesc}. Fields are plain strings: title=\"My Title\", content=\"<p>Body</p>\", status=\"draft\"|\"publish\". Both title and content are required (non-empty). Block markup in content is checked first: block names not registered on the site, and inner blocks or HTML inside a synced pattern (core/block), are refused; unknown attributes, invalid attribute values and raw values that equal a theme preset come back in `warnings`."
                ."\n\nMultilingual note: pass `lang` to assign a Polylang language to the new post. This creates a STANDALONE post in that language — it is NOT linked to other languages. "
                .'To create multiple linked translations of the same page: either use gds/translations-create (source post + target lang, links automatically), or create each with this tool then call gds/translations-link to connect them.'
                ."\n\nFor menu items, use gds/nav-menu-items-* instead — they have a dedicated schema that handles the post/term/url linkage and menu_order positioning.",
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => $typeEnum, 'description' => 'Post type to create'],
                    'title' => ['type' => ['string', 'object'], 'description' => 'Post title (plain string or {raw: "..."})'],
                    'content' => ['type' => ['string', 'object'], 'description' => 'Post content (HTML or block markup)'],
                    'excerpt' => ['type' => ['string', 'object'], 'description' => 'Post excerpt'],
                    'status' => ['type' => 'string', 'enum' => ['draft', 'publish', 'private', 'pending'], 'description' => 'Post status (default: draft)'],
                    'slug' => ['type' => 'string'],
                    'featured_media' => ['type' => 'integer', 'description' => 'Featured image attachment ID'],
                    'lang' => ['type' => 'string', 'description' => 'Language code'],
                    'author' => ['type' => 'integer', 'description' => 'Author user ID'],
                    'seo' => ['type' => 'object', 'description' => 'Yoast SEO fields to set on the new post, same shape as gds/seo-update `fields` (title, description, …). Ignored when Yoast is not active.'],
                    'fields' => self::acfFieldsSchema(),
                    'quiet' => ['type' => 'boolean', 'description' => 'Return only id, status, modified, link, edit_url and preview_url. Default: true. Pass false to get the whole post back; read it with gds/content-read instead when you need its content.', 'default' => true],
                ],
                'required' => ['type', 'title'],
            ],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'executeCreate'],
            'meta' => ['annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => false]],
        ]);

        HelpAbility::registerAbility('gds/content-update', [
            'label' => 'Update Content',
            'description' => "Update an existing post/page/CPT. Available types: {$typeDesc}. Requires type and id. Fields are plain strings. Only include fields you want to change. Sending content replaces the whole body: to change text use gds/content-replace, and to change one block's settings or markup use gds/blocks-patch, so you never resend the post. Block markup in content is checked as in gds/content-create: unregistered blocks and content inside core/block are refused, other problems come back in `warnings`. For wp_template / wp_template_part, the id is a composite \"{theme}//{slug}\" string (as returned by content-list).",
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => $typeEnum, 'description' => 'Post type'],
                    'id' => [
                        'type' => ['integer', 'string'],
                        'description' => 'Numeric post ID, or composite template id "{theme}//{slug}" for wp_template / wp_template_part.',
                    ],
                    'title' => ['type' => ['string', 'object']],
                    'content' => ['type' => ['string', 'object']],
                    'excerpt' => ['type' => ['string', 'object']],
                    'status' => ['type' => 'string', 'enum' => ['draft', 'publish', 'private', 'pending'], 'description' => 'To trash a post, use gds/content-delete.'],
                    'slug' => ['type' => 'string'],
                    'featured_media' => ['type' => 'integer'],
                    'lang' => ['type' => 'string', 'description' => 'Language code (re-assigns Polylang language if set).'],
                    'fields' => self::acfFieldsSchema(),
                    'quiet' => ['type' => 'boolean', 'description' => 'Return only id, status, modified, link, edit_url and preview_url. Default: true. Pass false to get the whole post back; read it with gds/content-read instead when you need its content.', 'default' => true],
                ],
                'required' => ['type', 'id'],
            ],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'executeUpdate'],
            'meta' => ['annotations' => ['readonly' => false, 'destructive' => false, 'idempotent' => true]],
        ]);

        HelpAbility::registerAbility('gds/content-delete', [
            'label' => 'Delete Content',
            'description' => "Move a post/page/CPT to trash (recoverable). Permanent deletion is not available — trashed content can be restored. Available types: {$typeDesc}. For wp_template / wp_template_part, the id is a composite \"{theme}//{slug}\" string (as returned by content-list).",
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => ['type' => 'string', 'enum' => $typeEnum, 'description' => 'Post type'],
                    'id' => [
                        'type' => ['integer', 'string'],
                        'description' => 'Numeric post ID, or composite template id "{theme}//{slug}" for wp_template / wp_template_part.',
                    ],
                ],
                'required' => ['type', 'id'],
            ],
            'permission_callback' => '__return_true',
            'execute_callback' => [$instance, 'executeDelete'],
            'meta' => ['annotations' => ['readonly' => false, 'destructive' => true, 'idempotent' => false]],
        ]);
    }

    /**
     * Get available post types as slug => label.
     *
     * Excludes nav_menu_item — use NavMenuItemsAbility for menu items, which
     * exposes a schema that treats the post/term/url linkage and menu_order
     * positioning as first-class fields instead of colliding with the
     * generic tool's `type` parameter.
     *
     * @return array<string, mixed>
     */
    private static function getAvailableTypes(): array
    {
        $types = [];
        foreach (get_post_types(['show_in_rest' => true], 'objects') as $type) {
            $restBase = $type->rest_base ?: $type->name;
            if (str_contains($restBase, '(')) {
                continue;
            }
            if ($type->name === 'nav_menu_item') {
                continue;
            }
            $types[$restBase] = $type->labels->singular_name;
        }

        return $types;
    }

    /**
     * Return a redirect error if the LLM asks to act on menu items via the
     * generic content-* tools. nav_menu_item has dedicated tools with a
     * menu-aware schema.
     */
    private static function menuItemsRedirect(string $requested): ?WP_Error
    {
        if ($requested === 'menu-items' || $requested === 'nav_menu_item') {
            return new WP_Error(
                'use_nav_menu_items_tools',
                'Menu items have dedicated tools. Use gds/nav-menu-items-list, -read, -create, -update, -delete, -move, or -reorder instead of gds/content-*.',
            );
        }

        return null;
    }

    /**
     * Resolve type parameter to REST route.
     */
    private static function resolveRoute(string $restBase): ?string
    {
        foreach (get_post_types(['show_in_rest' => true], 'objects') as $type) {
            $base = $type->rest_base ?: $type->name;
            if ($base === $restBase) {
                $namespace = $type->rest_namespace ?: 'wp/v2';

                return "/{$namespace}/{$base}";
            }
        }

        return null;
    }

    // ── Execute methods ─────────────────────────────────────────────

    /**
     * Normalize input so LLMs can send plain strings for title/content/excerpt.
     * The REST API schema defines these as type:object ({raw:"...", rendered:"..."}),
     * but LLMs naturally send plain strings. We wrap them for compatibility.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private static function normalizeInput(array $input): array
    {
        foreach (['title', 'content', 'excerpt'] as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                $input[$field] = ['raw' => $input[$field]];
            }
        }

        return $input;
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function executeList(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        $route = self::resolveRoute($input['type'] ?? '');
        if ($redirect = self::menuItemsRedirect((string) ($input['type'] ?? ''))) {
            return $redirect;
        }
        if (! $route) {
            return new WP_Error('invalid_type', 'Unknown content type: '.($input['type'] ?? ''));
        }
        unset($input['type']);

        $response = self::restGet($route, $input);

        if (self::isRestError($response)) {
            return self::restErrorToWpError($response);
        }

        $headers = $response->get_headers();

        return [
            'posts' => self::restResponseData($response),
            'total' => (int) ($headers['X-WP-Total'] ?? 0),
            'pages' => (int) ($headers['X-WP-TotalPages'] ?? 0),
        ];
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function executeRead(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        $route = self::resolveRoute($input['type'] ?? '');
        if ($redirect = self::menuItemsRedirect((string) ($input['type'] ?? ''))) {
            return $redirect;
        }
        if (! $route) {
            return new WP_Error('invalid_type', 'Unknown content type: '.($input['type'] ?? ''));
        }
        $id = self::normalizeId($input['id'] ?? null, $route);
        if (is_wp_error($id)) {
            return $id;
        }
        $rendered = ! empty($input['rendered']);
        unset($input['type'], $input['id'], $input['rendered']);

        // The edit context carries the raw block markup, which is what a
        // caller needs to change a post safely. Readers who may not edit it
        // get the view context.
        $response = null;
        if (! isset($input['context'])) {
            $response = self::restGet("{$route}/{$id}", $input + ['context' => 'edit']);
            if (self::isRestError($response) && in_array($response->get_status(), [401, 403], true)) {
                $response = null;
            }
        }
        $response ??= self::restGet("{$route}/{$id}", $input);
        $data = self::restResponseOrError($response);
        if (is_wp_error($data)) {
            return $data;
        }

        if (! $rendered && isset($data['content']['raw'])) {
            unset($data['content']['rendered']);
        }

        return self::enrichPostUrls($data);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function executeCreate(mixed $input = []): array|WP_Error
    {
        $input = self::normalizeInput((array) ($input ?? []));
        $route = self::resolveRoute($input['type'] ?? '');
        if ($redirect = self::menuItemsRedirect((string) ($input['type'] ?? ''))) {
            return $redirect;
        }
        if (! $route) {
            return new WP_Error('invalid_type', 'Unknown content type: '.($input['type'] ?? ''));
        }

        $acfFields = $input['fields'] ?? null;
        $lang = $input['lang'] ?? null;
        $quiet = (bool) ($input['quiet'] ?? true);
        $seo = $input['seo'] ?? null;
        unset($input['type'], $input['fields'], $input['quiet'], $input['seo']);

        if ($langError = self::validateLang($lang)) {
            return $langError;
        }
        if (! function_exists('pll_set_post_language')) {
            unset($input['lang']);
        }

        $warnings = self::lintContent($input);
        if (is_wp_error($warnings)) {
            return $warnings;
        }

        $response = self::restPost($route, $input);

        if (self::isRestError($response)) {
            return self::restErrorToWpError($response);
        }

        $data = self::restResponseData($response);

        // Templates expose composite ids in `id`, the numeric post id in `wp_id`.
        $numericId = (int) ($data['wp_id'] ?? $data['id'] ?? 0);

        if ($lang && $numericId) {
            self::assignLanguage($numericId, $lang);
        }

        if ($seo && $numericId) {
            $seoResult = self::updateSeo($numericId, $seo);
            if (is_wp_error($seoResult)) {
                $data['seo_error'] = $seoResult->get_error_message();
            }
        }

        if ($acfFields && is_array($acfFields) && $numericId && ($fieldsErrors = self::updateAcfFields($numericId, $acfFields))) {
            $data['fields_errors'] = $fieldsErrors;
        }

        $data = self::enrichPostUrls($data);
        if ($quiet) {
            $data = self::summary($data);
        }
        if ($warnings) {
            $data['warnings'] = $warnings;
        }

        // Undo a create by trashing the new post (recoverable).
        $createdId = (int) ($data['wp_id'] ?? $data['id'] ?? 0);
        if ($createdId) {
            $title = get_the_title($createdId) ?: "#{$createdId}";
            $data = $this->reversible($data, 'trash', ['id' => $createdId], "Remove the created \"{$title}\"");
        }

        return $data;
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function executeUpdate(mixed $input = []): array|WP_Error
    {
        $input = self::normalizeInput((array) ($input ?? []));
        $route = self::resolveRoute($input['type'] ?? '');
        if ($redirect = self::menuItemsRedirect((string) ($input['type'] ?? ''))) {
            return $redirect;
        }
        if (! $route) {
            return new WP_Error('invalid_type', 'Unknown content type: '.($input['type'] ?? ''));
        }
        $id = self::normalizeId($input['id'] ?? null, $route);
        if (is_wp_error($id)) {
            return $id;
        }

        $acfFields = $input['fields'] ?? null;
        $lang = $input['lang'] ?? null;
        $quiet = (bool) ($input['quiet'] ?? true);
        unset($input['type'], $input['id'], $input['fields'], $input['quiet']);

        if ($langError = self::validateLang($lang)) {
            return $langError;
        }
        if (! function_exists('pll_set_post_language')) {
            unset($input['lang']);
        }

        $warnings = self::lintContent($input);
        if (is_wp_error($warnings)) {
            return $warnings;
        }

        // Capture the full prior state (fields + meta + terms) BEFORE writing,
        // so the edit can be undone. Numeric ids only — composite template ids
        // are an edge case we don't snapshot. Skip snapshotting when the caller
        // cannot edit the post so unauthorized calls don't pay snapshot cost.
        $undo = is_int($id) && $id > 0 && current_user_can('edit_post', $id) ? Snapshot::postFields($id) : null;

        $response = self::restPost("{$route}/{$id}", $input);

        if (self::isRestError($response)) {
            return self::restErrorToWpError($response);
        }

        $data = self::restResponseData($response);

        // Templates expose composite ids in `id`, the numeric post id in `wp_id`.
        $numericId = (int) ($data['wp_id'] ?? $data['id'] ?? 0);

        if ($lang && $numericId) {
            self::assignLanguage($numericId, $lang);
        }

        if ($acfFields && is_array($acfFields) && $numericId && ($fieldsErrors = self::updateAcfFields($numericId, $acfFields))) {
            $data['fields_errors'] = $fieldsErrors;
        }

        $data = self::enrichPostUrls($data);
        if ($quiet) {
            $data = self::summary($data);
        }
        if ($warnings) {
            $data['warnings'] = $warnings;
        }

        if ($undo) {
            $title = get_the_title($id) ?: "#{$id}";
            $data = $this->reversible($data, 'restore-post', $undo, "Revert changes to \"{$title}\"");
        }

        return $data;
    }

    /**
     * Check the block markup in `content` before it goes to REST, which saves
     * whatever it is given.
     *
     * @param  array<string, mixed>  $input  Normalized input.
     * @return list<string>|WP_Error
     */
    private static function lintContent(array $input): array|WP_Error
    {
        $markup = $input['content']['raw'] ?? null;

        return is_string($markup) ? MarkupLint::markup($markup) : [];
    }

    /**
     * Add edit_url and preview_url to a post response so the LLM can
     * provide correct links regardless of post type or status.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function enrichPostUrls(array $data): array
    {
        // Templates expose the composite "{theme}//{slug}" in `id` and the
        // numeric post id in `wp_id`. Prefer wp_id so we still get edit links.
        $id = (int) ($data['wp_id'] ?? $data['id'] ?? 0);
        if (! $id) {
            return $data;
        }

        $data['edit_url'] = admin_url("post.php?post={$id}&action=edit");

        $post = get_post($id);
        if ($post) {
            $data['preview_url'] = get_preview_post_link($post) ?: add_query_arg([
                'post_type' => $post->post_type,
                'p' => $id,
                'preview' => 'true',
            ], home_url('/'));
        }

        return $data;
    }

    /**
     * Write Yoast SEO fields through gds/seo-update, so its validation and
     * permission checks apply.
     *
     * @param  array<string, mixed>  $fields
     */
    public static function updateSeo(int $postId, array $fields): true|WP_Error|null
    {
        $ability = function_exists('wp_get_ability') ? wp_get_ability('gds/seo-update') : null;
        if (! $ability) {
            return null;
        }

        $result = $ability->execute(['object_type' => 'post', 'id' => $postId, 'fields' => $fields]);

        return is_wp_error($result) ? $result : true;
    }

    /**
     * The fields a caller needs to confirm a write landed, and any part of it
     * that failed.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function summary(array $data): array
    {
        return array_intersect_key($data, array_flip(['id', 'wp_id', 'status', 'modified', 'link', 'edit_url', 'preview_url', 'seo_error', 'fields_errors']));
    }

    /**
     * The `fields` input of content-create and content-update.
     *
     * @return array<string, mixed>
     */
    private static function acfFieldsSchema(): array
    {
        return [
            'type' => 'object',
            'description' => 'ACF field values to set, keyed by field name or key (see gds/acf-fields), written with update_field(). Unregistered keys and values ACF refused come back in fields_errors, as does every key when ACF is not active.',
            'additionalProperties' => true,
        ];
    }

    /**
     * Validate the provided `lang` against Polylang's configured languages.
     * Returns a WP_Error if invalid, null if unset or valid. No-op when
     * Polylang is inactive (lang is silently ignored in that case).
     */
    private static function validateLang(mixed $lang): ?WP_Error
    {
        if (! $lang) {
            return null;
        }
        if (! function_exists('pll_languages_list')) {
            return null;
        }
        $configured = pll_languages_list();
        if (! in_array($lang, $configured, true)) {
            return new WP_Error(
                'invalid_lang',
                'Unknown language "'.$lang.'". Configured: '.implode(', ', $configured).'.',
            );
        }

        return null;
    }

    /**
     * Assign a Polylang language term to a post. `lang` also goes to REST:
     * Polylang Pro reads it there and sets the language before the terms, so
     * they are not swapped for the default language's translations. Free
     * Polylang ignores it, which is why it is set here as well.
     */
    private static function assignLanguage(int $postId, string $lang): void
    {
        if (function_exists('pll_set_post_language')) {
            pll_set_post_language($postId, $lang);
        }
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function executeDelete(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        $route = self::resolveRoute($input['type'] ?? '');
        if ($redirect = self::menuItemsRedirect((string) ($input['type'] ?? ''))) {
            return $redirect;
        }
        if (! $route) {
            return new WP_Error('invalid_type', 'Unknown content type: '.($input['type'] ?? ''));
        }
        $id = self::normalizeId($input['id'] ?? null, $route);
        if (is_wp_error($id)) {
            return $id;
        }
        $priorStatus = is_int($id) ? (string) get_post_status($id) : '';

        // Always trash (recoverable): permanent deletion is not exposed to
        // the assistant. Font families and font faces have no trash, so they
        // are refused, as are attachments without MEDIA_TRASH and every type
        // when EMPTY_TRASH_DAYS is 0 (core answers rest_trash_not_supported).
        if (is_int($id) && in_array(get_post_type($id), self::TRASHLESS_TYPES, true)) {
            return new WP_Error(
                'trash_not_supported',
                'Fonts have no trash, so deleting one would be permanent, and gds/content-delete never deletes permanently. Remove it in the Site Editor\'s font library.',
            );
        }
        // What trashing resets (the homepage settings, stickiness), so the
        // undo can put it back.
        $sideEffects = is_int($id) && $id > 0 && current_user_can('delete_post', $id) ? Snapshot::trashSideEffects($id) : [];
        $response = self::dispatchDelete($route, $id, false);
        if (self::isRestError($response)
            && self::restErrorToWpError($response)->get_error_code() === 'rest_trash_not_supported') {
            return new WP_Error(
                'trash_not_supported',
                'This item cannot be moved to trash on this site (trash is disabled for it), and gds/content-delete never deletes permanently. Delete it in wp-admin if it should be removed for good.',
            );
        }

        $result = self::restResponseOrError($response);

        // Undo a trash by untrashing.
        if (! is_wp_error($result) && is_int($id) && $id) {
            $result = $this->reversible($result, 'untrash', ['id' => $id, 'status' => $priorStatus] + $sideEffects, 'Restore the trashed item from trash');
        }

        return $result;
    }

    private static function dispatchDelete(string $route, int|string $id, bool $force): \WP_REST_Response
    {
        $request = new \WP_REST_Request('DELETE', "{$route}/{$id}");
        $request->set_param('force', $force);

        return rest_do_request($request);
    }

    /**
     * Normalize an id for REST routing.
     *
     * Accepts an integer post id, or — strictly on /wp/v2/templates and
     * /wp/v2/template-parts — a composite "{theme}//{slug}" id matching
     * `/^[a-zA-Z0-9._-]+\/\/[a-zA-Z0-9._-]+$/`. Rejects malformed composite
     * strings or `//` on any other route so callers cannot smuggle sub-routes
     * like `theme//slug/revisions/42`.
     */
    private static function normalizeId(mixed $rawId, string $route): int|string|WP_Error
    {
        if (is_string($rawId) && str_contains($rawId, '//')) {
            if (! in_array($route, ['/wp/v2/templates', '/wp/v2/template-parts'], true)) {
                return new WP_Error('invalid_id', 'Composite template IDs are only valid for templates and template parts.', ['status' => 400]);
            }
            if (preg_match('/^[a-zA-Z0-9._-]+\/\/[a-zA-Z0-9._-]+$/', $rawId) !== 1) {
                return new WP_Error('invalid_id', 'Invalid composite template ID format.', ['status' => 400]);
            }

            return $rawId;
        }

        return (int) ($rawId ?? 0);
    }
}
