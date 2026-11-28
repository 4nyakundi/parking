<?php
/**
 * Shared Entrance & Exit Camera Operations
 * Ensures identical snapshot health logging, plate classification,
 * restriction handling, and session payload formatting for both gates.
 */

declare(strict_types=1);

require_once __DIR__ . '/plate_helper.php';
require_once __DIR__ . '/phone_helper.php';
require_once __DIR__ . '/events.php';
require_once __DIR__ . '/visit_destinations.php';

function gate_camera_record_health(PDO $db, string $camera, string $status, string $message): void
{
    $device = $camera === 'exit' ? 'exit_cam' : 'entrance_cam';
    try {
        $db->prepare('
            INSERT INTO device_health (device, status, last_checked_at, message)
            VALUES (:device, :status, NOW(), :msg)
            ON DUPLICATE KEY UPDATE status = VALUES(status), last_checked_at = NOW(), message = VALUES(message)
        ')->execute([
            ':device' => $device,
            ':status' => $status,
            ':msg'    => substr($message, 0, 255),
        ]);
    } catch (Throwable) {
        // Telemetry logging should never abort gate processing.
    }
}

function gate_camera_has_driver_details(?string $driverName, ?string $driverPhone): bool
{
    $name = strtolower(trim((string)$driverName));
    if ($name === '' || in_array($name, ['visitor', 'visitor driver', 'uncollected driver', 'uncollected visitor', 'unknown'], true)) {
        return false;
    }
    return true;
}

function gate_camera_format_duration(int $minutes): string
{
    $minutes = max(0, $minutes);
    $hrs = intdiv($minutes, 60);
    $mins = $minutes % 60;
    return $hrs > 0 ? "{$hrs}h {$mins}m" : "{$mins} mins";
}

function gate_camera_exit_candidate_payload(PDO $db, array $session, string $cleanPlate, ?string $snapshotPath, array $policy = []): array
{
    $displayPlate = PlateHelper::format($cleanPlate);
    $sessionId = (int)($session['id'] ?? 0);
    if ($sessionId > 0) {
        $decorated = visit_store_decorate($db, [$session]);
        $session = $decorated[0] ?? $session;
    }

    $entryTime = $session['entry_time'] ?? null;
    $entryTs = $entryTime ? strtotime((string)$entryTime) : time();
    $approvedUntilTs = !empty($session['approved_until']) ? strtotime((string)$session['approved_until']) : 0;
    $expectedExitTs = max($entryTs + 7200, $approvedUntilTs);
    $nowTs = time();
    $overdueMinutes = max(0, (int)floor(($nowTs - $expectedExitTs) / 60));
    $isOverstay = $entryTime !== null && $nowTs >= $expectedExitTs;
    $isOverstayHolding = $isOverstay && ($nowTs - $expectedExitTs) >= 8 * 3600;
    $durMins = isset($session['duration_minutes'])
        ? max(0, (int)$session['duration_minutes'])
        : ($entryTime ? max(0, (int)floor(($nowTs - $entryTs) / 60)) : 0);

    return array_merge([
        'is_blacklisted'      => false,
        'is_clamped'          => false,
        'has_incident'        => false,
        'requires_supervisor' => false,
        'blacklist_reason'    => '',
    ], $policy, [
        'session_id'          => $sessionId,
        'ticket_id'           => (string)($session['ticket_id'] ?? ''),
        'plate_number'        => $cleanPlate,
        'formatted_plate'     => $displayPlate,
        'driver_name'         => (string)($session['driver_name'] ?? 'Details not collected'),
        'driver_phone'        => !empty($session['driver_phone']) ? PhoneHelper::formatDisplay((string)$session['driver_phone']) : '',
        'destination'         => (string)($session['destination'] ?? 'Mombasa Mall'),
        'destinations'        => $session['destinations'] ?? (!empty($session['destination']) ? [(string)$session['destination']] : []),
        'entry_time'          => $entryTime,
        'entry_time_display'  => $entryTime ? date('h:i A', $entryTs) : '--',
        'expected_exit_time'  => $entryTime ? date('Y-m-d H:i:s', $expectedExitTs) : null,
        'approved_until'      => $session['approved_until'] ?? null,
        'duration_minutes'    => $durMins,
        'duration_text'       => gate_camera_format_duration($durMins),
        'is_overstay'         => $isOverstay,
        'is_overstay_holding' => $isOverstayHolding,
        'overdue_minutes'     => $overdueMinutes,
        'snapshot_url'        => $snapshotPath ?: ($session['exit_snapshot'] ?? $session['entry_snapshot'] ?? null),
        'time'                => date('H:i:s'),
    ]);
}

function gate_camera_find_recent_prior_exit(PDO $db, string $cleanPlate): ?array
{
    $stmt = $db->prepare('
        SELECT p.id, p.ticket_id, p.exit_time
        FROM parking_sessions p
        WHERE p.plate_number = ?
          AND p.status = "COMPLETED"
          AND p.exit_time >= CURDATE()
          AND NOT EXISTS (
              SELECT 1 FROM alpr_detections ent
              WHERE ent.camera = "entrance"
                AND ent.plate_clean = p.plate_number
                AND ent.created_at > p.exit_time
          )
          AND NOT EXISTS (
              SELECT 1 FROM visitors vis
              WHERE vis.plate_number = p.plate_number
                AND vis.created_at > p.exit_time
          )
        ORDER BY p.exit_time DESC, p.id DESC
        LIMIT 1
    ');
    $stmt->execute([$cleanPlate]);
    $row = $stmt->fetch();
    return $row ?: null;
}

function gate_camera_create_uncollected_exit(
    PDO $db,
    string $cleanPlate,
    string $entryTime,
    string $destination,
    ?string $snapshotPath,
    string $driverName = 'Uncollected Visitor',
    string $driverPhone = '',
    string $note = 'AUTO-EXIT: Vehicle left without collection of details.',
    string $source = 'alpr_camera'
): array {
    $displayPlate = PlateHelper::format($cleanPlate);
    $entryTs = strtotime($entryTime) ?: (time() - 300);
    $nowTs = time();
    $exitTimestamp = date('Y-m-d H:i:s', $nowTs);
    $durationMinutes = max(1, (int)round(($nowTs - $entryTs) / 60));
    $durationText = gate_camera_format_duration($durationMinutes);
    $expectedExitTs = $entryTs + 7200;
    $overdueMinutes = max(0, (int)floor(($nowTs - $expectedExitTs) / 60));
    $isOverstay = $nowTs >= $expectedExitTs;
    $isOverstayHolding = $isOverstay && ($nowTs - $expectedExitTs) >= 8 * 3600;
    $exitMethod = $isOverstayHolding
        ? 'alpr_exit_overstay_hold'
        : ($isOverstay ? 'alpr_exit_overstay' : 'auto_exit_uncollected');

    $ticketId = sprintf('MM-%s-AUTO-%04d', date('Ymd'), random_int(1000, 9999));

    $insSess = $db->prepare('
        INSERT INTO parking_sessions (
            ticket_id, plate_number, driver_name, driver_phone, destination,
            entry_time, exit_time, status, duration_minutes,
            entry_snapshot, exit_snapshot, entry_method, exit_method, notes, synced_to_cloud, created_at
        ) VALUES (
            :ticket_id, :plate, :driver_name, :driver_phone, :dest,
            :entry_time, :exit_time, "COMPLETED", :duration,
            NULL, :exit_snapshot, "alpr", :exit_method, :notes, 0, NOW()
        )
    ');
    $insSess->execute([
        ':ticket_id'     => $ticketId,
        ':plate'         => $cleanPlate,
        ':driver_name'   => $driverName !== '' ? $driverName : 'Uncollected Visitor',
        ':driver_phone'  => $driverPhone,
        ':dest'          => $destination !== '' ? $destination : 'Mombasa Mall',
        ':entry_time'    => $entryTime,
        ':exit_time'     => $exitTimestamp,
        ':duration'      => $durationMinutes,
        ':exit_snapshot' => $snapshotPath,
        ':exit_method'   => $exitMethod,
        ':notes'         => $note,
    ]);
    $sessionId = (int)$db->lastInsertId();

    $eventPayload = [
        'session_id'          => $sessionId,
        'ticket_id'           => $ticketId,
        'plate_number'        => $cleanPlate,
        'formatted_plate'     => $displayPlate,
        'driver_name'         => $driverName !== '' ? $driverName : 'Uncollected Visitor',
        'entry_time'          => $entryTime,
        'entry_time_display'  => date('h:i A', $entryTs),
        'exit_time'           => $exitTimestamp,
        'exit_time_display'   => date('h:i A', $nowTs),
        'duration_minutes'    => $durationMinutes,
        'duration_text'       => $durationText,
        'exit_method'         => $exitMethod,
        'is_overstay'         => $isOverstay,
        'is_overstay_holding' => $isOverstayHolding,
        'overdue_minutes'     => $overdueMinutes,
        'snapshot_url'        => $snapshotPath,
        'source'              => $source,
        'message'             => "Vehicle {$displayPlate} exited without collection of details! Entered: " . date('h:i A', $entryTs) . " | Exited: " . date('h:i A', $nowTs) . " ({$durationText}).",
        'time'                => date('H:i:s', $nowTs),
    ];

    fire_event('exit_without_details', $eventPayload);
    fire_event('session_completed', $eventPayload);

    return [
        'session_id'          => $sessionId,
        'ticket_id'           => $ticketId,
        'entry_time'          => $entryTime,
        'exit_time'           => $exitTimestamp,
        'duration_minutes'    => $durationMinutes,
        'duration_text'       => $durationText,
        'exit_method'         => $exitMethod,
        'is_overstay'         => $isOverstay,
        'is_overstay_holding' => $isOverstayHolding,
        'overdue_minutes'     => $overdueMinutes,
    ];
}
