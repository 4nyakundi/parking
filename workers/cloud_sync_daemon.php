<?php
/**
 * Mombasa Mall Basement Parking - Continuous 2-Minute Cloud Sync Daemon
 *
 * Runs persistently on the on-premise XAMPP mother computer:
 *  - Uses an exclusive lockfile so only one daemon instance runs at a time
 *  - Syncs sessions, registered vehicles, incoming camera reads, R2 pictures,
 *    and hardware health to the live domain every 2 minutes (configured interval)
 *  - Pulls back pending mobile QR driver check-ins from the live domain
 *  - Recovers gracefully from temporary internet outages without crashing
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

set_time_limit(0);
date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/../includes/cloud_sync_service.php';

$logDir = __DIR__ . '/../storage/logs';
if (!is_dir($logDir)) {
    @mkdir($logDir, 0777, true);
}
$logFile = $logDir . '/cloud-sync-daemon.log';
$lockFile = $logDir . '/cloud-sync-daemon.lock';

$lockHandle = @fopen($lockFile, 'c+');
if (!$lockHandle || !flock($lockHandle, LOCK_EX | LOCK_NB)) {
    echo '[' . date('Y-m-d H:i:s') . "] Another Cloud Sync Daemon instance is already running. Exiting.\n";
    exit(0);
}
ftruncate($lockHandle, 0);
fwrite($lockHandle, (string)getmypid());
fflush($lockHandle);

function daemon_log(string $msg, string $logFile): void
{
    $line = '[' . date('Y-m-d H:i:s') . '] ' . $msg;
    echo $line . PHP_EOL;
    @file_put_contents($logFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX);
}

$config = get_config();
$syncCfg = $config['cloud_sync'] ?? [];
$intervalMinutes = max(1, (int)($syncCfg['interval_minutes'] ?? 2));
$batchSize = max(1, min(500, (int)($syncCfg['batch_size'] ?? 100)));

daemon_log("Cloud Sync Daemon started (PID=" . getmypid() . ", interval={$intervalMinutes}m, batch={$batchSize})", $logFile);

while (true) {
    $cycleStart = time();
    try {
        $config = get_config();
        $syncCfg = $config['cloud_sync'] ?? [];
        $intervalMinutes = max(1, (int)($syncCfg['interval_minutes'] ?? 2));
        $batchSize = max(1, min(500, (int)($syncCfg['batch_size'] ?? 100)));

        if (empty($syncCfg['enabled'])) {
            daemon_log('Cloud sync disabled in configuration. Waiting...', $logFile);
        } else {
            $schedule = CloudSyncService::claimScheduledRun($intervalMinutes);
            if ($schedule['due']) {
                $res = CloudSyncService::syncPendingBatch($batchSize);
                if (!empty($res['ok'])) {
                    daemon_log(
                        sprintf(
                            'OK: +%d sessions, +%d vehicles, +%d R2, pulled %d QR check-in(s)',
                            (int)($res['session_count'] ?? 0),
                            (int)($res['vehicle_count'] ?? 0),
                            (int)($res['media_count'] ?? 0),
                            (int)($res['pulled_requests'] ?? 0)
                        ),
                        $logFile
                    );
                } else {
                    daemon_log('WARN: Sync cycle failed: ' . (string)($res['error'] ?? 'Unknown error'), $logFile);
                }
            }
        }
    } catch (Throwable $e) {
        daemon_log('ERROR: ' . $e->getMessage(), $logFile);
    }

    // Sleep in 5-second increments until the next 2-minute cycle
    $sleepUntil = $cycleStart + ($intervalMinutes * 60);
    while (time() < $sleepUntil) {
        sleep(5);
    }
}
