<?php
/**
 * Mombasa Mall Basement Parking - ALPR Ingestion & Dahua NVR Endpoint
 * Authenticated via X-API-Key from Python ALPR Worker or Dahua ANPR Worker.
 * Aligns entrance and exit camera intake, restriction checks, snapshots, and events.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/plate_helper.php';
require_once __DIR__ . '/../../includes/phone_helper.php';
require_once __DIR__ . '/../../includes/events.php';
require_once __DIR__ . '/../../includes/databank.php';
require_once __DIR__ . '/../../includes/cloud_sync_service.php';
require_once __DIR__ . '/../../includes/vehicle_restrictions.php';
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/gate_camera_service.php';

$config = get_config();
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    echo json_encode(['ok' => false, 'error' => 'Use POST for camera submissions.']);
    exit;
}

// Check API Key
$providedKey = $_SERVER['HTTP_X_API_KEY'] ?? $_POST['api_key'] ?? null;
$rawInput = file_get_contents('php://input');
$jsonInput = json_decode($rawInput, true) ?? [];

if ($providedKey === null && isset($jsonInput['api_key'])) {
    $providedKey = $jsonInput['api_key'];
}

if (!security_machine_key_valid($config, $providedKey)) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Unauthorized machine access: Invalid ALPR API Key.']);
    exit;
}

// Require a recognized, unambiguous camera role before processing any detection.
$camera = parking_camera_role_from_payload($jsonInput, $_POST);
if ($camera === null) {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Provide a valid, unambiguous camera role (entrance or exit).']);
    exit;
}

// Extract raw plate from standard payload or native Dahua NVR payload
$rawPlate = trim((string)(
    $jsonInput['plate']
    ?? $jsonInput['PlateNumber']
    ?? $jsonInput['Events'][0]['Data']['PlateNumber']
    ?? $jsonInput['Events'][0]['Data']['Plate']
    ?? $_POST['plate']
    ?? $_POST['PlateNumber']
    ?? ''
));

// Extract confidence
$rawConf = $jsonInput['confidence']
    ?? $jsonInput['Events'][0]['Data']['Confidence']
    ?? $_POST['confidence']
    ?? 0.95;
$confidence = (float)$rawConf;
if ($confidence > 1.0) {
    $confidence /= 100.0;
}

$imageBase64 = $jsonInput['image_base64'] ?? $_POST['image_base64'] ?? null;

if ($rawPlate === '') {
    http_response_code(422);
    echo json_encode(['ok' => false, 'error' => 'Missing vehicle plate value.']);
    exit;
}

$cleanPlate = PlateHelper::clean($rawPlate);
if (!PlateHelper::validate($cleanPlate)) {
    http_response_code(422);
    echo json_encode([
        'ok'    => false,
        'error' => "Plate '{$rawPlate}' does not match allowed vehicle plate format.",
    ]);
    exit;
}
$displayPlate = PlateHelper::format($cleanPlate);

// Snapshot storage path: storage/snapshots/YYYY/MM/DD/
$relSnapshotPath = null;
if (!empty($_FILES['image']['tmp_name']) && is_uploaded_file($_FILES['image']['tmp_name'])) {
    $binaryData = @file_get_contents($_FILES['image']['tmp_name']);
    if (is_string($binaryData) && $binaryData !== '') {
        $relSnapshotPath = parking_camera_save_snapshot($config, $camera, $cleanPlate, $binaryData, 'cam');
    }
} elseif (!empty($imageBase64)) {
    $binaryData = base64_decode(preg_replace('#^data:image/\w+;base64,#i', '', (string)$imageBase64));
    if (is_string($binaryData) && $binaryData !== '') {
        $relSnapshotPath = parking_camera_save_snapshot($config, $camera, $cleanPlate, $binaryData, 'cam');
    }
}

try {
    $db = get_db();

    // Update camera device health symmetrically using locked camera IP
    $camIp = (string)($config['alpr'][$camera]['ip'] ?? ($camera === 'exit' ? '192.168.1.210' : '192.168.1.230'));
    gate_camera_record_health($db, $camera, 'OK', 'Dahua ' . ucfirst($camera) . " Camera ({$camIp}) active detection");

    $matchedRequestId = null;
    $matchedSessionId = null;
    $cloudSyncSessionId = null;
    $outcome = '';

    $db->beginTransaction();
    $restrictionSession = $db->prepare("SELECT id, ticket_id, driver_name, driver_phone, destination, entry_time, entry_snapshot, exit_snapshot FROM parking_sessions WHERE plate_number = ? AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1 FOR UPDATE");
    $restrictionSession->execute([$cleanPlate]);
    $heldVisit = $restrictionSession->fetch();
    $policy = vehicle_exit_policy($db, $cleanPlate, (int)($heldVisit['id'] ?? 0), true);

    if ($camera === 'exit' && $policy['requires_supervisor']) {
        // Detection is evidence of approach, not authorization to complete a restricted exit.
        if ($heldVisit) {
            $matchedSessionId = (int)$heldVisit['id'];
            if ($relSnapshotPath) {
                $db->prepare('UPDATE parking_sessions SET exit_snapshot = ? WHERE id = ?')->execute([$relSnapshotPath, $matchedSessionId]);
            }
            $extStmt = $db->prepare('SELECT approved_until FROM parking_extensions WHERE session_id = ?');
            $extStmt->execute([$matchedSessionId]);
            $heldVisit['approved_until'] = $extStmt->fetchColumn() ?: null;
            $candidatePayload = gate_camera_exit_candidate_payload($db, $heldVisit, $cleanPlate, $relSnapshotPath, $policy);
        } else {
            $candidatePayload = gate_camera_exit_candidate_payload($db, [], $cleanPlate, $relSnapshotPath, $policy);
        }
        fire_event('exit_candidate', $candidatePayload);
        $outcome = 'exit_restricted';
    } elseif ($camera === 'entrance') {
        // Find newest PENDING request matching this plate
        $reqStmt = $db->prepare('
            SELECT id, driver_name, driver_phone, destination, created_at
            FROM visitors
            WHERE plate_number = :plate AND status = "PENDING"
            ORDER BY id DESC
            LIMIT 1
        ');
        $reqStmt->execute([':plate' => $cleanPlate]);
        $pendingReq = $reqStmt->fetch();

        if ($pendingReq) {
            $matchedRequestId = (int)$pendingReq['id'];
            $db->prepare('UPDATE visitors SET alpr_verified = 1 WHERE id = ?')->execute([$matchedRequestId]);

            fire_event('plate_verified_entrance', [
                'request_id'         => $matchedRequestId,
                'plate_number'       => $cleanPlate,
                'formatted_plate'    => $displayPlate,
                'driver_name'        => $pendingReq['driver_name'],
                'destination'        => $pendingReq['destination'],
                'confidence'         => $confidence,
                'snapshot_url'       => $relSnapshotPath,
                'created_at'         => $pendingReq['created_at'],
                'entry_time'         => $pendingReq['created_at'],
                'entry_time_display' => date('h:i A', strtotime($pendingReq['created_at'])),
                'vehicle_type'       => PlateHelper::detectType($cleanPlate),
            ]);
            fire_event('alpr_banner_entrance', [
                'camera'             => 'entrance',
                'plate_number'       => $cleanPlate,
                'formatted_plate'    => $displayPlate,
                'confidence'         => $confidence,
                'snapshot_url'       => $relSnapshotPath,
                'time'               => date('H:i:s'),
                'entry_time_display' => date('h:i A', strtotime($pendingReq['created_at'])),
                'request_id'         => $matchedRequestId,
            ]);
            $outcome = 'pending_verified';
        } elseif ($heldVisit) {
            // Vehicle is already parked inside
            $matchedSessionId = (int)$heldVisit['id'];
            fire_event('alpr_banner_entrance', [
                'camera'             => 'entrance',
                'plate_number'       => $cleanPlate,
                'formatted_plate'    => $displayPlate,
                'confidence'         => $confidence,
                'snapshot_url'       => $relSnapshotPath,
                'time'               => date('H:i:s'),
                'entry_time_display' => date('h:i A', strtotime($heldVisit['entry_time'])),
                'is_duplicate'       => true,
                'ticket_id'          => $heldVisit['ticket_id'],
            ]);
            $outcome = 'duplicate_inside';
        } else {
            // Check Vehicle Data Bank for Frequent Client profile & registration
            $bankProfile = DataBank::lookup($cleanPlate);

            $driverName = (!empty($bankProfile['driver_name']) && $bankProfile['driver_name'] !== 'Visitor')
                ? $bankProfile['driver_name']
                : 'Visitor';
            $driverPhone = !empty($bankProfile['driver_phone']) ? $bankProfile['driver_phone'] : '';
            $destination = !empty($bankProfile['default_destination']) ? $bankProfile['default_destination'] : 'G-01 Naivas Supermarket';
            $isFrequent = !empty($bankProfile['is_frequent']);
            $visitCount = (int)($bankProfile['visit_count'] ?? 0);
            $category = $bankProfile['category'] ?? ($isFrequent ? 'frequent' : 'regular');
            $categoryNotes = $bankProfile['notes'] ?? ($isFrequent ? "Frequent Client ({$visitCount} past visits)" : '');

            $nowTime = date('Y-m-d H:i:s');
            $nowDisplay = date('h:i A');

            $insVis = $db->prepare('
                INSERT INTO visitors (plate_number, driver_name, driver_phone, destination, source, status, alpr_verified, created_at)
                VALUES (:plate, :driver, :phone, :dest, "alpr_camera", "PENDING", 1, :created_at)
            ');
            $insVis->execute([
                ':plate'      => $cleanPlate,
                ':driver'     => $driverName,
                ':phone'      => $driverPhone,
                ':dest'       => $destination,
                ':created_at' => $nowTime,
            ]);
            $matchedRequestId = (int)$db->lastInsertId();

            fire_event('new_request', [
                'id'                 => $matchedRequestId,
                'request_id'         => $matchedRequestId,
                'plate_number'       => $cleanPlate,
                'formatted_plate'    => $displayPlate,
                'driver_name'        => $driverName,
                'driver_phone'       => PhoneHelper::formatDisplay($driverPhone),
                'destination'        => $destination,
                'source'             => 'alpr_camera',
                'alpr_verified'      => true,
                'snapshot_url'       => $relSnapshotPath,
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

            fire_event('alpr_banner_entrance', [
                'camera'             => 'entrance',
                'plate_number'       => $cleanPlate,
                'formatted_plate'    => $displayPlate,
                'confidence'         => $confidence,
                'snapshot_url'       => $relSnapshotPath,
                'time'               => date('H:i:s'),
                'entry_time_display' => $nowDisplay,
                'request_id'         => $matchedRequestId,
            ]);
            $outcome = 'queued_entry';
        }
    } else {
        // Exit camera: Find ACTIVE session for this vehicle
        $sessStmt = $db->prepare('
            SELECT s.id, s.ticket_id, s.driver_name, s.driver_phone, s.destination, s.entry_time,
                   s.entry_snapshot, s.exit_snapshot, e.approved_until,
                   TIMESTAMPDIFF(MINUTE, s.entry_time, NOW()) AS duration_minutes
            FROM parking_sessions s
            LEFT JOIN parking_extensions e ON e.session_id = s.id
            WHERE s.plate_number = :plate AND s.status = "ACTIVE"
            ORDER BY s.id DESC LIMIT 1
        ');
        $sessStmt->execute([':plate' => $cleanPlate]);
        $activeSess = $sessStmt->fetch();

        if ($activeSess) {
            $matchedSessionId = (int)$activeSess['id'];
            $entryTs = strtotime($activeSess['entry_time']);
            $approvedUntilTs = !empty($activeSess['approved_until']) ? strtotime($activeSess['approved_until']) : 0;
            $expectedExitTs = max($entryTs + 7200, $approvedUntilTs);
            $overdueMinutes = max(0, (int)floor((time() - $expectedExitTs) / 60));
            $isOverstay = time() >= $expectedExitTs;
            $isOverstayHolding = $isOverstay && (time() - $expectedExitTs) >= 8 * 3600;
            $exitTimestamp = date('Y-m-d H:i:s');

            $hasDetails = gate_camera_has_driver_details($activeSess['driver_name'] ?? '', $activeSess['driver_phone'] ?? '');

            if ($hasDetails && $isOverstay) {
                $durationMinutes = max(1, (int)floor((time() - $entryTs) / 60));
                $exitMethod = $isOverstayHolding ? 'alpr_exit_overstay_hold' : 'alpr_exit_overstay';
                $exitNote = $isOverstayHolding
                    ? "ALPR exit recorded from overstay holding after {$overdueMinutes} overdue minutes."
                    : "ALPR exit recorded for overstay after {$overdueMinutes} overdue minutes.";

                $db->prepare('
                    UPDATE parking_sessions
                    SET status = "COMPLETED", exit_time = :exit_time, duration_minutes = :duration,
                        exit_snapshot = COALESCE(:snapshot, exit_snapshot), exit_method = :exit_method,
                        notes = CONCAT_WS(CHAR(10), NULLIF(notes, ""), :exit_note), synced_to_cloud = 0
                    WHERE id = :id AND status = "ACTIVE"
                ')->execute([
                    ':exit_time'   => $exitTimestamp,
                    ':duration'    => $durationMinutes,
                    ':snapshot'    => $relSnapshotPath,
                    ':exit_method' => $exitMethod,
                    ':exit_note'   => $exitNote,
                    ':id'          => $matchedSessionId,
                ]);
                $db->prepare('UPDATE visitors SET status = "EXPIRED" WHERE plate_number = ? AND status = "PENDING"')
                   ->execute([$cleanPlate]);

                fire_event('session_completed', [
                    'session_id'          => $matchedSessionId,
                    'ticket_id'           => $activeSess['ticket_id'],
                    'plate_number'        => $cleanPlate,
                    'formatted_plate'     => $displayPlate,
                    'entry_time'          => $activeSess['entry_time'],
                    'exit_time'           => $exitTimestamp,
                    'exit_time_display'   => date('h:i A', strtotime($exitTimestamp)),
                    'duration_minutes'    => $durationMinutes,
                    'duration_text'       => gate_camera_format_duration($durationMinutes),
                    'exit_method'         => $exitMethod,
                    'is_overstay'         => true,
                    'is_overstay_holding' => $isOverstayHolding,
                    'overdue_minutes'     => $overdueMinutes,
                    'snapshot_url'        => $relSnapshotPath,
                    'time'                => date('H:i:s', strtotime($exitTimestamp)),
                ]);
                $cloudSyncSessionId = $matchedSessionId;
                $outcome = 'exit_overstay_completed';
            } elseif ($hasDetails) {
                if ($relSnapshotPath) {
                    $db->prepare('UPDATE parking_sessions SET exit_snapshot = ? WHERE id = ?')
                       ->execute([$relSnapshotPath, $matchedSessionId]);
                }

                fire_event('exit_candidate', gate_camera_exit_candidate_payload($db, $activeSess, $cleanPlate, $relSnapshotPath, $policy));
                $outcome = 'exit_candidate';
            } else {
                $durationMinutes = max(1, (int)$activeSess['duration_minutes']);
                $durationText = gate_camera_format_duration($durationMinutes);
                $entryTime = $activeSess['entry_time'];
                $exitMethod = $isOverstayHolding ? 'alpr_exit_overstay_hold' : ($isOverstay ? 'alpr_exit_overstay' : 'auto_exit_uncollected');
                $exitNote = $isOverstayHolding
                    ? "ALPR exit recorded from overstay holding after {$overdueMinutes} overdue minutes; driver details were not collected."
                    : ($isOverstay
                        ? "ALPR exit recorded for overstay after {$overdueMinutes} overdue minutes; driver details were not collected."
                        : 'EXIT WITHOUT DETAILS: Vehicle left without collection of driver details.');

                $db->prepare('
                    UPDATE parking_sessions
                    SET status = "COMPLETED",
                        exit_time = :exit_time,
                        duration_minutes = :dur,
                        exit_snapshot = COALESCE(:snap, exit_snapshot),
                        exit_method = :exit_method,
                        notes = CONCAT_WS(CHAR(10), NULLIF(notes, ""), :exit_note),
                        synced_to_cloud = 0
                    WHERE id = :id
                ')->execute([
                    ':exit_time'   => $exitTimestamp,
                    ':dur'         => $durationMinutes,
                    ':snap'        => $relSnapshotPath,
                    ':exit_method' => $exitMethod,
                    ':exit_note'   => $exitNote,
                    ':id'          => $matchedSessionId,
                ]);

                $db->prepare('UPDATE visitors SET status = "EXPIRED" WHERE plate_number = ? AND status = "PENDING"')
                   ->execute([$cleanPlate]);

                $exitPayload = [
                    'session_id'          => $matchedSessionId,
                    'ticket_id'           => $activeSess['ticket_id'],
                    'plate_number'        => $cleanPlate,
                    'formatted_plate'     => $displayPlate,
                    'entry_time'          => $entryTime,
                    'entry_time_display'  => date('h:i A', strtotime($entryTime)),
                    'exit_time'           => $exitTimestamp,
                    'exit_time_display'   => date('h:i A', strtotime($exitTimestamp)),
                    'duration_minutes'    => $durationMinutes,
                    'duration_text'       => $durationText,
                    'exit_method'         => $exitMethod,
                    'is_overstay'         => $isOverstay,
                    'is_overstay_holding' => $isOverstayHolding,
                    'overdue_minutes'     => $overdueMinutes,
                    'snapshot_url'        => $relSnapshotPath,
                    'driver_name'         => $activeSess['driver_name'],
                    'message'             => "Vehicle {$displayPlate} exited without collection of details! Entered: " . date('h:i A', strtotime($entryTime)) . " | Exited: " . date('h:i A', strtotime($exitTimestamp)) . " ({$durationText}).",
                    'time'                => date('H:i:s', strtotime($exitTimestamp)),
                ];
                fire_event('exit_without_details', $exitPayload);
                fire_event('session_completed', $exitPayload);
                $cloudSyncSessionId = $matchedSessionId;
                $outcome = 'exit_uncollected_completed';
            }
        } else {
            // Exit detected with NO active session -> check pending visitor, else prior completed exit, else entrance ALPR
            $visStmt = $db->prepare('
                SELECT id, driver_name, driver_phone, destination, created_at
                FROM visitors
                WHERE plate_number = :plate AND status = "PENDING"
                ORDER BY id DESC LIMIT 1
            ');
            $visStmt->execute([':plate' => $cleanPlate]);
            $pendingVis = $visStmt->fetch();

            if ($pendingVis) {
                $matchedRequestId = (int)$pendingVis['id'];
                $db->prepare('UPDATE visitors SET status = "EXPIRED" WHERE id = ?')
                   ->execute([$matchedRequestId]);

                $visName = gate_camera_has_driver_details($pendingVis['driver_name'] ?? '', $pendingVis['driver_phone'] ?? '')
                    ? (string)$pendingVis['driver_name']
                    : 'Uncollected Visitor';
                $uncollected = gate_camera_create_uncollected_exit(
                    $db,
                    $cleanPlate,
                    (string)$pendingVis['created_at'],
                    (string)($pendingVis['destination'] ?: 'Mombasa Mall'),
                    $relSnapshotPath,
                    $visName,
                    (string)($pendingVis['driver_phone'] ?? ''),
                    'AUTO-EXIT: Vehicle exited while intake request was pending approval.'
                );
                $matchedSessionId = (int)$uncollected['session_id'];
                $cloudSyncSessionId = $matchedSessionId;
                $outcome = 'exit_uncollected_completed';
            } else {
                $priorExit = gate_camera_find_recent_prior_exit($db, $cleanPlate);

                if ($priorExit) {
                    $matchedSessionId = (int)$priorExit['id'];
                    fire_event('exit_already_recorded', [
                        'session_id'        => $matchedSessionId,
                        'ticket_id'         => $priorExit['ticket_id'],
                        'plate_number'      => $cleanPlate,
                        'formatted_plate'   => $displayPlate,
                        'exit_time'         => $priorExit['exit_time'],
                        'exit_time_display' => date('h:i A', strtotime($priorExit['exit_time'])),
                        'snapshot_url'      => $relSnapshotPath,
                        'time'              => date('H:i:s'),
                    ]);
                    $outcome = 'exit_already_recorded';
                } else {
                    $detStmt = $db->prepare('
                        SELECT created_at
                        FROM alpr_detections
                        WHERE camera = "entrance" AND plate_clean = :plate
                        ORDER BY id DESC LIMIT 1
                    ');
                    $detStmt->execute([':plate' => $cleanPlate]);
                    $entranceTime = $detStmt->fetchColumn();
                    $entryTime = $entranceTime ?: date('Y-m-d H:i:s', time() - 300);

                    $uncollected = gate_camera_create_uncollected_exit(
                        $db,
                        $cleanPlate,
                        (string)$entryTime,
                        'Mombasa Mall',
                        $relSnapshotPath
                    );
                    $matchedSessionId = (int)$uncollected['session_id'];
                    $cloudSyncSessionId = $matchedSessionId;
                    $outcome = 'exit_uncollected_completed';
                }
            }
        }
    }

    // Save detection record
    $ins = $db->prepare('
        INSERT INTO alpr_detections (camera, plate_raw, plate_clean, confidence, snapshot_path, matched_request_id, matched_session_id, created_at)
        VALUES (:camera, :raw, :clean, :conf, :path, :req_id, :sess_id, NOW())
    ');
    $ins->execute([
        ':camera'  => $camera,
        ':raw'     => $rawPlate,
        ':clean'   => $cleanPlate,
        ':conf'    => $confidence,
        ':path'    => $relSnapshotPath,
        ':req_id'  => $matchedRequestId,
        ':sess_id' => $matchedSessionId,
    ]);
    $detId = (int)$db->lastInsertId();

    if ($policy['requires_supervisor']) {
        fire_event('vehicle_restricted', array_merge($policy, [
            'detection_id'    => $detId,
            'camera'          => $camera,
            'plate_number'    => $cleanPlate,
            'formatted_plate' => $displayPlate,
            'session_id'      => $heldVisit['id'] ?? 0,
            'snapshot_url'    => $relSnapshotPath,
            'detected_at'     => date('Y-m-d H:i:s'),
        ]));
    }

    $db->commit();
    if ($cloudSyncSessionId !== null) {
        CloudSyncService::syncSession($cloudSyncSessionId);
    } elseif ($camera === 'entrance' && PHP_SAPI !== 'cli' && !empty($config['cloud_sync']['enabled'])) {
        // Fast non-blocking relay so drivers scanning the QR code on the live domain see their vehicle right away.
        CloudSyncService::pushEntranceDetection([
            'plate_raw'     => $rawPlate,
            'plate_clean'   => $cleanPlate,
            'confidence'    => $confidence,
            'snapshot_path' => $relSnapshotPath,
            'created_at'    => date('Y-m-d H:i:s'),
        ]);
    }

    echo json_encode([
        'ok'   => true,
        'data' => [
            'detection_id'       => $detId,
            'camera'             => $camera,
            'outcome'            => $outcome,
            'plate_number'       => $cleanPlate,
            'formatted_plate'    => $displayPlate,
            'snapshot_url'       => $relSnapshotPath,
            'matched_request_id' => $matchedRequestId,
            'matched_session_id' => $matchedSessionId,
            'restriction'        => $policy['requires_supervisor'] ? $policy : null,
        ],
    ]);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) {
        $db->rollBack();
    }
    error_log('ALPR DETECTION ERROR: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Database error while saving ALPR detection: ' . $e->getMessage()]);
}
