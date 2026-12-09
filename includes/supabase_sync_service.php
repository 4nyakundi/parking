<?php
/**
 * Mombasa Mall Basement Parking — Supabase PostgreSQL Dual-Sync Service
 *
 * Mirrors live parking sessions, registered vehicles, ALPR detections,
 * device telemetry, staff/cloud rosters, destinations, media metadata,
 * and edge heartbeats to Supabase PostgreSQL over HTTPS (PostgREST)
 * simultaneously alongside cPanel MySQL.
 *
 * Designed for strict fault isolation:
 *  - Runs strictly inside background CLI workers (never blocking Apache/gates)
 *  - Transient Supabase network errors never interrupt local XAMPP or cPanel MySQL
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';

class SupabaseSyncService
{
    private const MAX_BATCH_SIZE = 500;
    private const LOCAL_TZ = 'Africa/Nairobi';
    /** @var CurlHandle|null */
    private static ?CurlHandle $sharedCurl = null;

    private static function getCurlHandle(string $url): CurlHandle
    {
        if (self::$sharedCurl === null) {
            self::$sharedCurl = curl_init();
        } else {
            curl_reset(self::$sharedCurl);
        }
        curl_setopt(self::$sharedCurl, CURLOPT_URL, $url);
        curl_setopt(self::$sharedCurl, CURLOPT_IPRESOLVE, CURL_IPRESOLVE_V4);
        return self::$sharedCurl;
    }

    /**
     * @param array<string, mixed>|null $overrideCfg
     * @return array<string, mixed>
     */
    public static function getConfig(?array $overrideCfg = null): array
    {
        if ($overrideCfg !== null) {
            return $overrideCfg;
        }
        $config = get_config();
        return is_array($config['supabase'] ?? null) ? $config['supabase'] : [];
    }

    /**
     * @param array<string, mixed>|null $overrideCfg
     */
    public static function isEnabled(?array $overrideCfg = null): bool
    {
        $cfg = self::getConfig($overrideCfg);
        if (empty($cfg['enabled']) || !function_exists('curl_init')) {
            return false;
        }
        $url = trim((string)($cfg['url'] ?? ''));
        $apiKey = self::resolveApiKey($cfg);
        return $url !== '' && $apiKey !== '';
    }

    /**
     * @param array<string, mixed> $cfg
     */
    private static function resolveApiKey(array $cfg): string
    {
        $serviceRole = trim((string)($cfg['service_role_key'] ?? ''));
        if ($serviceRole !== '') {
            return $serviceRole;
        }
        return trim((string)($cfg['secret_key'] ?? ''));
    }

    /**
     * Convert a local Africa/Nairobi MySQL DATETIME string into an ISO-8601
     * TIMESTAMPTZ string with explicit +03:00 offset for PostgreSQL.
     */
    public static function formatTimestamptz(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $raw = trim((string)$value);
        if ($raw === '' || str_starts_with($raw, '0000-00-00')) {
            return null;
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+\-]\d{2}:\d{2})$/', $raw)) {
            return $raw;
        }
        try {
            $tz = new DateTimeZone(self::LOCAL_TZ);
            $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw, $tz);
            if ($dt === false) {
                $dt = new DateTimeImmutable($raw, $tz);
            }
            return $dt->format(DATE_ATOM);
        } catch (Throwable) {
            return null;
        }
    }

    private static function toBool(mixed $value, bool $default = false): bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null || $value === '') {
            return $default;
        }
        if (is_numeric($value)) {
            return ((int)$value) !== 0;
        }
        return in_array(strtolower(trim((string)$value)), ['1', 'true', 'yes', 'on'], true);
    }

    private static function nullableString(mixed $value, int $maxLen = 0): ?string
    {
        if ($value === null) {
            return null;
        }
        $str = trim((string)$value);
        if ($str === '') {
            return null;
        }
        if ($maxLen > 0) {
            return mb_substr($str, 0, $maxLen);
        }
        return $str;
    }

    /**
     * Deduplicate rows by conflict key (keeping the newest/last occurrence) and
     * upsert into a Supabase table via PostgREST in chunks.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, mixed>|null $overrideCfg
     * @return array{ok: bool, count: int, http_code: int, error: ?string}
     */
    public static function upsertRows(
        string $table,
        array $rows,
        string $onConflict,
        ?int $timeoutOverride = null,
        ?array $overrideCfg = null
    ): array {
        if (!$rows) {
            return ['ok' => true, 'count' => 0, 'http_code' => 200, 'error' => null];
        }
        if (!self::isEnabled($overrideCfg)) {
            return ['ok' => false, 'count' => 0, 'http_code' => 0, 'error' => 'Supabase sync is disabled'];
        }

        // Deduplicate by primary/conflict column so PostgreSQL ON CONFLICT never hits duplicate keys in one batch
        $dedupedMap = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row[$onConflict])) {
                continue;
            }
            $k = (string)$row[$onConflict];
            if ($k === '') {
                continue;
            }
            $dedupedMap[$k] = $row;
        }
        $deduped = array_values($dedupedMap);
        if (!$deduped) {
            return ['ok' => true, 'count' => 0, 'http_code' => 200, 'error' => null];
        }

        $cfg = self::getConfig($overrideCfg);
        $baseUrl = rtrim((string)$cfg['url'], '/');
        $endpoint = $baseUrl . '/rest/v1/' . rawurlencode($table) . '?on_conflict=' . rawurlencode($onConflict);
        $timeout = $timeoutOverride !== null
            ? max(3, min(45, $timeoutOverride))
            : max(5, min(45, (int)($cfg['timeout_seconds'] ?? 12)));

        $totalUpserted = 0;
        $lastCode = 200;
        foreach (array_chunk($deduped, self::MAX_BATCH_SIZE) as $chunk) {
            $res = self::postJson(
                $endpoint,
                $chunk,
                $cfg,
                ['Prefer: resolution=merge-duplicates,return=minimal'],
                $timeout
            );
            $lastCode = $res['http_code'];
            if (!$res['ok']) {
                return [
                    'ok'        => false,
                    'count'     => $totalUpserted,
                    'http_code' => $lastCode,
                    'error'     => $res['error'],
                ];
            }
            $totalUpserted += count($chunk);
        }

        return ['ok' => true, 'count' => $totalUpserted, 'http_code' => $lastCode, 'error' => null];
    }

    /**
     * Insert a single append-only row (e.g. cloud_edge_heartbeats).
     *
     * @param array<string, mixed> $row
     * @param array<string, mixed>|null $overrideCfg
     * @return array{ok: bool, http_code: int, error: ?string}
     */
    public static function insertRow(
        string $table,
        array $row,
        ?int $timeoutOverride = null,
        ?array $overrideCfg = null
    ): array {
        if (!self::isEnabled($overrideCfg)) {
            return ['ok' => false, 'http_code' => 0, 'error' => 'Supabase sync is disabled'];
        }
        $cfg = self::getConfig($overrideCfg);
        $baseUrl = rtrim((string)$cfg['url'], '/');
        $endpoint = $baseUrl . '/rest/v1/' . rawurlencode($table);
        $timeout = $timeoutOverride !== null
            ? max(3, min(45, $timeoutOverride))
            : max(5, min(45, (int)($cfg['timeout_seconds'] ?? 12)));

        return self::postJson($endpoint, $row, $cfg, ['Prefer: return=minimal'], $timeout);
    }

    /**
     * Count exact rows in a Supabase table via PostgREST Content-Range header.
     *
     * @param array<string, mixed>|null $overrideCfg
     * @return array{ok: bool, count: ?int, http_code: int, error: ?string}
     */
    public static function countRows(string $table, ?array $overrideCfg = null): array
    {
        if (!self::isEnabled($overrideCfg)) {
            return ['ok' => false, 'count' => null, 'http_code' => 0, 'error' => 'Supabase sync is disabled'];
        }
        $cfg = self::getConfig($overrideCfg);
        $apiKey = self::resolveApiKey($cfg);
        $baseUrl = rtrim((string)$cfg['url'], '/');
        $endpoint = $baseUrl . '/rest/v1/' . rawurlencode($table) . '?select=*';

        $contentRange = '';
        $ch = self::getCurlHandle($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 12,
            CURLOPT_CONNECTTIMEOUT => 6,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => [
                'apikey: ' . $apiKey,
                'Authorization: Bearer ' . $apiKey,
                'Prefer: count=exact',
                'Range: 0-0',
            ],
            CURLOPT_HEADERFUNCTION => static function ($curl, string $header) use (&$contentRange): int {
                if (stripos($header, 'content-range:') === 0) {
                    $contentRange = trim(substr($header, strlen('content-range:')));
                }
                return strlen($header);
            },
        ]);
        $body = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($httpCode < 200 || $httpCode >= 300) {
            return [
                'ok'        => false,
                'count'     => null,
                'http_code' => $httpCode,
                'error'     => $curlErr !== '' ? $curlErr : trim((string)$body),
            ];
        }

        $count = null;
        if (preg_match('#/(\d+)$#', $contentRange, $m)) {
            $count = (int)$m[1];
        }
        return ['ok' => true, 'count' => $count, 'http_code' => $httpCode, 'error' => null];
    }

    /**
     * Synchronize a full or delta batch of parking records to Supabase PostgreSQL.
     *
     * @param array<int, array<string, mixed>> $sessions
     * @param array<int, array<string, mixed>> $vehicles
     * @param array<int, array<string, mixed>> $deviceHealth
     * @param array<int, array<string, mixed>> $alprDetections
     * @param array<int, array<string, mixed>> $mediaAssets
     * @param array<int, array<string, mixed>> $staffUsers
     * @param array<int, array<string, mixed>> $cloudUsers
     * @param array<int, array<string, mixed>> $destinations
     * @return array{ok: bool, counts: array<string, int>, errors: array<int, string>}
     */
    public static function syncBatch(
        array $sessions = [],
        array $vehicles = [],
        array $deviceHealth = [],
        array $alprDetections = [],
        array $mediaAssets = [],
        array $staffUsers = [],
        array $cloudUsers = [],
        array $destinations = [],
        bool $heartbeat = false,
        ?int $timeoutOverride = null,
        string $sourceMode = 'dual_sync'
    ): array {
        if (!self::isEnabled()) {
            return ['ok' => false, 'counts' => [], 'errors' => ['Supabase mirror is disabled']];
        }

        $nowIso = (new DateTimeImmutable('now', new DateTimeZone(self::LOCAL_TZ)))->format(DATE_ATOM);
        $counts = [
            'sessions'        => 0,
            'vehicles'        => 0,
            'alpr_detections' => 0,
            'device_health'   => 0,
            'staff_users'     => 0,
            'cloud_users'     => 0,
            'destinations'    => 0,
            'media_assets'    => 0,
        ];
        $errors = [];

        // 1. Parking Sessions
        if ($sessions) {
            $mapped = [];
            foreach ($sessions as $s) {
                if (!is_array($s) || empty($s['ticket_id'])) {
                    continue;
                }
                $entryIso = self::formatTimestamptz($s['entry_time'] ?? null) ?? $nowIso;
                $exitIso = self::formatTimestamptz($s['exit_time'] ?? null);
                $duration = isset($s['duration_minutes']) && is_numeric($s['duration_minutes']) && (int)$s['duration_minutes'] > 0
                    ? (int)$s['duration_minutes']
                    : ($exitIso !== null && !empty($s['entry_time']) && !empty($s['exit_time'])
                        ? max(0, (int)round((strtotime((string)$s['exit_time']) - strtotime((string)$s['entry_time'])) / 60))
                        : null);
                $mapped[] = [
                    'ticket_id'          => substr(trim((string)$s['ticket_id']), 0, 64),
                    'edge_session_id'    => isset($s['id']) && is_numeric($s['id']) ? (int)$s['id'] : null,
                    'plate_number'       => strtoupper(trim((string)($s['plate_number'] ?? 'UNKNOWN'))),
                    'driver_name'        => trim((string)($s['driver_name'] ?? '')) !== '' ? mb_substr(trim((string)$s['driver_name']), 0, 120) : 'Unknown Driver',
                    'driver_phone'       => mb_substr(trim((string)($s['driver_phone'] ?? '')), 0, 32),
                    'destination'        => mb_substr(trim((string)($s['destination'] ?? '')), 0, 120),
                    'entry_time'         => $entryIso,
                    'exit_time'          => $exitIso,
                    'status'             => strtoupper(trim((string)($s['status'] ?? 'ACTIVE'))) ?: 'ACTIVE',
                    'duration_minutes'   => $duration,
                    'entry_snapshot_url' => self::nullableString($s['entry_snapshot_url'] ?? null, 512),
                    'exit_snapshot_url'  => self::nullableString($s['exit_snapshot_url'] ?? null, 512),
                    'entry_snapshot_key' => self::nullableString($s['entry_snapshot_key'] ?? null, 255),
                    'exit_snapshot_key'  => self::nullableString($s['exit_snapshot_key'] ?? null, 255),
                    'entry_method'       => self::nullableString($s['entry_method'] ?? 'self_signin', 40) ?? 'self_signin',
                    'exit_method'        => self::nullableString($s['exit_method'] ?? null, 40),
                    'notes'              => self::nullableString($s['notes'] ?? null, 1000),
                    'synced_at'          => $nowIso,
                ];
            }
            if ($mapped) {
                $res = self::upsertRows('cloud_parking_sessions', $mapped, 'ticket_id', $timeoutOverride);
                $counts['sessions'] = $res['count'];
                if (!$res['ok']) {
                    $errors[] = 'cloud_parking_sessions: ' . (string)$res['error'];
                }
            }
        }

        // 2. Registered Vehicles
        if ($vehicles) {
            $mapped = [];
            foreach ($vehicles as $v) {
                if (!is_array($v) || empty($v['plate_number'])) {
                    continue;
                }
                $plate = strtoupper(trim((string)$v['plate_number']));
                if ($plate === '') {
                    continue;
                }
                $mapped[] = [
                    'plate_number'        => substr($plate, 0, 32),
                    'owner_name'          => self::nullableString($v['owner_name'] ?? null, 120),
                    'phone'               => self::nullableString($v['phone'] ?? null, 32),
                    'vehicle_type'        => self::nullableString($v['vehicle_type'] ?? 'car', 40) ?? 'car',
                    'category'            => self::nullableString($v['category'] ?? 'regular', 40) ?? 'regular',
                    'notes'               => self::nullableString($v['notes'] ?? null, 1000),
                    'is_active'           => self::toBool($v['is_active'] ?? true, true),
                    'visit_count'         => max(0, (int)($v['visit_count'] ?? 0)),
                    'is_frequent'         => self::toBool($v['is_frequent'] ?? false, false),
                    'default_destination' => self::nullableString($v['default_destination'] ?? null, 120),
                    'last_visit_at'       => self::formatTimestamptz($v['last_visit_at'] ?? null),
                    'driver_name'         => self::nullableString($v['driver_name'] ?? null, 120),
                    'driver_phone'        => self::nullableString($v['driver_phone'] ?? null, 32),
                    'profile_archived'    => self::toBool($v['profile_archived'] ?? false, false),
                    'profile_reset_at'    => self::formatTimestamptz($v['profile_reset_at'] ?? null),
                    'created_at'          => self::formatTimestamptz($v['created_at'] ?? null),
                    'synced_at'           => $nowIso,
                ];
            }
            if ($mapped) {
                $res = self::upsertRows('registered_vehicles', $mapped, 'plate_number', $timeoutOverride);
                $counts['vehicles'] = $res['count'];
                if (!$res['ok']) {
                    $errors[] = 'registered_vehicles: ' . (string)$res['error'];
                }
            }
        }

        // 3. ALPR Camera Detections
        if ($alprDetections) {
            $mapped = [];
            foreach ($alprDetections as $det) {
                if (!is_array($det) || empty($det['plate_clean']) || empty($det['created_at'])) {
                    continue;
                }
                $plateClean = substr((string)preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$det['plate_clean'])), 0, 20);
                if ($plateClean === '') {
                    continue;
                }
                $camera = strtolower(trim((string)($det['camera'] ?? 'entrance'))) ?: 'entrance';
                $createdRaw = trim((string)$det['created_at']);
                $createdIso = self::formatTimestamptz($createdRaw) ?? $nowIso;
                $snapVal = $det['snapshot_url'] ?? $det['snapshot_key'] ?? $det['snapshot_path'] ?? null;

                $mapped[] = [
                    'dedupe_key'    => $camera . '|' . $plateClean . '|' . $createdRaw,
                    'camera'        => $camera,
                    'plate_raw'     => substr(trim((string)($det['plate_raw'] ?? $plateClean)), 0, 30),
                    'plate_clean'   => $plateClean,
                    'confidence'    => round(min(1.00, max(0.00, (float)($det['confidence'] ?? 0.90))), 2),
                    'snapshot_path' => self::nullableString($snapVal, 512),
                    'created_at'    => $createdIso,
                    'synced_at'     => $nowIso,
                ];
            }
            if ($mapped) {
                $res = self::upsertRows('alpr_detections', $mapped, 'dedupe_key', $timeoutOverride);
                $counts['alpr_detections'] = $res['count'];
                if (!$res['ok']) {
                    $errors[] = 'alpr_detections: ' . (string)$res['error'];
                }
            }
        }

        // 4. Device Health Telemetry
        if ($deviceHealth) {
            $mapped = [];
            foreach ($deviceHealth as $dh) {
                if (!is_array($dh) || empty($dh['device'])) {
                    continue;
                }
                $mapped[] = [
                    'device'          => substr(trim((string)$dh['device']), 0, 64),
                    'status'          => strtoupper(trim((string)($dh['status'] ?? 'OK'))) ?: 'OK',
                    'last_checked_at' => self::formatTimestamptz($dh['last_checked_at'] ?? null) ?? $nowIso,
                    'message'         => mb_substr(trim((string)($dh['message'] ?? '')), 0, 255),
                    'synced_at'       => $nowIso,
                ];
            }
            if ($mapped) {
                $res = self::upsertRows('device_health', $mapped, 'device', $timeoutOverride);
                $counts['device_health'] = $res['count'];
                if (!$res['ok']) {
                    $errors[] = 'device_health: ' . (string)$res['error'];
                }
            }
        }

        // 5. Staff Users (non-sensitive roster & Google email authorization metadata — never password hashes)
        if ($staffUsers) {
            $mapped = [];
            foreach ($staffUsers as $su) {
                if (!is_array($su) || empty($su['username'])) {
                    continue;
                }
                $mapped[] = [
                    'username'      => substr(trim((string)$su['username']), 0, 64),
                    'full_name'     => mb_substr(trim((string)($su['full_name'] ?? $su['username'])), 0, 120),
                    'role'          => strtolower(trim((string)($su['role'] ?? 'guard'))) ?: 'guard',
                    'phone'         => self::nullableString($su['phone'] ?? null, 32),
                    'google_email'  => self::nullableString($su['google_email'] ?? null, 180),
                    'is_active'     => self::toBool($su['is_active'] ?? true, true),
                    'last_login_at' => self::formatTimestamptz($su['last_login_at'] ?? null),
                    'created_at'    => self::formatTimestamptz($su['created_at'] ?? null),
                    'synced_at'     => $nowIso,
                ];
            }
            if ($mapped) {
                $res = self::upsertRows('staff_users', $mapped, 'username', $timeoutOverride);
                $counts['staff_users'] = $res['count'];
                if (!$res['ok']) {
                    $errors[] = 'staff_users: ' . (string)$res['error'];
                }
            }
        }

        // 6. Cloud Users (non-sensitive roster & Google email authorization metadata)
        if ($cloudUsers) {
            $mapped = [];
            foreach ($cloudUsers as $cu) {
                if (!is_array($cu) || empty($cu['username'])) {
                    continue;
                }
                $mapped[] = [
                    'username'             => substr(trim((string)$cu['username']), 0, 64),
                    'full_name'            => mb_substr(trim((string)($cu['full_name'] ?? $cu['username'])), 0, 120),
                    'role'                 => strtolower(trim((string)($cu['role'] ?? 'executive'))) ?: 'executive',
                    'google_email'         => self::nullableString($cu['google_email'] ?? null, 180),
                    'is_active'            => self::toBool($cu['is_active'] ?? true, true),
                    'must_change_password' => self::toBool($cu['must_change_password'] ?? false, false),
                    'created_at'           => self::formatTimestamptz($cu['created_at'] ?? null),
                    'synced_at'            => $nowIso,
                ];
            }
            if ($mapped) {
                $res = self::upsertRows('cloud_users', $mapped, 'username', $timeoutOverride);
                $counts['cloud_users'] = $res['count'];
                if (!$res['ok']) {
                    $errors[] = 'cloud_users: ' . (string)$res['error'];
                }
            }
        }

        // 7. Mall Destinations Directory
        if ($destinations) {
            $mapped = [];
            foreach ($destinations as $d) {
                if (!is_array($d) || empty($d['name'])) {
                    continue;
                }
                $mapped[] = [
                    'name'        => mb_substr(trim((string)$d['name']), 0, 120),
                    'unit_code'   => self::nullableString($d['unit_code'] ?? null, 40),
                    'floor_level' => self::nullableString($d['floor_level'] ?? null, 40),
                    'category'    => self::nullableString($d['category'] ?? null, 60),
                    'is_active'   => self::toBool($d['is_active'] ?? true, true),
                    'synced_at'   => $nowIso,
                ];
            }
            if ($mapped) {
                $res = self::upsertRows('destinations', $mapped, 'name', $timeoutOverride);
                $counts['destinations'] = $res['count'];
                if (!$res['ok']) {
                    $errors[] = 'destinations: ' . (string)$res['error'];
                }
            }
        }

        // 8. Cloud Media Assets (R2 metadata)
        if ($mediaAssets) {
            $mapped = [];
            foreach ($mediaAssets as $m) {
                if (!is_array($m) || empty($m['object_key'])) {
                    continue;
                }
                $mapped[] = [
                    'object_key'       => substr(trim((string)$m['object_key']), 0, 255),
                    'entity_type'      => substr(trim((string)($m['entity_type'] ?? 'parking_session')), 0, 40),
                    'entity_ref'       => substr(trim((string)($m['entity_ref'] ?? '')), 0, 64),
                    'media_role'       => substr(trim((string)($m['media_role'] ?? 'snapshot')), 0, 40),
                    'storage_provider' => substr(trim((string)($m['storage_provider'] ?? 'r2')), 0, 20),
                    'public_url'       => self::nullableString($m['public_url'] ?? null, 512),
                    'content_type'     => substr(trim((string)($m['content_type'] ?? 'image/jpeg')), 0, 80),
                    'size_bytes'       => max(0, (int)($m['size_bytes'] ?? 0)),
                    'sha256'           => self::nullableString($m['sha256'] ?? null, 64),
                    'captured_at'      => self::formatTimestamptz($m['captured_at'] ?? null),
                    'uploaded_at'      => $nowIso,
                ];
            }
            if ($mapped) {
                $res = self::upsertRows('cloud_media_assets', $mapped, 'object_key', $timeoutOverride);
                $counts['media_assets'] = $res['count'];
                if (!$res['ok']) {
                    $errors[] = 'cloud_media_assets: ' . (string)$res['error'];
                }
            }
        }

        // 9. Edge Heartbeat
        if ($heartbeat) {
            $hbRes = self::insertRow('cloud_edge_heartbeats', [
                'edge_pc'        => 'Mombasa-Mall-Edge-01',
                'records_count'  => $counts['sessions'] + $counts['vehicles'] + $counts['alpr_detections'],
                'source_mode'    => $sourceMode,
                'last_synced_at' => $nowIso,
            ], $timeoutOverride);
            if (!$hbRes['ok']) {
                $errors[] = 'cloud_edge_heartbeats: ' . (string)$hbRes['error'];
            }
        }

        return [
            'ok'     => empty($errors),
            'counts' => $counts,
            'errors' => $errors,
        ];
    }

    /**
     * @param array<string, mixed> $cfg
     * @param array<int, string> $extraHeaders
     * @return array{ok: bool, http_code: int, error: ?string}
     */
    private static function postJson(
        string $endpoint,
        mixed $payload,
        array $cfg,
        array $extraHeaders,
        int $timeoutSeconds
    ): array {
        $apiKey = self::resolveApiKey($cfg);
        $json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return ['ok' => false, 'http_code' => 0, 'error' => 'JSON encode failed: ' . json_last_error_msg()];
        }

        $headers = array_merge([
            'Content-Type: application/json; charset=utf-8',
            'apikey: ' . $apiKey,
            'Authorization: Bearer ' . $apiKey,
        ], $extraHeaders);

        $ch = self::getCurlHandle($endpoint);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $json,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => min(6, $timeoutSeconds),
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        $response = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr = curl_error($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return ['ok' => true, 'http_code' => $httpCode, 'error' => null];
        }

        $errDetail = $curlErr !== '' ? $curlErr : trim((string)$response);
        if (strlen($errDetail) > 260) {
            $errDetail = substr($errDetail, 0, 260) . '...';
        }
        return [
            'ok'        => false,
            'http_code' => $httpCode,
            'error'     => 'HTTP ' . $httpCode . ($errDetail !== '' ? ': ' . $errDetail : ''),
        ];
    }
}
