<?php

namespace GeneroWP\MCP\Abilities;

use GeneroWP\MCP\Concerns\PolylangAware;
use GeneroWP\MCP\Concerns\PostCopying;
use GeneroWP\MCP\Concerns\RestDelegation;
use GeneroWP\MCP\Undo\Reversible;
use WP_Error;

final class DuplicatePostAbility
{
    use PolylangAware;
    use PostCopying;
    use RestDelegation;
    use Reversible;

    public static function register(): void
    {
        HelpAbility::registerAbility('gds/posts-duplicate', [
            'label' => 'Duplicate Post',
            'description' => 'Clone a post with its content, meta, and taxonomy terms. The duplicate is created as a draft with a "(Copy)" title suffix. Optionally assign a different language.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => [
                        'type' => 'integer',
                        'description' => 'The post ID to duplicate.',
                    ],
                    'title' => [
                        'type' => 'string',
                        'description' => 'Custom title for the duplicate. Defaults to original title with "(Copy)" suffix.',
                    ],
                    'status' => [
                        'type' => 'string',
                        'description' => 'Status for the duplicate.',
                        'default' => 'draft',
                        'enum' => ['draft', 'publish', 'pending', 'private'],
                    ],
                    'lang' => [
                        'type' => 'string',
                        'description' => 'Polylang language slug for the duplicate (e.g. fi, en, sv). Omit to inherit the source language.',
                    ],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            'output_schema' => ['type' => 'object', 'additionalProperties' => true],
            'permission_callback' => '__return_true',
            'execute_callback' => [new self, 'execute'],
            'meta' => [
                'annotations' => [
                    'readonly' => false,
                    'destructive' => false,
                    'idempotent' => false,
                ],
            ],
        ]);
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function execute(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);
        $sourceId = (int) ($input['id'] ?? 0);
        $source = get_post($sourceId);

        if (! $source) {
            return new WP_Error('post_not_found', 'Source post not found.');
        }

        if (! current_user_can('edit_post', $sourceId)) {
            return new WP_Error('forbidden', 'You do not have permission to read this post.', ['status' => 403]);
        }

        // A copy would have none of the variations, which are posts of their own.
        if ($source->post_type === 'product' && has_term('variable', 'product_type', $sourceId)) {
            return new WP_Error('variable_product', 'Variable products cannot be duplicated here: the copy would have none of the variations. Use Duplicate in the WooCommerce products list instead.');
        }

        if (! ContentPostTypes::allows($source->post_type) || $source->post_type === 'attachment') {
            return new WP_Error('invalid_post_type', sprintf('Post type "%s" cannot be duplicated.', $source->post_type));
        }

        $typeObj = get_post_type_object($source->post_type);
        if (! $typeObj || ! current_user_can($typeObj->cap->create_posts)) {
            return new WP_Error('forbidden', 'You do not have permission to create posts of this type.', ['status' => 403]);
        }

        $title = $input['title'] ?? $source->post_title.' (Copy)';
        $status = $input['status'] ?? 'draft';

        if (in_array($status, ['publish', 'private', 'future'], true) && ! current_user_can($typeObj->cap->publish_posts)) {
            return new WP_Error('forbidden', 'You do not have permission to publish posts of this type.', ['status' => 403]);
        }

        if (! empty($input['lang']) && self::polylangAvailable() && ($langError = self::validateLanguage((string) $input['lang']))) {
            return $langError;
        }

        // wp_insert_post() unslashes its input; slash so serialized block
        // attributes keep their backslashes.
        $newId = wp_insert_post(wp_slash([
            'post_type' => $source->post_type,
            'post_title' => $title,
            'post_content' => $source->post_content,
            'post_excerpt' => $source->post_excerpt,
            'post_status' => $status,
            'post_password' => $source->post_password,
            'post_parent' => $source->post_parent,
            'menu_order' => $source->menu_order,
            'comment_status' => $source->comment_status,
            'ping_status' => $source->ping_status,
        ]), true);

        if (is_wp_error($newId)) {
            return $newId;
        }

        // The language goes first, as in translations-create: Polylang
        // assigns terms in the post's language. Only remap taxonomy terms and
        // primary-term meta when duplicating into a *different* language; a
        // same-language duplicate keeps the source post's terms as-is.
        $sourceLang = self::polylangAvailable() ? self::getPostLanguage($sourceId) : null;
        $targetLang = null;
        if (self::polylangAvailable()) {
            $lang = $input['lang'] ?? $sourceLang;
            if ($lang) {
                $targetLang = (string) $lang;
                pll_set_post_language($newId, $targetLang);
            }
        }
        $remapLang = ($targetLang !== null && $targetLang !== $sourceLang) ? $targetLang : null;

        self::copyPostMeta($sourceId, $newId, duplicate: true, targetLang: $remapLang);
        self::copyPostTaxonomies($sourceId, $newId, $source->post_type, $remapLang);

        $thumbnail = get_post_thumbnail_id($sourceId);
        if ($thumbnail) {
            set_post_thumbnail($newId, $thumbnail);
        }

        // Return canonical REST response
        $route = self::getRestRoute($source->post_type);
        if ($route) {
            $response = self::restGet("{$route}/{$newId}");
            if (! self::isRestError($response)) {
                $result = self::restResponseData($response);

                return $this->reversible($result, 'trash', ['id' => $newId], "Remove the duplicated post \"{$title}\"");
            }
        }

        // Fallback if no REST route
        $result = ['id' => $newId, 'source_id' => $sourceId];

        return $this->reversible($result, 'trash', ['id' => $newId], "Remove the duplicated post \"{$title}\"");
    }
}
