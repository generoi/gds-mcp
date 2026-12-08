<?php

namespace GeneroWP\MCP\Integrations\CacheTags;

use Genero\Sage\CacheTags\Actions\Site;
use Genero\Sage\CacheTags\CacheTags;
use GeneroWP\MCP\Abilities\HelpAbility;
use WP_Error;

/**
 * Cache clearing via sage-cachetags, which abstracts Kinsta, Fastly,
 * WP Super Cache, SiteGround, etc.
 *
 * When the Site action is enabled (multisite-aware), tags are prefixed
 * with site:N: (e.g. site:1:post:123) and a full-site purge uses
 * site:N tags instead of a global flush.
 */
final class ClearCacheAbility
{
    public static function register(): void
    {
        HelpAbility::registerAbility('gds/cache-clear', [
            'label' => 'Clear Cache',
            'description' => self::buildDescription(),
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'type' => [
                        'type' => 'string',
                        'description' => 'flush = clear all pages for the current site. tags = purge specific content by cache tags.',
                        'default' => 'flush',
                        'enum' => ['flush', 'tags'],
                    ],
                    'tags' => [
                        'type' => 'array',
                        'description' => self::buildTagsDescription(),
                        'items' => ['type' => 'string'],
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean'],
                    'message' => ['type' => 'string'],
                    'site_action' => ['type' => 'boolean', 'description' => 'Whether the Site action is active (tags are prefixed with site:N:).'],
                ],
            ],
            'permission_callback' => '__return_true',
            'execute_callback' => [new self, 'execute'],
            'meta' => [
                'annotations' => [
                    'readonly' => false,
                    'destructive' => false,
                    'idempotent' => true,
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function execute(mixed $input = []): array|WP_Error
    {
        if (! current_user_can('manage_options')) {
            return new WP_Error('forbidden', 'You do not have permission to clear the cache.', ['status' => 403]);
        }

        $input = (array) ($input ?? []);
        $type = $input['type'] ?? 'flush';

        if (! function_exists('app') || ! app()->bound(CacheTags::class)) {
            $why = 'sage-cachetags is not active, so the page cache cannot be reached from here. Clear it in the hosting dashboard.';
            // Flushing the object cache purges no tags. On multisite the
            // object cache is shared by the network, and flushing it would
            // hit every site.
            if ($type === 'tags' || is_multisite()) {
                return new WP_Error('page_cache_not_purged', 'Nothing was cleared: '.$why);
            }
            wp_cache_flush();

            return [
                'success' => true,
                'message' => 'The object cache was flushed, but no page cache was purged: '.$why,
                'site_action' => false,
            ];
        }

        $cacheTags = app(CacheTags::class);
        $siteActionEnabled = self::isSiteActionEnabled();

        // On multisite without the per-site Site action enabled, both flush()
        // and unprefixed tags purge the shared network cache across every site.
        if (is_multisite() && ! $siteActionEnabled && ! is_super_admin()) {
            return new WP_Error(
                'network_cache_forbidden',
                'On multisite without the per-site CacheTags Site action enabled, only network super admins may flush or purge cache tags.',
                ['status' => 403]
            );
        }

        if ($type === 'tags') {
            $rawTags = $input['tags'] ?? [];
            if (! is_array($rawTags) || empty($rawTags)) {
                return new WP_Error('missing_tags', 'At least one cache tag is required when using type=tags.');
            }

            $tags = self::validateTags($rawTags, $siteActionEnabled);
            if (is_wp_error($tags)) {
                return $tags;
            }

            $cacheTags->clear($tags);
            $result = $cacheTags->purgeQueued();

            return [
                'success' => $result,
                'message' => $result
                    ? sprintf('Purged %d cache tag(s): %s', count($tags), implode(', ', $tags))
                    : 'Cache tag purge failed.',
                'site_action' => $siteActionEnabled,
            ];
        }

        // Full flush -- sage-cachetags handles site IDs internally.
        $result = $cacheTags->flush();

        return [
            'success' => $result,
            'message' => $result ? 'Full cache flush completed.' : 'Cache flush failed.',
            'site_action' => $siteActionEnabled,
        ];
    }

    /**
     * Validate cache tags: enforce safe characters, cap count/length, and on
     * multisite with Site action enabled prevent non-super-admins from purging
     * another site's tags.
     *
     * @param  array<int|string, mixed>  $rawTags
     * @return list<string>|WP_Error
     */
    private static function validateTags(array $rawTags, bool $siteActionEnabled): array|WP_Error
    {
        if (count($rawTags) > 100) {
            return new WP_Error('too_many_tags', 'At most 100 cache tags may be purged in one call.');
        }

        $requireSitePrefix = is_multisite() && $siteActionEnabled && ! is_super_admin();
        $siteId = get_current_blog_id();
        $tags = [];

        foreach ($rawTags as $tag) {
            if (! is_string($tag) || $tag === '' || strlen($tag) > 200 || ! preg_match('/^[A-Za-z0-9:._-]+$/', $tag)) {
                return new WP_Error('invalid_cache_tag', 'Cache tags must be non-empty strings containing only letters, digits, ":", ".", "_", or "-".');
            }
            if ($requireSitePrefix && $tag !== "site:{$siteId}" && ! str_starts_with($tag, "site:{$siteId}:")) {
                return new WP_Error(
                    'cross_site_cache_tag',
                    sprintf('On multisite, cache tags must be prefixed with "site:%d:" (got "%s").', $siteId, $tag),
                    ['status' => 403]
                );
            }
            $tags[] = $tag;
        }

        return $tags;
    }

    private static function isSiteActionEnabled(): bool
    {
        if (! function_exists('config')) {
            return false;
        }

        $actions = config('cachetags.action', []);

        return is_array($actions) && in_array(Site::class, $actions, true);
    }

    private static function buildDescription(): string
    {
        $desc = 'Clear the site cache via sage-cachetags (handles Kinsta, Fastly, etc.). '
            .'Can flush the entire site or purge specific content by cache tag.';

        if (self::isSiteActionEnabled()) {
            $desc .= ' Site action is ENABLED — tags are prefixed with site:{blog_id}: (e.g. site:1:post:123).';
        }

        return $desc;
    }

    private static function buildTagsDescription(): string
    {
        if (self::isSiteActionEnabled()) {
            $siteId = get_current_blog_id();

            return 'Cache tags to purge (for type=tags). '
                ."Site action is enabled — all tags must be prefixed with site:{$siteId}: "
                ."(e.g. site:{$siteId}:post:123, site:{$siteId}:archive:post, site:{$siteId}:term:45).";
        }

        return 'Cache tags to purge (for type=tags). '
            .'Tag formats: post:{id}, term:{id}, archive:{post_type}, taxonomy:{taxonomy}, user:{id}.';
    }
}
