<?php
/**
 * Mombasa Mall Basement Parking - Remote Trigger Sync API
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../includes/management_auth.php';
require_once __DIR__ . '/../../includes/admin_actions.php';
security_require_cloud();
admin_require_mutation('sync', ['sync']);

require_once __DIR__ . '/../../includes/cloud_sync_service.php';

try {
    $config = require __DIR__ . '/../../config/config.php';
    $batchSize = (int)($config['cloud_sync']['batch_size'] ?? 50);
    $result = CloudSyncService::syncPendingBatch($batchSize);
    echo json_encode($result);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok'    => false,
        'error' => 'Sync failed: ' . $e->getMessage(),
    ]);
}
