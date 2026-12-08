<?php

namespace GeneroWP\MCP\Abilities;

use GeneroWP\MCP\Http\PublicUrlGuard;
use GeneroWP\MCP\Http\RemoteClient;
use GeneroWP\MCP\Undo\Reversible;
use WP_Error;
use WpOrg\Requests\Exception as RequestsException;

final class MediaUploadAbility
{
    use Reversible;

    private const MAX_BASE64_BYTES = 10 * 1024 * 1024; // 10 MB decoded

    /**
     * Active web extensions stripped from MCP media uploads by default so
     * unfiltered_html users cannot accidentally store same-origin executable
     * documents (XSS) without opting in via filter.
     */
    private const DISALLOWED_WEB_EXTENSIONS = ['htm', 'html', 'js', 'mjs', 'svg', 'svgz', 'xml', 'xhtml', 'swf'];

    public static function register(): void
    {
        HelpAbility::registerAbility('gds/media-upload', [
            'label' => 'Upload Media',
            'description' => 'Upload a file to the WordPress Media Library. Provide either base64-encoded data (for small files from chat) or a URL to download from. Returns the attachment ID, URL, and available sizes.',
            'category' => 'gds-content',
            'input_schema' => [
                'type' => 'object',
                'properties' => [
                    'base64' => [
                        'type' => 'string',
                        'description' => 'Base64-encoded file content. Use for small files (<10 MB).',
                    ],
                    'url' => [
                        'type' => 'string',
                        'description' => 'URL to download the file from. Use for large files or external images.',
                    ],
                    'filename' => [
                        'type' => 'string',
                        'description' => 'Filename (e.g. "photo.jpg"). Required for base64, optional for URL (taken from the URL). A missing extension is added from the file type.',
                    ],
                    'alt_text' => [
                        'type' => 'string',
                        'description' => 'Alt text for accessibility.',
                    ],
                    'title' => [
                        'type' => 'string',
                        'description' => 'Attachment title. Defaults to filename without extension.',
                    ],
                    'caption' => [
                        'type' => 'string',
                        'description' => 'Attachment caption / description.',
                    ],
                    'post_parent' => [
                        'type' => 'integer',
                        'description' => 'Attach to this post ID (sets the parent).',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema' => [
                'type' => 'object',
                'properties' => [
                    'id' => ['type' => 'integer'],
                    'url' => ['type' => 'string'],
                    'title' => ['type' => 'string'],
                    'alt_text' => ['type' => 'string'],
                    'media_type' => ['type' => 'string'],
                    'mime_type' => ['type' => 'string'],
                    'sizes' => ['type' => 'object'],
                ],
            ],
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

        add_filter('gds-assistant/tool_requires_approval', [self::class, 'requireApprovalForUntrustedUrl'], 10, 3);
    }

    /**
     * Require human approval in gds-assistant when uploading from an external
     * URL whose host is not already trusted (base64 uploads from chat need no
     * outbound fetch).
     *
     * @param  array<string, mixed>  $input
     */
    public static function requireApprovalForUntrustedUrl(bool $needs, string $abilityName, array $input): bool
    {
        if ($needs || $abilityName !== 'gds/media-upload') {
            return $needs;
        }

        $url = (string) ($input['url'] ?? '');
        if ($url === '') {
            return false;
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host !== '' && WebFetchAbility::isAutoTrustedUrl($url, $host)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    public function execute(mixed $input = []): array|WP_Error
    {
        $input = (array) ($input ?? []);

        // Require admin functions for media_handle_sideload.
        if (! function_exists('media_handle_sideload')) {
            require_once ABSPATH.'wp-admin/includes/image.php';
            require_once ABSPATH.'wp-admin/includes/file.php';
            require_once ABSPATH.'wp-admin/includes/media.php';
        }

        $hasBase64 = ! empty($input['base64']);
        $hasUrl = ! empty($input['url']);

        if (! $hasBase64 && ! $hasUrl) {
            return new WP_Error('missing_source', 'Provide either "base64" (encoded file data) or "url" (to download from).');
        }

        if ($hasBase64 && $hasUrl) {
            return new WP_Error('ambiguous_source', 'Provide either "base64" or "url", not both.');
        }

        $postParent = (int) ($input['post_parent'] ?? 0);
        if ($postParent && ! current_user_can('edit_post', $postParent)) {
            return new WP_Error('forbidden', sprintf('You do not have permission to attach files to post %d.', $postParent), ['status' => 403]);
        }

        if ($hasUrl) {
            return $this->uploadFromUrl($input);
        }

        return $this->uploadFromBase64($input);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function uploadFromUrl(array $input): array|WP_Error
    {
        $url = (string) $input['url'];

        if (wp_parse_url($url, PHP_URL_SCHEME) !== 'https') {
            return new WP_Error('invalid_url', 'URL must use https. Plain http is not allowed.');
        }

        $host = strtolower((string) wp_parse_url($url, PHP_URL_HOST));
        if ($host === '') {
            return new WP_Error('invalid_url', 'URL must include a valid hostname.');
        }

        $allowlist = self::resolveHostAllowlist($host);
        if (is_wp_error($allowlist)) {
            return $allowlist;
        }

        $maxBytes = wp_max_upload_size() ?: 50 * 1024 * 1024;
        $tmpFile = self::downloadToTempFile($url, $host, $maxBytes, $allowlist);
        if (is_wp_error($tmpFile)) {
            return $tmpFile;
        }

        // Derive filename from URL if not provided.
        $providedFilename = trim((string) ($input['filename'] ?? ''));
        $filename = $providedFilename !== ''
            ? $providedFilename
            : (basename((string) wp_parse_url($url, PHP_URL_PATH)) ?: 'download');
        $filename = self::withExtension(sanitize_file_name($filename), $tmpFile);

        return $this->sideloadAndRespond($tmpFile, $filename, $input);
    }

    /**
     * Resolve the configured host allowlist and reject disallowed hosts for
     * remote clients (mirroring WebFetchAbility's exfiltration boundary).
     *
     * @return array<int|string, mixed>|null|WP_Error
     */
    private static function resolveHostAllowlist(string $host): array|null|WP_Error
    {
        $allowlist = apply_filters(
            'gds-mcp/media_upload_allowed_hosts',
            apply_filters('gds-mcp/web_fetch_allowed_hosts', null)
        );

        if (! is_array($allowlist) && RemoteClient::isActive()) {
            return new WP_Error(
                'media_upload_url_not_configured',
                'Uploading media from a URL via a remote client is off on this site: no allowed hosts are configured (gds-mcp/media_upload_allowed_hosts or gds-mcp/web_fetch_allowed_hosts).',
                ['status' => 403]
            );
        }

        if (is_array($allowlist) && ! WebFetchAbility::hostMatchesAllowlist($host, $allowlist)) {
            return new WP_Error('host_not_allowed', sprintf('Host "%s" is not in the media-upload allowlist.', $host), ['status' => 403]);
        }

        return is_array($allowlist) ? $allowlist : null;
    }

    /**
     * Stream a remote HTTPS file to a temp file, enforcing PublicUrlGuard,
     * redirect-hop allowlist checks, and a streaming byte cap.
     *
     * @param  array<int|string, mixed>|null  $allowlist
     */
    private static function downloadToTempFile(string $url, string $host, int $maxBytes, ?array $allowlist): string|WP_Error
    {
        $tmpFile = wp_tempnam($url);
        // Mirror WebFetchAbility: when no explicit allowlist is set but the
        // initial URL was auto-trusted (so gds-assistant skipped approval),
        // keep every redirect hop inside the same auto-trusted boundary.
        $initialAutoTrusted = $allowlist === null && WebFetchAbility::isAutoTrustedUrl($url, $host);
        $beforeHop = ($allowlist === null && ! $initialAutoTrusted) ? null : static function (string $hopUrl) use ($allowlist, $initialAutoTrusted, $host): void {
            $hopHost = strtolower((string) wp_parse_url($hopUrl, PHP_URL_HOST));
            if ($allowlist !== null && ! WebFetchAbility::hostMatchesAllowlist($hopHost, $allowlist)) {
                throw new RequestsException(sprintf('Host "%s" is not in the media-upload allowlist.', $hopHost), 'gds_mcp_host_not_allowed');
            }
            if ($initialAutoTrusted && $hopHost !== $host && ! WebFetchAbility::isAutoTrustedUrl($hopUrl, $hopHost)) {
                throw new RequestsException(sprintf('Host "%s" is not in the media-upload allowlist.', $hopHost), 'gds_mcp_host_not_allowed');
            }
        };

        $response = PublicUrlGuard::guard(
            fn () => wp_safe_remote_get($url, [
                'timeout' => 30,
                'redirection' => 3,
                'stream' => true,
                'filename' => $tmpFile,
                'limit_response_size' => $maxBytes + 1,
            ]),
            $beforeHop
        );

        if (is_wp_error($response)) {
            @unlink($tmpFile);
            if (str_starts_with($response->get_error_message(), 'Host "')) {
                return new WP_Error('host_not_allowed', $response->get_error_message(), ['status' => 403]);
            }

            return PublicUrlGuard::refusal($response);
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        if ($status !== 200) {
            @unlink($tmpFile);

            return new WP_Error(
                sprintf('http_%d', $status),
                trim((string) wp_remote_retrieve_response_message($response)) ?: sprintf('HTTP %d', $status),
                ['status' => $status]
            );
        }

        if (filesize($tmpFile) > $maxBytes) {
            @unlink($tmpFile);

            return new WP_Error('file_too_large', sprintf(
                'Downloaded file exceeds maximum upload size of %d MB.',
                $maxBytes / 1024 / 1024
            ));
        }

        return $tmpFile;
    }

    /**
     * Filter MIME types allowed during MCP media uploads.
     *
     * Strips active web types (HTML, JS, SVG, XML, SWF) unless explicitly
     * opted in via `gds-mcp/media_upload_allow_active_web_types`.
     *
     * @param  array<string, string>  $mimes
     * @return array<string, string>
     */
    public static function filterAllowedMimes(array $mimes): array
    {
        if (apply_filters('gds-mcp/media_upload_allow_active_web_types', false)) {
            return $mimes;
        }

        $filtered = [];
        foreach ($mimes as $extKey => $mime) {
            $exts = array_values(array_filter(
                explode('|', (string) $extKey),
                static fn (string $ext): bool => ! in_array(strtolower($ext), self::DISALLOWED_WEB_EXTENSIONS, true)
            ));
            if ($exts !== []) {
                $filtered[implode('|', $exts)] = $mime;
            }
        }

        return $filtered;
    }

    /**
     * Add the extension the file's content calls for when the name has none,
     * as with a short link (`/a/<token>`) that redirects to the file. WordPress
     * rejects an upload it cannot type by its extension.
     */
    private static function withExtension(string $filename, string $file): string
    {
        if (pathinfo($filename, PATHINFO_EXTENSION) !== '') {
            return $filename;
        }

        $mime = wp_get_image_mime($file) ?: (function_exists('mime_content_type') ? mime_content_type($file) : false);
        if (! $mime) {
            return $filename;
        }

        foreach (self::filterAllowedMimes(get_allowed_mime_types()) as $extensions => $type) {
            if ($type === $mime) {
                return $filename.'.'.explode('|', $extensions)[0];
            }
        }

        return $filename;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function uploadFromBase64(array $input): array|WP_Error
    {
        if (empty($input['filename'])) {
            return new WP_Error('missing_filename', 'Filename is required when uploading base64 data.');
        }

        $filename = sanitize_file_name($input['filename']);

        // Strip data URI prefix if present (e.g. "data:image/png;base64,iVBOR...")
        $base64 = $input['base64'];
        if (str_contains($base64, ',')) {
            $base64 = substr($base64, strpos($base64, ',') + 1);
        }

        // Reject oversized base64 before allocating the decode buffer.
        // Base64 encodes 3 bytes as 4 chars, so decoded size ≈ strlen * 3/4.
        $siteMax = wp_max_upload_size();
        $maxBytes = $siteMax > 0 ? min(self::MAX_BASE64_BYTES, $siteMax) : self::MAX_BASE64_BYTES;
        $maxBase64Len = (int) ceil($maxBytes * 4 / 3) + 4;
        if (strlen($base64) > $maxBase64Len) {
            return new WP_Error('file_too_large', sprintf(
                'File exceeds maximum size of %d MB. Use the "url" parameter for large files.',
                max(1, (int) round($maxBytes / 1024 / 1024))
            ));
        }

        $decoded = base64_decode($base64, true);
        if ($decoded === false) {
            return new WP_Error('invalid_base64', 'The base64 data is not valid.');
        }

        if (strlen($decoded) > $maxBytes) {
            return new WP_Error('file_too_large', sprintf(
                'File exceeds maximum size of %d MB. Use the "url" parameter for large files.',
                max(1, (int) round($maxBytes / 1024 / 1024))
            ));
        }

        $tmpFile = wp_tempnam($filename);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
        file_put_contents($tmpFile, $decoded);
        unset($decoded); // Free memory before sideload processing.

        return $this->sideloadAndRespond($tmpFile, $filename, $input);
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>|WP_Error
     */
    private function sideloadAndRespond(string $tmpFile, string $filename, array $input): array|WP_Error
    {
        $postParent = (int) ($input['post_parent'] ?? 0);

        // Let WordPress detect the MIME type from file content.
        $fileArray = [
            'name' => $filename,
            'tmp_name' => $tmpFile,
        ];

        add_filter('upload_mimes', [self::class, 'filterAllowedMimes'], PHP_INT_MAX);
        try {
            $attachmentId = media_handle_sideload($fileArray, $postParent);
            if (is_wp_error($attachmentId)) {
                return $attachmentId;
            }

            // Set optional metadata.
            if (! empty($input['alt_text'])) {
                update_post_meta($attachmentId, '_wp_attachment_image_alt', sanitize_text_field($input['alt_text']));
            }

            $postUpdate = ['ID' => $attachmentId];
            if (! empty($input['title'])) {
                $postUpdate['post_title'] = sanitize_text_field($input['title']);
            }
            if (! empty($input['caption'])) {
                $postUpdate['post_excerpt'] = sanitize_text_field($input['caption']);
            }
            if (count($postUpdate) > 1) {
                wp_update_post($postUpdate);
            }

            $result = $this->formatResponse($attachmentId);

            // Undo deletes the attachment and its files: it was just created,
            // and without MEDIA_TRASH a trashed attachment is in no list.
            return $this->reversible($result, 'delete-attachment', ['id' => $attachmentId], 'Delete the uploaded file');
        } finally {
            remove_filter('upload_mimes', [self::class, 'filterAllowedMimes'], PHP_INT_MAX);
            // media_handle_sideload moves the temp file on success, so this is
            // a no-op then. On failure or any unhandled exception this catches
            // the leak. file_exists check skips the @-error for the common
            // success path.
            if (file_exists($tmpFile)) {
                @unlink($tmpFile);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function formatResponse(int $attachmentId): array
    {
        $metadata = wp_get_attachment_metadata($attachmentId);

        $sizes = [];
        if (! empty($metadata['sizes'])) {
            foreach ($metadata['sizes'] as $size => $data) {
                $src = wp_get_attachment_image_src($attachmentId, $size);
                $sizes[$size] = [
                    'url' => $src ? $src[0] : '',
                    'width' => $data['width'],
                    'height' => $data['height'],
                ];
            }
        }

        return [
            'id' => $attachmentId,
            'url' => wp_get_attachment_url($attachmentId),
            'title' => get_the_title($attachmentId),
            'alt_text' => get_post_meta($attachmentId, '_wp_attachment_image_alt', true) ?: '',
            'media_type' => get_post_mime_type($attachmentId) ? explode('/', get_post_mime_type($attachmentId))[0] : '',
            'mime_type' => get_post_mime_type($attachmentId) ?: '',
            'sizes' => $sizes,
        ];
    }
}
