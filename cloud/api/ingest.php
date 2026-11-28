<?php
/**
 * Mombasa Mall Basement Parking - Cloud Mirror Ingestion API
 * Receives signed sync batches from the on-premise Edge mother machine,
 * mirrors sessions, vehicles, device telemetry, and live entrance plates
 * to the domain database, and returns pending mobile QR driver check-ins.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

$config = require __DIR__ . '/../config.cloud.php';

// 1. Verify Secret API Key
$providedKey = $_SERVER['HTTP_X_API_KEY'] ?? '';
$expectedKey = $config['security']['api_key'] ?? '';

if (empty($providedKey) || $expectedKey === '' || !hash_equals($expectedKey, (string)$providedKey)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized: Invalid Cloud API Key.']);
    exit;
}

// 2. Read raw payload
$rawBody = file_get_contents('php://input');
if (empty($rawBody)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Empty request body.']);
    exit;
}

// 3. Verify HMAC-SHA256 signature
$providedSig = $_SERVER['HTTP_X_SIGNATURE'] ?? '';
$hmacSecret  = $config['security']['hmac_secret'] ?? '';
$expectedSig = hash_hmac('sha256', $rawBody, $hmacSecret);

if (empty($providedSig) || $hmacSecret === '' || !hash_equals($expectedSig, (string)$providedSig)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'HMAC signature verification failed. Tampered or corrupted transmission.']);
    exit;
}

// 4. Parse JSON payload
$data = json_decode($rawBody, true);
if (!is_array($data) || (!isset($data['sessions']) && !isset($data['vehicles']) && empty($data['heartbeat']))) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Malformed JSON payload structure.']);
    exit;
}

$edgePc         = (string)($data['edge_pc'] ?? 'Mombasa-Mall-Edge');
$sessions       = $data['sessions'] ?? [];
$vehicles       = $data['vehicles'] ?? [];
$deviceHealth   = $data['device_health'] ?? [];
$alprDetections = $data['alpr_detections'] ?? [];

if (!is_array($sessions) || !is_array($vehicles) || !is_array($deviceHealth) || !is_array($alprDetections)
    || count($sessions) + count($vehicles) > 1000 || count($deviceHealth) > 20 || count($alprDetections) > 50) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Invalid or oversized sync segment.']);
    exit;
}

foreach ($sessions as $session) {
    if (!is_array($session) || !isset($session['id'], $session['ticket_id'], $session['plate_number'], $session['driver_name'], $session['entry_time'], $session['status'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'A parking session record is incomplete.']);
        exit;
    }
}
foreach ($vehicles as $vehicle) {
    if (!is_array($vehicle) || !isset($vehicle['id'], $vehicle['plate_number'], $vehicle['created_at'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'A registered vehicle record is incomplete.']);
        exit;
    }
}

try {
    $dbCfg = $config['db'];
    $dsn = sprintf(
        'mysql:host=%s;port=%d;dbname=%s;charset=%s',
        $dbCfg['host'],
        $dbCfg['port'],
        $dbCfg['dbname'],
        $dbCfg['charset']
    );
    $pdo = new PDO($dsn, $dbCfg['username'], $dbCfg['password'], [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $pdo->exec("SET time_zone = '+03:00'");

    $syncedIds = [];
    $syncedVehicleIds = [];

    require_once __DIR__ . '/../schema_init.php';
    ensure_cloud_schema($pdo);

    $hasMainSessions = (bool)$pdo->query("SHOW TABLES LIKE 'parking_sessions'")->fetch();
    $hasDeviceHealth = (bool)$pdo->query("SHOW TABLES LIKE 'device_health'")->fetch();
    $hasAlprTable    = (bool)$pdo->query("SHOW TABLES LIKE 'alpr_detections'")->fetch();
    $hasVisitors     = (bool)$pdo->query("SHOW TABLES LIKE 'visitors'")->fetch();

    // 5. Idempotent Upsert of Cloud Sessions
    $upsertStmt = $pdo->prepare('
        INSERT INTO cloud_parking_sessions (
            edge_session_id, ticket_id, plate_number, driver_name, driver_phone,
            destination, entry_time, exit_time, status, duration_minutes,
            entry_method, exit_method, notes, synced_at
        ) VALUES (
            :edge_id, :ticket_id, :plate, :driver, :phone,
            :dest, :entry, :exit, :status, :dur,
            :emeth, :xmeth, :notes, NOW()
        )
        ON DUPLICATE KEY UPDATE
            driver_name      = VALUES(driver_name),
            driver_phone     = VALUES(driver_phone),
            destination      = VALUES(destination),
            exit_time        = VALUES(exit_time),
            status           = VALUES(status),
            duration_minutes = VALUES(duration_minutes),
            exit_method      = VALUES(exit_method),
            notes            = VALUES(notes),
            synced_at        = NOW()
    ');

    $mainSessionStmt = $hasMainSessions ? $pdo->prepare('
        INSERT INTO parking_sessions (
            ticket_id, plate_number, driver_name, driver_phone,
            destination, entry_time, exit_time, status, duration_minutes,
            entry_method, exit_method, notes, synced_to_cloud, synced_at
        ) VALUES (
            :ticket_id, :plate, :driver, :phone,
            :dest, :entry, :exit, :status, :dur,
            :emeth, :xmeth, :notes, 1, NOW()
        )
        ON DUPLICATE KEY UPDATE
            driver_name      = VALUES(driver_name),
            driver_phone     = VALUES(driver_phone),
            destination      = VALUES(destination),
            exit_time        = VALUES(exit_time),
            status           = VALUES(status),
            duration_minutes = VALUES(duration_minutes),
            exit_method      = VALUES(exit_method),
            notes            = VALUES(notes),
            synced_to_cloud  = 1,
            synced_at        = NOW()
    ') : null;

    $vehicleUpsertStmt = $pdo->prepare('
        INSERT INTO registered_vehicles (
            plate_number, owner_name, phone, vehicle_type, category, notes, is_active,
            visit_count, is_frequent, default_destination, last_visit_at, driver_name,
            driver_phone, profile_archived, profile_reset_at, created_at
        ) VALUES (
            :plate, :owner, :phone, :type, :category, :notes, :active, :visits,
            :frequent, :destination, :last_visit, :driver, :driver_phone, :archived,
            :reset_at, :created_at
        )
        ON DUPLICATE KEY UPDATE
            owner_name = VALUES(owner_name),
            phone = VALUES(phone), vehicle_type = VALUES(vehicle_type),
            category = VALUES(category), notes = VALUES(notes), is_active = VALUES(is_active),
            visit_count = VALUES(visit_count), is_frequent = VALUES(is_frequent),
            default_destination = VALUES(default_destination), last_visit_at = VALUES(last_visit_at),
            driver_name = VALUES(driver_name), driver_phone = VALUES(driver_phone),
            profile_archived = VALUES(profile_archived), profile_reset_at = VALUES(profile_reset_at)
    ');

    $pdo->beginTransaction();

    $allowedEntryMethods = ['self_signin', 'manual', 'alpr'];
    $allowedStatuses     = ['ACTIVE', 'COMPLETED', 'CANCELLED'];
    $approveVisitorStmt  = $hasVisitors ? $pdo->prepare('
        UPDATE visitors
        SET status = "APPROVED"
        WHERE plate_number = :plate AND status = "PENDING"
          AND created_at <= DATE_ADD(:entry_time, INTERVAL 10 MINUTE)
    ') : null;

    foreach ($sessions as $s) {
        $status      = in_array($s['status'] ?? '', $allowedStatuses, true) ? $s['status'] : 'ACTIVE';
        $entryMethod = in_array($s['entry_method'] ?? '', $allowedEntryMethods, true) ? $s['entry_method'] : 'self_signin';
        $upsertStmt->execute([
            ':edge_id'   => $s['id'],
            ':ticket_id' => $s['ticket_id'],
            ':plate'     => $s['plate_number'],
            ':driver'    => $s['driver_name'],
            ':phone'     => $s['driver_phone'] ?? '',
            ':dest'      => $s['destination'] ?? '',
            ':entry'     => $s['entry_time'],
            ':exit'      => $s['exit_time'] ?? null,
            ':status'    => $status,
            ':dur'       => $s['duration_minutes'] ?? null,
            ':emeth'     => $entryMethod,
            ':xmeth'     => $s['exit_method'] ?? null,
            ':notes'     => $s['notes'] ?? null,
        ]);
        if ($mainSessionStmt) {
            $mainSessionStmt->execute([
                ':ticket_id' => $s['ticket_id'],
                ':plate'     => $s['plate_number'],
                ':driver'    => $s['driver_name'],
                ':phone'     => $s['driver_phone'] ?? '',
                ':dest'      => $s['destination'] ?? '',
                ':entry'     => $s['entry_time'],
                ':exit'      => $s['exit_time'] ?? null,
                ':status'    => $status,
                ':dur'       => $s['duration_minutes'] ?? null,
                ':emeth'     => $entryMethod,
                ':xmeth'     => $s['exit_method'] ?? null,
                ':notes'     => $s['notes'] ?? null,
            ]);
        }
        if ($approveVisitorStmt) {
            $approveVisitorStmt->execute([
                ':plate'      => $s['plate_number'],
                ':entry_time' => $s['entry_time'],
            ]);
        }
        $syncedIds[] = $s['id'];
    }

    foreach ($vehicles as $vehicle) {
        $vehicleUpsertStmt->execute([
            ':plate'        => $vehicle['plate_number'],
            ':owner'        => $vehicle['owner_name'] ?? null,
            ':phone'        => $vehicle['phone'] ?? null,
            ':type'         => $vehicle['vehicle_type'] ?? 'car',
            ':category'     => $vehicle['category'] ?? 'regular',
            ':notes'        => $vehicle['notes'] ?? null,
            ':active'       => $vehicle['is_active'] ?? 1,
            ':visits'       => $vehicle['visit_count'] ?? 0,
            ':frequent'     => $vehicle['is_frequent'] ?? 0,
            ':destination'  => $vehicle['default_destination'] ?? null,
            ':last_visit'   => $vehicle['last_visit_at'] ?? null,
            ':driver'       => $vehicle['driver_name'] ?? null,
            ':driver_phone' => $vehicle['driver_phone'] ?? null,
            ':archived'     => $vehicle['profile_archived'] ?? 0,
            ':reset_at'     => $vehicle['profile_reset_at'] ?? null,
            ':created_at'   => $vehicle['created_at'],
        ]);
        $syncedVehicleIds[] = $vehicle['id'];
    }

    // Mirror Edge device telemetry
    if ($hasDeviceHealth && $deviceHealth) {
        $allowedDevices = ['entrance_cam', 'exit_cam', 'printer', 'alpr_worker', 'internet', 'cloud_sync'];
        $allowedHealth  = ['OK', 'WARNING', 'ERROR', 'OFFLINE'];
        $dhStmt = $pdo->prepare('
            INSERT INTO device_health (device, status, last_checked_at, message)
            VALUES (:device, :status, :checked_at, :message)
            ON DUPLICATE KEY UPDATE
                status = VALUES(status),
                last_checked_at = VALUES(last_checked_at),
                message = VALUES(message)
        ');
        foreach ($deviceHealth as $dh) {
            if (!is_array($dh) || !in_array($dh['device'] ?? '', $allowedDevices, true)) continue;
            $st = in_array($dh['status'] ?? '', $allowedHealth, true) ? $dh['status'] : 'OK';
            $dhStmt->execute([
                ':device'     => $dh['device'],
                ':status'     => $st,
                ':checked_at' => $dh['last_checked_at'] ?? date('Y-m-d H:i:s'),
                ':message'    => mb_substr((string)($dh['message'] ?? ''), 0, 255),
            ]);
        }
    }

    // Mirror recent entrance camera plates for public QR driver auto-selection
    if ($hasAlprTable && $alprDetections) {
        $chkAlpr = $pdo->prepare('SELECT 1 FROM alpr_detections WHERE camera = "entrance" AND plate_clean = ? AND created_at = ? LIMIT 1');
        $insAlpr = $pdo->prepare('INSERT INTO alpr_detections (camera, plate_raw, plate_clean, confidence, created_at) VALUES ("entrance", ?, ?, ?, ?)');
        foreach ($alprDetections as $det) {
            if (!is_array($det) || empty($det['plate_clean']) || empty($det['created_at'])) continue;
            $plateClean = substr(preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$det['plate_clean'])), 0, 20);
            if ($plateClean === '') continue;
            $chkAlpr->execute([$plateClean, $det['created_at']]);
            if (!$chkAlpr->fetchColumn()) {
                $insAlpr->execute([
                    substr((string)($det['plate_raw'] ?? $plateClean), 0, 30),
                    $plateClean,
                    min(1.00, max(0.00, (float)($det['confidence'] ?? 0.90))),
                    $det['created_at'],
                ]);
            }
        }
    }

    // 6. Record Edge Heartbeat
    $ip = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    $pdo->prepare('
        INSERT INTO cloud_edge_heartbeats (edge_pc, records_count, ip_address, last_synced_at)
        VALUES (:pc, :cnt, :ip, NOW())
    ')->execute([
        ':pc'  => $edgePc,
        ':cnt' => count($sessions) + count($vehicles),
        ':ip'  => $ip,
    ]);

    $pdo->commit();

    // 7. Return any pending mobile QR driver self sign-ins submitted on the live domain
    $pendingDriverRequests = [];
    if ($hasVisitors) {
        $pendingDriverRequests = $pdo->query('
            SELECT id, plate_number, driver_name, driver_phone, destination, source, status, created_at
            FROM visitors
            WHERE status = "PENDING"
              AND source = "self_signin"
              AND created_at > DATE_SUB(NOW(), INTERVAL 60 MINUTE)
            ORDER BY id ASC
            LIMIT 50
        ')->fetchAll();
    }

    echo json_encode([
        'ok'                      => true,
        'message'                 => 'Synced ' . count($syncedIds) . ' session(s) and ' . count($syncedVehicleIds) . ' vehicle profile(s) successfully.',
        'synced_ids'              => $syncedIds,
        'synced_vehicle_ids'      => $syncedVehicleIds,
        'pending_driver_requests' => $pendingDriverRequests,
        'cloud_time'              => date('Y-m-d H:i:s'),
    ]);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('CLOUD INGEST ERROR: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Cloud database error: ' . $e->getMessage()]);
}
