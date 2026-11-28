<?php
/**
 * Mombasa Mall Basement Parking - Fetch Camera Plate & Snapshot Endpoint
 * Fetches live snapshot and recent/manual plate data symmetrically for:
 *   - Entrance Camera (192.168.1.230 / NVR Ch 1)
 *   - Exit Camera (192.168.1.210 / NVR Ch 2)
 * Aligns Data Bank lookup, restriction checks, snapshot saving, and live event emission.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/plate_helper.php';
require_once __DIR__ . '/../../includes/phone_helper.php';
require_once __DIR__ . '/../../includes/events.php';
require_once __DIR__ . '/../../includes/databank.php';
require_once __DIR__ . '/../../includes/vehicle_restrictions.php';
require_once __DIR__ . '/../../includes/gate_camera_service.php';

$user = require_auth(true);
if (session_status() === PHP_SESSION_ACTIVE) {
    // Release the PHP session file lock before probing camera/NVR network endpoints.
    session_write_close();
}
$config = get_config();

$rawInput = file_get_contents('php://input');
$json = json_decode($rawInput, true);
if (!is_array($json)) {
    $json = [];
}

$targetCamera = parking_camera_role_from_payload($json, $_POST, $_GET, true);
if ($targetCamera === null) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Provide a valid, unambiguous camera role (entrance or exit).']);
    exit;
}

$manualPlate = trim((string)($json['plate'] ?? $_POST['plate'] ?? $_GET['plate'] ?? ''));
$wizardOnly = !empty($json['wizard_only']) || !empty($_POST['wizard_only']) || !empty($_GET['wizard_only']);

// 1. Fetch live snapshot using shared camera-direct + NVR fallback helper (short timeout so offline gates return fast)
$snapFetch = parking_camera_fetch_snapshot($config, $targetCamera, 1, 2);
$cameraOnline = (bool)$snapFetch['ok'];
$snapshotRelPath = null;
if ($cameraOnline && is_string($snapFetch['binary'])) {
    $snapshotRelPath = parking_camera_save_snapshot(
        $config,
        $targetCamera,
        $manualPlate !== '' ? $manualPlate : 'live',
        $snapFetch['binary'],
        'cam'
    );
}

$camIp = (string)$snapFetch['camera_ip'];
$nvrChannel = (int)$snapFetch['nvr_channel'];
$gateLabel = $targetCamera === 'exit' ? "Gate 2 Exit Camera ({$camIp})" : "Gate 1 Entrance Camera ({$camIp})";

try {
    $db = get_db();

    // Update device_health for target camera symmetrically
    $camStatus = $cameraOnline ? 'OK' : 'OFFLINE';
    $healthMsg = $cameraOnline
        ? "Dahua {$targetCamera} active via {$snapFetch['source']} (Latency: {$snapFetch['latency_ms']}ms)"
        : "Camera & NVR unreachable: {$snapFetch['error']}";
    gate_camera_record_health($db, $targetCamera, $camStatus, $healthMsg);

    // 2. Determine plate number & fallback snapshot symmetrically for target camera
    $detectedPlate = '';
    $fallbackSnapshotPath = null;
    if ($manualPlate !== '') {
        $detectedPlate = PlateHelper::clean($manualPlate);
    } else {
        // Primary: recent detection on target camera within last 2 minutes
        $detStmt = $db->prepare('
            SELECT plate_clean, snapshot_path
            FROM alpr_detections
            WHERE camera = :cam AND created_at >= (NOW() - INTERVAL 2 MINUTE)
            ORDER BY id DESC LIMIT 1
        ');
        $detStmt->execute([':cam' => $targetCamera]);
        $recentDet = $detStmt->fetch();

        if ($recentDet && !empty($recentDet['plate_clean'])) {
            $detectedPlate = (string)$recentDet['plate_clean'];
            $fallbackSnapshotPath = $recentDet['snapshot_path'] ?: null;
        } elseif ($targetCamera === 'entrance') {
            // Symmetrical 15-minute unhandled detection fallback on entrance
            $detStmt2 = $db->prepare('
                SELECT d.plate_clean, d.snapshot_path
                FROM alpr_detections d
                WHERE d.camera = "entrance"
                  AND d.created_at >= (NOW() - INTERVAL 15 MINUTE)
                  AND NOT EXISTS (
                      SELECT 1 FROM parking_sessions s
                      WHERE s.plate_number = d.plate_clean
                        AND (s.status = "ACTIVE" OR (s.status = "COMPLETED" AND s.exit_time >= d.created_at))
                  )
                ORDER BY d.id DESC LIMIT 1
            ');
            $detStmt2->execute();
            $fallbackDet = $detStmt2->fetch();
            if ($fallbackDet && !empty($fallbackDet['plate_clean'])) {
                $detectedPlate = (string)$fallbackDet['plate_clean'];
                $fallbackSnapshotPath = $fallbackDet['snapshot_path'] ?: null;
            } else {
                $visStmtPend = $db->query('
                    SELECT v.plate_number
                    FROM visitors v
                    WHERE v.status = "PENDING"
                      AND v.created_at >= (NOW() - INTERVAL 15 MINUTE)
                      AND NOT EXISTS (
                          SELECT 1 FROM parking_sessions s
                          WHERE s.plate_number = v.plate_number AND s.status = "ACTIVE"
                      )
                    ORDER BY v.id DESC LIMIT 1
                ');
                $detectedPlate = (string)($visStmtPend->fetchColumn() ?: '');
            }
        } else {
            // Symmetrical 15-minute unhandled detection fallback on exit (active or uncollected departure)
            $detStmt2 = $db->prepare('
                SELECT d.plate_clean, d.snapshot_path
                FROM alpr_detections d
                WHERE d.camera = "exit"
                  AND d.created_at >= (NOW() - INTERVAL 15 MINUTE)
                  AND (
                      EXISTS (
                          SELECT 1 FROM parking_sessions sa
                          WHERE sa.plate_number = d.plate_clean AND sa.status = "ACTIVE"
                      )
                      OR NOT EXISTS (
                          SELECT 1 FROM parking_sessions sc
                          WHERE sc.plate_number = d.plate_clean
                            AND sc.status = "COMPLETED"
                            AND sc.exit_time >= d.created_at
                      )
                  )
                ORDER BY d.id DESC LIMIT 1
            ');
            $detStmt2->execute();
            $fallbackDet = $detStmt2->fetch();
            if ($fallbackDet && !empty($fallbackDet['plate_clean'])) {
                $detectedPlate = (string)$fallbackDet['plate_clean'];
                $fallbackSnapshotPath = $fallbackDet['snapshot_path'] ?: null;
            }
        }
    }

    if (!$snapshotRelPath && $fallbackSnapshotPath) {
        $snapshotRelPath = $fallbackSnapshotPath;
    }

    $cleanPlate = PlateHelper::clean($detectedPlate);
    if ($cleanPlate === '' || !PlateHelper::validate($cleanPlate)) {
        echo json_encode([
            'ok'            => true,
            'camera'        => $targetCamera,
            'camera_ip'     => $camIp,
            'nvr_channel'   => $nvrChannel,
            'camera_online' => $cameraOnline,
            'snapshot_url'  => $snapshotRelPath,
            'plate_found'   => false,
            'message'       => $cameraOnline
                ? "{$gateLabel} is online. No vehicle plate currently in detection zone."
                : "{$gateLabel} is unreachable and no recent detection was found.",
        ]);
        exit;
    }

    $displayPlate = PlateHelper::format($cleanPlate);

    if ($targetCamera === 'exit') {
        $exitStmt = $db->prepare('
            SELECT s.id, s.ticket_id, s.driver_name, s.driver_phone, s.destination, s.entry_time,
                   s.entry_snapshot, s.exit_snapshot, e.approved_until,
                   TIMESTAMPDIFF(MINUTE, s.entry_time, NOW()) AS duration_minutes
            FROM parking_sessions s
            LEFT JOIN parking_extensions e ON e.session_id = s.id
            WHERE s.plate_number = :plate AND s.status = "ACTIVE"
            ORDER BY s.id DESC LIMIT 1
        ');
        $exitStmt->execute([':plate' => $cleanPlate]);
        $activeExit = $exitStmt->fetch();

        if ($activeExit) {
            $sessId = (int)$activeExit['id'];
            if ($snapshotRelPath) {
                $db->prepare('UPDATE parking_sessions SET exit_snapshot = ? WHERE id = ?')
                   ->execute([$snapshotRelPath, $sessId]);
            }

            if ($manualPlate !== '') {
                $db->prepare('
                    INSERT INTO alpr_detections (camera, plate_raw, plate_clean, confidence, snapshot_path, matched_session_id, created_at)
                    VALUES ("exit", :raw, :clean, 0.95, :snap, :sess_id, NOW())
                ')->execute([
                    ':raw'     => $detectedPlate,
                    ':clean'   => $cleanPlate,
                    ':snap'    => $snapshotRelPath,
                    ':sess_id' => $sessId,
                ]);
            }

            $policy = vehicle_exit_policy($db, $cleanPlate, $sessId);
            $candidate = gate_camera_exit_candidate_payload($db, $activeExit, $cleanPlate, $snapshotRelPath, $policy);

            fire_event('exit_candidate', $candidate);
            if ($policy['requires_supervisor']) {
                fire_event('vehicle_restricted', array_merge($policy, [
                    'detection_id'    => 0,
                    'camera'          => 'exit',
                    'plate_number'    => $cleanPlate,
                    'formatted_plate' => $displayPlate,
                    'session_id'      => $sessId,
                    'snapshot_url'    => $snapshotRelPath,
                    'detected_at'     => date('Y-m-d H:i:s'),
                ]));
            }

            echo json_encode([
                'ok'            => true,
                'camera'        => 'exit',
                'camera_ip'     => $camIp,
                'nvr_channel'   => $nvrChannel,
                'camera_online' => $cameraOnline,
                'plate_found'   => true,
                'already_exited'=> false,
                'data'          => $candidate,
            ]);
            exit;
        }

        // No active session: check if already completed earlier today (with no newer entrance)
        $priorExit = gate_camera_find_recent_prior_exit($db, $cleanPlate);
        $policy = vehicle_exit_policy($db, $cleanPlate);
        if ($policy['requires_supervisor']) {
            fire_event('vehicle_restricted', array_merge($policy, [
                'detection_id'    => 0,
                'camera'          => 'exit',
                'plate_number'    => $cleanPlate,
                'formatted_plate' => $displayPlate,
                'session_id'      => 0,
                'snapshot_url'    => $snapshotRelPath,
                'detected_at'     => date('Y-m-d H:i:s'),
            ]));
        }

        if ($priorExit) {
            echo json_encode([
                'ok'             => true,
                'camera'         => 'exit',
                'camera_ip'      => $camIp,
                'nvr_channel'    => $nvrChannel,
                'camera_online'  => $cameraOnline,
                'plate_found'    => true,
                'already_exited' => true,
                'message'        => "Exit already recorded today for {$displayPlate} (Ticket #{$priorExit['ticket_id']}) at " . date('h:i A', strtotime($priorExit['exit_time'])) . '.',
                'data'           => [
                    'session_id'        => (int)$priorExit['id'],
                    'ticket_id'         => $priorExit['ticket_id'],
                    'plate_number'      => $cleanPlate,
                    'formatted_plate'   => $displayPlate,
                    'exit_time'         => $priorExit['exit_time'],
                    'exit_time_display' => date('h:i A', strtotime($priorExit['exit_time'])),
                    'snapshot_url'      => $snapshotRelPath,
                    'restriction'       => $policy['requires_supervisor'] ? $policy : null,
                ],
            ]);
            exit;
        }

        $pendExitStmt = $db->prepare('SELECT id, driver_name, driver_phone, destination FROM visitors WHERE plate_number = :plate AND status = "PENDING" ORDER BY id DESC LIMIT 1');
        $pendExitStmt->execute([':plate' => $cleanPlate]);
        $pendExit = $pendExitStmt->fetch();
        $bankExit = DataBank::lookup($cleanPlate);

        echo json_encode([
            'ok'            => true,
            'camera'        => 'exit',
            'camera_ip'     => $camIp,
            'nvr_channel'   => $nvrChannel,
            'camera_online' => $cameraOnline,
            'plate_found'   => true,
            'already_exited'=> false,
            'data'          => [
                'session_id'         => null,
                'pending_request_id' => $pendExit ? (int)$pendExit['id'] : null,
                'ticket_id'          => null,
                'plate_number'       => $cleanPlate,
                'formatted_plate'    => $displayPlate,
                'driver_name'        => $pendExit ? ($pendExit['driver_name'] ?: null) : (($bankExit['driver_name'] ?? '') !== 'Visitor' ? ($bankExit['driver_name'] ?? null) : null),
                'driver_phone'       => $pendExit && !empty($pendExit['driver_phone']) ? PhoneHelper::formatDisplay((string)$pendExit['driver_phone']) : (!empty($bankExit['driver_phone']) ? PhoneHelper::formatDisplay((string)$bankExit['driver_phone']) : null),
                'destination'        => $pendExit ? ($pendExit['destination'] ?: null) : ($bankExit['default_destination'] ?? null),
                'entry_time'         => null,
                'snapshot_url'       => $snapshotRelPath,
                'unmatched'          => true,
                'restriction'        => $policy['requires_supervisor'] ? $policy : null,
            ],
        ]);
        exit;
    }

    // Entrance camera: check if vehicle is already parked inside
    $actStmt = $db->prepare('SELECT id, ticket_id, entry_time, driver_name, destination FROM parking_sessions WHERE plate_number = :plate AND status = "ACTIVE" LIMIT 1');
    $actStmt->execute([':plate' => $cleanPlate]);
    $activeInside = $actStmt->fetch();

    if ($activeInside) {
        $activePolicy = vehicle_exit_policy($db, $cleanPlate, (int)$activeInside['id']);
        $entryDisplay = date('h:i A', strtotime($activeInside['entry_time']));
        if (!$wizardOnly) {
            fire_event('alpr_banner_entrance', [
                'camera'             => 'entrance',
                'plate_number'       => $cleanPlate,
                'formatted_plate'    => $displayPlate,
                'confidence'         => 0.95,
                'snapshot_url'       => $snapshotRelPath,
                'time'               => date('H:i:s'),
                'entry_time_display' => $entryDisplay,
                'is_duplicate'       => true,
                'ticket_id'          => $activeInside['ticket_id'],
            ]);
        }

        echo json_encode([
            'ok'                => true,
            'camera'            => 'entrance',
            'camera_ip'         => $camIp,
            'nvr_channel'       => $nvrChannel,
            'camera_online'     => $cameraOnline,
            'plate_found'       => false,
            'is_duplicate'      => true,
            'session_id'        => (int)$activeInside['id'],
            'ticket_id'         => $activeInside['ticket_id'],
            'entry_time_display'=> $entryDisplay,
            'plate_number'      => $cleanPlate,
            'formatted_plate'   => $displayPlate,
            'snapshot_url'      => $snapshotRelPath,
            'active_session'    => $activeInside,
            'restriction'       => $activePolicy['requires_supervisor'] ? $activePolicy : null,
            'message'           => "Vehicle {$displayPlate} is already parked inside with Ticket #{$activeInside['ticket_id']}.",
        ]);
        exit;
    }

    // Check if already in pending visitors
    $visStmt = $db->prepare('SELECT id, driver_name, driver_phone, destination, created_at FROM visitors WHERE plate_number = :plate AND status = "PENDING" ORDER BY id DESC LIMIT 1');
    $visStmt->execute([':plate' => $cleanPlate]);
    $existing = $visStmt->fetch();

    $bankProfile = DataBank::lookup($cleanPlate);
    $policy = vehicle_exit_policy($db, $cleanPlate);

    $requestId = null;
    $driverName = $existing
        ? ($existing['driver_name'] ?: 'Visitor')
        : ((!empty($bankProfile['driver_name']) && $bankProfile['driver_name'] !== 'Visitor') ? $bankProfile['driver_name'] : 'Visitor');
    $driverPhone = $existing
        ? ($existing['driver_phone'] ?: '')
        : ($bankProfile['driver_phone'] ?? '');
    $destination = $existing
        ? ($existing['destination'] ?: 'G-01 Naivas Supermarket')
        : (!empty($bankProfile['default_destination']) ? $bankProfile['default_destination'] : 'G-01 Naivas Supermarket');
    $isFrequent = !empty($bankProfile['is_frequent']);
    $visitCount = (int)($bankProfile['visit_count'] ?? 0);
    $category = $bankProfile['category'] ?? ($isFrequent ? 'frequent' : 'regular');
    $categoryNotes = $bankProfile['notes'] ?? ($isFrequent ? "Frequent Client ({$visitCount} past visits)" : '');

    if ($wizardOnly) {
        $requestId = $existing ? (int)$existing['id'] : null;
    } elseif ($existing) {
        $requestId = (int)$existing['id'];
        $db->prepare('UPDATE visitors SET alpr_verified = 1 WHERE id = ?')->execute([$requestId]);
    } else {
        $ins = $db->prepare('
            INSERT INTO visitors (plate_number, driver_name, driver_phone, destination, source, status, alpr_verified, created_at)
            VALUES (:plate, :name, :phone, :dest, "alpr_camera", "PENDING", 1, NOW())
        ');
        $ins->execute([
            ':plate' => $cleanPlate,
            ':name'  => $driverName,
            ':phone' => $driverPhone,
            ':dest'  => $destination,
        ]);
        $requestId = (int)$db->lastInsertId();

        // Save detection record only if manual plate or no very recent detection exists
        $recentCheck = $db->prepare('SELECT id FROM alpr_detections WHERE camera = "entrance" AND plate_clean = ? AND created_at >= (NOW() - INTERVAL 30 SECOND) LIMIT 1');
        $recentCheck->execute([$cleanPlate]);
        if ($manualPlate !== '' || !$recentCheck->fetchColumn()) {
            $db->prepare('
                INSERT INTO alpr_detections (camera, plate_raw, plate_clean, confidence, snapshot_path, matched_request_id, created_at)
                VALUES ("entrance", :plate, :clean, 0.95, :snap, :req_id, NOW())
            ')->execute([
                ':plate'  => $detectedPlate,
                ':clean'  => $cleanPlate,
                ':snap'   => $snapshotRelPath,
                ':req_id' => $requestId,
            ]);
        }

        $nowTime = date('Y-m-d H:i:s');
        $nowDisplay = date('h:i A');

        fire_event('new_request', [
            'id'                 => $requestId,
            'request_id'         => $requestId,
            'plate_number'       => $cleanPlate,
            'formatted_plate'    => $displayPlate,
            'driver_name'        => $driverName,
            'driver_phone'       => PhoneHelper::formatDisplay($driverPhone),
            'destination'        => $destination,
            'source'             => 'alpr_camera',
            'alpr_verified'      => true,
            'snapshot_url'       => $snapshotRelPath,
            'created_at'         => $nowTime,
            'entry_time'         => $nowTime,
            'entry_time_display' => $nowDisplay,
            'wait_seconds'       => 0,
            'wait_text'          => 'Just now',
            'category'           => $category,
            'category_notes'     => $categoryNotes,
            'vehicle_type'       => PlateHelper::detectType($cleanPlate),
            'is_frequent'        => $isFrequent,
            'visit_count'        => $visitCount,
            'skip_details'       => $isFrequent,
        ]);
    }

    if (!$wizardOnly) {
        fire_event('alpr_banner_entrance', [
            'camera'             => 'entrance',
            'plate_number'       => $cleanPlate,
            'formatted_plate'    => $displayPlate,
            'confidence'         => 0.95,
            'snapshot_url'       => $snapshotRelPath,
            'time'               => date('H:i:s'),
            'entry_time_display' => date('h:i A'),
            'request_id'         => $requestId,
        ]);

        if ($policy['requires_supervisor']) {
            fire_event('vehicle_restricted', array_merge($policy, [
                'detection_id'    => 0,
                'camera'          => 'entrance',
                'plate_number'    => $cleanPlate,
                'formatted_plate' => $displayPlate,
                'session_id'      => 0,
                'snapshot_url'    => $snapshotRelPath,
                'detected_at'     => date('Y-m-d H:i:s'),
            ]));
        }
    }

    echo json_encode([
        'ok'            => true,
        'camera'        => 'entrance',
        'camera_ip'     => $camIp,
        'nvr_channel'   => $nvrChannel,
        'camera_online' => $cameraOnline,
        'plate_found'   => true,
        'data'          => [
            'request_id'      => $requestId,
            'plate_number'    => $cleanPlate,
            'formatted_plate' => $displayPlate,
            'driver_name'     => $driverName,
            'driver_phone'    => $driverPhone,
            'destination'     => $destination,
            'snapshot_url'    => $snapshotRelPath,
            'category'        => $category,
            'is_frequent'     => $isFrequent,
            'visit_count'     => $visitCount,
            'restriction'     => $policy['requires_supervisor'] ? $policy : null,
        ],
    ]);
} catch (Throwable $e) {
    error_log('FETCH CAMERA PLATE ERROR: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => 'Database error: ' . $e->getMessage(),
    ]);
}
