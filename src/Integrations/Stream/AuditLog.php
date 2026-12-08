<?php

namespace GeneroWP\MCP\Integrations\Stream;

use GeneroWP\MCP\Http\RemoteClient;
use WP_Stream\Connector;

/**
 * Logs WordPress Abilities / MCP tool executions to the Stream activity log
 * when the Stream plugin is active.
 *
 * Only top-level argument keys (never values) are recorded so PII, form
 * entries, or content payloads never leak into the activity log.
 */
final class AuditLog
{
    public const CONNECTOR = 'gds_mcp';

    public const CONTEXT_REMOTE = 'remote';

    public const CONTEXT_LOCAL = 'local';

    public const ACTION_READ = 'read';

    public const ACTION_WRITE = 'write';

    private const MAX_ARG_KEYS = 20;

    private const OBJECT_ID_KEYS = ['id', 'post_id', 'term_id', 'entry_id', 'order_id', 'menu_id'];

    public static function register(): void
    {
        add_filter('wp_stream_connectors', [self::class, 'registerConnector']);
    }

    /**
     * @param  array<int|string, mixed>  $connectors
     * @return array<int|string, mixed>
     */
    public static function registerConnector(array $connectors): array
    {
        if (! class_exists(Connector::class)) {
            return $connectors;
        }

        if (! (bool) apply_filters('gds-mcp/stream_audit_enabled', true)) {
            return $connectors;
        }

        $connectors[] = new McpAuditConnector;

        return $connectors;
    }

    /**
     * Build a Stream log payload for an executed ability, or null to skip.
     *
     * @return array{
     *     message: string,
     *     args: array<string, string>,
     *     object_id: int|null,
     *     context: string,
     *     action: string,
     * }|null
     */
    public static function buildEntry(
        string $abilityName,
        mixed $input = null,
        mixed $result = null,
        mixed $ability = null,
    ): ?array {
        if ($abilityName === '') {
            return null;
        }

        if (! (bool) apply_filters('gds-mcp/stream_audit_should_log', true, $abilityName, $input, $result, $ability)) {
            return null;
        }

        $context = RemoteClient::isActive() ? self::CONTEXT_REMOTE : self::CONTEXT_LOCAL;
        $action = self::resolveAction($abilityName, $ability);
        $argKeys = self::extractArgKeys($input);
        $objectId = self::extractObjectId($input) ?? self::extractObjectId($result);

        if ($argKeys !== []) {
            $message = 'Executed %1$s (args: %2$s)';
            $args = [
                'ability' => $abilityName,
                'arg_keys' => implode(', ', $argKeys),
                'transport' => $context,
            ];
        } else {
            $message = 'Executed %1$s';
            $args = [
                'ability' => $abilityName,
                'transport' => $context,
            ];
        }

        return [
            'message' => $message,
            'args' => $args,
            'object_id' => $objectId,
            'context' => $context,
            'action' => $action,
        ];
    }

    private static function resolveAction(string $abilityName, mixed $ability): string
    {
        if (! is_object($ability) && function_exists('wp_get_ability')) {
            $ability = wp_get_ability($abilityName);
        }

        if (is_object($ability) && method_exists($ability, 'get_meta_item')) {
            $annotations = $ability->get_meta_item('annotations');
            if (is_array($annotations) && ($annotations['readonly'] ?? false) === true) {
                return self::ACTION_READ;
            }
        }

        return self::ACTION_WRITE;
    }

    /**
     * @return string[]
     */
    private static function extractArgKeys(mixed $input): array
    {
        if (is_object($input)) {
            $input = get_object_vars($input);
        }

        if (! is_array($input) || $input === []) {
            return [];
        }

        $keys = [];
        foreach (array_keys($input) as $key) {
            if (! is_string($key)) {
                continue;
            }
            $clean = preg_replace('/[^a-zA-Z0-9_.-]/', '', $key);
            if (is_string($clean) && $clean !== '') {
                $keys[] = $clean;
            }
        }

        sort($keys);

        return array_slice($keys, 0, self::MAX_ARG_KEYS);
    }

    private static function extractObjectId(mixed $data): ?int
    {
        if (is_object($data)) {
            $data = get_object_vars($data);
        }

        if (! is_array($data)) {
            return null;
        }

        foreach (self::OBJECT_ID_KEYS as $key) {
            if (! isset($data[$key])) {
                continue;
            }
            if (is_int($data[$key]) && $data[$key] > 0) {
                return $data[$key];
            }
            if (is_string($data[$key]) && ctype_digit($data[$key]) && (int) $data[$key] > 0) {
                return (int) $data[$key];
            }
        }

        return null;
    }
}
