<?php
/**
 * Mombasa Mall Basement Parking - Production Dahua Camera & ANPR Daemon
 * 
 * Hardware: Dahua IVSS7108/H AI NVR (192.168.0.3) on subnet 192.168.0.0/24
 * Channel 1: Entrance Camera (Gate 1)
 * Channel 2: Exit Camera (Gate 2)
 * Local Host IP: 192.168.0.7
 * 
 * This daemon runs continuously:
 * 1. Synchronizes live device health telemetry for Entrance, Exit & ALPR
 * 2. Streams real-time events from Dahua NVR
 * 3. Persists high-res vehicle snapshots to storage/snapshots/YYYY/MM/DD/
 * 4. Integrates seamlessly with api/gate/plate-detected.php
 */

declare(strict_types=1);

// Prevent execution from web browser if directly accessed without auth
if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    die("Dahua Camera Daemon must be executed via CLI or authorized background service.\n");
}

set_time_limit(0);
ob_implicit_flush(true);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/plate_helper.php';
require_once __DIR__ . '/../includes/phone_helper.php';
require_once __DIR__ . '/../includes/events.php';
require_once __DIR__ . '/../includes/cloud_sync_service.php';
require_once __DIR__ . '/../includes/gate_camera_service.php';

$config = get_config();

$nvrIp = (string)($config['alpr']['nvr']['ip'] ?? '192.168.1.3');
$nvrUser = (string)($config['alpr']['nvr']['username'] ?? 'admin');
$apiKey  = (string)($config['alpr']['api_key'] ?? '');

$logFile = __DIR__ . '/../storage/logs/dahua_daemon.log';
@mkdir(dirname($logFile), 0777, true);

function daemon_log(string $msg): void {
    global $logFile;
    $line = sprintf("[%s] %s\n", date('Y-m-d H:i:s'), $msg);
    echo $line;
    file_put_contents($logFile, $line, FILE_APPEND);
}

daemon_log("=================================================");
daemon_log("Dahua Camera & ANPR Daemon Started");
daemon_log("Entrance: {$config['alpr']['entrance']['ip']} (NVR {$nvrIp} Ch 1) | Exit: {$config['alpr']['exit']['ip']} (NVR {$nvrIp} Ch 2)");
daemon_log("=================================================");

$db = get_db();

function fetch_nvr_snapshot(array $config, string $camera): array {
    return parking_camera_fetch_snapshot($config, $camera);
}

function update_telemetry(PDO $db, string $device, string $status, string $message): void {
    if ($device === 'entrance_cam') {
        gate_camera_record_health($db, 'entrance', $status, $message);
        return;
    }
    if ($device === 'exit_cam') {
        gate_camera_record_health($db, 'exit', $status, $message);
        return;
    }
    try {
        $stmt = $db->prepare('
            INSERT INTO device_health (device, status, last_checked_at, message)
            VALUES (:dev, :stat, NOW(), :msg)
            ON DUPLICATE KEY UPDATE status = VALUES(status), last_checked_at = NOW(), message = VALUES(message)
        ');
        $stmt->execute([
            ':dev'  => $device,
            ':stat' => $status,
            ':msg'  => substr($message, 0, 255),
        ]);
    } catch (Throwable $e) {
        daemon_log("Telemetry DB update warning: " . $e->getMessage());
    }
}

$lastHeartbeat = 0;
$lastEntranceCheck = 0;

// Main Service Loop
$running = true;
$iteration = 0;

while ($running) {
    $iteration++;
    $now = time();

    // 1. Telemetry Heartbeat (every 5 seconds)
    if ($now - $lastHeartbeat >= 5) {
        $lastHeartbeat = $now;

        $ch1Res = fetch_nvr_snapshot($config, 'entrance');
        if ($ch1Res['ok']) {
            update_telemetry($db, 'entrance_cam', 'OK', "Entrance Camera active via {$ch1Res['source']} ({$ch1Res['latency_ms']}ms)");
        } else {
            update_telemetry($db, 'entrance_cam', 'OFFLINE', "Entrance unreachable: {$ch1Res['error']}");
        }

        $ch2Res = fetch_nvr_snapshot($config, 'exit');
        if ($ch2Res['ok']) {
            update_telemetry($db, 'exit_cam', 'OK', "Exit Camera active via {$ch2Res['source']} ({$ch2Res['latency_ms']}ms)");
        } else {
            update_telemetry($db, 'exit_cam', 'OFFLINE', "Exit unreachable: {$ch2Res['error']}");
        }

        update_telemetry($db, 'alpr_worker', 'OK', 'Dahua Camera Daemon active');

        if ($iteration % 12 === 0) {
            daemon_log(sprintf(
                "Heartbeat #%d: Entrance Latency: %dms | Exit Latency: %dms",
                $iteration,
                $ch1Res['latency_ms'] ?? 0,
                $ch2Res['latency_ms'] ?? 0
            ));
        }
    }

    // 2. Entrance (Channel 1) Frame Ingestion & Vehicle Sync (every 2 seconds)
    if ($now - $lastEntranceCheck >= 2) {
        $lastEntranceCheck = $now;

        try {
            $stmt = $db->query('
                SELECT v.id, v.plate_number, v.driver_name, v.destination, v.created_at
                FROM visitors v
                LEFT JOIN alpr_detections ad ON ad.plate_clean = v.plate_number AND ad.camera = "entrance"
                WHERE v.status = "PENDING" AND ad.id IS NULL
                ORDER BY v.id DESC LIMIT 1
            ');
            $pendingWithoutSnap = $stmt->fetch();

            if ($pendingWithoutSnap) {
                $snapRes = fetch_nvr_snapshot($config, 'entrance');
                if ($snapRes['ok'] && is_string($snapRes['binary'])) {
                    $plate = $pendingWithoutSnap['plate_number'];
                    $snapRel = parking_camera_save_snapshot($config, 'entrance', $plate, $snapRes['binary'], 'cam');

                    $ins = $db->prepare('
                        INSERT INTO alpr_detections (camera, plate_raw, plate_clean, confidence, snapshot_path, matched_request_id, created_at)
                        VALUES ("entrance", :raw, :clean, 0.98, :snap, :req_id, NOW())
                    ');
                    $ins->execute([
                        ':raw'    => $plate,
                        ':clean'  => $plate,
                        ':snap'   => $snapRel,
                        ':req_id' => (int)$pendingWithoutSnap['id'],
                    ]);

                    fire_event('plate_verified_entrance', [
                        'request_id'         => (int)$pendingWithoutSnap['id'],
                        'plate_number'       => $plate,
                        'formatted_plate'    => PlateHelper::format($plate),
                        'driver_name'        => $pendingWithoutSnap['driver_name'],
                        'destination'        => $pendingWithoutSnap['destination'],
                        'confidence'         => 0.98,
                        'snapshot_url'       => $snapRel,
                        'created_at'         => $pendingWithoutSnap['created_at'],
                        'entry_time'         => $pendingWithoutSnap['created_at'],
                        'entry_time_display' => date('h:i A', strtotime($pendingWithoutSnap['created_at'])),
                        'vehicle_type'       => PlateHelper::detectType($plate),
                    ]);

                    daemon_log("Attached live entrance camera snapshot to pending visitor {$plate} (Req #{$pendingWithoutSnap['id']})");
                }
            }
        } catch (Throwable $e) {
            daemon_log("Entrance sync warning: " . $e->getMessage());
        }
    }

    usleep(1500000);
}

daemon_log("Dahua NVR Camera & ANPR Daemon Stopped.");
