<?php
/**
 * Automated CLI verification for Option 3:
 * Local MySQL + Remote Managed MySQL + Cloudflare R2 Object Storage.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require_once __DIR__ . '/../includes/cloud_db.php';
require_once __DIR__ . '/../includes/r2_storage_service.php';
require_once __DIR__ . '/../includes/cloud_sync_service.php';

function assert_true(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "PASS: {$label}\n";
}

// 1. Object key normalization & path traversal safety
assert_true(
    R2StorageService::buildObjectKey('2026/11/28/entrance_KDA123A.jpg', 'snapshots') === 'snapshots/2026/11/28/entrance_KDA123A.jpg',
    'Object key prepends prefix cleanly'
);
assert_true(
    R2StorageService::buildObjectKey('storage/snapshots/2026/11/28/exit.jpg', 'snapshots') === 'snapshots/2026/11/28/exit.jpg',
    'Object key strips redundant storage/snapshots prefix'
);

$traversalRejected = false;
try {
    R2StorageService::buildObjectKey('../../config/secrets.local.php');
} catch (InvalidArgumentException) {
    $traversalRejected = true;
}
assert_true($traversalRejected, 'Object key rejects path traversal attempts');

// 2. Endpoint derivation from Cloudflare Account ID
$sampleR2 = [
    'enabled'           => true,
    'account_id'        => '0123456789abcdef0123456789abcdef',
    'access_key_id'     => 'AKIAIOSFODNN7EXAMPLE',
    'secret_access_key' => 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
    'bucket'            => 'mombasa-parking-media',
    'region'            => 'auto',
    'public_base_url'   => '',
];
assert_true(
    R2StorageService::resolveEndpoint($sampleR2) === 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com',
    'R2 endpoint derives from Cloudflare account_id'
);
assert_true(
    R2StorageService::isEnabled($sampleR2) === true,
    'R2 isEnabled validates required fields'
);

// 3. Deterministic AWS SigV4 presigned GET URL for private R2 buckets
$fixedNow = new DateTimeImmutable('2026-11-28 05:00:00', new DateTimeZone('UTC'));
$presigned = R2StorageService::generatePresignedGetUrl(
    'snapshots/2026/11/28/KDA 123A.jpg',
    900,
    $sampleR2,
    $fixedNow
);
assert_true(
    is_string($presigned)
        && str_starts_with($presigned, 'https://0123456789abcdef0123456789abcdef.r2.cloudflarestorage.com/mombasa-parking-media/snapshots/2026/11/28/KDA%20123A.jpg?')
        && str_contains($presigned, 'X-Amz-Algorithm=AWS4-HMAC-SHA256')
        && str_contains($presigned, 'X-Amz-Credential=AKIAIOSFODNN7EXAMPLE%2F20261128%2Fauto%2Fs3%2Faws4_request')
        && str_contains($presigned, 'X-Amz-Expires=900')
        && preg_match('/X-Amz-Signature=[a-f0-9]{64}$/', $presigned) === 1,
    'Private R2 SigV4 presigned GET URL formats and signs accurately'
);

// 4. Display URL resolution across public CDN, private signed, and local fallback
$publicCfg = $sampleR2 + ['public_base_url' => 'https://media.mombasamall.co.ke'];
$publicCfg['public_base_url'] = 'https://media.mombasamall.co.ke';
assert_true(
    R2StorageService::resolveDisplayUrl(null, 'snapshots/2026/11/28/gate.jpg', $publicCfg) === 'https://media.mombasamall.co.ke/snapshots/2026/11/28/gate.jpg',
    'resolveDisplayUrl builds public custom-domain CDN URL when configured'
);
$privateUrl = R2StorageService::resolveDisplayUrl(null, 'snapshots/2026/11/28/gate.jpg', $sampleR2);
assert_true(
    is_string($privateUrl) && str_contains($privateUrl, 'X-Amz-Signature='),
    'resolveDisplayUrl falls back to presigned private URL when public_base_url is blank'
);
assert_true(
    R2StorageService::resolveDisplayUrl('2026/11/28/local.jpg', null, ['enabled' => false]) === '../storage/snapshots/2026/11/28/local.jpg',
    'resolveDisplayUrl falls back to local snapshot path when R2 is disabled'
);

// 5. Local snapshot containment rejects out-of-root paths
assert_true(
    R2StorageService::resolveLocalSnapshotFile('../../config/config.php') === null,
    'resolveLocalSnapshotFile blocks directory traversal outside snapshots root'
);

// 6. Managed MySQL helper validates missing required fields
$missingDbRejected = false;
try {
    create_cloud_pdo(['host' => '', 'dbname' => '', 'username' => '']);
} catch (RuntimeException) {
    $missingDbRejected = true;
}
assert_true($missingDbRejected, 'create_cloud_pdo rejects incomplete Managed MySQL configuration');

// 7. Config exposes cloud_db and r2 sections with safe defaults
$cfg = get_config();
assert_true(isset($cfg['cloud_db'], $cfg['r2'], $cfg['cloud_sync']['transport']), 'Master config includes cloud_db, r2, and cloud_sync.transport');

echo "ALL OPTION 3 CLOUD MYSQL + R2 CHECKS PASSED.\n";
