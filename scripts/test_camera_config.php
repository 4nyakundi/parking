<?php

declare(strict_types=1);

require_once __DIR__ . '/../config/camera_config.php';

$config = lock_parking_camera_config([
    'network' => ['cam_entrance_ip' => '10.0.0.8', 'cam_exit_ip' => '10.0.0.9'],
    'alpr' => [
        'entrance' => ['ip' => '10.0.0.10', 'nvr_channel' => 2],
        'exit' => ['ip' => '10.0.0.11', 'nvr_channel' => 1],
    ],
]);

$assert = static function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$assert($config['alpr']['entrance']['ip'] === '192.168.1.230', 'Entrance IP must remain fixed.');
$assert($config['alpr']['exit']['ip'] === '192.168.1.210', 'Exit IP must remain fixed.');
$assert($config['alpr']['entrance']['nvr_channel'] === 1, 'Entrance must remain on NVR channel 1.');
$assert($config['alpr']['exit']['nvr_channel'] === 2, 'Exit must remain on NVR channel 2.');
$assert(parking_camera_role_from_payload(['camera' => 'entrance'], []) === 'entrance', 'Explicit entrance role failed.');
$assert(parking_camera_role_from_payload(['camera' => 'exit'], []) === 'exit', 'Explicit exit role failed.');
$assert(parking_camera_role_from_payload(['channel' => 1], []) === 'entrance', 'Entrance channel mapping failed.');
$assert(parking_camera_role_from_payload(['channel' => 2], []) === 'exit', 'Exit channel mapping failed.');
$assert(parking_camera_role_from_payload(['Events' => [['Index' => 0]]], []) === 'entrance', 'Entrance event mapping failed.');
$assert(parking_camera_role_from_payload(['Events' => [['Index' => 1]]], []) === 'exit', 'Exit event mapping failed.');
$assert(parking_camera_role_from_payload(['channel' => 2, 'camera' => 'entrance'], []) === null, 'Conflicting camera role was accepted.');
$assert(parking_camera_role_from_payload(['channel' => 3], []) === null, 'Unknown channel was accepted.');
$assert(parking_camera_role_from_payload(['camera' => 'unknown'], []) === null, 'Unknown camera was accepted.');
$assert(parking_camera_role_from_payload([], []) === null, 'Missing camera role was accepted.');
$assert(parking_camera_role_from_payload([], [], ['camera' => 'exit']) === 'exit', 'Query camera exit mapping failed.');
$assert(parking_camera_role_from_payload([], [], ['camera' => 'cam2']) === 'exit', 'Legacy cam2 exit mapping failed.');
$assert(parking_camera_role_from_payload([], [], ['camera' => 'cam1']) === 'entrance', 'Legacy cam1 entrance mapping failed.');
$assert(parking_camera_role_from_payload([], [], [], true) === 'entrance', 'Default entrance fallback failed.');
$assert(parking_camera_role_from_payload([], [], ['camera' => 'unknown'], true) === null, 'Invalid camera must still fail when default fallback is enabled.');

$entranceEndpoints = parking_camera_snapshot_endpoints($config, 'entrance');
$exitEndpoints = parking_camera_snapshot_endpoints($config, 'exit');
$assert($entranceEndpoints[0]['url'] === 'http://192.168.1.230/cgi-bin/snapshot.cgi?channel=1', 'Entrance direct snapshot URL mismatch.');
$assert($exitEndpoints[0]['url'] === 'http://192.168.1.210/cgi-bin/snapshot.cgi?channel=1', 'Exit direct snapshot URL mismatch.');
$assert($entranceEndpoints[1]['url'] === 'https://192.168.1.3/cgi-bin/snapshot.cgi?channel=1', 'Entrance NVR snapshot URL mismatch.');
$assert($exitEndpoints[1]['url'] === 'https://192.168.1.3/cgi-bin/snapshot.cgi?channel=2', 'Exit NVR snapshot URL mismatch.');

echo "PASS: camera role mapping and locked configuration\n";
