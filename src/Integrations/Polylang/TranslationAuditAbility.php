<?php

namespace GeneroWP\MCP\Integrations\Polylang;

use GeneroWP\MCP\Abilities\ContentPostTypes;
use GeneroWP\MCP\Abilities\HelpAbility;
use GeneroWP\MCP\Concerns\PolylangAware;
use WP_Error;
use WP_Query;

final class TranslationAuditAbility
{
    use PolylangAware;

    private const PER_PAGE = 200;

    public static function register(): void
    {
        HelpAbility::registerAbility('gds/translations-audit', [
            'label' => 'Translation Audit',
            'description' => 'Audit all content for missing translations. Reports which posts are untranslated, partially translated, or fully translated across all languages. Paged: summary counts cover the current page; use page/total_pages to walk the rest.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'post_type' => [
                        'type' => 'string',
                        'description' => 'Post type to audit. Omit to audit all public post types.',
                    ],
                    'lang' => [
                        'type' => 'string',
                        'description' => 'Filter to a specific target language (e.g. "en" to find content missing English translations).',
                    ],
                    'status' => [
                        'type' => 'string',
                        'description' => 'Post status to audit.',
                        'default' => 'publish',
                    ],
                    'per_page' => [
                        'type' => 'integer',
                        'description' => 'Posts to audit per page (default 200, max 500).',
                        'default' => self::PER_PAGE,
                    ],
                    'page' => [
                        'type' => 'integer',
                        'description' => 'Page number (1-based). See total_pages in the output.',
                        'default' => 1,
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'total' => ['type' => 'integer'],
                    'page' => ['type' => 'integer'],
                    'per_page' => ['type' => 'integer'],
                    'total_pages' => ['type' => 'integer'],
                    'summary' => [
                        'type' => 'object',
                        'properties' => [
                            'total_posts' => ['type' => 'integer'],
                            'fully_translated' => ['type' => 'integer'],
                            'partially_translated' => ['type' => 'integer'],
                            'untranslated' => ['type' => 'integer'],
                        ],
                    ],
                    'languages' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'slug' => ['type' => 'string'],
                                'name' => ['type' => 'string'],
                            ],
                        ],
                    ],
                    'by_type' => [
                        'type' => 'array',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'post_type' => ['type' => 'string'],
                                'total' => ['type' => 'integer'],
                                'missing' => [
                                    'type' => 'array',
                                    'items' => [
                                        'type' => 'object',
                                        'properties' => [
                                            'id' => ['type' => 'integer'],
                                            'title' => ['type' => 'string'],
                                            'source_language' => ['type' => 'string'],
                                            'missing_languages' => [
                                                'type' => 'array',
                                                'items' => ['type' => 'string'],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
            'permission_callback' => [self::class, 'permissionCheck'],
            'execute_callback' => [new self, 'execute'],
            'meta' => [
                'annotations' => [
                    'readonly' => true,
                    'destructive' => false,
                    'idempotent' => true,
                ],
            ],
        ]);
    }

    /**
     * Published content is visible to any editor; other statuses (drafts,
     * private, trash) may belong to other users.
     */
    public static function permissionCheck(mixed $input = []): bool
    {
        $status = ((array) ($input ?? []))['status'] ?? 'publish';

        return current_user_can($status === 'publish' ? 'edit_posts' : 'edit_others_posts');
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function execute(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        if (! self::polylangAvailable()) {
            return new WP_Error('polylang_not_active', 'Polylang is not active.');
        }

        $languages = self::getAllLanguages();
        $languageSlugs = array_column($languages, 'slug');
        $targetLanguage = $input['lang'] ?? null;
        if ($targetLanguage !== null && $targetLanguage !== '') {
            if (! is_string($targetLanguage) || ! in_array($targetLanguage, $languageSlugs, true)) {
                return new WP_Error('invalid_language', sprintf(
                    'Invalid language "%s". Available: %s.',
                    (string) $targetLanguage,
                    implode(', ', $languageSlugs)
                ));
            }
        }
        $status = $input['status'] ?? 'publish';
        $perPage = max(1, min(500, (int) ($input['per_page'] ?? self::PER_PAGE)));
        $page = max(1, (int) ($input['page'] ?? 1));

        // Only the types and statuses the content-* tools work with: a raw
        // post_type would list privacy requests (user_request) by title,
        // which is the requester's email address.
        if (! is_string($status) || ! ContentPostTypes::allowsStatus($status)) {
            return new WP_Error('invalid_status', 'This status cannot be audited.');
        }

        // Determine post types to audit.
        if (! empty($input['post_type'])) {
            if (! is_string($input['post_type']) || ! ContentPostTypes::allows($input['post_type'])) {
                return new WP_Error('invalid_post_type', 'post_type must be one of the types the content-* tools list.');
            }
            $postTypes = [$input['post_type']];
        } else {
            $postTypes = get_post_types(['public' => true], 'names');
            $postTypes = array_values(array_intersect(array_diff($postTypes, ['attachment']), ContentPostTypes::names()));
        }

        $totalPosts = 0;
        $fullyTranslated = 0;
        $partiallyTranslated = 0;
        $untranslated = 0;
        $byType = [];

        $query = new WP_Query([
            'post_type' => $postTypes,
            'post_status' => $status,
            'posts_per_page' => $perPage,
            'paged' => $page,
            'orderby' => 'ID',
            'order' => 'ASC',
            'fields' => 'ids',
            'lang' => '', // Disable Polylang's automatic language filtering.
        ]);

        $postsByType = [];
        foreach ($query->posts as $postId) {
            // The status check above is coarse; a private post or another
            // user's draft may still be one this caller cannot read.
            if (! current_user_can('read_post', $postId)) {
                continue;
            }
            $postsByType[get_post_type($postId)][] = $postId;
        }

        foreach ($postsByType as $postType => $postIds) {
            $typeMissing = [];
            $typeTotal = 0;

            foreach ($postIds as $postId) {
                $translations = pll_get_post_translations($postId);

                // Report each translation group once, at its lowest-id member
                // with the same status — stable across pages.
                foreach ($translations as $siblingId) {
                    if ($siblingId < $postId && get_post_status($siblingId) === get_post_status($postId)) {
                        continue 2;
                    }
                }
                // A post written in the target language, with no other
                // language, is not a translation into it: leave it out.
                if ($targetLanguage && array_keys($translations) === [$targetLanguage]) {
                    continue;
                }
                $typeTotal++;

                // Find missing languages.
                $missingLangs = [];
                foreach ($languageSlugs as $slug) {
                    if ($targetLanguage && $slug !== $targetLanguage) {
                        continue;
                    }
                    if (empty($translations[$slug])) {
                        $missingLangs[] = $slug;
                    }
                }

                // Partial means it has a translation, just not every one asked
                // for; a post alone in its group is untranslated. Counting the
                // missing languages instead calls every post partial once
                // `lang` narrows them to one.
                if (empty($missingLangs)) {
                    $fullyTranslated++;
                } elseif (count($translations) > 1) {
                    $partiallyTranslated++;
                }

                if (! empty($missingLangs)) {
                    $sourcePost = get_post($postId);
                    $typeMissing[] = [
                        'id' => $postId,
                        'title' => $sourcePost ? $sourcePost->post_title : '(unknown)',
                        'source_language' => self::getPostLanguage($postId) ?? 'unknown',
                        'missing_languages' => $missingLangs,
                    ];
                }
            }

            $totalPosts += $typeTotal;

            if (! empty($typeMissing) || $typeTotal > 0) {
                $byType[] = [
                    'post_type' => $postType,
                    'total' => $typeTotal,
                    'missing' => $typeMissing,
                ];
            }
        }

        $untranslated = $totalPosts - $fullyTranslated - $partiallyTranslated;

        return [
            'total' => (int) $query->found_posts,
            'page' => $page,
            'per_page' => $perPage,
            'total_pages' => (int) $query->max_num_pages,
            'summary' => [
                'total_posts' => $totalPosts,
                'fully_translated' => $fullyTranslated,
                'partially_translated' => $partiallyTranslated,
                'untranslated' => $untranslated,
            ],
            'languages' => $languages,
            'by_type' => $byType,
        ];
    }
}
