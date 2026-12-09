<?php
/** Public vehicle selection: recent incoming camera plates & live gate thumbnails only, never visitor PII. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/plate_helper.php';
require_once __DIR__ . '/../../includes/r2_storage_service.php';

try {
    $db = get_db();
    $rows = $db->query("
        SELECT
            a.plate_clean,
            MAX(a.id) AS detection_id,
            MAX(a.created_at) AS detected_at,
            MAX(a.confidence) AS confidence,
            TIMESTAMPDIFF(SECOND, MAX(a.created_at), NOW()) AS age_seconds
        FROM alpr_detections a
        WHERE a.camera = 'entrance'
          AND a.created_at > DATE_SUB(NOW(), INTERVAL 10 MINUTE)
        GROUP BY a.plate_clean
        ORDER BY detected_at DESC
        LIMIT 12
    ")->fetchAll();

    $active = $db->prepare("SELECT EXISTS(SELECT 1 FROM parking_sessions WHERE plate_number=? AND status='ACTIVE')");
    $pendingSelf = $db->prepare("SELECT EXISTS(SELECT 1 FROM visitors WHERE plate_number=? AND status='PENDING' AND source='self_signin' AND created_at > DATE_SUB(NOW(), INTERVAL 30 MINUTE))");
    $snapLookup = $db->prepare("SELECT id, snapshot_path FROM alpr_detections WHERE camera = 'entrance' AND plate_clean = ? AND snapshot_path IS NOT NULL AND snapshot_path <> '' AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE) ORDER BY id DESC LIMIT 1");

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

        // Resolve live Gate 1 camera photo only if an actual image exists on disk or R2 (never exposes raw path)
        $cameraPhoto = null;
        $snapLookup->execute([$plate]);
        $snapRow = $snapLookup->fetch();
        if ($snapRow && !empty($snapRow['snapshot_path'])) {
            $rawSnap = trim((string)$snapRow['snapshot_path']);
            $hasRealPhoto = preg_match('#^https?://#i', $rawSnap) === 1
                || R2StorageService::resolveLocalSnapshotFile($rawSnap) !== null;
            if ($hasRealPhoto) {
                $cameraPhoto = '../api/driver/camera-image.php?id=' . (int)$snapRow['id'];
            }
        }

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
            'camera_photo'     => $cameraPhoto,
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
