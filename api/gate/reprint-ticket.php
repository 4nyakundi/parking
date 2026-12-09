<?php
/**
 * Mombasa Mall Basement Parking - Ticket Reprint Endpoint
 * Allows guards to reprint thermal ticket upon printer error or paper jam.
 * Logged to audit trail.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/plate_helper.php';
require_once __DIR__ . '/../../includes/printer_service.php';

$user = require_auth(true);
session_write_close();

$raw = file_get_contents('php://input');
$input = json_decode($raw, true) ?? $_POST;

$sessionId = isset($input['session_id']) ? (int)$input['session_id'] : 0;
$ticketId  = trim((string)($input['ticket_id'] ?? ''));

try {
    $db = get_db();

    if ($sessionId > 0) {
        $stmt = $db->prepare('SELECT * FROM parking_sessions WHERE id = ?');
        $stmt->execute([$sessionId]);
    } else {
        $stmt = $db->prepare('SELECT * FROM parking_sessions WHERE ticket_id = ?');
        $stmt->execute([$ticketId]);
    }

    $session = $stmt->fetch();
    if (!$session) {
        echo json_encode(['ok' => false, 'error' => 'Parking record not found.']);
        exit;
    }

    require_once __DIR__.'/../../includes/visit_destinations.php';
    $session=visit_store_decorate($db,[$session])[0];
    // Attempt reprint
    $entryTs = !empty($session['entry_time']) ? strtotime($session['entry_time']) : time();
    $q=$db->prepare('SELECT approved_until FROM parking_extensions WHERE session_id=?');$q->execute([$session['id']]);
    $deadline=max($entryTs+7200,strtotime($q->fetchColumn()?:'1970-01-01'));
    $sessionPayload = [
        'session_id'         => $session['id'],
        'ticket_id'          => $session['ticket_id'],
        'plate_number'       => $session['plate_number'],
        'formatted_plate'    => PlateHelper::format($session['plate_number']),
        'driver_name'        => $session['driver_name'],
        'driver_phone'       => $session['driver_phone'] ?? '',
        'destination'        => $session['destination'],
        'entry_time'         => $session['entry_time'],
        'entry_time_fmt'     => date('H:i:s - d/m/Y', $entryTs),
        'expected_exit_time' => date('Y-m-d H:i:s', $deadline),
        'expected_exit_fmt'  => date('H:i:s - d/m/Y', $deadline),
        'max_hours'          => 2.0,
        'guard_name'         => $user['full_name'],
    ];

    $printResult = PrinterService::printTicket($sessionPayload);
    $newStatus = $printResult['success'] ? 'printed' : 'failed';

    $db->prepare('UPDATE parking_sessions SET print_status = ? WHERE id = ?')
       ->execute([$newStatus, $session['id']]);

    // Audit log
    audit_log($user['id'], 'REPRINT_TICKET', 'parking_sessions', $session['ticket_id'], [
        'old_print_status' => $session['print_status'],
    ], [
        'new_print_status' => $newStatus,
        'reprinted_by'     => $user['full_name'],
    ]);

    echo json_encode([
        'ok'           => $printResult['success'],
        'print_status' => $newStatus,
        'message'      => $printResult['message'],
        'session'      => $sessionPayload,
    ]);
} catch (Throwable $e) {
    error_log('REPRINT TICKET ERROR: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => 'Reprint failure: ' . $e->getMessage()]);
}
