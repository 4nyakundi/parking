<?php
/**
 * Mombasa Mall Basement Parking - Cloud Synchronization Edge Worker
 * Runs on the existing Windows Task Scheduler cadence and sends bounded segments.
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli' && !isset($_GET['run_now'])) {
    http_response_code(403);
    echo "CLI execution only.\n";
    exit;
}

require_once __DIR__ . '/../includes/cloud_sync_service.php';

$config = get_config();
$syncConfig = $config['cloud_sync'] ?? [];
$cloudDbConfig = $config['cloud_db'] ?? [];
$transport = strtolower(trim((string)($syncConfig['transport'] ?? 'auto')));
$interval = max(1, (int)($syncConfig['interval_minutes'] ?? 1));
$segmentSize = max(1, min(500, (int)($syncConfig['batch_size'] ?? 50)));

echo '[' . date('Y-m-d H:i:s') . "] Starting Cloud Sync Edge Worker (transport={$transport})...\n";

if (empty($syncConfig['enabled'])) {
    echo "Cloud synchronization is disabled in local configuration. Skipping sync cycle.\n";
    exit;
}

$hasHttp = !empty($syncConfig['endpoint']) && !empty($syncConfig['api_key']) && !empty($syncConfig['hmac_secret']);
$hasManagedDb = !empty($cloudDbConfig['enabled']) && !empty($cloudDbConfig['host']) && !empty($cloudDbConfig['username']);

if (($transport === 'http' && !$hasHttp) || ($transport === 'direct_mysql' && !$hasManagedDb) || ($transport === 'auto' && !$hasHttp && !$hasManagedDb)) {
    echo "Neither Cloud HTTP ingest credentials nor Managed MySQL cloud_db credentials are configured.\n";
    exit;
}

try {
    $schedule = CloudSyncService::claimScheduledRun($interval);
    if (!$schedule['due']) {
        echo 'Next scheduled segment is due in ' . (int)$schedule['seconds_remaining'] . " second(s).\n";
        exit;
    }

    $result = CloudSyncService::syncPendingBatch($segmentSize);
    if (!$result['ok']) {
        updateCloudHealth('ERROR', (string)($result['error'] ?? 'Cloud synchronization failed.'));
        fwrite(STDERR, 'Cloud mirror returned error: ' . ($result['error'] ?? 'Sync failed.') . "\n");
        exit(1);
    }

    $sessionCount = (int)($result['session_count'] ?? 0);
    $vehicleCount = (int)($result['vehicle_count'] ?? 0);
    $mediaCount = (int)($result['media_count'] ?? 0);
    echo "Synchronized {$sessionCount} session(s), {$vehicleCount} vehicle profile(s), and {$mediaCount} R2 picture(s) in this segment.\n";
    updateCloudHealth('OK', "Synced {$sessionCount} session(s), {$vehicleCount} vehicle profile(s), {$mediaCount} R2 picture(s)");
} catch (Throwable $e) {
    error_log('SYNC WORKER ERROR: ' . $e->getMessage());
    updateCloudHealth('ERROR', 'Worker exception: ' . $e->getMessage());
    fwrite(STDERR, "SYNC WORKER ERROR: " . $e->getMessage() . "\n");
    exit(1);
}

function updateCloudHealth(string $status, string $message): void
{
    $db = get_db();
    $db->prepare('
        INSERT INTO device_health (device, status, last_checked_at, message)
        VALUES ("cloud_sync", :status, NOW(), :message)
        ON DUPLICATE KEY UPDATE status = VALUES(status), last_checked_at = NOW(), message = VALUES(message)
    ')->execute([
        ':status' => $status,
        ':message' => substr($message, 0, 255),
    ]);
}
