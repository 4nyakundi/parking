<?php
/**
 * Mombasa Mall Basement Parking - Live Gate 1 Entrance Camera Thumbnail Endpoint
 * Strictly serves ONLY active entrance camera captures from the last 15 minutes
 * for arriving drivers selecting their vehicle on the self sign-in carousel.
 * Historical snapshots and non-entrance photos are never exposed.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../config/database.php';
require_once __DIR__ . '/../../includes/r2_storage_service.php';

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($id <= 0) {
    http_response_code(404);
    exit;
}

try {
    $db = get_db();
    $stmt = $db->prepare("
        SELECT snapshot_path
        FROM alpr_detections
        WHERE id = :id
          AND camera = 'entrance'
          AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)
        LIMIT 1
    ");
    $stmt->execute([':id' => $id]);
    $snapPath = trim((string)($stmt->fetchColumn() ?: ''));

    if ($snapPath === '') {
        http_response_code(404);
        exit;
    }

    if (preg_match('#^https?://#i', $snapPath)) {
        header('Location: ' . $snapPath, true, 302);
        header('Cache-Control: private, max-age=120');
        exit;
    }

    $localFile = R2StorageService::resolveLocalSnapshotFile($snapPath);
    if ($localFile === null || !is_file($localFile)) {
        http_response_code(404);
        exit;
    }

    $fileSize = (int)@filesize($localFile);
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=180');

    // If image is large and GD is available, resize on-the-fly to a crisp 380px mobile thumbnail
    if ($fileSize > 85000 && function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $prepared = R2StorageService::prepareImagePayload($localFile, true, 380, 72);
        header('Content-Type: ' . $prepared['content_type']);
        header('Content-Length: ' . strlen($prepared['bytes']));
        echo $prepared['bytes'];
        exit;
    }

    $ext = strtolower(pathinfo($localFile, PATHINFO_EXTENSION));
    $mime = match ($ext) {
        'png'  => 'image/png',
        'webp' => 'image/webp',
        default => 'image/jpeg',
    };
    header('Content-Type: ' . $mime);
    header('Content-Length: ' . $fileSize);
    readfile($localFile);
} catch (Throwable $e) {
    error_log('DRIVER CAMERA IMAGE ERROR: ' . $e->getMessage());
    http_response_code(404);
}
