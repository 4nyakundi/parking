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

    // 2. Compute LIVE Occupancy directly from database using indexed range queries (zero full table scans)
    $cfg = get_config();
    $capacity = (int)($cfg['app']['capacity'] ?? 60);

    // Check system_settings (capacity + active_crisis_alert) in one single query
    $crisis = null;
    foreach ($db->query('SELECT `key`, value FROM system_settings WHERE `key` IN ("capacity", "active_crisis_alert")') as $sr) {
        if ($sr['key'] === 'capacity' && is_numeric($sr['value'])) {
            $capacity = (int)$sr['value'];
        } elseif ($sr['key'] === 'active_crisis_alert' && !empty($sr['value'])) {
            $crisisData = json_decode((string)$sr['value'], true);
            if ($crisisData && !empty($crisisData['is_active'])) {
                $crisis = $crisisData;
            }
        }
    }

    // Active occupancy & overstays in one indexed query (idx_sess_status_entry)
    $actRow = $db->query('
        SELECT
            COUNT(*) AS occupied,
            COALESCE(SUM(entry_time < DATE_SUB(NOW(), INTERVAL 2 HOUR)), 0) AS overstays
        FROM parking_sessions
        WHERE status = "ACTIVE"
    ')->fetch();
    $occupied = (int)($actRow['occupied'] ?? 0);
    $overstays = (int)($actRow['overstays'] ?? 0);
    $available = max(0, $capacity - $occupied);

    // 3. Count currently pending visitor requests (indexed on idx_vis_status_created)
    $pendStmt = $db->query('SELECT COUNT(*) FROM visitors WHERE status = "PENDING" AND created_at >= DATE_SUB(NOW(), INTERVAL 30 MINUTE)');
    $pendingCount = (int)$pendStmt->fetchColumn();

    // 4. Compute Daily Operations Stats using sargable date ranges (uses idx_sess_entry & idx_sess_status_exit)
    $todayInStmt = $db->query('SELECT COUNT(*) FROM parking_sessions WHERE entry_time >= CURDATE() AND entry_time < CURDATE() + INTERVAL 1 DAY');
    $todayEntries = (int)$todayInStmt->fetchColumn();

    $exitRow = $db->query('
        SELECT
            COUNT(*) AS today_exits,
            ROUND(AVG(TIMESTAMPDIFF(MINUTE, entry_time, exit_time))) AS avg_dwell
        FROM parking_sessions
        WHERE status = "COMPLETED"
          AND exit_time >= CURDATE()
          AND exit_time < CURDATE() + INTERVAL 1 DAY
    ')->fetch();
    $todayExits = (int)($exitRow['today_exits'] ?? 0);
    $avgDwellMinutes = (isset($exitRow['avg_dwell']) && $exitRow['avg_dwell'] !== null) ? (int)$exitRow['avg_dwell'] : 0;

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
