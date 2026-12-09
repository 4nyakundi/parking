<?php
/**
 * Mombasa Mall Basement Parking - Cloud Synchronization Edge Worker
 * Runs on the Windows Task Scheduler cadence (every 2 minutes) and syncs
 * sessions, registered vehicles, entrance camera reads, R2 pictures, device health,
 * and pulls pending mobile QR driver check-ins from the live domain.
 *
 * CLI flags:
 *   --force            Bypass the interval schedule gate and sync immediately
 *   --drain            Continue syncing segments until the unsynced backlog is clear
 *   --batch=N          Records per segment (1..500, default from config)
 *   --max-batches=N    Max segments in --drain mode (default 200)
 */

declare(strict_types=1);

if (php_sapi_name() !== 'cli' && !isset($_GET['run_now'])) {
    http_response_code(403);
    echo "CLI execution only.\n";
    exit;
}

require_once __DIR__ . '/../includes/cloud_sync_service.php';

$cliArgs = PHP_SAPI === 'cli' ? ($argv ?? []) : [];
$forceRun = in_array('--force', $cliArgs, true) || isset($_GET['force']);
$drainMode = in_array('--drain', $cliArgs, true);
$overrideBatch = null;
$maxBatches = 200;

foreach ($cliArgs as $arg) {
    if (str_starts_with($arg, '--batch=')) {
        $overrideBatch = max(1, min(500, (int)substr($arg, 8)));
    } elseif (str_starts_with($arg, '--max-batches=')) {
        $maxBatches = max(1, min(1000, (int)substr($arg, 14)));
    }
}

$config = get_config();
$syncConfig = $config['cloud_sync'] ?? [];
$cloudDbConfig = $config['cloud_db'] ?? [];
$transport = strtolower(trim((string)($syncConfig['transport'] ?? 'auto')));
$interval = max(1, (int)($syncConfig['interval_minutes'] ?? 2));
$segmentSize = $overrideBatch ?? max(1, min(500, (int)($syncConfig['batch_size'] ?? 100)));

echo '[' . date('Y-m-d H:i:s') . "] Starting Cloud Sync Edge Worker (transport={$transport}, interval={$interval}m, batch={$segmentSize})...\n";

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
    if (!$forceRun && !$drainMode) {
        $schedule = CloudSyncService::claimScheduledRun($interval);
        if (!$schedule['due']) {
            echo 'Next scheduled segment is due in ' . (int)$schedule['seconds_remaining'] . " second(s).\n";
            exit;
        }
    }

    $totalSessions = 0;
    $totalVehicles = 0;
    $totalMedia = 0;
    $totalPulled = 0;
    $batchesRun = 0;
    $vehiclesFinishedPass = false;

    $consecutiveFailures = 0;

    do {
        $batchesRun++;
        $beforeStats = $drainMode ? CloudSyncService::getBacklogStats() : null;
        $sessionsOnly = $drainMode && $vehiclesFinishedPass && ($beforeStats['unsynced_sessions'] ?? 0) > 0;

        $result = CloudSyncService::syncPendingBatch($segmentSize, $sessionsOnly);
        if (!$result['ok']) {
            $consecutiveFailures++;
            if ($drainMode && $consecutiveFailures <= 3) {
                echo "[Batch {$batchesRun}] Transient error, retrying in " . ($consecutiveFailures * 3) . "s ({$consecutiveFailures}/3)...\n";
                sleep($consecutiveFailures * 3);
                $batchesRun--;
                continue;
            }
            updateCloudHealth('ERROR', (string)($result['error'] ?? 'Cloud synchronization failed.'));
            fwrite(STDERR, 'Cloud mirror returned error: ' . ($result['error'] ?? 'Sync failed.') . "\n");
            exit(1);
        }
        $consecutiveFailures = 0;

        $sCnt = (int)($result['session_count'] ?? 0);
        $vCnt = (int)($result['vehicle_count'] ?? 0);
        $mCnt = (int)($result['media_count'] ?? 0);
        $pCnt = (int)($result['pulled_requests'] ?? 0);

        $totalSessions += $sCnt;
        $totalVehicles += $vCnt;
        $totalMedia += $mCnt;
        $totalPulled += $pCnt;

        if ($drainMode) {
            $afterStats = CloudSyncService::getBacklogStats();
            if (!$vehiclesFinishedPass && $afterStats['vehicle_cursor'] >= $afterStats['max_vehicle_id']) {
                $vehiclesFinishedPass = true;
            }
            echo sprintf(
                "[Batch %d] +%d sessions, +%d vehicles, +%d R2, +%d QR | Remaining unsynced sessions: %d\n",
                $batchesRun,
                $sCnt,
                $vCnt,
                $mCnt,
                $pCnt,
                $afterStats['unsynced_sessions']
            );
            if ($afterStats['unsynced_sessions'] === 0 && $vehiclesFinishedPass) {
                break;
            }
            if ($sCnt === 0 && $vCnt === 0 && $mCnt === 0) {
                break;
            }
            usleep(400000); // Gentle 400ms pacing for shared cPanel hosting
        }
    } while ($drainMode && $batchesRun < $maxBatches);

    $sbTag = SupabaseSyncService::isEnabled()
        ? (CloudSyncService::lastSupabaseError() === null ? ' + Supabase OK' : ' + Supabase WARN')
        : '';
    echo "Synchronized {$totalSessions} session(s), {$totalVehicles} vehicle profile(s), {$totalMedia} R2 picture(s), pulled {$totalPulled} QR check-in(s) across {$batchesRun} segment(s){$sbTag}.\n";
    updateCloudHealth(
        'OK',
        "Synced {$totalSessions} session(s), {$totalVehicles} vehicle(s), {$totalMedia} R2, pulled {$totalPulled} QR{$sbTag} (every {$interval}m)"
    );
    // Keep local polling table lean automatically
    CloudSyncService::pruneLocalEvents(get_db(), 24, 200);
} catch (Throwable $e) {
    error_log('SYNC WORKER ERROR: ' . $e->getMessage());
    updateCloudHealth('ERROR', 'Worker exception: ' . $e->getMessage());
    fwrite(STDERR, 'SYNC WORKER ERROR: ' . $e->getMessage() . "\n");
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
