<?php

namespace GeneroWP\MCP\Concerns;

trait AcfAware
{
    /**
     * Field types ACF stores as sent, so a stored value can tell a refused
     * write from an unchanged one.
     *
     * @var list<string>
     */
    private static array $comparableAcfTypes = ['text', 'textarea', 'number', 'range', 'email', 'url', 'password', 'wysiwyg', 'oembed', 'color_picker', 'radio', 'button_group'];

    private static function acfAvailable(): bool
    {
        return function_exists('get_field_objects') && function_exists('update_field');
    }

    /**
     * Update ACF fields on a post using update_field() so ACF hooks fire
     * (bidirectional relationships, validation, etc.).
     *
     * @param  array<string, mixed>  $fields
     * @return array<string, string> Field key → why it was not saved.
     */
    private static function updateAcfFields(int $postId, array $fields): array
    {
        if (! self::acfAvailable()) {
            return array_fill_keys(array_map('strval', array_keys($fields)), 'ACF is not active.');
        }

        // update_field() stores as given; ACF's own form and REST saves filter
        // for users who may not post unfiltered HTML, so this does too.
        $allowUnfiltered = function_exists('acf_allow_unfiltered_html') ? acf_allow_unfiltered_html() : current_user_can('unfiltered_html');

        // Build the allowlist from active field groups whose location rules
        // match this post and current user (post_type, template, current_user_role,
        // etc.), rather than acf_get_field()'s global lookup across all groups.
        $allowedFields = self::allowedAcfFieldsForPost($postId);

        $errors = [];
        foreach ($fields as $key => $value) {
            $keyStr = (string) $key;
            // Strings only: wp_kses_post_deep() would turn null, which ACF
            // reads as delete, and false into ''.
            if (! $allowUnfiltered) {
                $value = map_deep($value, fn ($item) => is_string($item) ? wp_kses_post($item) : $item);
            }
            $fieldObj = $allowedFields[$keyStr] ?? null;
            if (! $fieldObj) {
                $errors[$keyStr] = 'Not an active ACF field available for this post and user.';

                continue;
            }
            $fieldName = (string) ($fieldObj['name'] ?? '');
            if ($fieldName !== '' && ! current_user_can('edit_post_meta', $postId, $fieldName)) {
                $errors[$keyStr] = 'You do not have permission to edit this ACF field.';

                continue;
            }
            $comparable = in_array($fieldObj['type'] ?? '', self::$comparableAcfTypes, true);
            $stored = $comparable ? acf_get_value($postId, $fieldObj) : null;
            // update_field() ends in update_metadata(), which unslashes.
            $saved = update_field($fieldObj['key'], wp_slash($value), $postId);
            // It is also false when the value was already stored. A refusal
            // leaves the stored value as it was and unlike the one sent; one
            // that ACF reshaped or sanitized on the way in is not a refusal.
            // Groups, repeaters, dates are stored in another shape than sent,
            // so only plain fields are judged.
            if (! $saved && $comparable) {
                $after = acf_get_value($postId, $fieldObj);
                if ($after === $stored && $after != $value) {
                    $errors[$keyStr] = 'ACF did not save the value.';
                }
            }
        }

        return $errors;
    }

    /**
     * Top-level ACF fields from active field groups whose location rules match
     * the given post and current user, indexed by both field key and field name.
     *
     * @return array<string, array<string, mixed>>
     */
    private static function allowedAcfFieldsForPost(int $postId): array
    {
        if (! function_exists('acf_get_field_groups') || ! function_exists('acf_get_fields')) {
            return [];
        }

        $postType = get_post_type($postId);
        if (! is_string($postType) || $postType === '') {
            return [];
        }

        $groups = acf_get_field_groups([
            'post_id' => $postId,
            'post_type' => $postType,
        ]);

        $allowed = [];
        foreach ((array) $groups as $group) {
            if (empty($group['active'])) {
                continue;
            }

            foreach ((array) acf_get_fields($group) as $field) {
                if (! is_array($field) || empty($field['key'])) {
                    continue;
                }
                $allowed[(string) $field['key']] = $field;
                if (! empty($field['name'])) {
                    $allowed[(string) $field['name']] = $field;
                }
            }
        }

        return $allowed;
    }
}
