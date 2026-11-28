<?php
/** One-shot recovery for missed exit-camera events; schedule every 10 minutes. */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    echo "CLI execution only.\n";
    exit;
}

date_default_timezone_set('Africa/Nairobi');

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/plate_helper.php';
require_once __DIR__ . '/../includes/exit_reconciliation.php';

try {
    $result = reconcile_overdue_exit_detections(get_db());
    echo '[' . date('Y-m-d H:i:s') . '] Exit reconciliation completed: '
        . (int)$result['completed'] . ' visit(s) closed, '
        . (int)$result['restricted'] . " restricted visit(s) left for supervisor review.\n";
} catch (Throwable $e) {
    error_log('EXIT RECONCILIATION WORKER ERROR: ' . $e->getMessage());
    fwrite(STDERR, 'EXIT RECONCILIATION WORKER ERROR: ' . $e->getMessage() . "\n");
    exit(1);
}