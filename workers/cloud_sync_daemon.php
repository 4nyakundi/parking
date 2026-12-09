<?php
/**
 * Mombasa Mall Basement Parking - Continuous Mother-PC Cloud Sync Daemon
 *
 * Runs persistently on the on-premise XAMPP mother computer:
 *  - Exclusive lockfile guarantees only one daemon instance runs at a time
 *  - Reacts to urgent gate signals (`sync-urgent.flag`) within 2 seconds so incoming
 *    camera plates & new check-ins reach mombasamall.co.ke immediately without EVER
 *    blocking Apache or the guard tablet
 *  - Runs full scheduled 2-minute reconciliation cycles (sessions, vehicles, staff
 *    roster, destinations, recent shifts, camera reads, R2 pictures, device health,
 *    and pulls back mobile QR driver sign-ins)
 *  - Runs lightweight hourly local DB maintenance (prunes >24h `events` rows & stale
 *    abandoned pending visitors) so XAMPP stays fast and light permanently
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
$lastMaintenanceAt = 0;
$lastUrgentRunAt = 0;

daemon_log("Mother-PC Cloud Sync Daemon started (PID=" . getmypid() . ", interval={$intervalMinutes}m, batch={$batchSize})", $logFile);

while (true) {
    try {
        $config = get_config();
        $syncCfg = $config['cloud_sync'] ?? [];
        $intervalMinutes = max(1, (int)($syncCfg['interval_minutes'] ?? 2));
        $batchSize = max(1, min(500, (int)($syncCfg['batch_size'] ?? 100)));
        $now = time();

        if (!empty($syncCfg['enabled'])) {
            // 1. Check for scheduled 2-minute full sync cycle
            $schedule = CloudSyncService::claimScheduledRun($intervalMinutes);
            if ($schedule['due']) {
                CloudSyncService::consumeUrgentSync(); // Covered by full segment
                $res = CloudSyncService::syncPendingBatch($batchSize);
                if (!empty($res['ok'])) {
                    $sbInfo = is_array($res['supabase'] ?? null)
                        ? (!empty($res['supabase']['ok']) ? ', Supabase=OK' : ', Supabase=WARN')
                        : '';
                    daemon_log(
                        sprintf(
                            'SCHEDULED OK: +%d sessions, +%d vehicles, +%d R2, pulled %d QR check-in(s)%s',
                            (int)($res['session_count'] ?? 0),
                            (int)($res['vehicle_count'] ?? 0),
                            (int)($res['media_count'] ?? 0),
                            (int)($res['pulled_requests'] ?? 0),
                            $sbInfo
                        ),
                        $logFile
                    );
                } else {
                    daemon_log('SCHEDULED WARN: ' . (string)($res['error'] ?? 'Unknown error'), $logFile);
                }
                $lastUrgentRunAt = time();
            } else {
                // 2. Two-way live relay:
                //    - Immediately (within ~2s) when an incoming camera read or guard action fires
                //    - Every 15s lightweight bidirectional pull so driver QR sign-ins submitted on
                //      mombasamall.co.ke land on the local Guard Tablet within seconds!
                $urgentReason = ($now - $lastUrgentRunAt >= 4) ? CloudSyncService::consumeUrgentSync() : null;
                if ($urgentReason === null && ($now - $lastUrgentRunAt >= 15)) {
                    $urgentReason = 'two_way_pull';
                }
                if ($urgentReason !== null) {
                    $delta = CloudSyncService::syncUrgentDelta(25);
                    $lastUrgentRunAt = time();
                    if (!empty($delta['ok'])) {
                        if ($urgentReason !== 'two_way_pull' || (int)($delta['session_count'] ?? 0) > 0 || (int)($delta['pulled_requests'] ?? 0) > 0) {
                            $sbInfo = is_array($delta['supabase'] ?? null)
                                ? (!empty($delta['supabase']['ok']) ? ', Supabase=OK' : ', Supabase=WARN')
                                : '';
                            daemon_log(
                                sprintf(
                                    'LIVE RELAY (%s) OK: +%d sessions, %d entrance reads, pulled %d QR%s',
                                    $urgentReason,
                                    (int)($delta['session_count'] ?? 0),
                                    (int)($delta['alpr_count'] ?? 0),
                                    (int)($delta['pulled_requests'] ?? 0),
                                    $sbInfo
                                ),
                                $logFile
                            );
                        }
                    } else {
                        daemon_log("LIVE RELAY ({$urgentReason}) WARN: " . (string)($delta['error'] ?? 'Retry next tick'), $logFile);
                    }
                }
            }
        }

        // 3. Hourly lightweight local DB hygiene (keeps XAMPP fast and prevents events bloat)
        if ($now - $lastMaintenanceAt >= 3600) {
            $db = get_db();
            $pruned = CloudSyncService::pruneLocalEvents($db, 24, 200);
            $exp = $db->prepare("UPDATE visitors SET status = 'EXPIRED' WHERE status = 'PENDING' AND created_at < DATE_SUB(NOW(), INTERVAL 2 HOUR)");
            $exp->execute();
            $expired = $exp->rowCount();
            if ($pruned > 0 || $expired > 0) {
                daemon_log("HYGIENE: pruned {$pruned} old event(s), expired {$expired} abandoned pending visitor(s)", $logFile);
            }
            $lastMaintenanceAt = $now;
        }
    } catch (Throwable $e) {
        daemon_log('ERROR: ' . $e->getMessage(), $logFile);
    }

    sleep(2);
}
