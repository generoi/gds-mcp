<?php

namespace GeneroWP\MCP\Integrations\Polylang;

use GeneroWP\MCP\Abilities\HelpAbility;
use GeneroWP\MCP\Concerns\PolylangAware;
use GeneroWP\MCP\Undo\Reversible;
use PLL_MO;
use WP_Error;

final class UpdateStringTranslationAbility
{
    use PolylangAware;
    use Reversible;

    public static function register(): void
    {
        HelpAbility::registerAbility('gds/strings-update', [
            'label' => 'Update String Translation',
            'description' => 'Update the translation of a registered Polylang string for a specific language. Use gds/strings-list first to find the exact string value to translate; a string that is not registered is refused.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'string' => [
                        'type' => 'string',
                        'description' => 'The original (source) string value to translate. Must match exactly.',
                    ],
                    'lang' => [
                        'type' => 'string',
                        'description' => 'Target language slug (e.g. fi, en, sv).',
                    ],
                    'translation' => [
                        'type' => 'string',
                        'description' => 'The translated string value.',
                    ],
                ],
                'required' => ['string', 'lang', 'translation'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'string' => ['type' => 'string'],
                    'lang' => ['type' => 'string'],
                    'translation' => ['type' => 'string'],
                    'previous' => ['type' => ['string', 'null']],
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
        $input = (array) ($input ?? []);
        if (! self::polylangAvailable() || ! class_exists('PLL_MO')) {
            return new WP_Error('polylang_not_active', 'Polylang is not active.');
        }

        $string = isset($input['string']) ? (string) $input['string'] : '';
        $language = isset($input['lang']) ? (string) $input['lang'] : '';
        $translation = isset($input['translation']) ? (string) $input['translation'] : '';

        if ($string === '' || $language === '' || $translation === '') {
            return new WP_Error('missing_fields', 'string, language, and translation are all required.');
        }

        // Validate language.
        $langObject = \PLL()->model->get_language($language);
        if (! $langObject) {
            $validLanguages = array_column(self::getAllLanguages(), 'slug');

            return new WP_Error('invalid_language', sprintf(
                'Invalid language "%s". Valid languages: %s',
                $language,
                implode(', ', $validLanguages)
            ));
        }

        // Polylang shows and uses translations only of registered strings.
        if (! isset(RegisteredStrings::all()[md5($string)])) {
            return new WP_Error('string_not_registered', sprintf(
                '"%s" is not a registered Polylang string. Use gds/strings-list to find the exact source string. A string the theme registered recently is picked up the next time someone opens wp-admin.',
                $string
            ));
        }

        // Load existing translations for this language.
        $mo = new PLL_MO;
        $mo->import_from_db($langObject);

        // Get previous translation from stored entries so a same-as-source
        // translation or "0" is preserved instead of treated as missing.
        $prevEntry = $mo->entries[$string] ?? null;
        $previous = ($prevEntry && isset($prevEntry->translations[0]) && $prevEntry->translations[0] !== '')
            ? (string) $prevEntry->translations[0]
            : null;
        $translation = RegisteredStrings::sanitizeTranslation($string, $translation, $mo->translate_if_any($string));

        // Add/update the translation entry.
        $mo->add_entry($mo->make_entry($string, $translation));

        // Save back to database.
        $mo->export_to_db($langObject);

        $result = [
            'string' => $string,
            'lang' => $language,
            'translation' => $translation,
            'previous' => $previous,
        ];

        // Restore the prior value. When there was no prior translation,
        // $previous is null and the empty-string restore clears the entry.
        return $this->reversible(
            $result,
            'restore-string',
            ['string' => $string, 'lang' => $language, 'translation' => (string) ($previous ?? '')],
            sprintf('Revert the "%s" translation', $string),
        );
    }
}
