<?php
/**
 * Mombasa Mall Basement Parking - Dahua Dual-Camera ANPR Real-Time Worker
 *
 * Connects simultaneously to BOTH Dahua ANPR Cameras:
 *   - Entrance ANPR Camera: 192.168.1.230
 *   - Exit ANPR Camera:     192.168.1.210
 * Credentials are supplied by protected deployment configuration.
 *
 * Listens to multipart /cgi-bin/eventManager.cgi event streams concurrently via curl_multi.
 * Extracts vehicle number plates, fetches high-res frame snapshots, and dispatches them
 * instantly to the parking system API (api/gate/plate-detected.php).
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/../config/database.php';
$config = get_config();
require_once __DIR__ . '/../includes/plate_helper.php';

$apiKey          = (string)($config['alpr']['api_key'] ?? '');
$apiUrl          = 'http://127.0.0.1/parking/api/gate/plate-detected.php';
$healthUrl       = 'http://127.0.0.1/parking/api/health.php';
$debounceSeconds = max(1, (int)($config['alpr']['debounce_seconds'] ?? 8));

// Target Cameras Configuration (Locked to Mall Network: Cameras on 192.168.1.230/210, NVR on 192.168.1.3)
$nvrIp = (string)($config['alpr']['nvr']['ip'] ?? '192.168.1.3');

$cameras = [
    'entrance' => [
        'name'      => 'Entrance ANPR Camera',
        'ip'        => (string)($config['alpr']['entrance']['ip'] ?? '192.168.1.230'),
        'user'      => (string)($config['alpr']['entrance']['username'] ?? 'admin'),
        'pass'      => (string)($config['alpr']['entrance']['password'] ?? ''),
        'stream'    => (static function (string $url): string {
            return str_contains($url, 'heartbeat=') ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'heartbeat=5';
        })((string)($config['alpr']['entrance']['event_url'] ?? 'http://192.168.1.230/cgi-bin/eventManager.cgi?action=attach&codes=[Traffic,TrafficTollGate,PlateDetection,All]')),
        'last_seen' => 0,
        'status'    => 'CONNECTING',
    ],
    'exit' => [
        'name'      => 'Exit ANPR Camera',
        'ip'        => (string)($config['alpr']['exit']['ip'] ?? '192.168.1.210'),
        'user'      => (string)($config['alpr']['exit']['username'] ?? 'admin'),
        'pass'      => (string)($config['alpr']['exit']['password'] ?? ''),
        'stream'    => (static function (string $url): string {
            return str_contains($url, 'heartbeat=') ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'heartbeat=5';
        })((string)($config['alpr']['exit']['event_url'] ?? 'http://192.168.1.210/cgi-bin/eventManager.cgi?action=attach&codes=[Traffic,TrafficTollGate,PlateDetection,All]')),
        'last_seen' => 0,
        'status'    => 'CONNECTING',
    ],
];

echo "====================================================================\n";
echo " Mombasa Mall ANPR Worker - Dahua Dual-Camera Real-Time Engine\n";
echo " Entrance Camera: http://{$cameras['entrance']['ip']} (NVR Ch 1: {$nvrIp})\n";
echo " Exit Camera:     http://{$cameras['exit']['ip']} (NVR Ch 2: {$nvrIp})\n";
echo " API Receiver:    {$apiUrl}\n";
echo "====================================================================\n\n";

$debounceCache = []; // [plate_camera => timestamp]
$lastHeartbeat = 0;
$lastCloudSyncDispatch = 0;

function dispatch_background_cloud_sync(): void {
    $workerPath = __DIR__ . '/sync_worker.php';
    if (!is_file($workerPath)) {
        return;
    }
    $phpBin = PHP_BINARY ?: 'C:\\xampp\\php\\php.exe';
    if (DIRECTORY_SEPARATOR === '\\') {
        $cmd = 'start /B "" "' . $phpBin . '" -d extension=gd "' . $workerPath . '" > NUL 2>&1';
        @pclose(@popen($cmd, 'r'));
    } else {
        @exec(escapeshellarg($phpBin) . ' -d extension=gd ' . escapeshellarg($workerPath) . ' >/dev/null 2>&1 &');
    }
}

function log_msg(string $msg): void {
    $time = date('Y-m-d H:i:s');
    $line = "[{$time}] {$msg}";
    echo $line . "\n";

    $logFile = __DIR__ . '/../storage/logs/dahua-anpr-worker.log';
    $logDir = dirname($logFile);
    if (!is_dir($logDir)) {
        @mkdir($logDir, 0777, true);
    }
    if (@file_put_contents($logFile, $line . PHP_EOL, FILE_APPEND | LOCK_EX) === false) {
        error_log('Unable to write Dahua ANPR worker log: ' . $logFile);
    }
}

function grab_snapshot_base64(array $config, string $camera): ?string {
    $snap = parking_camera_fetch_snapshot($config, $camera);
    if ($snap['ok'] && is_string($snap['binary']) && $snap['binary'] !== '') {
        return base64_encode($snap['binary']);
    }
    return null;
}

function is_debounced_plate(string $camera, string $cleanPlate, int $debounceSeconds): bool {
    global $debounceCache;

    $now = time();
    foreach ($debounceCache as $key => $ts) {
        if (($now - $ts) >= $debounceSeconds) {
            unset($debounceCache[$key]);
        }
    }

    $cacheKey = "{$camera}_{$cleanPlate}";
    return isset($debounceCache[$cacheKey]) && ($now - $debounceCache[$cacheKey]) < $debounceSeconds;
}

function dispatch_plate_to_api(
    string $apiUrl,
    string $apiKey,
    string $camera,
    string $plate,
    float $confidence,
    ?string $imageBase64,
    int $debounceSeconds = 8
): bool {
    global $debounceCache;

    $clean = strtoupper(preg_replace('/[^A-Z0-9]/', '', $plate));
    if (is_debounced_plate($camera, $clean, $debounceSeconds)) {
        log_msg("[{$camera}] Debouncing repeat plate: {$clean}");
        return false;
    }
    $debounceCache["{$camera}_{$clean}"] = time();

    log_msg(">>> [{$camera}] DISPATCHING DETECTED PLATE: {$clean} (Confidence: " . round($confidence * 100) . "%)");

    $payload = [
        'camera'       => $camera,
        'plate'        => $clean,
        'confidence'   => $confidence,
        'image_base64' => $imageBase64,
        'api_key'      => $apiKey,
    ];

    $ch = curl_init($apiUrl);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'X-API-Key: ' . $apiKey,
    ]);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $resp = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    log_msg("[{$camera}] API Response [HTTP {$code}]: " . substr((string)$resp, 0, 150));
    return ($code === 200);
}

function send_system_heartbeat(string $healthUrl, string $apiKey, array &$cameras): void {
    $camStatus = [];
    foreach ($cameras as $camKey => $cam) {
        $camStatus[$camKey] = [
            'ip'      => $cam['ip'],
            'status'  => $cam['status'] === 'OK'
                ? 'OK'
                : ($cam['status'] === 'OFFLINE' ? 'OFFLINE' : 'WARNING'),
            'message' => "Dahua {$cam['name']} ({$cam['ip']}): {$cam['status']}",
        ];
    }

    $payload = [
        'api_key'  => $apiKey,
        'message'  => 'Dahua Dual-Camera ANPR Worker active (Entrance: ' . $cameras['entrance']['status'] . ', Exit: ' . $cameras['exit']['status'] . ')',
        'cameras'  => $camStatus,
    ];

    $ch = curl_init($healthUrl);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($payload));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'X-API-Key: ' . $apiKey,
    ]);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 3);
    curl_exec($ch);
    curl_close($ch);

    log_msg("Heartbeat sent -> Entrance: {$cameras['entrance']['status']} | Exit: {$cameras['exit']['status']}");
}

// -----------------------------------------------------------------------
// Multi-cURL Concurrent Streaming Engine
// -----------------------------------------------------------------------
$mh = curl_multi_init();
$handles = []; // [camKey => [ch, buffer, retry_at]]

function init_camera_stream(string $camKey, array &$camConfig, array $config, string $apiUrl, string $apiKey, int $debounceSeconds): array {
    log_msg("Connecting stream for [{$camKey}] -> {$camConfig['stream']} ...");

    $buffer = '';
    $camConfig['last_seen'] = time();
    $camConfig['status'] = 'CONNECTING';
    $ch = curl_init($camConfig['stream']);
    curl_setopt($ch, CURLOPT_HTTPAUTH, CURLAUTH_DIGEST | CURLAUTH_BASIC);
    curl_setopt($ch, CURLOPT_USERPWD, "{$camConfig['user']}:{$camConfig['pass']}");
    curl_setopt($ch, CURLOPT_TIMEOUT, 0); // Continuous stream
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
    curl_setopt($ch, CURLOPT_BUFFERSIZE, 1024 * 16);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

    curl_setopt($ch, CURLOPT_WRITEFUNCTION, function($ch, $chunk) use (
        &$buffer, &$camConfig, $camKey, $config, $apiUrl, $apiKey, $debounceSeconds
    ) {
        $buffer .= $chunk;
        $camConfig['last_seen'] = time();
        $camConfig['status'] = 'OK';

        // Split on Dahua boundary markers, including the initial boundary without CRLF.
        while (true) {
            $boundary = "\r\n--myboundary\r\n";
            $boundaryLength = strlen($boundary);
            $pos = strpos($buffer, $boundary);
            if ($pos === false) {
                $boundary = "--myboundary\r\n";
                $boundaryLength = strlen($boundary);
                $pos = strpos($buffer, $boundary);
            }
            if ($pos === false) {
                break;
            }

            $part = substr($buffer, 0, $pos);
            $buffer = substr($buffer, $pos + $boundaryLength);

            if (empty(trim($part))) continue;

            if (stripos($part, 'PlateNumber') !== false || stripos($part, 'Traffic') !== false) {
                log_msg("[{$camKey}] ANPR Event Received (" . strlen($part) . " bytes)");

                $matchedPlate = null;
                $currentConf = 0.95;

                $vehicleType = null;

                // 1. JSON parsing
                if (preg_match('/data\s*=\s*(\{.*\})/is', $part, $m)) {
                    $jsonObj = json_decode($m[1], true);
                    if ($jsonObj) {
                        $matchedPlate = $jsonObj['TrafficCar']['PlateNumber']
                            ?? $jsonObj['PlateNumber']
                            ?? $jsonObj['Plate']['PlateNumber']
                            ?? $jsonObj['Events'][0]['Data']['PlateNumber']
                            ?? $jsonObj['Events'][0]['Data']['Plate']
                            ?? null;
                        $vehicleType = strtolower((string)($jsonObj['TrafficCar']['VehicleType'] ?? $jsonObj['TrafficCar']['ObjectType'] ?? ''));
                        $rawConf = $jsonObj['TrafficCar']['Confidence']
                            ?? $jsonObj['Confidence']
                            ?? $jsonObj['Events'][0]['Data']['Confidence']
                            ?? null;
                        if ($rawConf !== null) {
                            $currentConf = (float)$rawConf;
                            if ($currentConf > 1.0) {
                                $currentConf /= 100.0;
                            }
                        }
                    }
                }

                // 2. Regex fallback for PlateNumber
                if (empty($matchedPlate) && preg_match('/["\']?PlateNumber["\']?\s*[:=]\s*["\']?([^"\'\r\n,;]+)/i', $part, $m)) {
                    $matchedPlate = trim($m[1]);
                }

                // Filter out motorcycles if camera classified as such
                if ($vehicleType && in_array($vehicleType, ['motorcycle', 'motorbike', 'bike'], true)) {
                    log_msg("[{$camKey}] Filtered out 2-wheel vehicle type '{$vehicleType}' (Only cars and tuktuks captured).");
                    continue;
                }

                if (!empty($matchedPlate) && !in_array(strtolower($matchedPlate), ['null', 'none', 'unknown', 'noplate', 'undefined'], true)) {
                    $matchedPlate = trim($matchedPlate);
                    $cleanPlate = PlateHelper::clean($matchedPlate);

                    // Strictly validate: Cars & TukTuks starting with K, G, or County Gov
                    if (PlateHelper::validate($cleanPlate)) {
                        $formattedPlate = PlateHelper::format($cleanPlate);
                        if (is_debounced_plate($camKey, $cleanPlate, $debounceSeconds)) {
                            log_msg("[{$camKey}] Debouncing repeat plate: {$cleanPlate}");
                            continue;
                        }
                        log_msg("[{$camKey}] ACCEPTED PLATE: {$formattedPlate} [{$cleanPlate}] (Confidence: " . round($currentConf * 100) . "%)");

                        // Grab live high-res snapshot only after passing debounce so rapid repeat frames do not stall either stream
                        $snapB64 = grab_snapshot_base64($config, $camKey);
                        dispatch_plate_to_api($apiUrl, $apiKey, $camKey, $cleanPlate, $currentConf, $snapB64, $debounceSeconds);
                    } else {
                        log_msg("[{$camKey}] Filtered out non-qualifying plate '{$matchedPlate}' (Cars and TukTuks only: starting with K, G, or County format).");
                    }
                }
            }
        }

        // Buffer limit protection
        if (strlen($buffer) > 2 * 1024 * 1024) {
            $buffer = substr($buffer, -512 * 1024);
        }

        return strlen($chunk);
    });

    return [
        'ch'       => $ch,
        'buffer'   => &$buffer,
        'retry_at' => 0,
    ];
}

// Attach both cameras
foreach ($cameras as $camKey => &$camConfig) {
    $handles[$camKey] = init_camera_stream($camKey, $camConfig, $config, $apiUrl, $apiKey, $debounceSeconds);
    curl_multi_add_handle($mh, $handles[$camKey]['ch']);
}
unset($camConfig);

// Main asynchronous event loop
$running = null;

while (true) {
    // Check heartbeats every 30s
    $now = time();
    if (($now - $lastHeartbeat) >= 30) {
        send_system_heartbeat($healthUrl, $apiKey, $cameras);
        $lastHeartbeat = $now;
    }

    // Trigger non-blocking 2-minute cloud sync cycle alongside the ANPR worker
    if (!empty($config['cloud_sync']['enabled']) && ($now - $lastCloudSyncDispatch) >= 120) {
        dispatch_background_cloud_sync();
        $lastCloudSyncDispatch = $now;
    }

    // Step multi-curl
    do {
        $mrc = curl_multi_exec($mh, $running);
    } while ($mrc === CURLM_CALL_MULTI_PERFORM);

    if ($mrc !== CURLM_OK) {
        log_msg("Multi-cURL error: {$mrc}");
    }

    // Check completed/failed handles
    while ($info = curl_multi_info_read($mh)) {
        $doneCh = $info['handle'];
        $result = $info['result'];

        foreach ($handles as $camKey => $data) {
            if ($data['ch'] === $doneCh) {
                $err = curl_error($doneCh);
                log_msg("[{$camKey}] Stream ended or disconnected (Err: {$err}). Will re-connect in 3s...");
                $cameras[$camKey]['status'] = 'OFFLINE';

                curl_multi_remove_handle($mh, $doneCh);
                curl_close($doneCh);

                // Schedule reconnect in 3s
                $handles[$camKey]['ch'] = null;
                $handles[$camKey]['retry_at'] = time() + 3;
                break;
            }
        }
    }

    // Reconnect streams that stay open but stop delivering event data.
    foreach ($handles as $camKey => $data) {
        if ($data['ch'] !== null && time() - $cameras[$camKey]['last_seen'] > 120) {
            log_msg("[{$camKey}] Stream idle for over 120 seconds. Reconnecting...");
            curl_multi_remove_handle($mh, $data['ch']);
            curl_close($data['ch']);
            $handles[$camKey]['ch'] = null;
            $handles[$camKey]['retry_at'] = time() + 3;
            $cameras[$camKey]['status'] = 'OFFLINE';
        }
    }

    // Handle reconnections
    foreach ($handles as $camKey => $data) {
        if ($data['ch'] === null && time() >= $data['retry_at']) {
            $handles[$camKey] = init_camera_stream($camKey, $cameras[$camKey], $config, $apiUrl, $apiKey, $debounceSeconds);
            curl_multi_add_handle($mh, $handles[$camKey]['ch']);
            $cameras[$camKey]['status'] = 'CONNECTING';
        }
    }

    // Non-busy wait with curl_multi_select
    if ($running > 0) {
        curl_multi_select($mh, 0.5);
    } else {
        usleep(300000); // 300ms sleep if waiting for reconnects
    }
}
