<?php
/**
 * Mombasa Mall Basement Parking - High-Performance Polling Endpoint
 * Called every 2 seconds by guard tablets and dashboards.
 * Returns events strictly newer than `since` ID and fresh live occupancy counters.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-cache, no-store, must-revalidate');

require_once __DIR__ . '/../config/database.php';

if (isset($_GET['guard'])) {
    require_once __DIR__ . '/../includes/auth.php';
    require_auth(true);
    session_write_close();
}

$sinceId = isset($_GET['since']) ? (int)$_GET['since'] : 0;

try {
    $db = get_db();

    $currentEventId = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM events')->fetchColumn();

    // 1. Fetch new events since the requested ID
    $evtStmt = $db->prepare('
        SELECT id, type, payload, created_at
        FROM events
        WHERE id > :since
        ORDER BY id ASC
        LIMIT 50
    ');
    $evtStmt->execute([':since' => $sinceId]);
    $rawEvents = $evtStmt->fetchAll();

    $events = [];
    $maxId = $sinceId;

    foreach ($rawEvents as $row) {
        $maxId = max($maxId, (int)$row['id']);
        $payload = json_decode($row['payload'], true) ?? [];
        $events[] = [
            'id'         => (int)$row['id'],
            'type'       => $row['type'],
            'payload'    => $payload,
            'created_at' => $row['created_at'],
        ];
    }

    // 2. Compute LIVE Occupancy directly from database to prevent counter drift
    // Occupied = COUNT(parking_sessions WHERE status = 'ACTIVE')
    $cfg = require __DIR__ . '/../config/config.php';
    $capacity = (int)($cfg['app']['capacity'] ?? 60);

    // Check system_settings if customized
    $setStmt = $db->query('SELECT value FROM system_settings WHERE `key` = "capacity" LIMIT 1');
    $dbCap = $setStmt->fetchColumn();
    if ($dbCap !== false && is_numeric($dbCap)) {
        $capacity = (int)$dbCap;
    }

    $occStmt = $db->query('SELECT COUNT(*) FROM parking_sessions WHERE status = "ACTIVE"');
    $occupied = (int)$occStmt->fetchColumn();
    $available = max(0, $capacity - $occupied);

    // 3. Count currently pending visitor requests
    $pendStmt = $db->query('SELECT COUNT(*) FROM visitors WHERE status = "PENDING"');
    $pendingCount = (int)$pendStmt->fetchColumn();

    // 4. Compute Daily Operations Stats
    $todayInStmt = $db->query('SELECT COUNT(*) FROM parking_sessions WHERE DATE(entry_time) = CURDATE()');
    $todayEntries = (int)$todayInStmt->fetchColumn();

    $todayOutStmt = $db->query('SELECT COUNT(*) FROM parking_sessions WHERE DATE(exit_time) = CURDATE() AND status = "COMPLETED"');
    $todayExits = (int)$todayOutStmt->fetchColumn();

    $overstayStmt = $db->query('SELECT COUNT(*) FROM parking_sessions WHERE status = "ACTIVE" AND entry_time < DATE_SUB(NOW(), INTERVAL 2 HOUR)');
    $overstays = (int)$overstayStmt->fetchColumn();

    $dwellStmt = $db->query('SELECT ROUND(AVG(TIMESTAMPDIFF(MINUTE, entry_time, exit_time))) FROM parking_sessions WHERE DATE(exit_time) = CURDATE() AND status = "COMPLETED"');
    $avgDwell = $dwellStmt->fetchColumn();
    $avgDwellMinutes = ($avgDwell !== false && $avgDwell !== null) ? (int)$avgDwell : 0;

    // 5. Read Device Health
    $devStmt = $db->query('SELECT device, status, message, TIMESTAMPDIFF(SECOND, last_checked_at, NOW()) AS age_seconds FROM device_health');
    $devRows = $devStmt->fetchAll();
    $devices = [];
    foreach ($devRows as $dr) {
        $stat = $dr['status'];
        // If no heartbeat in 120s, mark warning
        if (in_array($dr['device'], ['alpr_worker', 'entrance_cam', 'exit_cam'], true) && (int)$dr['age_seconds'] > 120) {
            $stat = 'WARNING';
        }
        $devices[$dr['device']] = [
            'status'  => $stat,
            'message' => $dr['message'],
            'age_seconds' => (int)$dr['age_seconds'],
            'last_checked_at' => date('Y-m-d H:i:s', time() - (int)$dr['age_seconds']),
        ];
    }

    // 6. Active Crisis Alert
    $crisisStmt = $db->query('SELECT value FROM system_settings WHERE `key` = "active_crisis_alert" LIMIT 1');
    $crisisVal = $crisisStmt ? $crisisStmt->fetchColumn() : null;
    $crisisData = $crisisVal ? json_decode((string)$crisisVal, true) : null;
    $crisis = ($crisisData && !empty($crisisData['is_active'])) ? $crisisData : null;

    echo json_encode([
        'ok'            => true,
        'last_event_id' => $maxId,
        'server_timestamp' => time(),
        'reset_required' => $sinceId > $currentEventId,
        'events'        => $events,
        'crisis'        => $crisis,
        'stats'         => [
            'capacity'          => $capacity,
            'occupied'          => $occupied,
            'available'         => $available,
            'pending_count'     => $pendingCount,
            'today_entries'     => $todayEntries,
            'today_exits'       => $todayExits,
            'overstays'         => $overstays,
            'avg_dwell_minutes' => $avgDwellMinutes,
            'server_time'       => date('H:i:s'),
        ],
        'devices'       => $devices,
    ]);
} catch (Throwable $e) {
    error_log('POLL ERROR: ' . $e->getMessage());
    echo json_encode([
        'ok'    => false,
        'error' => 'Polling temporary failure: ' . $e->getMessage(),
    ]);
}
