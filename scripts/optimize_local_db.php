<?php
/**
 * Mombasa Mall Basement Parking - Local Edge Database Performance Optimizer
 * Idempotently adds composite indexes for 2-second polling & guard snapshots,
 * safely prunes historical short-polling rows from `events` (preserving latest 200),
 * expires abandoned pending visitor rows older than 2 hours, and reclaims space.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/cloud_sync_service.php';

$db = get_db();

$indexes = [
    ['parking_sessions', 'idx_sess_status_exit',  '(status, exit_time)'],
    ['parking_sessions', 'idx_sess_status_entry', '(status, entry_time)'],
    ['parking_sessions', 'idx_sess_print_id',     '(print_status, id)'],
    ['parking_sessions', 'idx_sess_sync_at',      '(synced_to_cloud, synced_at)'],
    ['alpr_detections',  'idx_alpr_plate_cam_id', '(plate_clean, camera, id)'],
    ['visitors',         'idx_vis_status_created','(status, created_at)'],
];

$checkIdx = $db->prepare('
    SELECT COUNT(*) FROM information_schema.statistics
    WHERE table_schema = DATABASE() AND table_name = ? AND index_name = ?
');

echo "=== 1. Ensuring High-Speed Composite Indexes ===\n";
foreach ($indexes as [$table, $name, $cols]) {
    $checkIdx->execute([$table, $name]);
    if ((int)$checkIdx->fetchColumn() > 0) {
        echo "OK (exists): {$table}.{$name}\n";
        continue;
    }
    $t0 = microtime(true);
    $db->exec("ALTER TABLE `{$table}` ADD INDEX `{$name}` {$cols}");
    $ms = round((microtime(true) - $t0) * 1000, 1);
    echo "ADDED: {$table}.{$name} {$cols} ({$ms} ms)\n";
}

echo "\n=== 2. Pruning Stale Short-Polling Events (>24h old, keeping newest 200) ===\n";
$totalPruned = 0;
do {
    $deleted = CloudSyncService::pruneLocalEvents($db, 24, 200);
    $totalPruned += $deleted;
} while ($deleted > 0);
echo "Pruned {$totalPruned} stale event row(s).\n";

if ($totalPruned > 1000) {
    echo "Reclaiming InnoDB space on `events`...\n";
    $db->query('OPTIMIZE TABLE events')->fetchAll();
}

echo "\n=== 3. Expiring Abandoned Pending Visitor Rows (>2h old) ===\n";
$expStmt = $db->prepare("UPDATE visitors SET status = 'EXPIRED' WHERE status = 'PENDING' AND created_at < DATE_SUB(NOW(), INTERVAL 2 HOUR)");
$expStmt->execute();
echo "Expired " . $expStmt->rowCount() . " stale pending visitor row(s).\n";

echo "\n=== 4. Cleaning Unsent WhatsApp Queue When Disabled ===\n";
if (empty(get_config()['whatsapp']['enabled'])) {
    $waDel = $db->exec("DELETE FROM whatsapp_queue WHERE status = 'pending'");
    echo "Removed {$waDel} unsent pending WhatsApp queue row(s) (WhatsApp disabled in config).\n";
    if ($waDel > 1000) {
        $db->query('OPTIMIZE TABLE whatsapp_queue')->fetchAll();
    }
} else {
    echo "WhatsApp enabled — skipping queue cleanup.\n";
}

echo "\n=== 5. Analyzing Hot Tables ===\n";
$db->query('ANALYZE TABLE parking_sessions, alpr_detections, visitors, events, whatsapp_queue')->fetchAll();
echo "Done.\n";
