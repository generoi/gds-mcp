<?php

namespace GeneroWP\MCP;

use Genero\Sage\CacheTags\CacheTags;
use WP_Syntex\Polylang_Pro\Modules\Machine_Translation\Factory;

class Plugin
{
    protected static ?self $instance = null;

    public static function getInstance(): self
    {
        if (! isset(self::$instance)) {
            self::$instance = new self;
        }

        return self::$instance;
    }

    public function __construct()
    {
        add_action('wp_abilities_api_categories_init', [$this, 'registerCategory']);
        add_action('wp_abilities_api_init', [$this, 'registerAbilities']);

        // Enforce least-privilege capabilities on gds/* abilities before they
        // register (they default to __return_true, deferring all auth to the
        // chat-level gate). Must be hooked before wp_abilities_api_init fires.
        Abilities\CapabilityPolicy::register();

        // Read-only mode: drop every write ability when GDS_MCP_READ_ONLY is on.
        Abilities\ReadOnlyMode::register();

        // Undo: handle restore requests from gds-assistant (snapshots captured
        // by mutating abilities and replayed via the gds-mcp/restore_snapshot
        // filter).
        Undo\RestoreSnapshot::register();

        // Track /wp-abilities/* REST dispatches so RemoteClient treats direct
        // REST callers (regardless of auth method) as remote clients.
        Http\RemoteClient::register();

        // OAuth: let remote MCP clients (Claude Desktop, claude.ai, Claude
        // Code) authenticate as their own WordPress user instead of sharing an
        // application password. Opt in per site with the GDS_MCP_OAUTH constant.
        OAuth\Server::register();

        add_action('plugins_loaded', [$this, 'bootstrapMcpAdapter'], 20);

        // Polylang drops pll_register_string() outside wp-admin, where the
        // MCP endpoint runs; remember what wp-admin registers.
        Integrations\Polylang\RegisteredStrings::register();

        // Gravity Forms Webhooks execution-time SSRF guard must be registered
        // on every request (including frontend form submissions / cron), not
        // only when wp_abilities_api_init fires.
        Integrations\GravityForms\FeedGuard::register();

        // Stream activity log: record executed MCP / Abilities tool calls when
        // the Stream plugin is active.
        Integrations\Stream\AuditLog::register();

        // Clear cached schemas when plugins change (abilities may differ)
        add_action('activated_plugin', [self::class, 'clearSchemaCache'], 10, 2);
        add_action('deactivated_plugin', [self::class, 'clearSchemaCache'], 10, 2);

        // WooCommerce — bridge its built-in abilities into the global registry
        // so they're available outside the /woocommerce/mcp endpoint. Deferred
        // because WC may load after gds-mcp on the plugins_loaded cycle.
        add_action('plugins_loaded', [Integrations\WooCommerce\AbilitiesBridge::class, 'register'], 20);
    }

    public function bootstrapMcpAdapter(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        // Boot through the adapter's Plugin class, as its own plugin file does.
        // Since 0.7 the adapter warns when McpAdapter runs without it (bundled
        // as a library). Plugin::instance() is a no-op once the adapter plugin
        // has booted itself.
        $adapterClass = '\\WP\\MCP\\Plugin';
        if (! class_exists($adapterClass)) {
            add_action('admin_notices', [self::class, 'missingAdapterNotice']);

            return;
        }

        $adapterClass::instance();
    }

    public static function missingAdapterNotice(): void
    {
        if (! current_user_can('activate_plugins')) {
            return;
        }

        echo '<div class="notice notice-error"><p>'
            .esc_html__('GDS MCP needs the MCP Adapter plugin. Install and activate it, or no MCP endpoint is served.', 'gds-mcp')
            .'</p></div>';
    }

    public static function clearSchemaCache(string $plugin = '', bool $networkWide = false): void
    {
        $clearCurrentSite = static function (): void {
            global $wpdb;

            // Bump a version counter so external object caches (Redis/Memcached)
            // miss immediately even when transients are not stored in wp_options.
            update_option('gds_mcp_schema_cache_version', (int) get_option('gds_mcp_schema_cache_version', 1) + 1, false);

            $names = $wpdb->get_col(
                $wpdb->prepare(
                    "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $wpdb->esc_like('_transient_gds_mcp_input_schema_').'%'
                )
            );
            foreach ($names as $name) {
                delete_transient(substr($name, strlen('_transient_')));
            }
        };

        if ($networkWide && is_multisite()) {
            foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
                switch_to_blog((int) $siteId);
                $clearCurrentSite();
                restore_current_blog();
            }

            return;
        }

        $clearCurrentSite();
    }

    public function registerCategory(): void
    {
        if (! function_exists('wp_register_ability_category')) {
            return;
        }

        wp_register_ability_category('gds-content', [
            'label' => 'Content Management',
            'description' => 'Abilities for reading, creating, and managing content and translations',
        ]);
    }

    public function registerAbilities(): void
    {
        if (! function_exists('wp_register_ability')) {
            return;
        }

        Abilities\HelpAbility::register();

        // Generic CRUD: 10 tools (content-list/read/create/update/delete + terms-*)
        // instead of 5 per type (150+ tools). Stays under OpenAI's 128 tool limit.
        Abilities\GenericPostTypeAbility::register();
        Abilities\GenericTaxonomyAbility::register();

        // Custom abilities (no REST equivalent)
        Abilities\NavMenuItemsAbility::register();
        Abilities\MediaUploadAbility::register();
        Abilities\DuplicatePostAbility::register();
        Abilities\BulkUpdatePostsAbility::register();
        Abilities\ManageRevisionsAbility::register();
        Abilities\BlockCatalogResource::register();
        Abilities\GetBlockAbility::register();
        Abilities\PatchBlockAbility::register();
        Abilities\ReplaceContentAbility::register();
        Abilities\SiteMapResource::register();
        Abilities\ThemeJsonResource::register();
        Abilities\WebFetchAbility::register();
        Abilities\MailSendAbility::register();

        // ACF -- only if active
        if (function_exists('acf_get_field_groups')) {
            Abilities\AcfFieldsResource::register();
        }

        // Polylang -- only if active
        if (function_exists('pll_get_post_language')) {
            Integrations\Polylang\ListLanguagesAbility::register();
            Integrations\Polylang\CreateTranslationAbility::register();
            Integrations\Polylang\LinkTranslationsAbility::register();
            Integrations\Polylang\CreateTermTranslationAbility::register();
            Integrations\Polylang\TranslationAuditAbility::register();
            Integrations\Polylang\ListStringTranslationsAbility::register();
            Integrations\Polylang\UpdateStringTranslationAbility::register();

            // Machine translation -- only if Polylang Pro module is available.
            if (class_exists(Factory::class)) {
                Integrations\Polylang\MachineTranslateAbility::register();
            }
        }

        // Gravity Forms -- only if REST API is available
        if (class_exists('GFAPI')) {
            Integrations\GravityForms\GravityFormsAbility::register();
            Integrations\GravityForms\FeedsAbility::register();
        }

        // Cache clearing -- via sage-cachetags (abstracts Kinsta, Fastly, etc.)
        if (class_exists(CacheTags::class)) {
            Integrations\CacheTags\ClearCacheAbility::register();
        }

        // Stream -- activity log
        if (class_exists(\WP_Stream\Plugin::class)) {
            Integrations\Stream\QueryActivityLogAbility::register();
        }

        // Yoast SEO -- per-post and per-term SEO and social fields
        if (defined('WPSEO_VERSION')) {
            Integrations\Yoast\SeoAbility::register();
        }

        // Redirects -- if any supported redirect plugin is active
        if (function_exists('srm_create_redirect') || class_exists('Red_Item') || Integrations\Redirects\Providers\YoastRedirects::isAvailable()) {
            Integrations\Redirects\ManageRedirectsAbility::register();
        }
    }
}
