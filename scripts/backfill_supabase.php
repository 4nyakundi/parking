<?php
/**
 * Mombasa Mall Basement Parking — One-Time / On-Demand Supabase Historical Backfill
 *
 * Seeds Supabase PostgreSQL with existing records from the local XAMPP Mother PC
 * so Supabase matches local MySQL & cPanel MySQL immediately, while the continuous
 * Mother-PC daemon keeps both cPanel MySQL and Supabase in sync simultaneously.
 *
 * Usage:
 *   php scripts/backfill_supabase.php [--alpr-days=7] [--chunk=500]
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

set_time_limit(0);

require_once __DIR__ . '/../includes/supabase_sync_service.php';

if (!SupabaseSyncService::isEnabled()) {
    fwrite(STDERR, "Supabase mirror is not enabled in config/secrets.local.php.\n");
    exit(1);
}

$alprDays = 7;
$chunkSize = 500;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--alpr-days=')) {
        $alprDays = max(1, min(90, (int)substr($arg, 12)));
    } elseif (str_starts_with($arg, '--chunk=')) {
        $chunkSize = max(50, min(500, (int)substr($arg, 8)));
    }
}

$db = get_db();
echo '[' . date('Y-m-d H:i:s') . "] Starting Supabase backfill (chunk={$chunkSize}, alpr_days={$alprDays})...\n";

// 1. Reference & telemetry tables (destinations, staff_users, cloud_users, device_health)
$deviceHealth = $db->query('SELECT device, status, last_checked_at, message FROM device_health')->fetchAll();
$destinations = $db->query('SELECT name, unit_code, floor_level, category, is_active FROM destinations ORDER BY id ASC')->fetchAll();
$hasUserGoogle = (bool)$db->query("SHOW COLUMNS FROM users LIKE 'google_email'")->fetch();
$staffUsers = $db->query('SELECT username, full_name, role, phone, is_active, last_login_at, created_at' . ($hasUserGoogle ? ', google_email' : '') . ' FROM users ORDER BY id ASC')->fetchAll();
$cloudUsers = [];
if ((bool)$db->query("SHOW TABLES LIKE 'cloud_users'")->fetch()) {
    $hasCloudGoogle = (bool)$db->query("SHOW COLUMNS FROM cloud_users LIKE 'google_email'")->fetch();
    $cloudUsers = $db->query('SELECT username, full_name, role, is_active, must_change_password, created_at' . ($hasCloudGoogle ? ', google_email' : '') . ' FROM cloud_users ORDER BY id ASC')->fetchAll();
}

$refRes = SupabaseSyncService::syncBatch([], [], $deviceHealth, [], [], $staffUsers, $cloudUsers, $destinations, false, 20, 'backfill');
if (!$refRes['ok']) {
    fwrite(STDERR, 'Reference table sync failed: ' . implode('; ', $refRes['errors']) . "\n");
    exit(1);
}
echo '  Reference tables synced: ' . json_encode($refRes['counts']) . "\n";

// 2. Registered Vehicles (chunked by id)
$totalVehicles = 0;
$cursor = 0;
$vStmt = $db->prepare('
    SELECT id, plate_number, owner_name, phone, vehicle_type, category, notes, is_active,
           visit_count, is_frequent, default_destination, last_visit_at, driver_name,
           driver_phone, profile_archived, profile_reset_at, created_at
    FROM registered_vehicles
    WHERE id > :cursor
    ORDER BY id ASC
    LIMIT :limit
');
while (true) {
    $vStmt->bindValue(':cursor', $cursor, PDO::PARAM_INT);
    $vStmt->bindValue(':limit', $chunkSize, PDO::PARAM_INT);
    $vStmt->execute();
    $rows = $vStmt->fetchAll();
    if (!$rows) {
        break;
    }
    $res = SupabaseSyncService::syncBatch([], $rows, [], [], [], [], [], [], false, 25, 'backfill');
    if (!$res['ok']) {
        fwrite(STDERR, 'Vehicles chunk failed at id>' . $cursor . ': ' . implode('; ', $res['errors']) . "\n");
        exit(1);
    }
    $totalVehicles += (int)$res['counts']['vehicles'];
    $cursor = (int)end($rows)['id'];
    echo "  Vehicles upserted: {$totalVehicles} (cursor={$cursor})\n";
    usleep(100000);
}

// 3. Parking Sessions (chunked by id)
$totalSessions = 0;
$cursor = 0;
$sStmt = $db->prepare('
    SELECT id, ticket_id, plate_number, driver_name, driver_phone, destination,
           entry_time, exit_time, status, duration_minutes,
           entry_snapshot, exit_snapshot, entry_method, exit_method, notes
    FROM parking_sessions
    WHERE id > :cursor
    ORDER BY id ASC
    LIMIT :limit
');
while (true) {
    $sStmt->bindValue(':cursor', $cursor, PDO::PARAM_INT);
    $sStmt->bindValue(':limit', $chunkSize, PDO::PARAM_INT);
    $sStmt->execute();
    $rows = $sStmt->fetchAll();
    if (!$rows) {
        break;
    }
    $res = SupabaseSyncService::syncBatch($rows, [], [], [], [], [], [], [], false, 25, 'backfill');
    if (!$res['ok']) {
        fwrite(STDERR, 'Sessions chunk failed at id>' . $cursor . ': ' . implode('; ', $res['errors']) . "\n");
        exit(1);
    }
    $totalSessions += (int)$res['counts']['sessions'];
    $cursor = (int)end($rows)['id'];
    if ($totalSessions % 2500 === 0 || count($rows) < $chunkSize) {
        echo "  Sessions upserted: {$totalSessions} (cursor={$cursor})\n";
    }
    usleep(80000);
}

// 4. Recent ALPR Detections (last N days)
$totalAlpr = 0;
$cursor = 0;
$aStmt = $db->prepare('
    SELECT id, camera, plate_raw, plate_clean, confidence, snapshot_path, created_at
    FROM alpr_detections
    WHERE id > :cursor
      AND created_at >= DATE_SUB(NOW(), INTERVAL :days DAY)
    ORDER BY id ASC
    LIMIT :limit
');
while (true) {
    $aStmt->bindValue(':cursor', $cursor, PDO::PARAM_INT);
    $aStmt->bindValue(':days', $alprDays, PDO::PARAM_INT);
    $aStmt->bindValue(':limit', $chunkSize, PDO::PARAM_INT);
    $aStmt->execute();
    $rows = $aStmt->fetchAll();
    if (!$rows) {
        break;
    }
    $res = SupabaseSyncService::syncBatch([], [], [], $rows, [], [], [], [], false, 25, 'backfill');
    if (!$res['ok']) {
        fwrite(STDERR, 'ALPR chunk failed at id>' . $cursor . ': ' . implode('; ', $res['errors']) . "\n");
        exit(1);
    }
    $totalAlpr += (int)$res['counts']['alpr_detections'];
    $cursor = (int)end($rows)['id'];
    usleep(80000);
}
echo "  ALPR detections (last {$alprDays}d) upserted: {$totalAlpr}\n";

// 5. Final Heartbeat
SupabaseSyncService::syncBatch([], [], [], [], [], [], [], [], true, 15, 'backfill_complete');
echo '[' . date('Y-m-d H:i:s') . "] Supabase backfill COMPLETE: {$totalSessions} sessions, {$totalVehicles} vehicles, {$totalAlpr} ALPR detections.\n";
