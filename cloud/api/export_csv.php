<?php
/**
 * Mombasa Mall Basement Parking - Remote Cloud Mirror CSV Export
 */
declare(strict_types=1);

require_once __DIR__ . '/../../includes/management_auth.php';
require_once __DIR__ . '/../includes/cloud_metrics.php';

security_require_cloud();
$pdo = security_cloud_db();

$filter = strtolower(trim((string)($_GET['status'] ?? 'all')));
$range = strtolower(trim((string)($_GET['range'] ?? 'all')));

$hasCloud = cloud_table_exists($pdo, 'cloud_parking_sessions');
$hasMain = cloud_table_exists($pdo, 'parking_sessions');
$table = 'cloud_parking_sessions';
if ($hasCloud && (int)$pdo->query('SELECT COUNT(*) FROM cloud_parking_sessions')->fetchColumn() === 0 && $hasMain) {
    $table = 'parking_sessions';
} elseif (!$hasCloud && $hasMain) {
    $table = 'parking_sessions';
}

$where = [];
if ($filter === 'active') {
    $where[] = "status = 'ACTIVE'";
} elseif ($filter === 'completed') {
    $where[] = "status = 'COMPLETED'";
} elseif ($filter === 'overstay') {
    $where[] = "status = 'ACTIVE' AND TIMESTAMPDIFF(MINUTE, entry_time, NOW()) >= 120";
} elseif ($filter === 'today') {
    $where[] = 'DATE(entry_time) = CURDATE()';
}

if ($range === 'today') {
    $where[] = 'DATE(entry_time) = CURDATE()';
} elseif ($range === '7d') {
    $where[] = 'entry_time >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)';
} elseif ($range === '30d') {
    $where[] = 'entry_time >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)';
}

$sql = "SELECT * FROM `{$table}`";
if ($where) {
    $sql .= ' WHERE ' . implode(' AND ', $where);
}
$sql .= ' ORDER BY id DESC';

$rows = $pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);

$filename = 'mombasa_mall_parking_' . preg_replace('/[^a-z0-9_-]/', '', $filter) . '_' . date('Ymd_His') . '.csv';

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Pragma: no-cache');
header('Expires: 0');

$output = fopen('php://output', 'w');
// UTF-8 BOM for Microsoft Excel
fprintf($output, chr(0xEF) . chr(0xBB) . chr(0xBF));

fputcsv($output, [
    'Ticket ID',
    'Plate Number',
    'Driver Name',
    'Driver Phone',
    'Destination',
    'Entry Time',
    'Exit Time',
    'Stay Duration (Mins)',
    'Status',
    'Entry Method',
    'Exit Method',
    'Notes',
    'Synced At',
]);

foreach ($rows as $r) {
    $dur = $r['duration_minutes'] ?? '';
    if (($dur === '' || $dur === null) && !empty($r['entry_time'])) {
        $endTs = !empty($r['exit_time']) ? strtotime((string)$r['exit_time']) : time();
        $dur = max(0, (int)round(($endTs - strtotime((string)$r['entry_time'])) / 60));
    }
    fputcsv($output, [
        $r['ticket_id'] ?? '',
        cloud_format_plate((string)($r['plate_number'] ?? '')),
        $r['driver_name'] ?? '',
        $r['driver_phone'] ?? '',
        $r['destination'] ?? '',
        $r['entry_time'] ?? '',
        $r['exit_time'] ?? 'Inside Basement',
        $dur,
        $r['status'] ?? '',
        $r['entry_method'] ?? 'alpr',
        $r['exit_method'] ?? '',
        $r['notes'] ?? '',
        $r['synced_at'] ?? '',
    ]);
}

fclose($output);
exit;
