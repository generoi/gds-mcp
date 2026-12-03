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

        if (! current_user_can('edit_post', $postId)) {
            return array_fill_keys(array_map('strval', array_keys($fields)), 'You do not have permission to edit this post.');
        }

        // update_field() stores as given; ACF's own form and REST saves filter
        // for users who may not post unfiltered HTML, so this does too.
        $allowUnfiltered = function_exists('acf_allow_unfiltered_html') ? acf_allow_unfiltered_html() : current_user_can('unfiltered_html');

        $errors = [];
        foreach ($fields as $key => $value) {
            $keyStr = (string) $key;
            // Strings only: wp_kses_post_deep() would turn null, which ACF
            // reads as delete, and false into ''.
            if (! $allowUnfiltered) {
                $value = map_deep($value, fn ($item) => is_string($item) ? wp_kses_post($item) : $item);
            }
            // Only allow registered top-level ACF fields from an active field
            // group whose location rules match this post and current user.
            // (Note: ACF's acf_map_post_meta_caps() intentionally denies
            // edit_post_meta on its own field keys for all users so raw custom
            // field UI cannot bypass ACF, so we authorize via edit_post +
            // ACF's own field group visibility rules.)
            $fieldObj = acf_get_field($keyStr);
            if (! is_array($fieldObj) || ! self::isFieldAllowedForPost($fieldObj, $postId)) {
                $errors[$keyStr] = 'Not an active ACF field available for this post and user.';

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
     * Check that a field belongs directly to an active ACF field group whose
     * location rules match this post and current user (post_type, template,
     * current_user_role, etc.).
     *
     * @param  array<string, mixed>  $fieldObj
     */
    private static function isFieldAllowedForPost(array $fieldObj, int $postId): bool
    {
        $parent = $fieldObj['parent'] ?? null;
        if (! $parent || ! function_exists('acf_get_field_group') || ! function_exists('acf_get_field_group_visibility')) {
            return false;
        }

        $group = acf_get_field_group($parent);
        if (! is_array($group) || empty($group['active'])) {
            return false;
        }

        $postType = get_post_type($postId);
        if (! is_string($postType) || $postType === '') {
            return false;
        }

        return (bool) acf_get_field_group_visibility($group, [
            'post_id' => $postId,
            'post_type' => $postType,
        ]);
    }
}
