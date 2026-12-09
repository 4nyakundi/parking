<?php

declare(strict_types=1);

function lock_parking_camera_config(array $config): array
{
    $cameras = [
        'entrance' => ['ip' => '192.168.1.230', 'channel' => 1, 'nvr_channel' => 1],
        'exit'     => ['ip' => '192.168.1.210', 'channel' => 1, 'nvr_channel' => 2],
    ];

    foreach ($cameras as $name => $camera) {
        $cameraConfig = $config['alpr'][$name] ?? [];
        $username = rawurlencode((string)($cameraConfig['username'] ?? ''));
        $password = rawurlencode((string)($cameraConfig['password'] ?? ''));
        $ip = $camera['ip'];
        $channel = $camera['channel'];
        $credentials = $username . ':' . $password . '@';
        $nvrChannel = $camera['nvr_channel'];

        $config['network']['cam_' . $name . '_ip'] = $ip;
        $config['alpr'][$name]['ip'] = $ip;
        $config['alpr'][$name]['nvr_channel'] = $nvrChannel;
        $config['alpr'][$name]['snapshot_url'] = "http://{$ip}/cgi-bin/snapshot.cgi?channel={$channel}";
        $config['alpr'][$name]['event_url'] = "http://{$ip}/cgi-bin/eventManager.cgi?action=attach&codes=[Traffic,TrafficTollGate,PlateDetection,All]";
        $config['alpr'][$name]['rtsp_main'] = "rtsp://{$credentials}{$ip}:554/cam/realmonitor?channel={$channel}&subtype=0";
        $config['alpr'][$name]['rtsp_sub'] = "rtsp://{$credentials}{$ip}:554/cam/realmonitor?channel={$channel}&subtype=1";
        $nvr = $config['alpr']['nvr'] ?? [];
        $nvrCredentials = rawurlencode((string)($nvr['username'] ?? '')) . ':' . rawurlencode((string)($nvr['password'] ?? '')) . '@';
        $nvrIp = (string)($nvr['ip'] ?? '192.168.1.3');
        $nvrChannel = (int)($cameraConfig['nvr_channel'] ?? $camera['nvr_channel']);
        $config['alpr'][$name]['nvr_snapshot_url'] = "https://{$nvrIp}/cgi-bin/snapshot.cgi?channel={$nvrChannel}";
        $config['alpr'][$name]['nvr_rtsp'] = "rtsp://{$nvrCredentials}{$nvrIp}:554/cam/realmonitor?channel={$nvrChannel}&subtype=0";
    }

    return $config;
}

function parking_camera_role_from_payload(array $jsonInput, array $postInput, array $queryInput = [], bool $allowDefaultEntrance = false): ?string
{
    $roles = [];
    $hasAnyRoleField = false;
    foreach ([$jsonInput, $postInput, $queryInput] as $input) {
        if (!array_key_exists('camera', $input)) {
            continue;
        }
        $hasAnyRoleField = true;
        if (!is_string($input['camera'])) {
            return null;
        }
        $camera = strtolower(trim($input['camera']));
        if ($camera === 'cam1') {
            $camera = 'entrance';
        } elseif ($camera === 'cam2') {
            $camera = 'exit';
        }
        if (!in_array($camera, ['entrance', 'exit'], true)) {
            return null;
        }
        $roles[] = $camera;
    }

    foreach ([$jsonInput, $postInput, $queryInput] as $input) {
        if (!array_key_exists('channel', $input)) {
            continue;
        }
        $hasAnyRoleField = true;
        $channel = $input['channel'];
        if (!in_array($channel, [1, 2, '1', '2'], true)) {
            return null;
        }
        $roles[] = (string)$channel === '2' ? 'exit' : 'entrance';
    }

    if (isset($jsonInput['Events'][0]) && is_array($jsonInput['Events'][0])
        && array_key_exists('Index', $jsonInput['Events'][0])) {
        $hasAnyRoleField = true;
        $index = $jsonInput['Events'][0]['Index'];
        if (!in_array($index, [0, 1, '0', '1'], true)) {
            return null;
        }
        $roles[] = (string)$index === '1' ? 'exit' : 'entrance';
    }

    if (!$hasAnyRoleField && $allowDefaultEntrance) {
        return 'entrance';
    }

    if (!$roles || count(array_unique($roles)) !== 1) {
        return null;
    }

    return $roles[0];
}

function parking_camera_snapshot_endpoints(array $config, string $camera): array
{
    $role = $camera === 'exit' ? 'exit' : 'entrance';
    $camConfig = $config['alpr'][$role] ?? [];
    $nvrConfig = $config['alpr']['nvr'] ?? [];

    $camIp = (string)($camConfig['ip'] ?? ($role === 'exit' ? '192.168.1.210' : '192.168.1.230'));
    $camUser = (string)($camConfig['username'] ?? 'admin');
    $camPass = (string)($camConfig['password'] ?? '');
    $directSnapUrl = (string)($camConfig['snapshot_url'] ?? "http://{$camIp}/cgi-bin/snapshot.cgi?channel=1");

    $nvrChannel = (int)($camConfig['nvr_channel'] ?? ($role === 'exit' ? 2 : 1));
    $nvrIp = (string)($nvrConfig['ip'] ?? '192.168.1.3');
    $nvrUser = (string)($nvrConfig['username'] ?? $camUser);
    $nvrPass = (string)($nvrConfig['password'] ?? $camPass);
    $gateLabel = $role === 'exit' ? 'Exit' : 'Entrance';

    $endpoints = [
        [
            'url'    => $directSnapUrl,
            'user'   => $camUser,
            'pass'   => $camPass,
            'source' => "Dahua {$gateLabel} Camera Direct ({$camIp})",
        ],
        [
            'url'    => "https://{$nvrIp}/cgi-bin/snapshot.cgi?channel={$nvrChannel}",
            'user'   => $nvrUser,
            'pass'   => $nvrPass,
            'source' => "Dahua NVR ({$nvrIp} Ch {$nvrChannel})",
        ],
        [
            'url'    => "http://{$nvrIp}/cgi-bin/snapshot.cgi?channel={$nvrChannel}",
            'user'   => $nvrUser,
            'pass'   => $nvrPass,
            'source' => "Dahua NVR HTTP ({$nvrIp} Ch {$nvrChannel})",
        ],
    ];

    foreach (['ip_cctv' => 'CCTV', 'ip_lan' => 'LAN'] as $ipKey => $label) {
        $altIp = trim((string)($nvrConfig[$ipKey] ?? ''));
        if ($altIp !== '' && $altIp !== $nvrIp) {
            $endpoints[] = [
                'url'    => "https://{$altIp}/cgi-bin/snapshot.cgi?channel={$nvrChannel}",
                'user'   => $nvrUser,
                'pass'   => $nvrPass,
                'source' => "Dahua NVR {$label} ({$altIp} Ch {$nvrChannel})",
            ];
            $endpoints[] = [
                'url'    => "http://{$altIp}/cgi-bin/snapshot.cgi?channel={$nvrChannel}",
                'user'   => $nvrUser,
                'pass'   => $nvrPass,
                'source' => "Dahua NVR {$label} HTTP ({$altIp} Ch {$nvrChannel})",
            ];
        }
    }

    return $endpoints;
}

function parking_camera_http_stream_get(string $url, string $user, string $pass, int $timeout, float $connectTimeout = 1.0): array
{
    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? 'http'));
    $host = (string)($parts['host'] ?? '');
    $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));

    if ($scheme === 'https' && !extension_loaded('openssl')) {
        return [
            'code' => 0,
            'body' => '',
            'err'  => 'OpenSSL extension not loaded for HTTPS stream',
        ];
    }

    if ($host !== '') {
        $probeTimeout = max(0.3, min($connectTimeout, (float)$timeout));
        $fp = @fsockopen($host, $port, $errno, $errstr, $probeTimeout);
        if (!$fp) {
            return [
                'code' => 0,
                'body' => '',
                'err'  => $errstr !== '' ? "Connect failed ({$errno}): {$errstr}" : 'Connection failed or timed out',
            ];
        }
        fclose($fp);
    }

    $context = stream_context_create([
        'http' => [
            'method'          => 'GET',
            'protocol_version'=> 1.1,
            'header'          => "Connection: close\r\n",
            'timeout'         => $timeout,
            'ignore_errors'   => true,
        ],
        'ssl' => [
            'verify_peer'      => false,
            'verify_peer_name' => false,
        ],
    ]);

    $body = @file_get_contents($url, false, $context);
    $headers = $http_response_header ?? [];
    $code = 0;
    $wwwAuth = '';
    foreach ($headers as $h) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $h, $m)) {
            $code = (int)$m[1];
        } elseif (stripos($h, 'WWW-Authenticate:') === 0) {
            $wwwAuth = trim(substr($h, 17));
        }
    }

    if ($code === 401 && $wwwAuth !== '' && ($user !== '' || $pass !== '')) {
        $authHeader = '';
        if (stripos($wwwAuth, 'Digest ') === 0) {
            $needed = [];
            foreach (['realm', 'nonce', 'qop', 'opaque', 'algorithm'] as $k) {
                if (preg_match('/' . $k . '="([^"]*)"/i', $wwwAuth, $m) || preg_match('/' . $k . '=([^,\s]+)/i', $wwwAuth, $m)) {
                    $needed[$k] = trim($m[1], '"');
                }
            }
            if (!empty($needed['realm']) && !empty($needed['nonce'])) {
                $uri = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
                $nc = '00000001';
                $cnonce = bin2hex(random_bytes(8));
                $qop = (!empty($needed['qop']) && stripos($needed['qop'], 'auth') !== false) ? 'auth' : '';
                $ha1 = md5("{$user}:{$needed['realm']}:{$pass}");
                $ha2 = md5("GET:{$uri}");
                $resp = $qop !== ''
                    ? md5("{$ha1}:{$needed['nonce']}:{$nc}:{$cnonce}:{$qop}:{$ha2}")
                    : md5("{$ha1}:{$needed['nonce']}:{$ha2}");
                $authHeader = sprintf(
                    'Digest username="%s", realm="%s", nonce="%s", uri="%s", response="%s"',
                    $user,
                    $needed['realm'],
                    $needed['nonce'],
                    $uri,
                    $resp
                );
                if ($qop !== '') {
                    $authHeader .= sprintf(', qop=%s, nc=%s, cnonce="%s"', $qop, $nc, $cnonce);
                }
                if (!empty($needed['opaque'])) {
                    $authHeader .= sprintf(', opaque="%s"', $needed['opaque']);
                }
            }
        } elseif (stripos($wwwAuth, 'Basic') === 0) {
            $authHeader = 'Basic ' . base64_encode("{$user}:{$pass}");
        }

        if ($authHeader !== '') {
            $authCtx = stream_context_create([
                'http' => [
                    'method'           => 'GET',
                    'protocol_version' => 1.1,
                    'header'           => "Authorization: {$authHeader}\r\nConnection: close\r\n",
                    'timeout'          => $timeout,
                    'ignore_errors'    => true,
                ],
                'ssl' => [
                    'verify_peer'      => false,
                    'verify_peer_name' => false,
                ],
            ]);
            $body = @file_get_contents($url, false, $authCtx);
            $headers = $http_response_header ?? [];
            $code = 0;
            foreach ($headers as $h) {
                if (preg_match('#^HTTP/\S+\s+(\d{3})#i', $h, $m)) {
                    $code = (int)$m[1];
                }
            }
        }
    }

    return [
        'code' => $code,
        'body' => is_string($body) ? $body : '',
        'err'  => $code === 0 ? 'Connection failed or timed out' : '',
    ];
}

function parking_camera_fetch_snapshot(array $config, string $camera, int $connectTimeout = 2, int $timeout = 8): array
{
    $role = $camera === 'exit' ? 'exit' : 'entrance';
    $camConfig = $config['alpr'][$role] ?? [];
    $camIp = (string)($camConfig['ip'] ?? ($role === 'exit' ? '192.168.1.210' : '192.168.1.230'));
    $nvrChannel = (int)($camConfig['nvr_channel'] ?? ($role === 'exit' ? 2 : 1));
    $endpoints = parking_camera_snapshot_endpoints($config, $role);

    $startTime = microtime(true);
    $lastErr = 'No configured camera endpoints';
    $useCurl = function_exists('curl_init');

    // Fast concurrent race between Direct Camera and Primary NVR HTTPS via curl_multi:
    // whichever delivers a complete valid JPEG first wins immediately (~600ms via NVR,
    // with up to 8s headroom on direct camera fallback so large 600KB exit frames succeed).
    if ($useCurl && function_exists('curl_multi_init') && count($endpoints) >= 2) {
        $raceEndpoints = array_slice($endpoints, 0, 2);
        $mh = curl_multi_init();
        $handles = [];
        foreach ($raceEndpoints as $idx => $ep) {
            $ch = curl_init($ep['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPAUTH       => CURLAUTH_DIGEST | CURLAUTH_BASIC,
                CURLOPT_USERPWD        => "{$ep['user']}:{$ep['pass']}",
                CURLOPT_CONNECTTIMEOUT => max(2, $connectTimeout),
                CURLOPT_TIMEOUT        => max(6, $timeout),
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            curl_multi_add_handle($mh, $ch);
            $handles[(int)$idx] = ['ch' => $ch, 'ep' => $ep];
        }

        $winner = null;
        $running = null;
        do {
            do {
                $mrc = curl_multi_exec($mh, $running);
            } while ($mrc === CURLM_CALL_MULTI_PERFORM);

            while ($info = curl_multi_info_read($mh)) {
                $doneCh = $info['handle'];
                foreach ($handles as $idx => $item) {
                    if ($item['ch'] !== $doneCh) {
                        continue;
                    }
                    $res = curl_multi_getcontent($doneCh);
                    $code = (int)curl_getinfo($doneCh, CURLINFO_HTTP_CODE);
                    $err = curl_error($doneCh);
                    if ($code === 200 && is_string($res) && strlen($res) > 1000 && str_starts_with($res, "\xFF\xD8\xFF")) {
                        $winner = [
                            'ok'          => true,
                            'binary'      => $res,
                            'source'      => $item['ep']['source'],
                            'latency_ms'  => (int)round((microtime(true) - $startTime) * 1000),
                            'error'       => '',
                            'camera_ip'   => $camIp,
                            'nvr_channel' => $nvrChannel,
                        ];
                        break 2;
                    }
                    $lastErr = "{$item['ep']['source']} [HTTP {$code}]: " . ($err ?: 'No data');
                }
            }

            if ($winner !== null) {
                break;
            }
            if ($running > 0) {
                curl_multi_select($mh, 0.2);
            }
        } while ($running > 0);

        foreach ($handles as $item) {
            curl_multi_remove_handle($mh, $item['ch']);
        }
        curl_multi_close($mh);

        if ($winner !== null) {
            return $winner;
        }
        $endpoints = array_slice($endpoints, 2);
    }

    foreach ($endpoints as $ep) {
        if ($useCurl) {
            $ch = curl_init($ep['url']);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HTTPAUTH       => CURLAUTH_DIGEST | CURLAUTH_BASIC,
                CURLOPT_USERPWD        => "{$ep['user']}:{$ep['pass']}",
                CURLOPT_CONNECTTIMEOUT => max(2, $connectTimeout),
                CURLOPT_TIMEOUT        => max(5, $timeout),
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => false,
                CURLOPT_FOLLOWLOCATION => true,
            ]);
            $res = curl_exec($ch);
            $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err = curl_error($ch);
            unset($ch);
        } else {
            $streamRes = parking_camera_http_stream_get($ep['url'], $ep['user'], $ep['pass'], max(1, $timeout), max(0.5, (float)$connectTimeout));
            $res = $streamRes['body'];
            $code = $streamRes['code'];
            $err = $streamRes['err'];
        }

        if ($code === 200 && is_string($res) && strlen($res) > 1000 && str_starts_with($res, "\xFF\xD8\xFF")) {
            return [
                'ok'          => true,
                'binary'      => $res,
                'source'      => $ep['source'],
                'latency_ms'  => (int)round((microtime(true) - $startTime) * 1000),
                'error'       => '',
                'camera_ip'   => $camIp,
                'nvr_channel' => $nvrChannel,
            ];
        }

        $lastErr = "{$ep['source']} [HTTP {$code}]: " . ($err ?: 'No data');
    }

    return [
        'ok'          => false,
        'binary'      => null,
        'source'      => '',
        'latency_ms'  => (int)round((microtime(true) - $startTime) * 1000),
        'error'       => $lastErr,
        'camera_ip'   => $camIp,
        'nvr_channel' => $nvrChannel,
    ];
}

function parking_camera_save_snapshot(array $config, string $camera, string $plate, string $binaryData, string $prefix = 'cam'): ?string
{
    if ($binaryData === '') {
        return null;
    }
    $role = $camera === 'exit' ? 'exit' : 'entrance';
    $dateFolder = date('Y/m/d');
    $baseDir = rtrim((string)($config['paths']['snapshots'] ?? (__DIR__ . '/../storage/snapshots')), '/\\');
    $fullDir = $baseDir . '/' . $dateFolder;
    if (!is_dir($fullDir) && !@mkdir($fullDir, 0777, true) && !is_dir($fullDir)) {
        return null;
    }
    $cleanPlate = preg_replace('/[^A-Za-z0-9]/', '', strtoupper($plate)) ?: 'LIVE';
    $fileName = sprintf('%s_%s_%s_%s_%s.jpg', $prefix, $role, $cleanPlate, date('His'), substr(md5(uniqid('', true)), 0, 6));
    if (@file_put_contents($fullDir . '/' . $fileName, $binaryData) === false) {
        return null;
    }
    return 'storage/snapshots/' . $dateFolder . '/' . $fileName;
}
