<?php

namespace GeneroWP\MCP\Integrations\Polylang;

use GeneroWP\MCP\Abilities\HelpAbility;
use GeneroWP\MCP\Concerns\RestDelegation;
use WP_Error;

/**
 * List Polylang languages via /pll/v1/languages REST endpoint.
 */
final class ListLanguagesAbility
{
    use RestDelegation;

    private static ?self $instance = null;

    public static function instance(): self
    {
        return self::$instance ??= new self;
    }

    public static function register(): void
    {
        $ability = self::instance();

        HelpAbility::registerAbility('gds/languages-list', [
            'label' => 'List Languages',
            'description' => 'List all Polylang languages. Delegates to /pll/v1/languages REST endpoint.',
            'category' => 'gds-content',
            'input_schema' => self::getRestInputSchema('/pll/v1/languages'),
            'output_schema' => ['type' => 'array', 'items' => ['type' => 'object', 'additionalProperties' => true]],
            'permission_callback' => '__return_true',
            'execute_callback' => [$ability, 'execute'],
            'meta' => ['annotations' => ['readonly' => true, 'destructive' => false, 'idempotent' => true]],
        ]);
    }

    /**
     * @return array<int|string, mixed>|WP_Error
     */
    public function execute(mixed $input = []): array|WP_Error
    {
        $response = self::restGet('/pll/v1/languages', (array) ($input ?? []));
        if (! self::isRestError($response)) {
            return self::restResponseData($response);
        }

        $error = self::restErrorToWpError($response);
        // Free Polylang does not expose the /pll/v1/languages REST endpoint;
        // fall back to pll_languages_list() when the route is absent.
        if ($error->get_error_code() !== 'rest_no_route' || ! function_exists('pll_languages_list')) {
            return $error;
        }

        $defaultSlug = function_exists('pll_default_language') ? (string) pll_default_language('slug') : '';
        $languages = pll_languages_list(['fields' => '']);
        $result = [];
        foreach (is_array($languages) ? $languages : [] as $lang) {
            if (! is_object($lang)) {
                continue;
            }
            $slug = (string) ($lang->slug ?? '');
            $result[] = [
                'term_id' => (int) ($lang->term_id ?? 0),
                'name' => (string) ($lang->name ?? $slug),
                'slug' => $slug,
                'locale' => (string) ($lang->locale ?? ''),
                'is_rtl' => ! empty($lang->is_rtl),
                'flag_url' => (string) ($lang->flag_url ?? ''),
                'home_url' => (string) ($lang->home_url ?? ''),
                'is_default' => $slug !== '' && $slug === $defaultSlug,
            ];
        }

        return $result;
    }
}
