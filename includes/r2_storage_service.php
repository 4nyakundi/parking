<?php
/**
 * Mombasa Mall Basement Parking - Cloudflare R2 (S3-Compatible) Object Storage Service
 *
 * Lightweight zero-dependency AWS Signature Version 4 client built on PHP cURL + HMAC-SHA256.
 * Stores ANPR gate snapshots, vehicle photos, and incident media in Cloudflare R2 while keeping
 * only object keys and URLs inside MySQL.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

class R2StorageService
{
    private const SERVICE = 's3';
    private const HASH_ALGO = 'sha256';

    /**
     * Return merged R2 storage configuration.
     *
     * @param array<string, mixed>|null $overrideCfg
     * @return array<string, mixed>
     */
    public static function getConfig(?array $overrideCfg = null): array
    {
        $base = function_exists('get_config') ? (get_config()['r2'] ?? []) : [];
        if ($overrideCfg !== null) {
            return array_replace_recursive($base, $overrideCfg);
        }
        return is_array($base) ? $base : [];
    }

    /**
     * Check whether R2 storage is enabled and has the required credentials.
     *
     * @param array<string, mixed>|null $overrideCfg
     */
    public static function isEnabled(?array $overrideCfg = null): bool
    {
        $cfg = self::getConfig($overrideCfg);
        if (empty($cfg['enabled'])) {
            return false;
        }
        $endpoint = self::resolveEndpoint($cfg);
        return $endpoint !== ''
            && trim((string)($cfg['bucket'] ?? '')) !== ''
            && trim((string)($cfg['access_key_id'] ?? '')) !== ''
            && trim((string)($cfg['secret_access_key'] ?? '')) !== '';
    }

    /**
     * Resolve the S3 API endpoint URL for Cloudflare R2 (or another S3-compatible store).
     *
     * @param array<string, mixed> $cfg
     */
    public static function resolveEndpoint(array $cfg): string
    {
        $endpoint = trim((string)($cfg['endpoint'] ?? ''));
        if ($endpoint !== '') {
            return rtrim($endpoint, '/');
        }
        $accountId = trim((string)($cfg['account_id'] ?? ''));
        if ($accountId === '') {
            return '';
        }
        return 'https://' . $accountId . '.r2.cloudflarestorage.com';
    }

    /**
     * Normalize and sanitize a relative snapshot path into a safe R2 object key.
     */
    public static function buildObjectKey(string $relativePath, ?string $prefix = null): string
    {
        $clean = str_replace('\\', '/', trim($relativePath));
        $clean = ltrim($clean, '/');
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            throw new InvalidArgumentException('Invalid snapshot path for object storage.');
        }

        // Strip redundant leading storage/snapshots/ if present
        $clean = preg_replace('#^(?:storage/snapshots/)+#i', '', $clean) ?? $clean;
        $segments = array_values(array_filter(explode('/', $clean), static fn(string $seg): bool => $seg !== '' && $seg !== '.'));
        if (!$segments) {
            throw new InvalidArgumentException('Snapshot path resolved to an empty object key.');
        }

        $prefixClean = trim(str_replace('\\', '/', (string)($prefix ?? 'snapshots')), '/');
        if ($prefixClean !== '' && strcasecmp($segments[0], $prefixClean) !== 0) {
            array_unshift($segments, $prefixClean);
        }

        return implode('/', $segments);
    }

    /**
     * Safely resolve a relative snapshot path on the local Edge PC disk.
     *
     * @param array<string, mixed>|null $overrideCfg
     */
    public static function resolveLocalSnapshotFile(string $relativePath, ?array $overrideCfg = null): ?string
    {
        $trimmed = trim($relativePath);
        if ($trimmed === '' || preg_match('#^https?://#i', $trimmed)) {
            return null;
        }

        $appCfg = function_exists('get_config') ? get_config() : [];
        $snapshotsRoot = (string)($overrideCfg['local_snapshots_dir']
            ?? $appCfg['paths']['snapshots']
            ?? (__DIR__ . '/../storage/snapshots'));

        $rootReal = realpath($snapshotsRoot);
        if ($rootReal === false) {
            return null;
        }

        $clean = ltrim(str_replace('\\', '/', $trimmed), '/');
        $clean = preg_replace('#^(?:storage/snapshots/)+#i', '', $clean) ?? $clean;
        if ($clean === '' || str_contains($clean, '..') || str_contains($clean, "\0")) {
            return null;
        }

        $candidate = realpath($rootReal . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $clean));
        if ($candidate === false || !is_file($candidate)) {
            return null;
        }

        $rootPrefix = rtrim($rootReal, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strncasecmp($candidate, $rootPrefix, strlen($rootPrefix)) !== 0) {
            return null;
        }

        return $candidate;
    }

    /**
     * Optionally resize/compress JPEG/PNG/WebP images using GD before upload.
     * Gracefully falls back to raw file bytes if GD is unavailable.
     *
     * @return array{bytes: string, content_type: string, optimized: bool}
     */
    public static function prepareImagePayload(
        string $filePath,
        bool $compressJpeg = true,
        int $maxWidth = 1280,
        int $quality = 78
    ): array {
        $raw = @file_get_contents($filePath);
        if ($raw === false) {
            throw new RuntimeException('Unable to read snapshot file: ' . $filePath);
        }

        $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
        $defaultMime = match ($ext) {
            'png'  => 'image/png',
            'webp' => 'image/webp',
            'gif'  => 'image/gif',
            default => 'image/jpeg',
        };

        if (!$compressJpeg || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return [
                'bytes'        => $raw,
                'content_type' => $defaultMime,
                'optimized'    => false,
            ];
        }

        $img = @imagecreatefromstring($raw);
        if ($img === false) {
            return [
                'bytes'        => $raw,
                'content_type' => $defaultMime,
                'optimized'    => false,
            ];
        }

        $width = imagesx($img);
        $height = imagesy($img);
        $target = $img;

        if ($maxWidth > 0 && $width > $maxWidth && $height > 0) {
            $newWidth = $maxWidth;
            $newHeight = max(1, (int)round(($height / $width) * $newWidth));
            $resized = imagecreatetruecolor($newWidth, $newHeight);
            if ($resized !== false) {
                imagecopyresampled($resized, $img, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);
                imagedestroy($img);
                $target = $resized;
            }
        }

        ob_start();
        imagejpeg($target, null, max(45, min(95, $quality)));
        $compressed = ob_get_clean();
        imagedestroy($target);

        if (is_string($compressed) && $compressed !== '' && strlen($compressed) < strlen($raw)) {
            return [
                'bytes'        => $compressed,
                'content_type' => 'image/jpeg',
                'optimized'    => true,
            ];
        }

        return [
            'bytes'        => $raw,
            'content_type' => $defaultMime,
            'optimized'    => false,
        ];
    }

    /**
     * Upload a local snapshot file to Cloudflare R2.
     *
     * @param array<string, mixed>|null $overrideCfg
     * @return array<string, mixed>
     */
    public static function uploadSnapshot(string $relativePath, ?array $overrideCfg = null): array
    {
        $cfg = self::getConfig($overrideCfg);
        if (!self::isEnabled($cfg)) {
            return ['ok' => false, 'error' => 'Cloudflare R2 storage is disabled or not configured.'];
        }

        $trimmed = trim($relativePath);
        if ($trimmed === '') {
            return ['ok' => false, 'error' => 'Empty snapshot path.'];
        }

        if (preg_match('#^https?://#i', $trimmed)) {
            return [
                'ok'           => true,
                'already_url'  => true,
                'key'          => null,
                'url'          => $trimmed,
                'content_type' => 'image/jpeg',
                'size_bytes'   => 0,
                'sha256'       => null,
            ];
        }

        $localFile = self::resolveLocalSnapshotFile($trimmed, $cfg);
        if ($localFile === null) {
            return ['ok' => false, 'error' => 'Local snapshot file not found: ' . $trimmed];
        }

        $prefix = (string)($cfg['key_prefix'] ?? 'snapshots');
        $objectKey = self::buildObjectKey($trimmed, $prefix);

        $prepared = self::prepareImagePayload(
            $localFile,
            (bool)($cfg['compress_jpeg'] ?? true),
            (int)($cfg['max_width'] ?? 1280),
            (int)($cfg['jpeg_quality'] ?? 78)
        );

        $upload = self::putObject($objectKey, $prepared['bytes'], $prepared['content_type'], $cfg);
        if (!$upload['ok']) {
            return $upload;
        }

        $upload['local_path'] = $trimmed;
        $upload['optimized'] = $prepared['optimized'];
        return $upload;
    }

    /**
     * Upload raw binary bytes to Cloudflare R2 using AWS Signature Version 4.
     *
     * @param array<string, mixed>|null $overrideCfg
     * @return array<string, mixed>
     */
    public static function putObject(
        string $objectKey,
        string $binaryBody,
        string $contentType = 'application/octet-stream',
        ?array $overrideCfg = null
    ): array {
        $cfg = self::getConfig($overrideCfg);
        if (!self::isEnabled($cfg)) {
            return ['ok' => false, 'error' => 'Cloudflare R2 storage is disabled or not configured.'];
        }
        if (!function_exists('curl_init')) {
            return ['ok' => false, 'error' => 'PHP cURL extension is required for R2 uploads.'];
        }

        $endpoint = self::resolveEndpoint($cfg);
        $bucket = trim((string)$cfg['bucket'], '/');
        $region = trim((string)($cfg['region'] ?? 'auto')) ?: 'auto';
        $accessKey = (string)$cfg['access_key_id'];
        $secretKey = (string)$cfg['secret_access_key'];
        $timeout = max(5, min(60, (int)($cfg['timeout_seconds'] ?? 20)));

        $encodedKey = self::encodeObjectKey($objectKey);
        $canonicalUri = '/' . rawurlencode($bucket) . '/' . $encodedKey;
        $url = $endpoint . $canonicalUri;
        $host = (string)(parse_url($endpoint, PHP_URL_HOST) ?? '');
        $port = parse_url($endpoint, PHP_URL_PORT);
        if ($port !== null && $port !== 443 && $port !== 80) {
            $host .= ':' . $port;
        }

        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $dateStamp = $now->format('Ymd');
        $payloadHash = hash(self::HASH_ALGO, $binaryBody);
        $cacheControl = (string)($cfg['cache_control'] ?? 'private, max-age=31536000, immutable');

        $headersToSign = [
            'cache-control'        => $cacheControl,
            'content-type'         => $contentType,
            'host'                 => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date'           => $amzDate,
        ];
        ksort($headersToSign);

        $canonicalHeaders = '';
        foreach ($headersToSign as $name => $val) {
            $canonicalHeaders .= $name . ':' . trim($val) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headersToSign));

        $canonicalRequest = implode("\n", [
            'PUT',
            $canonicalUri,
            '',
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $credentialScope = "{$dateStamp}/{$region}/" . self::SERVICE . '/aws4_request';
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash(self::HASH_ALGO, $canonicalRequest),
        ]);

        $signingKey = self::deriveSigningKey($secretKey, $dateStamp, $region, self::SERVICE);
        $signature = hash_hmac(self::HASH_ALGO, $stringToSign, $signingKey);
        $authorization = "AWS4-HMAC-SHA256 Credential={$accessKey}/{$credentialScope}, SignedHeaders={$signedHeaders}, Signature={$signature}";

        $httpHeaders = [
            'Authorization: ' . $authorization,
            'Cache-Control: ' . $cacheControl,
            'Content-Type: ' . $contentType,
            'Content-Length: ' . strlen($binaryBody),
            'X-Amz-Content-Sha256: ' . $payloadHash,
            'X-Amz-Date: ' . $amzDate,
        ];

        $responseHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST  => 'PUT',
            CURLOPT_POSTFIELDS     => $binaryBody,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => $httpHeaders,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $header) use (&$responseHeaders): int {
                $len = strlen($header);
                $parts = explode(':', $header, 2);
                if (count($parts) === 2) {
                    $responseHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return $len;
            },
        ]);

        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($httpCode < 200 || $httpCode >= 300) {
            $detail = $curlError !== '' ? $curlError : trim(substr((string)$body, 0, 300));
            error_log("R2StorageService PUT failed (HTTP {$httpCode}) for {$objectKey}: {$detail}");
            return [
                'ok'        => false,
                'http_code' => $httpCode,
                'error'     => "R2 upload failed (HTTP {$httpCode}): {$detail}",
            ];
        }

        return [
            'ok'           => true,
            'key'          => $objectKey,
            'url'          => self::buildPublicUrl($objectKey, $cfg),
            'etag'         => isset($responseHeaders['etag']) ? trim($responseHeaders['etag'], '"') : null,
            'content_type' => $contentType,
            'size_bytes'   => strlen($binaryBody),
            'sha256'       => $payloadHash,
        ];
    }

    /**
     * Build the public CDN URL if public_base_url is configured, otherwise null (private bucket).
     *
     * @param array<string, mixed>|null $overrideCfg
     */
    public static function buildPublicUrl(string $objectKey, ?array $overrideCfg = null): ?string
    {
        $cfg = self::getConfig($overrideCfg);
        $baseUrl = rtrim(trim((string)($cfg['public_base_url'] ?? '')), '/');
        if ($baseUrl === '') {
            return null;
        }
        return $baseUrl . '/' . self::encodeObjectKey($objectKey);
    }

    /**
     * Generate a time-limited AWS SigV4 presigned GET URL for private R2 buckets.
     *
     * @param array<string, mixed>|null $overrideCfg
     */
    public static function generatePresignedGetUrl(
        string $objectKey,
        ?int $expiresSeconds = null,
        ?array $overrideCfg = null,
        ?DateTimeImmutable $nowOverride = null
    ): ?string {
        $cfg = self::getConfig($overrideCfg);
        $endpoint = self::resolveEndpoint($cfg);
        $bucket = trim((string)($cfg['bucket'] ?? ''), '/');
        $accessKey = trim((string)($cfg['access_key_id'] ?? ''));
        $secretKey = trim((string)($cfg['secret_access_key'] ?? ''));
        if ($endpoint === '' || $bucket === '' || $accessKey === '' || $secretKey === '') {
            return null;
        }

        $region = trim((string)($cfg['region'] ?? 'auto')) ?: 'auto';
        $ttl = $expiresSeconds ?? (int)($cfg['presign_ttl_seconds'] ?? 900);
        $ttl = max(60, min(604800, $ttl));

        $now = $nowOverride ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $amzDate = $now->format('Ymd\THis\Z');
        $dateStamp = $now->format('Ymd');
        $credentialScope = "{$dateStamp}/{$region}/" . self::SERVICE . '/aws4_request';

        $encodedKey = self::encodeObjectKey($objectKey);
        $canonicalUri = '/' . rawurlencode($bucket) . '/' . $encodedKey;
        $host = (string)(parse_url($endpoint, PHP_URL_HOST) ?? '');
        $port = parse_url($endpoint, PHP_URL_PORT);
        if ($port !== null && $port !== 443 && $port !== 80) {
            $host .= ':' . $port;
        }

        $queryParams = [
            'X-Amz-Algorithm'     => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential'    => "{$accessKey}/{$credentialScope}",
            'X-Amz-Date'          => $amzDate,
            'X-Amz-Expires'       => (string)$ttl,
            'X-Amz-SignedHeaders' => 'host',
        ];
        ksort($queryParams);
        $canonicalQuery = http_build_query($queryParams, '', '&', PHP_QUERY_RFC3986);

        $canonicalHeaders = "host:{$host}\n";
        $canonicalRequest = implode("\n", [
            'GET',
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            'host',
            'UNSIGNED-PAYLOAD',
        ]);

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $credentialScope,
            hash(self::HASH_ALGO, $canonicalRequest),
        ]);

        $signingKey = self::deriveSigningKey($secretKey, $dateStamp, $region, self::SERVICE);
        $signature = hash_hmac(self::HASH_ALGO, $stringToSign, $signingKey);

        return $endpoint . $canonicalUri . '?' . $canonicalQuery . '&X-Amz-Signature=' . $signature;
    }

    /**
     * Resolve a browser-safe display URL from stored snapshot URL and/or R2 object key.
     * Supports public R2 custom domains, private R2 presigned URLs, and local fallback paths.
     *
     * @param array<string, mixed>|null $overrideCfg
     */
    public static function resolveDisplayUrl(
        ?string $snapshotUrl,
        ?string $snapshotKey = null,
        ?array $overrideCfg = null,
        string $localWebPrefix = '../storage/snapshots/'
    ): ?string {
        $url = trim((string)($snapshotUrl ?? ''));
        if ($url !== '' && preg_match('#^https?://#i', $url)) {
            return $url;
        }

        $key = trim((string)($snapshotKey ?? ''));
        if ($key !== '') {
            $public = self::buildPublicUrl($key, $overrideCfg);
            if ($public !== null) {
                return $public;
            }
            $signed = self::generatePresignedGetUrl($key, null, $overrideCfg);
            if ($signed !== null) {
                return $signed;
            }
        }

        if ($url !== '' && !str_contains($url, '..')) {
            $clean = ltrim(str_replace('\\', '/', $url), '/');
            $clean = preg_replace('#^(?:storage/snapshots/)+#i', '', $clean) ?? $clean;
            return rtrim($localWebPrefix, '/') . '/' . self::encodeObjectKey($clean);
        }

        return null;
    }

    /**
     * Safely prune old local snapshot files ONLY after confirming they are uploaded to R2
     * and recorded in cloud_sync_media.
     *
     * @param array<string, mixed>|null $overrideCfg
     */
    public static function pruneUploadedLocalSnapshots(PDO $db, int $retentionDays, ?array $overrideCfg = null): int
    {
        if ($retentionDays < 1) {
            return 0;
        }

        try {
            $stmt = $db->prepare('
                SELECT local_path
                FROM cloud_sync_media
                WHERE status = "UPLOADED"
                  AND uploaded_at < DATE_SUB(NOW(), INTERVAL :days DAY)
                LIMIT 200
            ');
            $stmt->bindValue(':days', $retentionDays, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
        } catch (Throwable) {
            return 0;
        }

        $pruned = 0;
        foreach ($rows as $relPath) {
            $file = self::resolveLocalSnapshotFile((string)$relPath, $overrideCfg);
            if ($file !== null && is_file($file) && @unlink($file)) {
                $pruned++;
            }
        }

        return $pruned;
    }

    /**
     * Encode each slash-separated segment of an S3/R2 object key per RFC 3986.
     */
    public static function encodeObjectKey(string $objectKey): string
    {
        $segments = explode('/', ltrim(str_replace('\\', '/', $objectKey), '/'));
        return implode('/', array_map('rawurlencode', $segments));
    }

    private static function deriveSigningKey(string $secretKey, string $dateStamp, string $region, string $service): string
    {
        $kDate = hash_hmac(self::HASH_ALGO, $dateStamp, 'AWS4' . $secretKey, true);
        $kRegion = hash_hmac(self::HASH_ALGO, $region, $kDate, true);
        $kService = hash_hmac(self::HASH_ALGO, $service, $kRegion, true);
        return hash_hmac(self::HASH_ALGO, 'aws4_request', $kService, true);
    }
}
