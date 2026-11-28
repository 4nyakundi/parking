<?php
/**
 * Mombasa Mall Basement Parking - Live Connectivity Verifier for Option 3
 * Verifies:
 *  1. Local XAMPP MySQL connection & cloud_sync_media table
 *  2. Remote Managed MySQL connection (with TLS) & cloud schema initialization
 *  3. Cloudflare R2 bucket upload & presigned URL generation
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/cloud_db.php';
require_once __DIR__ . '/../includes/r2_storage_service.php';
require_once __DIR__ . '/../cloud/schema_init.php';

$cfg = get_config();
$exitCode = 0;

echo "=== 1. Local Edge MySQL ===\n";
try {
    $localDb = get_db();
    $sessions = (int)$localDb->query('SELECT COUNT(*) FROM parking_sessions')->fetchColumn();
    $unsynced = (int)$localDb->query('SELECT COUNT(*) FROM parking_sessions WHERE synced_to_cloud = 0')->fetchColumn();
    $withPhotos = (int)$localDb->query('SELECT COUNT(*) FROM parking_sessions WHERE entry_snapshot IS NOT NULL OR exit_snapshot IS NOT NULL')->fetchColumn();
    echo "OK: Connected to local DB '{$cfg['db']['dbname']}' ({$sessions} sessions, {$unsynced} unsynced, {$withPhotos} with snapshots)\n";
} catch (Throwable $e) {
    echo "ERROR: Local MySQL failed: {$e->getMessage()}\n";
    exit(1);
}

echo "\n=== 2. Remote Managed MySQL (cloud_db) ===\n";
$cloudDbCfg = $cfg['cloud_db'] ?? [];
if (empty($cloudDbCfg['enabled']) || empty($cloudDbCfg['host'])) {
    echo "PENDING: cloud_db is not yet configured in config/secrets.local.php (or PARKING_CLOUD_DB_* env vars).\n";
    $exitCode = 2;
} else {
    try {
        $cloudDb = create_cloud_pdo($cloudDbCfg);
        ensure_cloud_schema($cloudDb);
        $ver = (string)$cloudDb->query('SELECT VERSION()')->fetchColumn();
        $cloudSessions = (int)$cloudDb->query('SELECT COUNT(*) FROM cloud_parking_sessions')->fetchColumn();
        $cloudMedia = (int)$cloudDb->query('SELECT COUNT(*) FROM cloud_media_assets')->fetchColumn();
        echo "OK: Connected to Managed MySQL '{$cloudDbCfg['host']}:{$cloudDbCfg['port']}/{$cloudDbCfg['dbname']}' (MySQL {$ver}, {$cloudSessions} mirrored sessions, {$cloudMedia} media assets)\n";
    } catch (Throwable $e) {
        echo "ERROR: Managed MySQL connection failed: {$e->getMessage()}\n";
        $exitCode = 1;
    }
}

echo "\n=== 3. Cloudflare R2 Object Storage ===\n";
if (!R2StorageService::isEnabled()) {
    echo "PENDING: Cloudflare R2 is not yet configured in config/secrets.local.php (or PARKING_R2_* env vars).\n";
    $exitCode = max($exitCode, 2);
} else {
    $probeKey = 'healthcheck/probe_' . date('Ymd_His') . '.txt';
    $probeBody = "Mombasa Mall Parking R2 health check at " . date('c') . "\n";
    $put = R2StorageService::putObject($probeKey, $probeBody, 'text/plain');
    if (!$put['ok']) {
        echo "ERROR: R2 upload probe failed: " . ($put['error'] ?? 'Unknown error') . "\n";
        $exitCode = 1;
    } else {
        $viewUrl = R2StorageService::resolveDisplayUrl($put['url'] ?? null, $probeKey);
        echo "OK: Uploaded probe object '{$probeKey}' to R2 bucket '{$cfg['r2']['bucket']}' (" . ($put['size_bytes'] ?? 0) . " bytes)\n";
        echo "OK: Display URL resolved (" . (str_contains((string)$viewUrl, 'X-Amz-Signature=') ? 'private presigned URL' : 'public CDN URL') . ")\n";
    }
}

exit($exitCode);
