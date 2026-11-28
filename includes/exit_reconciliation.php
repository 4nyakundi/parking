<?php
declare(strict_types=1);

require_once __DIR__ . '/events.php';
require_once __DIR__ . '/plate_helper.php';
require_once __DIR__ . '/vehicle_restrictions.php';
require_once __DIR__ . '/cloud_sync_service.php';

function reconcile_overdue_exit_detections(PDO $db, bool $syncCloud = true): array
{
    $db->beginTransaction();
    $completed = [];
    $restricted = 0;

    try {
        $stmt = $db->query('
            SELECT d.id AS detection_id, d.plate_clean, d.snapshot_path, d.created_at AS detected_at,
                   s.id AS session_id, s.ticket_id, s.driver_name, s.entry_time,
                   e.approved_until
            FROM alpr_detections d
            JOIN parking_sessions s ON s.id = (
                SELECT MAX(active.id)
                FROM parking_sessions active
                WHERE active.plate_number = d.plate_clean AND active.status = "ACTIVE"
            )
            LEFT JOIN parking_extensions e ON e.session_id = s.id
            WHERE d.camera = "exit"
              AND d.confidence >= 0.85
              AND d.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
              AND s.entry_time <= d.created_at
              AND d.created_at >= GREATEST(TIMESTAMPADD(HOUR, 2, s.entry_time), COALESCE(e.approved_until, s.entry_time))
              AND NOT EXISTS (
                  SELECT 1 FROM alpr_detections newer
                  WHERE newer.plate_clean = d.plate_clean
                    AND newer.id > d.id
                    AND (newer.camera = "entrance" OR newer.confidence >= 0.85)
              )
            ORDER BY d.created_at, d.id
            FOR UPDATE
        ');
        $candidates = $stmt->fetchAll();

        foreach ($candidates as $candidate) {
            $sessionId = (int)$candidate['session_id'];
            $policy = vehicle_exit_policy($db, $candidate['plate_clean'], $sessionId, true);
            if ($policy['requires_supervisor']) {
                $restricted++;
                continue;
            }

            $entryTimestamp = strtotime($candidate['entry_time']);
            $detectedTimestamp = strtotime($candidate['detected_at']);
            $expectedExitTimestamp = max(
                $entryTimestamp + 7200,
                !empty($candidate['approved_until']) ? strtotime($candidate['approved_until']) : 0
            );
            if ($detectedTimestamp < $expectedExitTimestamp) {
                continue;
            }

            $overdueMinutes = max(0, (int)floor(($detectedTimestamp - $expectedExitTimestamp) / 60));
            $isOverstayHolding = ($detectedTimestamp - $expectedExitTimestamp) >= 8 * 3600;
            $durationMinutes = max(0, (int)floor(($detectedTimestamp - $entryTimestamp) / 60));
            $exitMethod = $isOverstayHolding ? 'alpr_exit_overstay_hold' : 'alpr_exit_overstay';
            $note = $isOverstayHolding
                ? "Scheduled ALPR reconciliation recorded exit from overstay holding after {$overdueMinutes} overdue minutes."
                : "Scheduled ALPR reconciliation recorded exit for overstay after {$overdueMinutes} overdue minutes.";

            $update = $db->prepare('
                UPDATE parking_sessions
                SET status = "COMPLETED", exit_time = ?, duration_minutes = ?,
                    exit_snapshot = COALESCE(?, exit_snapshot), exit_method = ?,
                    notes = CONCAT_WS(CHAR(10), NULLIF(notes, ""), ?), synced_to_cloud = 0
                WHERE id = ? AND status = "ACTIVE"
            ');
            $update->execute([
                $candidate['detected_at'],
                $durationMinutes,
                $candidate['snapshot_path'],
                $exitMethod,
                $note,
                $sessionId,
            ]);
            if ($update->rowCount() !== 1) {
                continue;
            }

            $db->prepare('UPDATE visitors SET status = "EXPIRED" WHERE plate_number = ? AND status = "PENDING"')
                ->execute([$candidate['plate_clean']]);
            $db->prepare('UPDATE alpr_detections SET matched_session_id = ? WHERE id = ?')
                ->execute([$sessionId, $candidate['detection_id']]);

            $completed[] = [
                'session_id' => $sessionId,
                'ticket_id' => $candidate['ticket_id'],
                'plate_number' => $candidate['plate_clean'],
                'formatted_plate' => PlateHelper::format($candidate['plate_clean']),
                'entry_time' => $candidate['entry_time'],
                'exit_time' => $candidate['detected_at'],
                'exit_time_display' => date('h:i A', $detectedTimestamp),
                'duration_minutes' => $durationMinutes,
                'duration_text' => intdiv($durationMinutes, 60) > 0
                    ? intdiv($durationMinutes, 60) . 'h ' . ($durationMinutes % 60) . 'm'
                    : $durationMinutes . ' mins',
                'exit_method' => $exitMethod,
                'is_overstay' => true,
                'is_overstay_holding' => $isOverstayHolding,
                'overdue_minutes' => $overdueMinutes,
                'snapshot_url' => $candidate['snapshot_path'],
                'time' => date('H:i:s', $detectedTimestamp),
                'source' => 'scheduled_exit_reconciliation',
            ];
        }

        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        throw $e;
    }

    foreach ($completed as $event) {
        fire_event('session_completed', $event);
        if ($syncCloud) {
            CloudSyncService::syncSession((int)$event['session_id']);
        }
    }

    return ['completed' => count($completed), 'restricted' => $restricted];
}