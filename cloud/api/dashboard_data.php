<?php
/**
 * Mombasa Mall Basement Parking - Cloud Live Telemetry JSON Endpoint
 * Powers automatic live KPI & heartbeat refresh for the Executive Cloud Dashboard.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

require_once __DIR__ . '/../../includes/management_auth.php';
require_once __DIR__ . '/../includes/cloud_metrics.php';

security_require_cloud(true);
session_write_close();

try {
    $cfg = require __DIR__ . '/../config.cloud.php';
    $pdo = security_cloud_db();
    $range = (string)($_GET['range'] ?? 'today');
    $data = cloud_collect_dashboard_data($pdo, $cfg, $range);

    echo json_encode([
        'ok'           => true,
        'generated_at' => $data['generated_at'],
        'status'       => $data['status'],
        'edge'         => [
            'online'         => $data['edge']['online'],
            'host'           => $data['edge']['host'],
            'ip'             => $data['edge']['ip'],
            'last_synced_at' => $data['edge']['last_synced_at'],
            'age_text'       => $data['edge']['age_text'],
        ],
        'kpis'         => $data['kpis'],
        'alerts'       => $data['alerts'],
        'data_source'  => $data['data_source'],
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    error_log('CLOUD DASHBOARD DATA ERROR: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Telemetry snapshot unavailable.']);
}
