<?php
/**
 * Mombasa Mall Basement Parking - Incidents, Crisis & Follow-ups Management API
 * Bi-directional operational relay between Admin/Supervisor and Guard terminals.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/admin_actions.php';
require_once __DIR__ . '/../../includes/events.php';
require_once __DIR__ . '/../../includes/vehicle_restrictions.php';

// Requires supervisor or admin privilege
$user = require_auth(true);
$db = get_db();

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: '{}', true) ?: $_POST;
$action = (string)($_GET['action'] ?? $input['action'] ?? 'list');

admin_require_mutation($action, [
    'create_incident',
    'resolve',
    'extend_time',
    'blacklist',
    'unblacklist',
    'crisis_broadcast',
    'clear_crisis'
]);
session_write_close();

function incident_audit(PDO $db, array $user, string $action, string $entity, string $id, array $data): void
{
    $stmt = $db->prepare('INSERT INTO audit_log(user_id, action, entity, entity_id, new_value, ip, created_at) VALUES(?, ?, ?, ?, ?, ?, NOW())');
    $stmt->execute([
        $user['id'],
        $action,
        $entity,
        $id,
        json_encode($data, JSON_UNESCAPED_UNICODE),
        substr($_SERVER['REMOTE_ADDR'] ?? 'CLI', 0, 45)
    ]);
}

try {
    if ($action === 'list') {
        // 1. All incidents and follow-up actions
        $stmt = $db->query("
            SELECT a.id, a.session_id, a.action_type, a.notes, a.created_at,
                   a.resolved_at, u.full_name AS reported_by, r.full_name AS resolved_by,
                   approver.full_name AS authorized_by,
                   s.ticket_id, s.plate_number, s.driver_name, s.driver_phone, s.status AS session_status,
                   s.entry_time, s.exit_time
            FROM parking_actions a
            LEFT JOIN users u ON u.id = a.user_id
            LEFT JOIN users r ON r.id = a.resolved_by
            LEFT JOIN users approver ON approver.id = a.authorized_by
            LEFT JOIN parking_sessions s ON s.id = a.session_id
            ORDER BY a.id DESC
            LIMIT 150
        ");
        $incidents = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Fetch resolution notes from audit_log for resolved actions
        $resStmt = $db->query("
            SELECT entity_id, new_value FROM audit_log
            WHERE action IN ('PARKING_RESOLVE_ACTION', 'INCIDENT_RESOLVE')
            ORDER BY id DESC LIMIT 200
        ");
        $outcomes = [];
        while ($row = $resStmt->fetch(PDO::FETCH_ASSOC)) {
            $details = json_decode($row['new_value'] ?: '{}', true);
            if (isset($details['action_id']) && !isset($outcomes[$details['action_id']])) {
                $outcomes[$details['action_id']] = $details['resolution_notes'] ?? null;
            }
        }
        foreach ($incidents as &$inc) {
            $inc['resolution_notes'] = $outcomes[$inc['id']] ?? null;
        }
        unset($inc);

        // 2. Active extensions
        $extStmt = $db->query("
            SELECT e.session_id, e.approved_until, e.reason, e.updated_at,
                   u.full_name AS approved_by,
                   s.ticket_id, s.plate_number, s.driver_name, s.entry_time
            FROM parking_extensions e
            JOIN parking_sessions s ON s.id = e.session_id AND s.status = 'ACTIVE'
            LEFT JOIN users u ON u.id = e.approved_by
            ORDER BY e.approved_until DESC
        ");
        $extensions = $extStmt->fetchAll(PDO::FETCH_ASSOC);

        // 3. Blacklisted vehicles
        $blStmt = $db->query("
            SELECT id, plate_number, owner_name, phone, driver_name, driver_phone,
                   notes, updated_at
            FROM registered_vehicles
            WHERE category = 'blacklisted' AND is_active = 1
            ORDER BY id DESC
        ");
        $blacklisted = $blStmt->fetchAll(PDO::FETCH_ASSOC);

        // 4. Currently clamped active sessions
        $clampStmt = $db->query("
            SELECT s.id AS session_id, s.ticket_id, s.plate_number, s.driver_name, s.driver_phone,
                   s.entry_time, a.id AS clamp_action_id, a.notes AS clamp_notes, a.created_at AS clamped_at,
                   u.full_name AS clamped_by
            FROM parking_sessions s
            JOIN parking_actions a ON a.session_id = s.id AND a.action_type = 'clamped' AND a.resolved_at IS NULL
            LEFT JOIN users u ON u.id = a.user_id
            WHERE s.status = 'ACTIVE'
        ");
        $clamped = $clampStmt->fetchAll(PDO::FETCH_ASSOC);

        // 5. Active Crisis Alert
        $crisisStmt = $db->query('SELECT value FROM system_settings WHERE `key` = "active_crisis_alert" LIMIT 1');
        $crisisVal = $crisisStmt ? $crisisStmt->fetchColumn() : null;
        $crisisData = $crisisVal ? json_decode((string)$crisisVal, true) : null;
        $crisis = ($crisisData && !empty($crisisData['is_active'])) ? $crisisData : null;

        // 6. KPIs
        $openIncidentsCount = 0;
        foreach ($incidents as $inc) {
            if (empty($inc['resolved_at']) && in_array($inc['action_type'], ['incident', 'clamped', 'security_concern', 'theft_attempt', 'damage'], true)) {
                $openIncidentsCount++;
            }
        }

        echo json_encode([
            'ok' => true,
            'data' => [
                'incidents' => $incidents,
                'extensions' => $extensions,
                'blacklisted' => $blacklisted,
                'clamped' => $clamped,
                'crisis' => $crisis,
                'kpi' => [
                    'open_incidents' => $openIncidentsCount,
                    'clamped_count' => count($clamped),
                    'active_extensions' => count($extensions),
                    'blacklisted_count' => count($blacklisted)
                ]
            ]
        ]);
        exit;
    }

    if ($action === 'create_incident') {
        $sessionId = (int)($input['session_id'] ?? 0);
        $plate = strtoupper(trim((string)($input['plate_number'] ?? '')));
        $type = trim((string)($input['type'] ?? 'incident'));
        $notes = trim((string)($input['notes'] ?? ''));

        if ($notes === '' || mb_strlen($notes) > 4000) {
            throw new InvalidArgumentException('Enter incident details up to 4,000 characters.');
        }

        $allowedTypes = ['incident', 'clamped', 'follow_up', 'security_concern', 'damage', 'theft_attempt', 'overstay'];
        if (!in_array($type, $allowedTypes, true)) {
            $type = 'incident';
        }

        // Try to bind to active session if not provided
        $session = null;
        if ($sessionId > 0) {
            $sStmt = $db->prepare('SELECT * FROM parking_sessions WHERE id = ?');
            $sStmt->execute([$sessionId]);
            $session = $sStmt->fetch(PDO::FETCH_ASSOC);
        } elseif ($plate !== '') {
            $cleanPlate = preg_replace('/[^A-Za-z0-9]/', '', $plate);
            $sStmt = $db->prepare("SELECT * FROM parking_sessions WHERE REPLACE(plate_number, ' ', '') = ? AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1");
            $sStmt->execute([$cleanPlate]);
            $session = $sStmt->fetch(PDO::FETCH_ASSOC);
            if ($session) {
                $sessionId = (int)$session['id'];
            }
        }

        if ($type === 'clamped' && (!$session || $session['status'] !== 'ACTIVE')) {
            throw new InvalidArgumentException('Only a parked vehicle inside the basement can be clamped.');
        }

        $db->beginTransaction();
        try {
            $insStmt = $db->prepare('
                INSERT INTO parking_actions(session_id, user_id, action_type, notes, authorized_by, created_at)
                VALUES(?, ?, ?, ?, ?, NOW())
            ');
            $insStmt->execute([
                $sessionId,
                $user['id'],
                $type,
                $notes,
                $user['id']
            ]);
            $actionId = (int)$db->lastInsertId();

            incident_audit($db, $user, 'INCIDENT_CREATE', 'parking_actions', (string)$actionId, [
                'session_id' => $sessionId,
                'plate_number' => $session['plate_number'] ?? $plate,
                'type' => $type,
                'notes' => $notes
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        fire_event('incident_reported', [
            'action_id' => $actionId,
            'session_id' => $sessionId,
            'ticket_id' => $session['ticket_id'] ?? null,
            'plate_number' => $session['plate_number'] ?? $plate,
            'action_type' => $type,
            'notes' => $notes,
            'reported_by' => $user['full_name'] ?? 'Supervisor',
            'created_at' => date('Y-m-d H:i:s')
        ]);

        echo json_encode(['ok' => true, 'message' => 'Incident reported successfully.', 'action_id' => $actionId]);
        exit;
    }

    if ($action === 'resolve') {
        $actionId = (int)($input['action_id'] ?? 0);
        $notes = trim((string)($input['resolution_notes'] ?? ''));

        if ($actionId <= 0) {
            throw new InvalidArgumentException('Invalid action ID.');
        }

        $db->beginTransaction();
        try {
            $q = $db->prepare('SELECT * FROM parking_actions WHERE id = ? AND resolved_at IS NULL FOR UPDATE');
            $q->execute([$actionId]);
            $actionRow = $q->fetch(PDO::FETCH_ASSOC);

            if (!$actionRow) {
                throw new InvalidArgumentException('Action already resolved or not found.');
            }

            $uStmt = $db->prepare('UPDATE parking_actions SET resolved_at = NOW(), resolved_by = ? WHERE id = ?');
            $uStmt->execute([$user['id'], $actionId]);

            // If clamped, insert clamp_released record
            if ($actionRow['action_type'] === 'clamped') {
                $db->prepare("
                    INSERT INTO parking_actions(session_id, user_id, action_type, notes, authorized_by, resolved_at, resolved_by, created_at)
                    VALUES(?, ?, 'clamp_released', ?, ?, NOW(), ?, NOW())
                ")->execute([
                    $actionRow['session_id'],
                    $user['id'],
                    $notes ?: 'Clamp release authorized by ' . $user['full_name'],
                    $user['id'],
                    $user['id']
                ]);
            }

            // Fetch session info for event and audit
            $session = null;
            if ($actionRow['session_id'] > 0) {
                $sStmt = $db->prepare('SELECT ticket_id, plate_number FROM parking_sessions WHERE id = ?');
                $sStmt->execute([$actionRow['session_id']]);
                $session = $sStmt->fetch(PDO::FETCH_ASSOC);
            }

            incident_audit($db, $user, 'INCIDENT_RESOLVE', 'parking_actions', (string)$actionId, [
                'action_id' => $actionId,
                'action_type' => $actionRow['action_type'],
                'resolution_notes' => $notes,
                'plate_number' => $session['plate_number'] ?? ''
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        fire_event('incident_resolved', [
            'action_id' => $actionId,
            'session_id' => $actionRow['session_id'],
            'ticket_id' => $session['ticket_id'] ?? null,
            'plate_number' => $session['plate_number'] ?? '',
            'action_type' => $actionRow['action_type'],
            'resolution_notes' => $notes,
            'resolved_by' => $user['full_name'] ?? 'Supervisor',
            'resolved_at' => date('Y-m-d H:i:s')
        ]);

        echo json_encode(['ok' => true, 'message' => 'Incident resolved successfully.']);
        exit;
    }

    if ($action === 'extend_time') {
        $sessionId = (int)($input['session_id'] ?? 0);
        $plate = strtoupper(trim((string)($input['plate_number'] ?? '')));
        $mins = filter_var($input['minutes'] ?? null, FILTER_VALIDATE_INT);
        $reason = trim((string)($input['reason'] ?? ''));

        if ($mins === false || $mins < 1 || $mins > 1440) {
            throw new InvalidArgumentException('Use an extension duration between 1 and 1,440 minutes.');
        }
        if ($reason === '' || mb_strlen($reason) > 4000) {
            throw new InvalidArgumentException('Approval reason is required (up to 4,000 characters).');
        }

        $db->beginTransaction();
        try {
            $session = null;
            if ($sessionId > 0) {
                $q = $db->prepare('SELECT * FROM parking_sessions WHERE id = ? AND status = "ACTIVE" FOR UPDATE');
                $q->execute([$sessionId]);
                $session = $q->fetch(PDO::FETCH_ASSOC);
            } elseif ($plate !== '') {
                $cleanPlate = preg_replace('/[^A-Za-z0-9]/', '', $plate);
                $q = $db->prepare("SELECT * FROM parking_sessions WHERE REPLACE(plate_number, ' ', '') = ? AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1 FOR UPDATE");
                $q->execute([$cleanPlate]);
                $session = $q->fetch(PDO::FETCH_ASSOC);
                if ($session) $sessionId = (int)$session['id'];
            }

            if (!$session) {
                throw new InvalidArgumentException('Active parking session not found for this vehicle.');
            }

            $extQ = $db->prepare('SELECT approved_until FROM parking_extensions WHERE session_id = ?');
            $extQ->execute([$sessionId]);
            $existingApproved = $extQ->fetchColumn();

            $base = max(strtotime($session['entry_time']) + 7200, strtotime($existingApproved ?: '1970-01-01'), time());
            $until = date('Y-m-d H:i:s', $base + ($mins * 60));

            $db->prepare('
                INSERT INTO parking_extensions(session_id, approved_until, approved_by, reason, updated_at)
                VALUES(?, ?, ?, ?, NOW())
                ON DUPLICATE KEY UPDATE approved_until = VALUES(approved_until), approved_by = VALUES(approved_by), reason = VALUES(reason), updated_at = NOW()
            ')->execute([$sessionId, $until, $user['id'], $reason]);

            // Also record in parking_actions as an audit trace
            $db->prepare('
                INSERT INTO parking_actions(session_id, user_id, action_type, notes, authorized_by, resolved_at, resolved_by, created_at)
                VALUES(?, ?, "time_extended", ?, ?, NOW(), ?, NOW())
            ')->execute([
                $sessionId,
                $user['id'],
                "Extended by {$mins} mins until {$until}. Reason: {$reason}",
                $user['id'],
                $user['id']
            ]);

            incident_audit($db, $user, 'PARKING_EXTEND', 'parking_sessions', $session['ticket_id'], [
                'session_id' => $sessionId,
                'plate_number' => $session['plate_number'],
                'minutes' => $mins,
                'approved_until' => $until,
                'reason' => $reason
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        fire_event('vehicle_extended', [
            'session_id' => $sessionId,
            'ticket_id' => $session['ticket_id'],
            'plate_number' => $session['plate_number'],
            'minutes' => $mins,
            'approved_until' => $until,
            'reason' => $reason,
            'extended_by' => $user['full_name'] ?? 'Supervisor',
            'created_at' => date('Y-m-d H:i:s')
        ]);

        echo json_encode([
            'ok' => true,
            'message' => "Approved {$mins} minutes extension until {$until}.",
            'approved_until' => $until
        ]);
        exit;
    }

    if ($action === 'blacklist') {
        $plate = strtoupper(trim((string)($input['plate_number'] ?? '')));
        $reason = trim((string)($input['reason'] ?? ''));
        $name = trim((string)($input['driver_name'] ?? ''));
        $phone = trim((string)($input['driver_phone'] ?? ''));

        if ($plate === '' || mb_strlen($plate) < 2) {
            throw new InvalidArgumentException('A valid plate number or subject identifier is required.');
        }
        if ($reason === '' || mb_strlen($reason) > 4000) {
            throw new InvalidArgumentException('A blacklist reason is required (up to 4,000 characters).');
        }

        $db->beginTransaction();
        try {
            $regStmt = $db->prepare('SELECT id, notes FROM registered_vehicles WHERE plate_number = ? FOR UPDATE');
            $regStmt->execute([$plate]);
            $existing = $regStmt->fetch(PDO::FETCH_ASSOC);

            $noteTag = '[FLAGGED/BLACKLIST ' . date('Y-m-d H:i:s') . ' by ' . ($user['full_name'] ?? 'Admin') . '] ' . $reason;

            if ($existing) {
                $db->prepare("UPDATE registered_vehicles SET category = 'blacklisted', is_active = 1, notes = ? WHERE id = ?")
                   ->execute([trim(($existing['notes'] ?? '') . "\n" . $noteTag), $existing['id']]);
            } else {
                $db->prepare("INSERT INTO registered_vehicles(plate_number, owner_name, phone, driver_name, driver_phone, category, notes, is_active) VALUES(?, ?, ?, ?, ?, 'blacklisted', ?, 1)")
                   ->execute([$plate, $name, $phone, $name, $phone, $noteTag]);
            }

            // Check if active session exists to attach parking_action
            $cleanPlate = preg_replace('/[^A-Za-z0-9]/', '', $plate);
            $sStmt = $db->prepare("SELECT id, ticket_id FROM parking_sessions WHERE REPLACE(plate_number, ' ', '') = ? AND status = 'ACTIVE' ORDER BY id DESC LIMIT 1");
            $sStmt->execute([$cleanPlate]);
            $activeSession = $sStmt->fetch(PDO::FETCH_ASSOC);
            $sessionId = $activeSession ? (int)$activeSession['id'] : 0;

            if ($sessionId > 0) {
                $db->prepare("
                    INSERT INTO parking_actions(session_id, user_id, action_type, notes, authorized_by, resolved_at, resolved_by, created_at)
                    VALUES(?, ?, 'blacklisted', ?, ?, NOW(), ?, NOW())
                ")->execute([$sessionId, $user['id'], $reason, $user['id'], $user['id']]);
            }

            incident_audit($db, $user, 'VEHICLE_BLACKLIST', 'registered_vehicles', $plate, [
                'plate_number' => $plate,
                'reason' => $reason,
                'session_id' => $sessionId
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        fire_event('vehicle_blacklisted', [
            'plate_number' => $plate,
            'reason' => $reason,
            'blacklisted_by' => $user['full_name'] ?? 'Supervisor',
            'session_id' => $sessionId,
            'created_at' => date('Y-m-d H:i:s')
        ]);

        echo json_encode([
            'ok' => true,
            'message' => "Vehicle / Subject {$plate} successfully flagged to Blacklist."
        ]);
        exit;
    }

    if ($action === 'unblacklist') {
        $plate = strtoupper(trim((string)($input['plate_number'] ?? '')));
        $reason = trim((string)($input['reason'] ?? 'Lifted by supervisor'));

        if ($plate === '') {
            throw new InvalidArgumentException('Plate number is required.');
        }

        $db->beginTransaction();
        try {
            $regStmt = $db->prepare('SELECT id, notes FROM registered_vehicles WHERE plate_number = ? FOR UPDATE');
            $regStmt->execute([$plate]);
            $existing = $regStmt->fetch(PDO::FETCH_ASSOC);

            if (!$existing) {
                throw new InvalidArgumentException('Vehicle not found in registry.');
            }

            $unflagTag = '[FLAG LIFTED ' . date('Y-m-d H:i:s') . ' by ' . ($user['full_name'] ?? 'Admin') . '] ' . $reason;
            $db->prepare("UPDATE registered_vehicles SET category = 'standard', notes = ? WHERE id = ?")
               ->execute([trim(($existing['notes'] ?? '') . "\n" . $unflagTag), $existing['id']]);

            incident_audit($db, $user, 'VEHICLE_UNBLACKLIST', 'registered_vehicles', $plate, [
                'plate_number' => $plate,
                'reason' => $reason
            ]);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        fire_event('vehicle_unblacklisted', [
            'plate_number' => $plate,
            'reason' => $reason,
            'lifted_by' => $user['full_name'] ?? 'Supervisor',
            'created_at' => date('Y-m-d H:i:s')
        ]);

        echo json_encode(['ok' => true, 'message' => "Blacklist restriction lifted for {$plate}."]);
        exit;
    }

    if ($action === 'crisis_broadcast') {
        $message = trim((string)($input['message'] ?? ''));
        $severity = strtoupper(trim((string)($input['severity'] ?? 'CRITICAL')));

        if ($message === '' || mb_strlen($message) > 500) {
            throw new InvalidArgumentException('Crisis broadcast message is required (up to 500 characters).');
        }

        $validSeverities = ['CRITICAL', 'WARNING', 'EVACUATION', 'LOCKDOWN', 'INFO'];
        if (!in_array($severity, $validSeverities, true)) {
            $severity = 'CRITICAL';
        }

        $crisisPayload = [
            'is_active' => true,
            'message' => $message,
            'severity' => $severity,
            'broadcast_by' => $user['full_name'] ?? 'Command Center',
            'timestamp' => date('Y-m-d H:i:s'),
            'epoch' => time()
        ];

        $jsonVal = json_encode($crisisPayload, JSON_UNESCAPED_UNICODE);

        $db->beginTransaction();
        try {
            $db->prepare('
                INSERT INTO system_settings(`key`, `value`, `description`, `updated_at`)
                VALUES("active_crisis_alert", ?, "Live crisis broadcast alert banner across terminals", NOW())
                ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = NOW()
            ')->execute([$jsonVal]);

            incident_audit($db, $user, 'CRISIS_BROADCAST', 'system_settings', 'active_crisis_alert', $crisisPayload);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        fire_event('crisis_alert', $crisisPayload);

        echo json_encode([
            'ok' => true,
            'message' => "Crisis alert [{$severity}] broadcasted to all active guard terminals and dashboards.",
            'crisis' => $crisisPayload
        ]);
        exit;
    }

    if ($action === 'clear_crisis') {
        $clearPayload = [
            'is_active' => false,
            'cleared_by' => $user['full_name'] ?? 'Command Center',
            'cleared_at' => date('Y-m-d H:i:s')
        ];

        $jsonVal = json_encode($clearPayload, JSON_UNESCAPED_UNICODE);

        $db->beginTransaction();
        try {
            $db->prepare('
                INSERT INTO system_settings(`key`, `value`, `description`, `updated_at`)
                VALUES("active_crisis_alert", ?, "Live crisis broadcast alert banner across terminals", NOW())
                ON DUPLICATE KEY UPDATE `value` = VALUES(`value`), `updated_at` = NOW()
            ')->execute([$jsonVal]);

            incident_audit($db, $user, 'CRISIS_CLEARED', 'system_settings', 'active_crisis_alert', $clearPayload);

            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }

        fire_event('crisis_cleared', $clearPayload);

        echo json_encode([
            'ok' => true,
            'message' => 'Crisis alert cleared. Normal operational status restored.'
        ]);
        exit;
    }

    throw new InvalidArgumentException("Unknown action: {$action}");
} catch (Throwable $e) {
    http_response_code($e instanceof DomainException ? 403 : ($e instanceof InvalidArgumentException ? 422 : 500));
    error_log('INCIDENTS API ERROR: ' . $e->getMessage());
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage()
    ]);
}
