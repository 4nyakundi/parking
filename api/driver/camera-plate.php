<?php
/** Public vehicle selection: recent incoming camera plates only, never visitor details or photographs. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/plate_helper.php';

try {
    $db = get_db();
    $rows = $db->query("SELECT plate_clean, MAX(created_at) detected_at, MAX(confidence) confidence,
        TIMESTAMPDIFF(SECOND, MAX(created_at), NOW()) age_seconds
        FROM alpr_detections WHERE camera='entrance' AND created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        GROUP BY plate_clean ORDER BY detected_at DESC LIMIT 12")->fetchAll();

    $active = $db->prepare("SELECT EXISTS(SELECT 1 FROM parking_sessions WHERE plate_number=? AND status='ACTIVE')");
    $pendingSelf = $db->prepare("SELECT EXISTS(SELECT 1 FROM visitors WHERE plate_number=? AND status='PENDING' AND source='self_signin' AND created_at > DATE_SUB(NOW(), INTERVAL 30 MINUTE))");

    $cars = [];
    foreach ($rows as $row) {
        $plate = PlateHelper::clean((string)$row['plate_clean']);
        if (!PlateHelper::validate($plate)) {
            continue;
        }
        $active->execute([$plate]);
        $inside = (bool)$active->fetchColumn();
        $pendingSelf->execute([$plate]);
        $hasPending = !$inside && (bool)$pendingSelf->fetchColumn();
        $age = max(0, (int)$row['age_seconds']);

        if ($inside) {
            $badge = 'ALREADY_INSIDE';
            $label = 'Parked in Basement';
        } elseif ($hasPending) {
            $badge = 'SUBMITTED';
            $label = 'Sent to Guard Booth';
        } else {
            $badge = 'NEEDS_DATA';
            $label = 'Awaiting Details';
        }

        $cars[] = [
            'plate_number'     => $plate,
            'formatted_plate'  => PlateHelper::format($plate),
            'vehicle_type'     => PlateHelper::detectType($plate),
            'confidence'       => round((float)$row['confidence'], 2),
            'detected_at'      => date('h:i A', strtotime((string)$row['detected_at'])),
            'age_seconds'      => $age,
            'time_ago'         => $age < 60 ? 'Just now' : (int)floor($age / 60) . ' min ago',
            'camera_name'      => 'Gate 1 Entrance Camera',
            'already_inside'   => $inside,
            'has_pending_info' => $hasPending,
            'status_badge'     => $badge,
            'status_label'     => $label,
        ];
    }

    // Non-PII camera and sync heartbeat status for live UI indicator
    $cameraStatus = 'UNKNOWN';
    $cameraLastSeenSeconds = null;
    $cameraOnline = false;
    try {
        $camRow = $db->query("SELECT status, TIMESTAMPDIFF(SECOND, last_checked_at, NOW()) AS age_sec FROM device_health WHERE device = 'entrance_cam' LIMIT 1")->fetch();
        if ($camRow) {
            $cameraStatus = (string)($camRow['status'] ?? 'UNKNOWN');
            $cameraLastSeenSeconds = $camRow['age_sec'] !== null ? max(0, (int)$camRow['age_sec']) : null;
            $cameraOnline = ($cameraStatus === 'OK' && $cameraLastSeenSeconds !== null && $cameraLastSeenSeconds <= 300);
        }
    } catch (Throwable) {
        // Ignore if device_health is unavailable
    }

    $syncAgeSeconds = null;
    foreach ([
        "SELECT TIMESTAMPDIFF(SECOND, MAX(last_synced_at), NOW()) AS age_sec FROM cloud_edge_heartbeats",
        "SELECT TIMESTAMPDIFF(SECOND, last_checked_at, NOW()) AS age_sec FROM device_health WHERE device = 'cloud_sync' LIMIT 1",
    ] as $syncSql) {
        try {
            $syncRow = $db->query($syncSql)->fetch();
            if ($syncRow && $syncRow['age_sec'] !== null) {
                $candidateAge = max(0, (int)$syncRow['age_sec']);
                if ($syncAgeSeconds === null || $candidateAge < $syncAgeSeconds) {
                    $syncAgeSeconds = $candidateAge;
                }
            }
        } catch (Throwable) {
            // Table may not exist on all deployments
        }
    }

    echo json_encode([
        'ok'                       => true,
        'found'                    => count($cars) > 0,
        'count'                    => count($cars),
        'data'                     => $cars[0] ?? null,
        'cars'                     => $cars,
        'camera_online'            => $cameraOnline,
        'camera_status'            => $cameraStatus,
        'camera_last_seen_seconds' => $cameraLastSeenSeconds,
        'sync_age_seconds'         => $syncAgeSeconds,
        'server_time'              => date('h:i:s A'),
        'message'                  => $cars ? 'Vehicles fetched from entrance camera' : 'No recent camera detections at gate.',
    ]);
} catch (Throwable $e) {
    error_log('DRIVER CAMERA PLATE ERROR: ' . $e->getMessage());
    http_response_code(503);
    echo json_encode(['ok' => false, 'error' => 'Unable to read camera plate right now.']);
}
