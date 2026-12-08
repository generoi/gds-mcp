<?php

namespace GeneroWP\MCP\Concerns;

use GeneroWP\MCP\Undo\RestoreSnapshot;

trait PostCopying
{
    /**
     * WooCommerce identifiers that must be unique, and sales and review stats
     * that belong to one product. A duplicate is a different product, so it
     * starts without them; a translation is the same product, and Polylang for
     * WooCommerce shares them across its languages. (A static property: traits
     * can hold constants only from PHP 8.2.)
     *
     * @var list<string>
     */
    private static array $productIdentityMeta = ['_sku', '_global_unique_id', 'total_sales', '_wc_average_rating', '_wc_rating_count', '_wc_review_count'];

    /**
     * Copy meta from one post to another, including underscore-prefixed meta
     * such as `_wp_page_template`, SEO fields and ACF field references.
     *
     * @param  bool  $duplicate  A new, separate post rather than a translation of the source.
     * @param  string|null  $targetLang  When set, cross-language Yoast primary term IDs are remapped or skipped.
     */
    protected static function copyPostMeta(int $sourceId, int $targetId, bool $duplicate, ?string $targetLang = null): void
    {
        $allMeta = get_post_meta($sourceId);

        foreach ($allMeta as $key => $values) {
            $key = (string) $key;
            if (self::isPerPostMeta($key) || ($duplicate && in_array($key, self::$productIdentityMeta, true))) {
                continue;
            }

            if ($targetLang !== null && str_starts_with($key, '_yoast_wpseo_primary_')) {
                $taxonomy = substr($key, strlen('_yoast_wpseo_primary_'));
                if ($taxonomy !== ''
                    && function_exists('pll_is_translated_taxonomy')
                    && pll_is_translated_taxonomy($taxonomy)
                    && function_exists('pll_get_term')) {
                    foreach ($values as $value) {
                        $termId = (int) $value;
                        $translated = $termId > 0 ? (int) pll_get_term($termId, $targetLang) : 0;
                        if ($translated > 0) {
                            add_post_meta($targetId, wp_slash($key), (string) $translated);
                        }
                    }

                    continue;
                }
            }

            // add_post_meta() unslashes both key and value, so re-slash raw DB
            // strings and restrict unserialize() to stdClass only.
            foreach ($values as $value) {
                add_post_meta($targetId, wp_slash($key), wp_slash(self::safeUnserializeMeta((string) $value)));
            }
        }
    }

    /**
     * Unserialize a raw DB meta string without allowing arbitrary PHP class
     * instantiation. Preserves malformed or disallowed-class payloads as safe
     * strings rather than instantiating gadgets or wiping them to false.
     */
    protected static function safeUnserializeMeta(string $value): mixed
    {
        if (! is_serialized($value)) {
            return $value;
        }

        $trimmed = trim($value);
        // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_unserialize -- allowed_classes is explicitly restricted.
        $decoded = @unserialize($trimmed, ['allowed_classes' => [\stdClass::class]]);
        if ($decoded === false && $trimmed !== 'b:0;') {
            return $value;
        }

        return self::hasIncompleteClass($decoded) ? $value : $decoded;
    }

    /**
     * @param  \SplObjectStorage<\stdClass, null>|null  $seen
     */
    private static function hasIncompleteClass(mixed $value, ?\SplObjectStorage $seen = null): bool
    {
        if ($value instanceof \__PHP_Incomplete_Class) {
            return true;
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                if (self::hasIncompleteClass($item, $seen)) {
                    return true;
                }
            }
        }
        if ($value instanceof \stdClass) {
            $seen ??= new \SplObjectStorage;
            if ($seen->contains($value)) {
                return false;
            }
            $seen->attach($value);
            foreach ((array) $value as $item) {
                if (self::hasIncompleteClass($item, $seen)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Meta that belongs to one post's lifecycle and must not follow a copy:
     * edit locks, slug/trash bookkeeping, Polylang internals, the featured
     * image (set separately, translated where media is), attachment file
     * pointers (two posts sharing one file would delete it with either), Yoast
     * redirect and canonical (the copy would redirect to, or canonicalise to,
     * its source).
     */
    private static function isPerPostMeta(string $key): bool
    {
        $keys = [
            ...RestoreSnapshot::BOOKKEEPING_META,
            '_wp_desired_post_slug', '_thumbnail_id', '_encloseme', '_pingme',
            '_wp_attached_file', '_wp_attachment_metadata', '_wp_attachment_backup_sizes',
            '_yoast_wpseo_redirect', '_yoast_wpseo_canonical',
        ];

        return in_array($key, $keys, true) || str_starts_with($key, '_pll_') || str_starts_with($key, '_wp_trash_');
    }

    /**
     * Copy taxonomy terms from one post to another, excluding Polylang internals.
     * When $targetLang is provided, terms in Polylang-translated taxonomies are
     * mapped to their translated term IDs (untranslated terms are skipped so
     * source-language terms are never attached to the translated post).
     */
    protected static function copyPostTaxonomies(int $sourceId, int $targetId, string $postType, ?string $targetLang = null): void
    {
        $taxonomies = get_object_taxonomies($postType, 'names');
        $taxonomies = array_diff($taxonomies, ['language', 'post_translations', 'term_language', 'term_translations']);

        foreach ($taxonomies as $taxonomy) {
            $terms = get_the_terms($sourceId, $taxonomy);
            if (! $terms || is_wp_error($terms)) {
                continue;
            }

            $termIds = array_map('intval', array_column($terms, 'term_id'));
            if ($targetLang !== null
                && function_exists('pll_is_translated_taxonomy')
                && pll_is_translated_taxonomy($taxonomy)
                && function_exists('pll_get_term')) {
                $termIds = array_values(array_unique(array_filter(array_map(
                    static fn (int $termId): int => (int) pll_get_term($termId, $targetLang),
                    $termIds
                ))));
                if ($termIds === []) {
                    continue;
                }
            }

            wp_set_object_terms($targetId, $termIds, $taxonomy);
        }
    }
}
