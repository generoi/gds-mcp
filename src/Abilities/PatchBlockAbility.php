<?php

namespace GeneroWP\MCP\Abilities;

use GeneroWP\MCP\Blocks\MarkupLint;
use GeneroWP\MCP\Concerns\ResolvesPostId;
use GeneroWP\MCP\Undo\Reversible;
use GeneroWP\MCP\Undo\Snapshot;
use WP_Block_Type_Registry;
use WP_Error;
use WP_HTML_Tag_Processor;

final class PatchBlockAbility
{
    use ResolvesPostId;
    use Reversible;

    private const OPERATION_FIELDS = [
        'action', 'block_name', 'occurrence', 'attrs', 'set_attrs',
        'remove_attrs', 'inner_html', 'inner_blocks', 'search_depth',
        'position', 'markup',
    ];

    private const OPERATION_SCHEMA = [
        'type' => 'object',
        'properties' => [
            'action' => [
                'type' => 'string',
                'description' => 'Operation type: "patch" (default), "insert", or "delete".',
                'enum' => ['patch', 'insert', 'delete'],
                'default' => 'patch',
            ],
            'block_name' => [
                'type' => 'string',
                'description' => 'Block name to find (e.g. "gds/card", "core/heading"). For insert: the reference block.',
            ],
            'occurrence' => [
                'type' => 'integer',
                'description' => 'Which occurrence to target (1-based). Default: 1. Use 0 for ALL (patch/delete only).',
                'default' => 1,
            ],
            'attrs' => [
                'type' => 'object',
                'description' => 'Patch: merge attributes (existing preserved, provided override).',
            ],
            'set_attrs' => [
                'type' => 'object',
                'description' => 'Patch: replace ALL attributes.',
            ],
            'remove_attrs' => [
                'type' => 'array',
                'items' => ['type' => 'string'],
                'description' => 'Patch: attribute keys to remove.',
            ],
            'inner_html' => [
                'type' => 'string',
                'description' => 'Patch: replace the FULL innerHTML including HTML tags (leaf blocks only). Must include the complete inner markup, e.g. for a button: \'<div class="wp-block-button"><a class="wp-block-button__link" href="...">Text</a></div>\'. NEVER pass plain text — always include the wrapping HTML. Read the block first with content-read to see the current structure. For URL changes, prefer attrs only (auto-syncs to HTML for static blocks).',
            ],
            'inner_blocks' => [
                'type' => 'string',
                'description' => 'Patch: replace inner blocks with new block markup.',
            ],
            'position' => [
                'type' => 'string',
                'description' => 'Insert: where to insert relative to the target block. "before", "after" (default), "prepend" (first child), "append" (last child).',
                'enum' => ['before', 'after', 'prepend', 'append'],
                'default' => 'after',
            ],
            'markup' => [
                'type' => 'string',
                'description' => 'Insert: block markup to insert (parsed via parse_blocks).',
            ],
            'search_depth' => [
                'type' => 'integer',
                'description' => 'Max recursion depth (default: 10, 1 = top-level only).',
                'default' => 10,
            ],
        ],
        'required' => ['block_name'],
    ];

    public static function register(): void
    {
        HelpAbility::registerAbility('gds/blocks-patch', [
            'label' => 'Patch Block',
            'description' => 'Modify, insert, or delete blocks within a post without resending its content. To find a target id, call gds/content-list first — do not query REST endpoints directly. Finds blocks by name (+ occurrence) and patches attributes/content, inserts new blocks before/after/inside, or deletes blocks. Read the post with gds/content-read first: content.raw shows each block as <!-- wp:name {attrs} -->. Examples: fix a stat prefix with {block_name: "gds/count-up-item", occurrence: 1, attrs: {prefix: "jopa ", displayPrefix: true}}; set a block style or custom class with attrs {className: "is-style-stripes"} (the HTML class follows); clear it with remove_attrs: ["className"]. Supports batch operations; a batch is all or nothing — if any operation fails, none is saved. When you change attrs that have a source definition in block.json (e.g. url → href), the rendered HTML is auto-synced. For other changes to rendered HTML, use inner_html; when an attr cannot be synced, a warning says so and you must patch inner_html too. Markup in insert markup and inner_blocks must use registered block names. A core/block is a synced pattern: it takes no inner blocks or inner_html (they are discarded on save), so edit the wp_block post its ref attribute points to instead. Unknown attributes, invalid values and raw values equal to a theme preset come back in `warnings`. Templates and template parts can be addressed by their composite REST id ("{theme}//{slug}", e.g. "gds//footer", "gds//footer___sv") in addition to a numeric post id.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => [
                        'type' => ['integer', 'string'],
                        'description' => 'The post ID containing the block(s). Numeric, or a composite template id "{theme}//{slug}" (e.g. "gds//footer", "gds//footer___sv") for wp_template / wp_template_part. File-based template parts (no DB override) are not patchable — edit the theme file directly or customize via the Site Editor first.',
                    ],
                    // Single operation fields.
                    ...array_map(fn ($p) => $p, self::OPERATION_SCHEMA['properties']),
                    // Batch operations.
                    'operations' => [
                        'type' => 'array',
                        'items' => self::OPERATION_SCHEMA,
                        'description' => 'Array of operations. All applied in one parse/serialize round-trip.',
                    ],
                    'quiet' => [
                        'type' => 'boolean',
                        'description' => 'Leave the updated content out of the result. The per-operation results still confirm the change. Default: true. Pass false to get the updated content back.',
                        'default' => true,
                    ],
                ],
                'required' => ['id'],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'success' => ['type' => 'boolean'],
                    'id' => ['type' => 'integer'],
                    'results' => ['type' => 'array'],
                    'total_modified' => ['type' => 'integer'],
                    'warnings' => ['type' => 'array', 'items' => ['type' => 'string']],
                    'content' => ['type' => 'string'],
                    'modified' => ['type' => 'string'],
                ],
            ],
            'permission_callback' => '__return_true',
            'execute_callback' => [new self, 'execute'],
            'meta' => [
                'annotations' => [
                    'readonly' => false,
                    'destructive' => false,
                    // Inserts add a block on every call; deletes remove the
                    // next match.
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

        $postId = self::resolvePostId($input['id'] ?? null);
        if (is_wp_error($postId)) {
            return $postId;
        }
        if (! $postId) {
            return new WP_Error('missing_id', 'id is required.');
        }

        $post = get_post($postId);
        if (! $post) {
            return new WP_Error('post_not_found', 'Post not found.');
        }

        if (! current_user_can('edit_post', $postId)) {
            return new WP_Error('forbidden', 'You do not have permission to edit this post.', ['status' => 403]);
        }

        if (! ContentPostTypes::allows($post->post_type)) {
            return new WP_Error('invalid_post_type', sprintf('Post type "%s" cannot be patched.', $post->post_type));
        }

        $operations = self::normalizeOperations($input);
        if (is_wp_error($operations)) {
            return $operations;
        }

        $blocks = parse_blocks($post->post_content);

        $results = [];
        $totalModified = 0;
        $warnings = [];

        foreach ($operations as $i => $op) {
            $action = $op['action'] ?? 'patch';
            $blockName = $op['block_name'];
            $occurrence = (int) ($op['occurrence'] ?? 1);
            $searchDepth = max(1, min((int) ($op['search_depth'] ?? 10), 50));

            $modifiedCount = 0;
            $opWarnings = self::lintOperation($op, $action, $blockName);
            $error = is_wp_error($opWarnings) ? $opWarnings : match ($action) {
                'patch' => self::applyPatch($blocks, $blockName, $occurrence, $searchDepth, $op, $modifiedCount, $opWarnings),
                'insert' => self::applyInsert($blocks, $blockName, $occurrence, $searchDepth, $op, $modifiedCount),
                'delete' => self::applyDelete($blocks, $blockName, $occurrence, $searchDepth, $modifiedCount),
                default => new WP_Error('invalid_action', "Unknown action: {$action}"),
            };
            if (! is_wp_error($opWarnings)) {
                foreach (array_unique($opWarnings) as $warning) {
                    $warnings[] = "operations[{$i}]: {$warning}";
                }
            }

            $results[] = [
                'action' => $action,
                'block_name' => $blockName,
                'occurrence' => $occurrence,
                'modified_count' => $modifiedCount,
                'error' => $error ? $error->get_error_message() : null,
            ];

            $totalModified += $modifiedCount;
        }

        // A batch is all or nothing: later operations may rely on earlier
        // ones, so one failure saves none of them.
        $failed = array_filter($results, fn ($r) => $r['error'] !== null);
        if (count($failed) === count($results)) {
            return new WP_Error('all_operations_failed', 'No blocks were modified.', ['results' => $results]);
        }
        if ($failed) {
            return new WP_Error(
                'operation_failed',
                sprintf('Nothing was saved: %d of %d operations failed (%s). Fix them and resend the batch.', count($failed), count($results), implode('; ', array_column($failed, 'error'))),
                ['results' => $results],
            );
        }

        $newContent = serialize_blocks($blocks);

        // Capture the content before overwriting it; nothing else changes.
        $before = Snapshot::postContent($postId);

        // wp_update_post() runs its data through wp_unslash(), so serialized
        // block content with backslashes is corrupted unless slashed first.
        $updateResult = wp_update_post([
            'ID' => $postId,
            'post_content' => wp_slash($newContent),
        ], true);

        if (is_wp_error($updateResult)) {
            return $updateResult;
        }

        $updated = get_post($postId);

        $result = [
            'success' => true,
            'id' => $postId,
            'results' => $results,
            'total_modified' => $totalModified,
        ];
        if ($warnings) {
            $result['warnings'] = $warnings;
        }
        if (! ($input['quiet'] ?? true)) {
            $result['content'] = $updated->post_content;
        }
        $result['modified'] = $updated->post_modified_gmt;

        if ($before) {
            $result = $this->reversible($result, 'restore-post-content', $before, "Revert block changes to \"{$post->post_title}\"");
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return list<array<string, mixed>>|WP_Error
     */
    private static function normalizeOperations(array $input): array|WP_Error
    {
        $operations = [];

        if (! empty($input['operations']) && is_array($input['operations'])) {
            foreach ($input['operations'] as $i => $op) {
                $op = (array) $op;
                if (empty($op['block_name'])) {
                    return new WP_Error('missing_block_name', "operations[{$i}] is missing block_name.");
                }
                $action = $op['action'] ?? 'patch';
                if ($action === 'patch' && ! self::hasPatchFields($op)) {
                    return new WP_Error('no_patch', "operations[{$i}] has no patch fields.");
                }
                if ($action === 'insert' && empty($op['markup'])) {
                    return new WP_Error('missing_markup', "operations[{$i}] insert requires markup.");
                }
                if ($error = self::guardOccurrenceZeroContent($op, "operations[{$i}]")) {
                    return $error;
                }
                $operations[] = $op;
            }
        }

        if (! empty($input['block_name'])) {
            $singleOp = array_intersect_key($input, array_flip(self::OPERATION_FIELDS));
            $action = $singleOp['action'] ?? 'patch';

            if ($action === 'patch' && ! self::hasPatchFields($singleOp) && empty($operations)) {
                return new WP_Error('no_patch', 'Patch requires at least one of: attrs, set_attrs, remove_attrs, inner_html, inner_blocks.');
            }
            if ($action === 'insert' && empty($singleOp['markup'])) {
                return new WP_Error('missing_markup', 'Insert requires markup.');
            }
            if ($error = self::guardOccurrenceZeroContent($singleOp, 'patch')) {
                return $error;
            }

            if ($action !== 'patch' || self::hasPatchFields($singleOp)) {
                $operations[] = $singleOp;
            }
        }

        if (empty($operations)) {
            return new WP_Error('no_operations', 'Provide block_name with action/patch fields, or an operations array.');
        }

        return $operations;
    }

    /**
     * @param  array<string, mixed>  $op
     */
    private static function hasPatchFields(array $op): bool
    {
        return isset($op['attrs']) || isset($op['set_attrs']) || isset($op['remove_attrs'])
            || isset($op['inner_html']) || isset($op['inner_blocks']);
    }

    /**
     * Guard the destructive "broadcast" footgun: occurrence:0 (ALL) combined
     * with inner_html / inner_blocks would write the SAME content into every
     * matching block — e.g. occurrence:0 inner_html on core/paragraph overwrites
     * every paragraph on the page with identical text. attrs/set_attrs/
     * remove_attrs with occurrence:0 stay allowed — applying one attribute to
     * all matches is a legitimate bulk edit.
     *
     * @param  array<string, mixed>  $op
     */
    private static function guardOccurrenceZeroContent(array $op, string $where): ?WP_Error
    {
        $action = $op['action'] ?? 'patch';
        if ((int) ($op['occurrence'] ?? 1) !== 0) {
            return null;
        }
        // An insert goes in one place; 0 used to mean the first match.
        if ($action === 'insert') {
            return new WP_Error('occurrence_zero_insert', "{$where}: occurrence:0 (ALL) is for patch and delete only. Give the occurrence (1-based) to insert at.");
        }
        if ($action !== 'patch') {
            return null;
        }

        if (isset($op['inner_html']) || isset($op['inner_blocks'])) {
            return new WP_Error(
                'occurrence_zero_content',
                "{$where}: occurrence:0 (ALL) cannot be combined with inner_html/inner_blocks — "
                .'it would overwrite every matching block with identical content. Target a specific '
                .'occurrence (1-based), or to change text wherever it appears use the gds/content-replace tool.',
            );
        }

        return null;
    }

    /**
     * Check the markup and attributes an operation writes, before it is
     * applied. Markup that cannot render is refused; the rest is warned about.
     *
     * @param  array<string, mixed>  $op
     * @return list<string>|WP_Error
     */
    private static function lintOperation(array $op, string $action, string $blockName): array|WP_Error
    {
        $markup = match ($action) {
            'insert' => $op['markup'] ?? null,
            'patch' => $op['inner_blocks'] ?? null,
            default => null,
        };
        $warnings = is_string($markup) ? MarkupLint::markup($markup) : [];
        if (is_wp_error($warnings) || $action !== 'patch') {
            return $warnings;
        }

        foreach (['attrs', 'set_attrs'] as $field) {
            if (isset($op[$field])) {
                array_push($warnings, ...MarkupLint::attrs($blockName, (array) $op[$field]));
            }
        }

        return $warnings;
    }

    // ── Patch ───────────────────────────────────────────────────────────────

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  array<string, mixed>  $op
     * @param  list<string>  $warnings
     */
    private static function applyPatch(
        array &$blocks,
        string $blockName,
        int $occurrence,
        int $searchDepth,
        array $op,
        int &$modifiedCount,
        array &$warnings,
    ): ?WP_Error {
        $matchCount = 0;
        $error = null;

        self::walkBlocks($blocks, $blockName, $occurrence, $searchDepth, 0, $matchCount, $modifiedCount, $error, function (&$block) use ($op, $blockName, &$warnings) {
            // A synced pattern renders its wp_block post; content here is dropped.
            if ($blockName === 'core/block' && (isset($op['inner_html']) || isset($op['inner_blocks']))) {
                return MarkupLint::syncedPatternError($block['attrs']['ref'] ?? null);
            }

            $oldAttrs = $block['attrs'] ?? [];

            if (isset($op['attrs'])) {
                $block['attrs'] = array_merge($oldAttrs, (array) $op['attrs']);
            }
            if (isset($op['set_attrs'])) {
                $block['attrs'] = (array) $op['set_attrs'];
            }
            if (isset($op['remove_attrs'])) {
                foreach ($op['remove_attrs'] as $key) {
                    unset($block['attrs'][$key]);
                }
            }

            if (isset($op['inner_html'])) {
                if (! empty($block['innerBlocks'])) {
                    return new WP_Error('has_inner_blocks', 'Cannot set inner_html on a block with inner blocks.');
                }

                $newHtml = $op['inner_html'];

                // Failsafe: if the current innerHTML has HTML tags but the new
                // value is plain text, the LLM likely forgot the wrapper markup.
                // Reject to prevent destroying block structure.
                $currentHasHtml = isset($block['innerHTML']) && preg_match('/<[a-z][\s\S]*>/i', $block['innerHTML']);
                $newHasHtml = preg_match('/<[a-z][\s\S]*>/i', $newHtml);

                if ($currentHasHtml && ! $newHasHtml && trim($newHtml) !== '') {
                    return new WP_Error(
                        'inner_html_missing_markup',
                        'inner_html must include HTML tags. You passed plain text but the block expects full markup (e.g. \'<div class="wp-block-button"><a href="...">Text</a></div>\'). For URL changes, use attrs only — the HTML auto-syncs.',
                    );
                }

                $block['innerHTML'] = $newHtml;
                $block['innerContent'] = [$newHtml];
            }

            // Auto-sync: when attrs change without an explicit inner_html
            // replacement, update innerContent/innerHTML using the block type's
            // attribute source definitions (selector + attribute from block.json).
            if (! isset($op['inner_html']) && (isset($op['attrs']) || isset($op['set_attrs']) || isset($op['remove_attrs']))) {
                array_push($warnings, ...self::syncAttrsToInnerHtml($block, $oldAttrs, $blockName));
            }
            if (isset($op['attrs']) || isset($op['set_attrs']) || isset($op['remove_attrs'])) {
                self::syncClassNameToInnerHtml($block, $oldAttrs);
            }
            if (isset($op['inner_blocks'])) {
                $newInnerBlocks = self::parseMarkup($op['inner_blocks']);
                if ($spliceError = self::spliceInnerContent($block, 0, count($block['innerBlocks'] ?? []), count($newInnerBlocks))) {
                    return $spliceError;
                }
                $block['innerBlocks'] = $newInnerBlocks;
            }

            return true;
        });

        if ($modifiedCount === 0 && $error === null) {
            return new WP_Error('block_not_found', "No '{$blockName}' block found".($occurrence > 1 ? " (occurrence #{$occurrence})" : ''));
        }

        return $error;
    }

    // ── Insert ──────────────────────────────────────────────────────────────

    /**
     * @param  array<array<string, mixed>>  $blocks
     * @param  array<string, mixed>  $op
     */
    private static function applyInsert(
        array &$blocks,
        string $blockName,
        int $occurrence,
        int $searchDepth,
        array $op,
        int &$modifiedCount,
    ): ?WP_Error {
        $position = $op['position'] ?? 'after';
        $newBlocks = self::parseMarkup($op['markup'] ?? '');

        if (empty($newBlocks)) {
            return new WP_Error('empty_markup', 'Insert markup produced no blocks.');
        }

        $matchCount = 0;
        $error = null;

        if ($position === 'prepend' || $position === 'append') {
            // Insert inside the target block's innerBlocks
            self::walkBlocks($blocks, $blockName, $occurrence, $searchDepth, 0, $matchCount, $modifiedCount, $error, function (&$block) use ($newBlocks, $position, $blockName) {
                if ($blockName === 'core/block') {
                    return MarkupLint::syncedPatternError($block['attrs']['ref'] ?? null);
                }
                $existing = $block['innerBlocks'] ?? [];
                $at = $position === 'prepend' ? 0 : count($existing);
                if ($spliceError = self::spliceInnerContent($block, $at, 0, count($newBlocks))) {
                    return $spliceError;
                }
                array_splice($existing, $at, 0, $newBlocks);
                $block['innerBlocks'] = $existing;

                return true;
            });
        } else {
            // Insert before/after the target block as a sibling
            $insertedAt = null;
            $inserted = self::insertSibling($blocks, $blockName, $occurrence, $searchDepth, 0, $matchCount, $newBlocks, $position, $insertedAt, $error);
            if ($inserted && $error === null) {
                $modifiedCount = 1;
            }
        }

        if ($modifiedCount === 0 && $error === null) {
            return new WP_Error('block_not_found', "No '{$blockName}' block found for insert.");
        }

        return $error;
    }

    /**
     * @param  array<array<string, mixed>>  $blocks
     * @param  array<int, array<string, mixed>>  $newBlocks
     * @param  ?int  $insertedAt  Set to the index in $blocks when the insert happened at this level.
     */
    private static function insertSibling(
        array &$blocks,
        string $targetName,
        int $occurrence,
        int $maxDepth,
        int $currentDepth,
        int &$matchCount,
        array $newBlocks,
        string $position,
        ?int &$insertedAt,
        ?WP_Error &$error = null,
    ): bool {
        for ($i = 0; $i < count($blocks); $i++) {
            if (($blocks[$i]['blockName'] ?? null) === $targetName) {
                $matchCount++;
                if ($matchCount === $occurrence || $occurrence === 0) {
                    $insertedAt = $position === 'before' ? $i : $i + 1;
                    array_splice($blocks, $insertedAt, 0, $newBlocks);

                    return true;
                }
            }

            if (! empty($blocks[$i]['innerBlocks']) && $currentDepth + 1 < $maxDepth) {
                if (self::insertSibling($blocks[$i]['innerBlocks'], $targetName, $occurrence, $maxDepth, $currentDepth + 1, $matchCount, $newBlocks, $position, $insertedAt, $error)) {
                    // Only the direct parent's markup gains placeholders.
                    if ($insertedAt !== null) {
                        $spliceError = self::spliceInnerContent($blocks[$i], $insertedAt, 0, count($newBlocks));
                        if ($spliceError !== null) {
                            array_splice($blocks[$i]['innerBlocks'], $insertedAt, count($newBlocks));
                            $insertedAt = null;
                            $error = $spliceError;

                            return false;
                        }
                        $insertedAt = null;
                    }

                    return true;
                }
                if ($error !== null) {
                    return false;
                }
            }
        }

        return false;
    }

    // ── Delete ──────────────────────────────────────────────────────────────

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     */
    private static function applyDelete(
        array &$blocks,
        string $blockName,
        int $occurrence,
        int $searchDepth,
        int &$modifiedCount,
    ): ?WP_Error {
        $matchCount = 0;
        $removedAt = [];
        $error = null;
        self::deleteBlocks($blocks, $blockName, $occurrence, $searchDepth, 0, $matchCount, $modifiedCount, $removedAt, $error);

        if ($error !== null) {
            return $error;
        }

        if ($modifiedCount === 0) {
            return new WP_Error('block_not_found', "No '{$blockName}' block found to delete.");
        }

        return null;
    }

    /**
     * Counts matches in document order, like walkBlocks(), so occurrence 1 is
     * the first one on the page.
     *
     * @param  array<int, array<string, mixed>>  $blocks
     * @param  list<int>  $removedAt  Indexes removed from $blocks, each as it stood when removed.
     * @return bool Whether the single targeted occurrence was deleted.
     */
    private static function deleteBlocks(
        array &$blocks,
        string $targetName,
        int $occurrence,
        int $maxDepth,
        int $currentDepth,
        int &$matchCount,
        int &$deletedCount,
        array &$removedAt,
        ?WP_Error &$error = null,
    ): bool {
        $i = 0;
        while ($i < count($blocks)) {
            if (($blocks[$i]['blockName'] ?? null) === $targetName) {
                $matchCount++;
                if ($occurrence === 0 || $matchCount === $occurrence) {
                    array_splice($blocks, $i, 1);
                    $removedAt[] = $i;
                    $deletedCount++;

                    if ($occurrence > 0) {
                        return true;
                    }

                    continue;
                }
            }

            if (! empty($blocks[$i]['innerBlocks']) && $currentDepth + 1 < $maxDepth) {
                $childRemovedAt = [];
                $done = self::deleteBlocks($blocks[$i]['innerBlocks'], $targetName, $occurrence, $maxDepth, $currentDepth + 1, $matchCount, $deletedCount, $childRemovedAt, $error);
                if ($error !== null) {
                    return true;
                }
                foreach ($childRemovedAt as $at) {
                    $spliceError = self::spliceInnerContent($blocks[$i], $at, 1, 0);
                    if ($spliceError !== null) {
                        $error = $spliceError;

                        return true;
                    }
                }

                if ($done) {
                    return true;
                }
            }

            $i++;
        }

        return false;
    }

    /**
     * Keep innerContent in step with an array_splice() on innerBlocks. Each
     * inner block has a null placeholder there, between the HTML chunks that
     * hold the wrapper markup (<ul>, a group's <div>): only placeholders are
     * removed or added, the chunks stay as they were.
     *
     * A block with no inner blocks yet has nothing to show where they go,
     * unless its markup is one empty wrapper (<ul></ul>) or none at all
     * (a dynamic block); anything else is refused.
     *
     * @param  array<string, mixed>  $block
     */
    private static function spliceInnerContent(array &$block, int $at, int $remove, int $insert): ?WP_Error
    {
        $content = $block['innerContent'] ?? [];
        $slots = array_keys($content, null, true);
        $name = (string) ($block['blockName'] ?? '');

        if (isset($slots[$at])) {
            $pos = $slots[$at];
        } elseif ($slots) {
            $pos = end($slots) + 1;
        } elseif ($insert === 0) {
            $pos = count($content);
        } else {
            $markup = implode('', array_filter($content, 'is_string'));
            // Leaves can be empty wrappers too (<p></p>, a spacer's <div>).
            $leaf = $name === 'core/spacer' || preg_match('#^\s*<(p|h[1-6]|hr)\b#i', $markup);
            if (trim($markup) === '') {
                $pos = count($content);
            } elseif ($leaf) {
                return new WP_Error('not_a_container', "{$name} holds no inner blocks. Insert before or after it instead.");
            } elseif (preg_match('#^(\s*<([a-z][a-z0-9-]*)\b[^>]*>)(\s*</\2>\s*)$#i', $markup, $m)) {
                $content = [$m[1], $m[3]];
                $pos = 1;
            } else {
                return new WP_Error(
                    'unknown_inner_position',
                    "{$name} has no inner blocks yet, and its markup does not show where they go. Insert the complete block markup, with its inner blocks, after it and delete this one.",
                );
            }
        }

        $removed = array_slice($slots, $at, $remove);
        $rebuilt = [];
        foreach ($content as $key => $chunk) {
            if ($key === $pos) {
                array_push($rebuilt, ...array_fill(0, $insert, null));
            }
            if (! in_array($key, $removed, true)) {
                $rebuilt[] = $chunk;
            }
        }
        if ($pos >= count($content)) {
            array_push($rebuilt, ...array_fill(0, $insert, null));
        }

        $block['innerContent'] = $rebuilt;

        return null;
    }

    // ── Helpers ──────────────────────────────────────────────────────────────

    /**
     * Sync changed block attrs into innerHTML using the block type's attribute
     * source definitions. Only updates attrs that have source: "attribute" in
     * block.json — these define an exact selector + HTML attribute mapping.
     *
     * Uses WP_HTML_Tag_Processor for safe, spec-compliant HTML modification.
     *
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $oldAttrs
     * @return list<string> A warning for each changed attribute whose HTML could not be updated.
     */
    private static function syncAttrsToInnerHtml(array &$block, array $oldAttrs, string $blockName): array
    {
        $blockType = WP_Block_Type_Registry::get_instance()->get_registered($blockName);
        if (! $blockType) {
            return [];
        }

        // Dynamic (server-rendered) blocks have no saved HTML — nothing to
        // sync. WP stubs type render_callback as always-callable but
        // unregistered static blocks have it null at runtime; is_callable
        // is the runtime-honest check the stubs don't let PHPStan model.
        if (is_callable($blockType->render_callback)) {
            return [];
        }

        $attrDefs = $blockType->attributes ?? [];
        $newAttrs = $block['attrs'] ?? [];
        $chunks = ! empty($block['innerContent']) && is_array($block['innerContent'])
            ? $block['innerContent']
            : (($block['innerHTML'] ?? '') !== '' ? [$block['innerHTML']] : []);

        if ($chunks === [] || trim(implode('', array_filter($chunks, 'is_string'))) === '') {
            return [];
        }

        $modified = false;
        $warnings = [];
        $unsynced = fn (string $key, string $selector, string $htmlAttr, string $why) => sprintf(
            '%s attribute "%s" is saved in the HTML (%s on "%s"), but %s, so the attribute and the saved HTML now disagree and the editor will flag the block invalid. Patch inner_html too, with the new value in the HTML.',
            $blockName, $key, $htmlAttr, $selector, $why,
        );

        $keys = array_unique(array_merge(array_keys($newAttrs), array_keys($oldAttrs)));

        foreach ($keys as $key) {
            $def = $attrDefs[$key] ?? null;
            if (! $def || ! is_array($def) || ($def['source'] ?? null) !== 'attribute') {
                continue;
            }

            $selector = $def['selector'] ?? null;
            $htmlAttr = $def['attribute'] ?? null;
            if (! $selector || ! $htmlAttr) {
                continue;
            }

            $removed = ! array_key_exists($key, $newAttrs);
            $newValue = $removed ? null : $newAttrs[$key];
            $oldValue = $oldAttrs[$key] ?? null;

            if (! $removed && $oldValue === $newValue) {
                continue;
            }

            $isBool = is_bool($removed ? $oldValue : $newValue);
            if ($removed) {
                if (! is_scalar($oldValue)) {
                    if ($oldValue !== null) {
                        $warnings[] = $unsynced($key, $selector, $htmlAttr, 'its non-scalar value cannot be synced automatically');
                    }

                    continue;
                }
            } elseif (! is_scalar($newValue)) {
                $warnings[] = $unsynced($key, $selector, $htmlAttr, 'its non-scalar value cannot be synced automatically');

                continue;
            }

            $oldStr = is_int($oldValue) || is_float($oldValue) || is_string($oldValue) ? (string) $oldValue : null;
            $newStr = is_int($newValue) || is_float($newValue) || is_string($newValue) ? (string) $newValue : null;

            // The selector is typically a simple tag name (a, img, div) or class (.wp-block-button__link)
            // WP_HTML_Tag_Processor::next_tag() accepts tag name or class queries.
            $query = self::selectorToQuery($selector);
            if (! $query) {
                $warnings[] = $unsynced($key, $selector, $htmlAttr, 'that selector is too complex to update automatically');

                continue;
            }

            // Sync each string chunk in innerContent so multi-chunk container
            // blocks (core/cover, core/media-text) keep their HTML in sync too.
            $synced = false;
            foreach ($chunks as $idx => $chunk) {
                if (! is_string($chunk) || trim($chunk) === '') {
                    continue;
                }

                $processor = new WP_HTML_Tag_Processor($chunk);
                $chunkChanged = false;
                while ($processor->next_tag($query)) {
                    $current = $processor->get_attribute($htmlAttr);
                    if ($isBool) {
                        if ($removed || $newValue === false) {
                            if ($current !== null) {
                                $processor->remove_attribute($htmlAttr);
                                $chunkChanged = true;
                            }
                        } elseif ($newValue === true) {
                            $processor->set_attribute($htmlAttr, true);
                            $chunkChanged = true;
                        }
                    } elseif ($removed) {
                        if ($current === $oldStr) {
                            $processor->remove_attribute($htmlAttr);
                            $chunkChanged = true;
                        }
                    } elseif ($newStr !== null && ($current === $oldStr || ($oldStr === null && $current !== null))) {
                        $processor->set_attribute($htmlAttr, $newStr);
                        $chunkChanged = true;
                    }
                }

                if ($chunkChanged) {
                    $chunks[$idx] = $processor->get_updated_html();
                    $synced = true;
                }
            }

            if ($synced) {
                $modified = true;
            } else {
                $warnings[] = $unsynced($key, $selector, $htmlAttr, 'no element in the saved HTML matched it with the previous value');
            }
        }

        if (! $modified) {
            return $warnings;
        }

        $block['innerContent'] = $chunks;
        $block['innerHTML'] = implode('', array_filter($chunks, 'is_string'));

        return $warnings;
    }

    /**
     * Mirror a changed `className` attr (custom classes and block styles such
     * as is-style-stripes) on the block's wrapper element. A static block
     * saves its classes in the HTML too; without this the editor flags the
     * block as invalid and the front end keeps the old classes.
     *
     * @param  array<string, mixed>  $block
     * @param  array<string, mixed>  $oldAttrs
     */
    private static function syncClassNameToInnerHtml(array &$block, array $oldAttrs): void
    {
        $oldRaw = $oldAttrs['className'] ?? '';
        $newRaw = $block['attrs']['className'] ?? '';
        if (! is_string($oldRaw) || ! is_string($newRaw)) {
            return;
        }

        $old = preg_split('/\s+/', trim($oldRaw), -1, PREG_SPLIT_NO_EMPTY);
        $new = preg_split('/\s+/', trim($newRaw), -1, PREG_SPLIT_NO_EMPTY);
        if ($old === $new) {
            return;
        }

        // The wrapper is the first tag of the first HTML chunk; with inner
        // blocks, innerContent splits the markup around them. A dynamic block
        // that saves no HTML has no chunk, and keeps its classes in attrs only.
        foreach ($block['innerContent'] ?? [] as $i => $chunk) {
            if (! is_string($chunk) || trim($chunk) === '') {
                continue;
            }

            $processor = new WP_HTML_Tag_Processor($chunk);
            if (! $processor->next_tag()) {
                return;
            }
            foreach (array_diff($old, $new) as $class) {
                $processor->remove_class($class);
            }
            foreach (array_diff($new, $old) as $class) {
                $processor->add_class($class);
            }

            $block['innerContent'][$i] = $processor->get_updated_html();
            $block['innerHTML'] = implode('', array_filter($block['innerContent'], 'is_string'));

            return;
        }
    }

    /**
     * Convert a CSS selector (from block.json) to a WP_HTML_Tag_Processor query.
     * Supports: tag names (a, img, div), class selectors (.classname),
     * and tag.class combinations (a.wp-block-button__link).
     *
     * @return array<string, mixed>|null Query array for next_tag(), or null if unsupported.
     */
    private static function selectorToQuery(string $selector): ?array
    {
        $selector = trim($selector);

        // Simple tag: "a", "img", "div"
        if (preg_match('/^[a-z][a-z0-9]*$/i', $selector)) {
            return ['tag_name' => strtoupper($selector)];
        }

        // Class only: ".wp-block-button__link"
        if (preg_match('/^\.([a-zA-Z0-9_-]+)$/', $selector, $m)) {
            return ['class_name' => $m[1]];
        }

        // Tag + class: "a.wp-block-button__link"
        if (preg_match('/^([a-z][a-z0-9]*)\.([a-zA-Z0-9_-]+)$/i', $selector, $m)) {
            return ['tag_name' => strtoupper($m[1]), 'class_name' => $m[2]];
        }

        // Descendant selectors or complex selectors — not supported by Tag Processor
        // Fall back: just use the last segment
        $parts = preg_split('/\s+/', $selector);
        $last = end($parts);
        if ($last !== $selector) {
            return self::selectorToQuery($last);
        }

        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function parseMarkup(string $markup): array
    {
        $blocks = parse_blocks($markup);

        return array_values(array_filter(
            $blocks,
            fn ($b) => $b['blockName'] !== null || trim($b['innerHTML']) !== ''
        ));
    }

    /**
     * @param  array<int, array<string, mixed>>  $blocks
     */
    private static function walkBlocks(
        array &$blocks,
        string $targetName,
        int $occurrence,
        int $maxDepth,
        int $currentDepth,
        int &$matchCount,
        int &$modifiedCount,
        ?WP_Error &$error,
        callable $callback,
    ): void {
        foreach ($blocks as &$block) {
            if (($block['blockName'] ?? null) === $targetName) {
                $matchCount++;

                if ($occurrence === 0 || $matchCount === $occurrence) {
                    $result = $callback($block);
                    if (is_wp_error($result)) {
                        $error = $result;

                        return;
                    }
                    $modifiedCount++;

                    if ($occurrence > 0 && $matchCount === $occurrence) {
                        return;
                    }
                }
            }

            if (! empty($block['innerBlocks']) && $currentDepth + 1 < $maxDepth) {
                self::walkBlocks(
                    $block['innerBlocks'],
                    $targetName,
                    $occurrence,
                    $maxDepth,
                    $currentDepth + 1,
                    $matchCount,
                    $modifiedCount,
                    $error,
                    $callback,
                );

                if ($error || ($occurrence > 0 && $modifiedCount > 0)) {
                    return;
                }
            }
        }
    }
}
