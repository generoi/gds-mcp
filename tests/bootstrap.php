<?php

use WP\MCP\Plugin;
use WP_Stream\Admin;

/**
 * PHPUnit bootstrap file.
 */

// Composer autoloader must be loaded before WP_PHPUNIT__DIR is available.
if (file_exists($autoload = dirname(__DIR__).'/vendor/autoload.php')) {
    require_once $autoload;
}

// Give access to tests_add_filter() function.
require_once getenv('WP_PHPUNIT__DIR').'/includes/functions.php';

// Polylang needs PLL_ADMIN defined to initialize without pre-existing languages.
// Without this, Polylang skips init_context() and $GLOBALS['polylang'] is never set.
if (! defined('PLL_ADMIN')) {
    define('PLL_ADMIN', true);
}

// Stream only instantiates $stream->install outside wp-admin/WP-CLI when
// WP_STREAM_DEV_DEBUG is defined.
if (! defined('WP_STREAM_DEV_DEBUG')) {
    define('WP_STREAM_DEV_DEBUG', true);
}

/**
 * Locate a plugin file by its `slug/file.php` name.
 *
 * `wp-env` installs plugins listed by download URL into a directory named
 * after the zip — `redirection.latest-stable` rather than `redirection` — while
 * CI installs the same plugins by slug. A plugin that is not found here does
 * not fail: its tests skip, silently, so both spellings are tried.
 */
function gds_mcp_plugin_file(string $plugin): ?string
{
    $pluginsDir = dirname(__DIR__, 2);
    [$slug, $file] = explode('/', $plugin, 2);

    foreach ([$slug, $slug.'.latest-stable'] as $dir) {
        $path = $pluginsDir.'/'.$dir.'/'.$file;
        if (file_exists($path)) {
            return $path;
        }
    }

    return null;
}

/**
 * Load gds-mcp and integration plugins in muplugins_loaded.
 *
 * wp-phpunit uses a fresh DB where no plugins are "activated".
 * We manually require plugin files so they initialize.
 */
// Gravity Forms 3.1 hooks the (unprefixed) mcp_adapter_create_default_server
// filter and turns the default server off unless its own MCP setting is on,
// which would skip the protocol tests whenever GF is mounted.
tests_add_filter('mcp_adapter_create_default_server', '__return_true', 99);

tests_add_filter('muplugins_loaded', function () {
    $pluginsDir = dirname(__DIR__, 2);

    // Load MCP adapter before integration plugins and gds-mcp so standalone
    // mcp-adapter wins over any bundled copy (e.g. WooCommerce / Gravity Forms)
    // and hooks wp_abilities_api_init before any abilities registry call happens.
    // When Composer already autoloads WP\MCP\Plugin (e.g. a Bedrock site), boot
    // it directly and disable its bundled-vendor autoloader check.
    if (class_exists(Plugin::class)) {
        if (! defined('WP_MCP_AUTOLOAD')) {
            define('WP_MCP_AUTOLOAD', false);
        }
        Plugin::instance();
    } else {
        $mcpAdapterPaths = [
            dirname(__DIR__).'/vendor/wordpress/mcp-adapter/mcp-adapter.php',
            dirname(__DIR__, 5).'/vendor/wordpress/mcp-adapter/mcp-adapter.php',
            $pluginsDir.'/trunk/mcp-adapter.php',                  // wp-env GitHub trunk zip
            $pluginsDir.'/mcp-adapter-trunk/mcp-adapter.php',   // wp-env GitHub zip (alt)
            gds_mcp_plugin_file('mcp-adapter/mcp-adapter.php') ?? '', // CI by slug, wp-env by wp.org zip
        ];
        foreach ($mcpAdapterPaths as $path) {
            if (file_exists($path)) {
                require_once $path;

                break;
            }
        }
    }

    // Each entry is either a single plugin or a Pro-over-Free fallback list
    // (only the first installed variant is loaded so Pro and Free never collide).
    $integrations = [
        ['polylang-pro/polylang.php', 'polylang/polylang.php'],
        'wordpress-seo/wp-seo.php',
        'safe-redirect-manager/safe-redirect-manager.php',
        'redirection/redirection.php',
        'stream/stream.php',
        ['advanced-custom-fields-pro/acf.php', 'advanced-custom-fields/acf.php'],
        'gravityforms/gravityforms.php',
        'gravityformswebhooks/webhooks.php',
        'gravityformsactivecampaign/activecampaign.php',
        'woocommerce/woocommerce.php',
    ];

    foreach ($integrations as $candidates) {
        foreach ((array) $candidates as $plugin) {
            $path = gds_mcp_plugin_file($plugin);
            if ($path !== null) {
                require_once $path;

                break;
            }
        }
    }

    // Create Stream DB tables before wp-phpunit calls _delete_all_posts() at
    // the end of its bootstrap, otherwise Stream's Posts connector logs
    // "Table '..._stream' doesn't exist" errors on every delete and test.
    if (function_exists('wp_stream_get_instance')) {
        global $wpdb;
        $stream = wp_stream_get_instance();
        $streamTable = $wpdb->base_prefix.'stream';
        if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $streamTable)) !== $streamTable) {
            if (! isset($stream->install) && isset($stream->db->driver) && method_exists($stream->db->driver, 'setup_storage')) {
                if (! isset($stream->admin) && class_exists(Admin::class)) {
                    $stream->admin = new Admin($stream);
                }
                $stream->install = $stream->db->driver->setup_storage($stream);
            }
            if (isset($stream->install)) {
                if (method_exists($stream->install, 'install')) {
                    $version = method_exists($stream, 'get_version') ? $stream->get_version() : null;
                    $stream->install->install($version);
                }
                if ($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $streamTable)) !== $streamTable
                    && method_exists($stream->install, 'create_tables')) {
                    $stream->install->create_tables();
                }
            }
        }
    }

    require dirname(__DIR__).'/gds-mcp.php';
});

// Ensure Abilities API initializes before McpAdapter creates its default server
// on rest_api_init (priority 15).
tests_add_filter('rest_api_init', function () {
    if (function_exists('wp_get_abilities') && ! did_action('wp_abilities_api_init')) {
        wp_get_abilities();
    }
}, 1);

// Start up the WP testing environment.
require getenv('WP_PHPUNIT__DIR').'/includes/bootstrap.php';

// Initialize the Abilities API registries if they haven't run yet.
// Calling wp_get_abilities() triggers WP_Abilities_Registry::get_instance(),
// which initializes categories and fires wp_abilities_api_init once.
// Firing those actions directly causes recursive double-registration when
// the first wp_register_ability*() call initializes the singleton registry.
if (function_exists('wp_get_abilities') && ! did_action('wp_abilities_api_init')) {
    wp_get_abilities();
}

// Configure Polylang languages in the fresh test DB.
if (function_exists('PLL') && PLL() && isset(PLL()->model)) {
    $model = PLL()->model;

    // Find the languages definition file (Pro or free).
    foreach ([
        'polylang-pro/vendor/wpsyntex/polylang/settings/languages.php',
        'polylang/settings/languages.php',
    ] as $path) {
        $languagesFile = gds_mcp_plugin_file($path);
        if ($languagesFile !== null) {
            break;
        }
    }
    $knownLanguages = $languagesFile ? include $languagesFile : [];

    foreach ([
        ['name' => 'English', 'slug' => 'en', 'locale' => 'en_US', 'term_group' => 0],
        ['name' => 'Finnish', 'slug' => 'fi', 'locale' => 'fi', 'term_group' => 1],
        ['name' => 'Swedish', 'slug' => 'sv', 'locale' => 'sv_SE', 'term_group' => 2],
    ] as $lang) {
        if ($model->get_language($lang['slug'])) {
            continue;
        }
        $defaults = $knownLanguages[$lang['locale']] ?? [];
        $model->add_language(array_merge($defaults, $lang));
    }

    // Set English as default.
    $model->update_default_lang('en');
    $model->clean_languages_cache();
}

// Create Redirection DB tables and default group.
if (class_exists('Red_Item')) {
    require_once ABSPATH.'wp-admin/includes/upgrade.php';

    // Redirection 5.5 moved its database code under includes/ and namespaced
    // the schema class; both layouts are tried so the tests run against either.
    $schemas = [
        ['redirection/includes/database/schema/class-latest.php', 'Redirection\\Database\\Schema\\Latest'],
        ['redirection/database/schema/latest.php', 'Red_Latest_Database'],
    ];

    foreach ($schemas as [$file, $class]) {
        $schemaFile = gds_mcp_plugin_file($file);
        if ($schemaFile === null) {
            continue;
        }

        if (! class_exists($class)) {
            require_once $schemaFile;
        }

        if (class_exists($class)) {
            (new $class)->install();

            break;
        }
    }

    // Redirection requires group 1 for creating redirects.
    if (class_exists('Red_Group') && ! Red_Group::get(1)) {
        Red_Group::create('Redirections', 1);
    }
}

// Create Gravity Forms DB tables if the plugin is loaded.
// Plain plugin activation in wp-phpunit doesn't trigger GF's install routine,
// so do it manually. install() creates the modern gf_* tables; without the
// corresponding gf_db_version option GFFormsModel falls back to the legacy
// rg_* table names and every GFAPI call fails with "table doesn't exist".
//
// wp-phpunit's per-test transaction rollback wipes any option we write in
// bootstrap, so we force the value via a pre_option filter instead.
if (function_exists('gf_upgrade') && class_exists('GFForms')) {
    gf_upgrade()->install();
    add_filter('pre_option_gf_db_version', fn () => GFForms::$version);
    gf_upgrade()->flush_versions();

    // gf_addon_feed is normally created by GFFeedAddOn::upgrade_base() when a
    // feed addon (ActiveCampaign, Webhooks, ...) activates. No feed addon is
    // loaded in tests, so create the table manually so feed CRUD works.
    global $wpdb;
    require_once ABSPATH.'wp-admin/includes/upgrade.php';
    $charsetCollate = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE {$wpdb->prefix}gf_addon_feed (
        id mediumint(8) unsigned not null auto_increment,
        form_id mediumint(8) unsigned not null,
        is_active tinyint(1) not null default 1,
        feed_order mediumint(8) unsigned not null default 0,
        meta longtext,
        addon_slug varchar(50),
        event_type varchar(20),
        PRIMARY KEY  (id),
        KEY addon_form (addon_slug,form_id)
    ) {$charsetCollate};");
}
