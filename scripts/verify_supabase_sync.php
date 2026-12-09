<?php
/**
 * Mombasa Mall Basement Parking — Verify Live Supabase PostgreSQL Mirror
 *
 * Tests PostgREST authentication, upserts a live telemetry/roster sample,
 * and compares row counts across all 9 Supabase tables against local XAMPP MySQL.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/supabase_sync_service.php';

echo "=== Supabase PostgreSQL Dual-Mirror Verification ===\n";

$cfg = SupabaseSyncService::getConfig();
echo 'Enabled: ' . (SupabaseSyncService::isEnabled() ? 'YES' : 'NO') . "\n";
echo 'Project URL: ' . (string)($cfg['url'] ?? '(not set)') . "\n";

if (!SupabaseSyncService::isEnabled()) {
    fwrite(STDERR, "ERROR: Supabase sync is not enabled or missing credentials in config/secrets.local.php.\n");
    exit(1);
}

$db = get_db();

$deviceHealth = $db->query('SELECT device, status, last_checked_at, message FROM device_health')->fetchAll();
$destinations = $db->query('SELECT name, unit_code, floor_level, category, is_active FROM destinations ORDER BY id ASC LIMIT 200')->fetchAll();
$hasUserGoogle = (bool)$db->query("SHOW COLUMNS FROM users LIKE 'google_email'")->fetch();
$staffUsers = $db->query('SELECT username, full_name, role, phone, is_active, last_login_at, created_at' . ($hasUserGoogle ? ', google_email' : '') . ' FROM users ORDER BY id ASC LIMIT 200')->fetchAll();
$cloudUsers = [];
if ((bool)$db->query("SHOW TABLES LIKE 'cloud_users'")->fetch()) {
    $hasCloudGoogle = (bool)$db->query("SHOW COLUMNS FROM cloud_users LIKE 'google_email'")->fetch();
    $cloudUsers = $db->query('SELECT username, full_name, role, is_active, must_change_password, created_at' . ($hasCloudGoogle ? ', google_email' : '') . ' FROM cloud_users ORDER BY id ASC LIMIT 200')->fetchAll();
}
$latestSessions = $db->query('
    SELECT id, ticket_id, plate_number, driver_name, driver_phone, destination,
           entry_time, exit_time, status, duration_minutes,
           entry_snapshot, exit_snapshot, entry_method, exit_method, notes
    FROM parking_sessions
    ORDER BY id DESC
    LIMIT 25
')->fetchAll();
$latestAlpr = $db->query('
    SELECT camera, plate_raw, plate_clean, confidence, snapshot_path, created_at
    FROM alpr_detections
    ORDER BY id DESC
    LIMIT 25
')->fetchAll();

echo "Pushing live sample batch to Supabase...\n";
$syncRes = SupabaseSyncService::syncBatch(
    $latestSessions,
    [],
    $deviceHealth,
    $latestAlpr,
    [],
    $staffUsers,
    $cloudUsers,
    $destinations,
    true,
    15,
    'verify_probe'
);

if (!$syncRes['ok']) {
    fwrite(STDERR, "FAIL: Supabase syncBatch reported errors:\n");
    foreach ($syncRes['errors'] as $err) {
        fwrite(STDERR, "  - {$err}\n");
    }
    exit(1);
}

echo 'Sync probe OK: ' . json_encode($syncRes['counts']) . "\n\n";

$tables = [
    'cloud_parking_sessions' => 'parking_sessions',
    'registered_vehicles'    => 'registered_vehicles',
    'alpr_detections'        => 'alpr_detections',
    'device_health'          => 'device_health',
    'cloud_edge_heartbeats'  => null,
    'staff_users'            => 'users',
    'cloud_users'            => 'cloud_users',
    'destinations'           => 'destinations',
    'cloud_media_assets'     => null,
];

$allOk = true;
printf("%-26s %-14s %-14s %s\n", 'Supabase Table', 'Supabase Rows', 'Local MySQL', 'Status');
echo str_repeat('-', 68) . "\n";
foreach ($tables as $sbTable => $localTable) {
    $cnt = SupabaseSyncService::countRows($sbTable);
    $localCount = '-';
    if ($localTable !== null) {
        try {
            $localCount = (string)$db->query("SELECT COUNT(*) FROM `{$localTable}`")->fetchColumn();
        } catch (Throwable) {
            $localCount = 'n/a';
        }
    }
    if (!$cnt['ok']) {
        $allOk = false;
        printf("%-26s %-14s %-14s ERR: %s\n", $sbTable, 'ERROR', $localCount, (string)$cnt['error']);
    } else {
        printf("%-26s %-14s %-14s OK\n", $sbTable, (string)($cnt['count'] ?? '?'), $localCount);
    }
}

exit($allOk ? 0 : 1);
