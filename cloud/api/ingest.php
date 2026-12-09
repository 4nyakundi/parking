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
if (!is_array($data) || (!isset($data['sessions']) && !isset($data['vehicles']) && !isset($data['alpr_detections']) && empty($data['heartbeat']))) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Malformed JSON payload structure.']);
    exit;
}

$edgePc         = (string)($data['edge_pc'] ?? 'Mombasa-Mall-Edge');
$sessions       = $data['sessions'] ?? [];
$vehicles       = $data['vehicles'] ?? [];
$deviceHealth   = $data['device_health'] ?? [];
$alprDetections = $data['alpr_detections'] ?? [];
$mediaAssets    = $data['media_assets'] ?? [];
$staffUsers     = $data['staff_users'] ?? [];
$cloudUsers     = $data['cloud_users'] ?? [];
$destinations   = $data['destinations'] ?? [];

if (!is_array($sessions) || !is_array($vehicles) || !is_array($deviceHealth) || !is_array($alprDetections) || !is_array($mediaAssets)
    || !is_array($staffUsers) || !is_array($cloudUsers) || !is_array($destinations)
    || count($sessions) + count($vehicles) > 1000 || count($deviceHealth) > 20 || count($alprDetections) > 50 || count($mediaAssets) > 500
    || count($staffUsers) > 100 || count($cloudUsers) > 100 || count($destinations) > 200) {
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
    require_once __DIR__ . '/../../includes/cloud_db.php';
    $pdo = create_cloud_pdo($config['db']);

    $syncedIds = [];
    $syncedVehicleIds = [];
    $syncedMediaCount = 0;

    require_once __DIR__ . '/../schema_init.php';
    ensure_cloud_schema($pdo);

    $hasMainSessions = (bool)$pdo->query("SHOW TABLES LIKE 'parking_sessions'")->fetch();
    $hasDeviceHealth = (bool)$pdo->query("SHOW TABLES LIKE 'device_health'")->fetch();
    $hasAlprTable    = (bool)$pdo->query("SHOW TABLES LIKE 'alpr_detections'")->fetch();
    $hasVisitors     = (bool)$pdo->query("SHOW TABLES LIKE 'visitors'")->fetch();

    // 5. Idempotent Upsert of Cloud Sessions (with Cloudflare R2 snapshot keys/URLs)
    $upsertStmt = $pdo->prepare('
        INSERT INTO cloud_parking_sessions (
            edge_session_id, ticket_id, plate_number, driver_name, driver_phone,
            destination, entry_time, exit_time, status, duration_minutes,
            entry_snapshot_url, exit_snapshot_url, entry_snapshot_key, exit_snapshot_key,
            entry_method, exit_method, notes, synced_at
        ) VALUES (
            :edge_id, :ticket_id, :plate, :driver, :phone,
            :dest, :entry, :exit, :status, :dur,
            :entry_snap_url, :exit_snap_url, :entry_snap_key, :exit_snap_key,
            :emeth, :xmeth, :notes, NOW()
        )
        ON DUPLICATE KEY UPDATE
            driver_name        = VALUES(driver_name),
            driver_phone       = VALUES(driver_phone),
            destination        = VALUES(destination),
            exit_time          = VALUES(exit_time),
            status             = VALUES(status),
            duration_minutes   = VALUES(duration_minutes),
            entry_snapshot_url = COALESCE(VALUES(entry_snapshot_url), entry_snapshot_url),
            exit_snapshot_url  = COALESCE(VALUES(exit_snapshot_url), exit_snapshot_url),
            entry_snapshot_key = COALESCE(VALUES(entry_snapshot_key), entry_snapshot_key),
            exit_snapshot_key  = COALESCE(VALUES(exit_snapshot_key), exit_snapshot_key),
            exit_method        = VALUES(exit_method),
            notes              = VALUES(notes),
            synced_at          = NOW()
    ');

    $mainSessionStmt = $hasMainSessions ? $pdo->prepare('
        INSERT INTO parking_sessions (
            ticket_id, plate_number, driver_name, driver_phone,
            destination, entry_time, exit_time, status, duration_minutes,
            entry_snapshot, exit_snapshot,
            entry_method, exit_method, notes, synced_to_cloud, synced_at
        ) VALUES (
            :ticket_id, :plate, :driver, :phone,
            :dest, :entry, :exit, :status, :dur,
            :entry_snap, :exit_snap,
            :emeth, :xmeth, :notes, 1, NOW()
        )
        ON DUPLICATE KEY UPDATE
            driver_name      = VALUES(driver_name),
            driver_phone     = VALUES(driver_phone),
            destination      = VALUES(destination),
            exit_time        = VALUES(exit_time),
            status           = VALUES(status),
            duration_minutes = VALUES(duration_minutes),
            entry_snapshot   = COALESCE(VALUES(entry_snapshot), entry_snapshot),
            exit_snapshot    = COALESCE(VALUES(exit_snapshot), exit_snapshot),
            exit_method      = VALUES(exit_method),
            notes            = VALUES(notes),
            synced_to_cloud  = 1,
            synced_at        = NOW()
    ') : null;

    $mediaUpsertStmt = $pdo->prepare('
        INSERT INTO cloud_media_assets (
            entity_type, entity_ref, media_role, storage_provider, object_key,
            public_url, content_type, size_bytes, sha256, captured_at, uploaded_at
        ) VALUES (
            :entity_type, :entity_ref, :media_role, :provider, :object_key,
            :public_url, :content_type, :size_bytes, :sha256, :captured_at, NOW()
        )
        ON DUPLICATE KEY UPDATE
            public_url   = COALESCE(VALUES(public_url), public_url),
            content_type = VALUES(content_type),
            size_bytes   = VALUES(size_bytes),
            sha256       = COALESCE(VALUES(sha256), sha256),
            captured_at  = COALESCE(VALUES(captured_at), captured_at)
    ');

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
        $entrySnapUrl = isset($s['entry_snapshot_url']) && $s['entry_snapshot_url'] !== '' ? substr((string)$s['entry_snapshot_url'], 0, 512) : null;
        $exitSnapUrl  = isset($s['exit_snapshot_url']) && $s['exit_snapshot_url'] !== '' ? substr((string)$s['exit_snapshot_url'], 0, 512) : null;
        $entrySnapKey = isset($s['entry_snapshot_key']) && $s['entry_snapshot_key'] !== '' ? substr((string)$s['entry_snapshot_key'], 0, 255) : null;
        $exitSnapKey  = isset($s['exit_snapshot_key']) && $s['exit_snapshot_key'] !== '' ? substr((string)$s['exit_snapshot_key'], 0, 255) : null;
        $upsertStmt->execute([
            ':edge_id'        => $s['id'],
            ':ticket_id'      => $s['ticket_id'],
            ':plate'          => $s['plate_number'],
            ':driver'         => $s['driver_name'],
            ':phone'          => $s['driver_phone'] ?? '',
            ':dest'           => $s['destination'] ?? '',
            ':entry'          => $s['entry_time'],
            ':exit'           => $s['exit_time'] ?? null,
            ':status'         => $status,
            ':dur'            => $s['duration_minutes'] ?? null,
            ':entry_snap_url' => $entrySnapUrl,
            ':exit_snap_url'  => $exitSnapUrl,
            ':entry_snap_key' => $entrySnapKey,
            ':exit_snap_key'  => $exitSnapKey,
            ':emeth'          => $entryMethod,
            ':xmeth'          => $s['exit_method'] ?? null,
            ':notes'          => $s['notes'] ?? null,
        ]);
        if ($mainSessionStmt) {
            $mainSessionStmt->execute([
                ':ticket_id'  => $s['ticket_id'],
                ':plate'      => $s['plate_number'],
                ':driver'     => $s['driver_name'],
                ':phone'      => $s['driver_phone'] ?? '',
                ':dest'       => $s['destination'] ?? '',
                ':entry'      => $s['entry_time'],
                ':exit'       => $s['exit_time'] ?? null,
                ':status'     => $status,
                ':dur'        => $s['duration_minutes'] ?? null,
                ':entry_snap' => substr((string)($entrySnapUrl ?? $entrySnapKey ?? $s['entry_snapshot'] ?? ''), 0, 255) ?: null,
                ':exit_snap'  => substr((string)($exitSnapUrl ?? $exitSnapKey ?? $s['exit_snapshot'] ?? ''), 0, 255) ?: null,
                ':emeth'      => $entryMethod,
                ':xmeth'      => $s['exit_method'] ?? null,
                ':notes'      => $s['notes'] ?? null,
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

    foreach ($mediaAssets as $asset) {
        if (!is_array($asset) || empty($asset['object_key'])) {
            continue;
        }
        $mediaUpsertStmt->execute([
            ':entity_type'  => substr((string)($asset['entity_type'] ?? 'parking_session'), 0, 40),
            ':entity_ref'   => substr((string)($asset['entity_ref'] ?? ''), 0, 64),
            ':media_role'   => substr((string)($asset['media_role'] ?? 'snapshot'), 0, 40),
            ':provider'     => substr((string)($asset['storage_provider'] ?? 'r2'), 0, 20),
            ':object_key'   => substr((string)$asset['object_key'], 0, 255),
            ':public_url'   => isset($asset['public_url']) && $asset['public_url'] !== '' ? substr((string)$asset['public_url'], 0, 512) : null,
            ':content_type' => substr((string)($asset['content_type'] ?? 'image/jpeg'), 0, 80),
            ':size_bytes'   => max(0, (int)($asset['size_bytes'] ?? 0)),
            ':sha256'       => isset($asset['sha256']) && $asset['sha256'] !== '' ? substr((string)$asset['sha256'], 0, 64) : null,
            ':captured_at'  => $asset['captured_at'] ?? null,
        ]);
        $syncedMediaCount++;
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

    // Regulate cPanel domain storage: no car snapshot stays on the domain for more than 24 hours (86400s).
    // Strictly skipped on localhost/LAN so the Mother PC's permanent local snapshot archive is never touched.
    $prunedDomainSnapshots = 0;
    $reqHost = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
    $isLocalEdgeHost = $reqHost === ''
        || in_array($reqHost, ['localhost', '127.0.0.1', '::1'], true)
        || preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $reqHost) === 1;
    $snapshotsRoot = realpath(__DIR__ . '/../../storage/snapshots');
    if (!$isLocalEdgeHost && $snapshotsRoot !== false && is_dir($snapshotsRoot)) {
        $pruneStampFile = $snapshotsRoot . DIRECTORY_SEPARATOR . '.last_prune_24h';
        $lastPrune = is_file($pruneStampFile) ? (int)@filemtime($pruneStampFile) : 0;
        if (time() - $lastPrune >= 600) {
            @touch($pruneStampFile);
            $cutoff24h = time() - 86400;
            $keepDir = realpath($snapshotsRoot . DIRECTORY_SEPARATOR . 'live_entrance');
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($snapshotsRoot, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $entry) {
                $path = $entry->getPathname();
                if ($entry->isFile()) {
                    $ext = strtolower($entry->getExtension());
                    if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true) && @filemtime($path) < $cutoff24h) {
                        if (@unlink($path)) {
                            $prunedDomainSnapshots++;
                        }
                    }
                } elseif ($entry->isDir()) {
                    $realDir = realpath($path);
                    if ($realDir !== false && $realDir !== $snapshotsRoot && $realDir !== $keepDir) {
                        @rmdir($path); // Only removes if completely empty
                    }
                }
            }
        }
    }

    // Mirror recent camera plates & compact live entrance thumbnails for public QR driver auto-selection
    if ($hasAlprTable && $alprDetections) {
        $liveSnapDir = __DIR__ . '/../../storage/snapshots/live_entrance';
        if (!is_dir($liveSnapDir)) {
            @mkdir($liveSnapDir, 0755, true);
        }
        // Strict 24-hour maximum retention on live entrance thumbnails
        $cutoffTs = time() - 86400;
        foreach (glob($liveSnapDir . '/*.jpg') ?: [] as $oldThumb) {
            if (@filemtime($oldThumb) < $cutoffTs) {
                if (@unlink($oldThumb)) {
                    $prunedDomainSnapshots++;
                }
            }
        }

        $chkAlpr = $pdo->prepare('SELECT id, snapshot_path FROM alpr_detections WHERE camera = ? AND plate_clean = ? AND created_at = ? LIMIT 1');
        $updAlprSnap = $pdo->prepare('UPDATE alpr_detections SET snapshot_path = ? WHERE id = ?');
        $insAlpr = $pdo->prepare('INSERT INTO alpr_detections (camera, plate_raw, plate_clean, confidence, snapshot_path, created_at) VALUES (?, ?, ?, ?, ?, ?)');
        foreach ($alprDetections as $det) {
            if (!is_array($det) || empty($det['plate_clean']) || empty($det['created_at'])) continue;
            $camRole = strtolower((string)($det['camera'] ?? 'entrance')) === 'exit' ? 'exit' : 'entrance';
            $plateClean = substr((string)preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$det['plate_clean'])), 0, 20);
            if ($plateClean === '') continue;

            $snapVal = $det['snapshot_url'] ?? $det['snapshot_key'] ?? $det['snapshot_path'] ?? null;
            if ($camRole === 'entrance' && !empty($det['thumb_b64']) && is_string($det['thumb_b64']) && strlen($det['thumb_b64']) <= 110000) {
                $bin = base64_decode($det['thumb_b64'], true);
                if (is_string($bin) && strlen($bin) >= 100 && strlen($bin) <= 75000 && str_starts_with($bin, "\xFF\xD8\xFF")) {
                    $tsTag = preg_replace('/[^0-9]/', '', (string)$det['created_at']) ?: date('YmdHis');
                    $thumbFileName = $plateClean . '_' . $tsTag . '.jpg';
                    $thumbAbsPath = $liveSnapDir . DIRECTORY_SEPARATOR . $thumbFileName;
                    if (!is_file($thumbAbsPath)) {
                        @file_put_contents($thumbAbsPath, $bin, LOCK_EX);
                    }
                    if (is_file($thumbAbsPath)) {
                        $snapVal = 'storage/snapshots/live_entrance/' . $thumbFileName;
                    }
                }
            }

            $chkAlpr->execute([$camRole, $plateClean, $det['created_at']]);
            $existingAlpr = $chkAlpr->fetch();
            if (!$existingAlpr) {
                $insAlpr->execute([
                    $camRole,
                    substr((string)($det['plate_raw'] ?? $plateClean), 0, 30),
                    $plateClean,
                    min(1.00, max(0.00, (float)($det['confidence'] ?? 0.90))),
                    $snapVal !== null ? substr((string)$snapVal, 0, 255) : null,
                    $det['created_at'],
                ]);
            } elseif ($snapVal !== null && str_starts_with((string)$snapVal, 'storage/snapshots/live_entrance/') && ($existingAlpr['snapshot_path'] ?? '') !== $snapVal) {
                $updAlprSnap->execute([substr((string)$snapVal, 0, 255), (int)$existingAlpr['id']]);
            }
        }
    }

    // Mirror System-Admin-authorized staff accounts & Google emails (never overwrites existing domain passwords or PINs)
    $hasUsersTable = (bool)$pdo->query("SHOW TABLES LIKE 'users'")->fetch();
    if ($hasUsersTable && $staffUsers) {
        $hasUserGoogle = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'google_email'")->fetch();
        $allowedRoles = ['guard', 'supervisor', 'admin'];
        $uUpsert = $hasUserGoogle ? $pdo->prepare('
            INSERT INTO users (username, full_name, role, phone, google_email, is_active, last_login_at, created_at)
            VALUES (:username, :full_name, :role, :phone, :google_email, :active, :last_login, :created_at)
            ON DUPLICATE KEY UPDATE
                full_name     = VALUES(full_name),
                role          = VALUES(role),
                phone         = COALESCE(NULLIF(VALUES(phone), ""), phone),
                google_email  = VALUES(google_email),
                is_active     = VALUES(is_active),
                last_login_at = GREATEST(COALESCE(last_login_at, "1970-01-01"), COALESCE(VALUES(last_login_at), "1970-01-01"))
        ') : $pdo->prepare('
            INSERT INTO users (username, full_name, role, phone, is_active, last_login_at, created_at)
            VALUES (:username, :full_name, :role, :phone, :active, :last_login, :created_at)
            ON DUPLICATE KEY UPDATE
                full_name     = VALUES(full_name),
                role          = VALUES(role),
                phone         = COALESCE(NULLIF(VALUES(phone), ""), phone),
                is_active     = VALUES(is_active),
                last_login_at = GREATEST(COALESCE(last_login_at, "1970-01-01"), COALESCE(VALUES(last_login_at), "1970-01-01"))
        ');
        foreach ($staffUsers as $su) {
            if (!is_array($su) || empty($su['username']) || empty($su['full_name'])) continue;
            $role = in_array($su['role'] ?? '', $allowedRoles, true) ? $su['role'] : 'guard';
            $gEmail = ($role !== 'guard' && !empty($su['google_email']) && filter_var($su['google_email'], FILTER_VALIDATE_EMAIL))
                ? strtolower(substr(trim((string)$su['google_email']), 0, 150))
                : null;
            $uParams = [
                ':username'   => substr((string)$su['username'], 0, 50),
                ':full_name'  => substr((string)$su['full_name'], 0, 100),
                ':role'       => $role,
                ':phone'      => isset($su['phone']) ? substr((string)$su['phone'], 0, 20) : null,
                ':active'     => !empty($su['is_active']) ? 1 : 0,
                ':last_login' => !empty($su['last_login_at']) ? (string)$su['last_login_at'] : null,
                ':created_at' => !empty($su['created_at']) ? (string)$su['created_at'] : date('Y-m-d H:i:s'),
            ];
            if ($hasUserGoogle) {
                $uParams[':google_email'] = $gEmail;
            }
            $uUpsert->execute($uParams);
        }
    }

    // Mirror System-Admin-authorized Cloud Panel accounts & Google emails (never overwrites existing domain passwords)
    $hasCloudUsersTable = (bool)$pdo->query("SHOW TABLES LIKE 'cloud_users'")->fetch();
    if ($hasCloudUsersTable && $cloudUsers) {
        $allowedCloudRoles = ['management', 'executive'];
        $cuUpsert = $pdo->prepare('
            INSERT INTO cloud_users (username, password_hash, full_name, role, google_email, is_active, must_change_password, created_at)
            VALUES (:username, :pw_hash, :full_name, :role, :google_email, :active, :must_change, :created_at)
            ON DUPLICATE KEY UPDATE
                full_name    = VALUES(full_name),
                role         = VALUES(role),
                google_email = VALUES(google_email),
                is_active    = VALUES(is_active)
        ');
        foreach ($cloudUsers as $cu) {
            if (!is_array($cu) || empty($cu['username']) || empty($cu['full_name'])) continue;
            $cRole = in_array($cu['role'] ?? '', $allowedCloudRoles, true) ? $cu['role'] : 'executive';
            $cgEmail = (!empty($cu['google_email']) && filter_var($cu['google_email'], FILTER_VALIDATE_EMAIL))
                ? strtolower(substr(trim((string)$cu['google_email']), 0, 150))
                : null;
            // For brand-new synced cloud users without a domain password yet, store an unusable sentinel hash so they sign in via authorized Google Sign-In until password is set
            $cuUpsert->execute([
                ':username'     => substr((string)$cu['username'], 0, 50),
                ':pw_hash'      => '!google-only-until-set',
                ':full_name'    => substr((string)$cu['full_name'], 0, 100),
                ':role'         => $cRole,
                ':google_email' => $cgEmail,
                ':active'       => !empty($cu['is_active']) ? 1 : 0,
                ':must_change'  => !empty($cu['must_change_password']) ? 1 : 0,
                ':created_at'   => !empty($cu['created_at']) ? (string)$cu['created_at'] : date('Y-m-d H:i:s'),
            ]);
        }
    }

    // Mirror mall tenant/destination directory cleanly
    $hasDestTable = (bool)$pdo->query("SHOW TABLES LIKE 'destinations'")->fetch();
    if ($hasDestTable && $destinations) {
        $chkDest = $pdo->prepare('SELECT id FROM destinations WHERE name = ? LIMIT 1');
        $updDest = $pdo->prepare('UPDATE destinations SET unit_code = COALESCE(NULLIF(?, ""), unit_code), floor_level = COALESCE(NULLIF(?, ""), floor_level), category = COALESCE(NULLIF(?, ""), category), is_active = ? WHERE id = ?');
        $insDest = $pdo->prepare('INSERT INTO destinations (name, unit_code, floor_level, category, is_active) VALUES (?, ?, ?, ?, ?)');
        foreach ($destinations as $dest) {
            if (!is_array($dest) || empty($dest['name'])) continue;
            $dName = substr((string)$dest['name'], 0, 120);
            $dUnit = substr((string)($dest['unit_code'] ?? ''), 0, 20);
            $dFloor = substr((string)($dest['floor_level'] ?? ''), 0, 40);
            $dCat = substr((string)($dest['category'] ?? ''), 0, 60);
            $dAct = !empty($dest['is_active']) ? 1 : 0;
            $chkDest->execute([$dName]);
            $dId = (int)($chkDest->fetchColumn() ?: 0);
            if ($dId > 0) {
                $updDest->execute([$dUnit, $dFloor, $dCat, $dAct, $dId]);
            } else {
                $insDest->execute([$dName, $dUnit ?: null, $dFloor ?: null, $dCat ?: null, $dAct]);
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
        'message'                 => 'Synced ' . count($syncedIds) . ' session(s), ' . count($syncedVehicleIds) . ' vehicle profile(s), and ' . $syncedMediaCount . ' media asset(s) successfully.',
        'synced_ids'              => $syncedIds,
        'synced_vehicle_ids'      => $syncedVehicleIds,
        'synced_media_count'      => $syncedMediaCount,
        'pruned_domain_snapshots' => $prunedDomainSnapshots,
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
