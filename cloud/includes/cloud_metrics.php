<?php
/**
 * Mombasa Mall Basement Parking - Executive Cloud Dashboard Metrics & Data Layer
 *
 * Centralizes all read-only executive queries with graceful fallbacks across both
 * standalone cloud mirror databases (mombasa_parking_cloud) and unified cPanel/Edge
 * databases (mombasam_parking). Never fabricates sample data.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../includes/r2_storage_service.php';
require_once __DIR__ . '/../../includes/plate_helper.php';

/**
 * Format a duration in minutes into an executive-friendly string (e.g. "1h 42m" or "38m").
 */
function cloud_fmt_duration(?int $minutes): string
{
    if ($minutes === null || $minutes < 0) {
        return '—';
    }
    if ($minutes < 60) {
        return $minutes . 'm';
    }
    $hours = intdiv($minutes, 60);
    $rem = $minutes % 60;
    if ($hours >= 24) {
        $days = intdiv($hours, 24);
        $remHours = $hours % 24;
        return "{$days}d {$remHours}h";
    }
    return $rem > 0 ? "{$hours}h {$rem}m" : "{$hours}h";
}

/**
 * Format an age in seconds into a concise relative string (e.g. "14s ago", "6m ago", "2h 10m ago").
 */
function cloud_fmt_age(?int $seconds): string
{
    if ($seconds === null) {
        return 'Never';
    }
    if ($seconds < 0) {
        return 'Just now';
    }
    if ($seconds < 60) {
        return $seconds . 's ago';
    }
    $mins = intdiv($seconds, 60);
    if ($mins < 60) {
        return $mins . 'm ago';
    }
    $hours = intdiv($mins, 60);
    if ($hours < 24) {
        $remM = $mins % 60;
        return $remM > 0 ? "{$hours}h {$remM}m ago" : "{$hours}h ago";
    }
    $days = intdiv($hours, 24);
    return $days . 'd ago';
}

/**
 * Format bytes to human-readable storage footprint.
 */
function cloud_fmt_bytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $pow = min(count($units) - 1, (int)floor(log($bytes, 1024)));
    $val = $bytes / (1024 ** $pow);
    return ($pow === 0 ? (string)$bytes : number_format($val, $val >= 100 ? 0 : 1)) . ' ' . $units[$pow];
}

/**
 * Check if a table exists in the current database schema.
 */
function cloud_table_exists(PDO $pdo, string $table): bool
{
    static $cache = [];
    $key = spl_object_id($pdo) . ':' . $table;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->prepare('
            SELECT 1 FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = ?
            LIMIT 1
        ');
        $stmt->execute([$table]);
        $cache[$key] = (bool)$stmt->fetchColumn();
    } catch (Throwable) {
        $cache[$key] = false;
    }
    return $cache[$key];
}

/**
 * Normalize Kenyan plate display safely.
 */
function cloud_format_plate(string $plate): string
{
    $clean = trim($plate);
    if ($clean === '') {
        return 'UNKNOWN';
    }
    if (class_exists('PlateHelper')) {
        return PlateHelper::format($clean);
    }
    return strtoupper($clean);
}

/**
 * Collect the full executive dataset for the Cloud Command Dashboard.
 *
 * @param array<string, mixed> $cfg Cloud configuration array from config.cloud.php
 * @param string $range Reporting window: 'today' | '7d' | '30d' | 'all'
 * @return array<string, mixed>
 */
function cloud_collect_dashboard_data(PDO $pdo, array $cfg, string $range = 'today'): array
{
    $allowedRanges = ['today', '7d', '30d', 'all'];
    if (!in_array($range, $allowedRanges, true)) {
        $range = 'today';
    }

    $appCfg = function_exists('get_config') ? get_config() : [];
    $r2Cfg = is_array($cfg['r2'] ?? null) ? $cfg['r2'] : ($appCfg['r2'] ?? []);
    $r2Enabled = R2StorageService::isEnabled($r2Cfg);

    // ------------------------------------------------------------------
    // 1. System Settings (with sensitive values redacted)
    // ------------------------------------------------------------------
    $settingsMap = [];
    $systemSettings = [];
    if (cloud_table_exists($pdo, 'system_settings')) {
        try {
            $rows = $pdo->query('SELECT `key`, `value`, `description`, `updated_at` FROM system_settings ORDER BY `key` ASC')->fetchAll();
            foreach ($rows as $row) {
                $k = (string)$row['key'];
                $settingsMap[$k] = (string)$row['value'];
                $isSensitive = (bool)preg_match('/(password|secret|token|api_key|hmac|private)/i', $k);
                $systemSettings[] = [
                    'key'         => $k,
                    'value'       => $isSensitive ? ($row['value'] !== '' ? '•••••••• (Configured)' : '(Not Set)') : (string)$row['value'],
                    'description' => (string)($row['description'] ?? ''),
                    'updated_at'  => (string)($row['updated_at'] ?? ''),
                    'sensitive'   => $isSensitive,
                ];
            }
        } catch (Throwable) {}
    }

    $capacity = (int)($settingsMap['capacity'] ?? $cfg['mall']['capacity'] ?? 60);
    if ($capacity < 1) {
        $capacity = 60;
    }
    $freeLimitHours = 2; // Standard Mombasa Mall complimentary shopper stay
    $longStayHours = max(2, (int)($settingsMap['overstay_hours'] ?? ($appCfg['app']['overstay_hours'] ?? 8)));

    $camEntranceIp = $settingsMap['cam_entrance_ip'] ?? ($appCfg['network']['cam_entrance_ip'] ?? '192.168.1.230');
    $camExitIp = $settingsMap['cam_exit_ip'] ?? ($appCfg['network']['cam_exit_ip'] ?? '192.168.1.210');
    $nvrIp = $settingsMap['nvr_cctv_ip'] ?? ($appCfg['network']['nvr_ip'] ?? '192.168.1.3');
    $edgeLanIp = $appCfg['network']['nic1_lan_ip'] ?? '192.168.1.7';

    // ------------------------------------------------------------------
    // 2. Edge Heartbeats & Sync Telemetry
    // ------------------------------------------------------------------
    $heartbeats = [];
    $latestHeartbeat = null;
    if (cloud_table_exists($pdo, 'cloud_edge_heartbeats')) {
        try {
            $heartbeats = $pdo->query('
                SELECT id, edge_pc, records_count, ip_address, last_synced_at,
                       TIMESTAMPDIFF(SECOND, last_synced_at, NOW()) AS age_seconds
                FROM cloud_edge_heartbeats
                ORDER BY id DESC
                LIMIT 15
            ')->fetchAll();
            $latestHeartbeat = $heartbeats[0] ?? null;
        } catch (Throwable) {}
    }

    $syncIntervalMins = max(1, (int)($appCfg['cloud_sync']['interval_minutes'] ?? 1));
    $onlineThresholdSec = max(180, ($syncIntervalMins * 60) + 120);
    $edgeOnline = false;
    $heartbeatAgeSec = null;
    $edgeHostName = 'Mombasa-Mall-Edge-01';
    $edgeIp = $edgeLanIp;
    $lastSyncAt = null;
    if ($latestHeartbeat) {
        $heartbeatAgeSec = max(0, (int)$latestHeartbeat['age_seconds']);
        $edgeOnline = $heartbeatAgeSec <= $onlineThresholdSec;
        $edgeHostName = (string)($latestHeartbeat['edge_pc'] ?: $edgeHostName);
        if (!empty($latestHeartbeat['ip_address'])) {
            $edgeIp = (string)$latestHeartbeat['ip_address'];
        }
        $lastSyncAt = (string)$latestHeartbeat['last_synced_at'];
    }

    // ------------------------------------------------------------------
    // 3. Determine Authoritative Session Table
    //    Prefer cloud_parking_sessions; fallback cleanly to parking_sessions
    //    only if cloud_parking_sessions is empty and parking_sessions has data.
    // ------------------------------------------------------------------
    $hasCloudSessions = cloud_table_exists($pdo, 'cloud_parking_sessions');
    $hasMainSessions = cloud_table_exists($pdo, 'parking_sessions');
    $sessionTable = 'cloud_parking_sessions';
    $dataSourceLabel = 'Cloud Mirror';
    $isCloudTable = true;

    $cloudSessionCount = 0;
    $mainSessionCount = 0;
    if ($hasCloudSessions) {
        try {
            $cloudSessionCount = (int)$pdo->query('SELECT COUNT(*) FROM cloud_parking_sessions')->fetchColumn();
        } catch (Throwable) {}
    }
    if ($hasMainSessions) {
        try {
            $mainSessionCount = (int)$pdo->query('SELECT COUNT(*) FROM parking_sessions')->fetchColumn();
        } catch (Throwable) {}
    }
    if ($cloudSessionCount === 0 && $mainSessionCount > 0) {
        $sessionTable = 'parking_sessions';
        $dataSourceLabel = 'Live Edge Database';
        $isCloudTable = false;
    } elseif (!$hasCloudSessions && $hasMainSessions) {
        $sessionTable = 'parking_sessions';
        $dataSourceLabel = 'Live Edge Database';
        $isCloudTable = false;
    }

    $unsyncedCount = 0;
    if ($hasMainSessions) {
        try {
            $unsyncedCount = (int)$pdo->query('SELECT COUNT(*) FROM parking_sessions WHERE synced_to_cloud = 0')->fetchColumn();
        } catch (Throwable) {}
    }

    // Range SQL predicates
    $rangeLabel = match ($range) {
        '7d'  => 'Last 7 Days',
        '30d' => 'Last 30 Days',
        'all' => 'All Recorded Time',
        default => 'Today (' . date('D, d M Y') . ')',
    };
    $entryRangeWhere = match ($range) {
        '7d'  => 'entry_time >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)',
        '30d' => 'entry_time >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)',
        'all' => '1=1',
        default => 'DATE(entry_time) = CURDATE()',
    };
    $exitRangeWhere = match ($range) {
        '7d'  => 'exit_time >= DATE_SUB(CURDATE(), INTERVAL 6 DAY)',
        '30d' => 'exit_time >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)',
        'all' => '1=1',
        default => 'DATE(exit_time) = CURDATE()',
    };

    // ------------------------------------------------------------------
    // 4. Core Operational KPIs & Dwell Analytics
    // ------------------------------------------------------------------
    $occupied = 0;
    $todayEntries = 0;
    $yesterdayEntries = 0;
    $periodEntries = 0;
    $periodExits = 0;
    $todayExits = 0;
    $avgDwellMins = 0;
    $maxDwellMins = 0;
    $overstay2hCount = 0;
    $longStayCount = 0;
    $compliance2hPct = 100;
    $totalSessions = $isCloudTable ? $cloudSessionCount : $mainSessionCount;
    $longestActive = null;

    $hourlyEntries = array_fill(0, 24, 0);
    $hourlyExits = array_fill(0, 24, 0);
    $dailyTrend = [];
    $destStats = [];
    $destVisitMap = [];
    $entryMethods = ['self_signin' => 0, 'alpr' => 0, 'manual' => 0];
    $dwellBands = [
        'under_30' => 0,
        '30_60'    => 0,
        '60_120'   => 0,
        '120_240'  => 0,
        'over_240' => 0,
    ];
    $activeVehicles = [];
    $recentSessions = [];

    if ($hasCloudSessions || $hasMainSessions) {
        try {
            $occupied = (int)$pdo->query("SELECT COUNT(*) FROM `{$sessionTable}` WHERE status = 'ACTIVE'")->fetchColumn();
            $todayEntries = (int)$pdo->query("SELECT COUNT(*) FROM `{$sessionTable}` WHERE status IN ('ACTIVE','COMPLETED') AND DATE(entry_time) = CURDATE()")->fetchColumn();
            $yesterdayEntries = (int)$pdo->query("SELECT COUNT(*) FROM `{$sessionTable}` WHERE status IN ('ACTIVE','COMPLETED') AND DATE(entry_time) = DATE_SUB(CURDATE(), INTERVAL 1 DAY)")->fetchColumn();
            $todayExits = (int)$pdo->query("SELECT COUNT(*) FROM `{$sessionTable}` WHERE status = 'COMPLETED' AND DATE(exit_time) = CURDATE()")->fetchColumn();

            $periodEntries = (int)$pdo->query("SELECT COUNT(*) FROM `{$sessionTable}` WHERE status IN ('ACTIVE','COMPLETED') AND {$entryRangeWhere}")->fetchColumn();
            $periodExits = (int)$pdo->query("SELECT COUNT(*) FROM `{$sessionTable}` WHERE status = 'COMPLETED' AND {$exitRangeWhere}")->fetchColumn();

            $dwellRow = $pdo->query("
                SELECT
                    ROUND(AVG(COALESCE(duration_minutes, TIMESTAMPDIFF(MINUTE, entry_time, exit_time)))) AS avg_d,
                    MAX(COALESCE(duration_minutes, TIMESTAMPDIFF(MINUTE, entry_time, exit_time))) AS max_d,
                    COUNT(*) AS cnt,
                    SUM(CASE WHEN COALESCE(duration_minutes, TIMESTAMPDIFF(MINUTE, entry_time, exit_time)) <= 120 THEN 1 ELSE 0 END) AS within_2h
                FROM `{$sessionTable}`
                WHERE status = 'COMPLETED' AND exit_time IS NOT NULL AND {$exitRangeWhere}
            ")->fetch();
            if ($dwellRow && (int)$dwellRow['cnt'] > 0) {
                $avgDwellMins = max(0, (int)($dwellRow['avg_d'] ?? 0));
                $maxDwellMins = max(0, (int)($dwellRow['max_d'] ?? 0));
                $compliance2hPct = (int)round(((int)$dwellRow['within_2h'] / (int)$dwellRow['cnt']) * 100);
            }

            $overstay2hCount = (int)$pdo->query("
                SELECT COUNT(*) FROM `{$sessionTable}`
                WHERE status = 'ACTIVE' AND TIMESTAMPDIFF(MINUTE, entry_time, NOW()) >= 120
            ")->fetchColumn();

            $longStayStmt = $pdo->prepare("
                SELECT COUNT(*) FROM `{$sessionTable}`
                WHERE status = 'ACTIVE' AND TIMESTAMPDIFF(HOUR, entry_time, NOW()) >= ?
            ");
            $longStayStmt->execute([$longStayHours]);
            $longStayCount = (int)$longStayStmt->fetchColumn();

            // Hourly arrivals & departures today
            $hIn = $pdo->query("
                SELECT HOUR(entry_time) AS hr, COUNT(*) AS cnt
                FROM `{$sessionTable}`
                WHERE status IN ('ACTIVE','COMPLETED') AND DATE(entry_time) = CURDATE()
                GROUP BY HOUR(entry_time)
            ");
            while ($r = $hIn->fetch()) {
                $hourlyEntries[(int)$r['hr']] = (int)$r['cnt'];
            }
            $hOut = $pdo->query("
                SELECT HOUR(exit_time) AS hr, COUNT(*) AS cnt
                FROM `{$sessionTable}`
                WHERE status = 'COMPLETED' AND DATE(exit_time) = CURDATE()
                GROUP BY HOUR(exit_time)
            ");
            while ($r = $hOut->fetch()) {
                $hourlyExits[(int)$r['hr']] = (int)$r['cnt'];
            }

            // 14-day daily trend (pre-seeded with zeros for all 14 dates so chart is continuous)
            $trendMap = [];
            for ($i = 13; $i >= 0; $i--) {
                $d = date('Y-m-d', strtotime("-{$i} days"));
                $trendMap[$d] = [
                    'date'      => $d,
                    'label'     => date('d M', strtotime($d)),
                    'day'       => date('D', strtotime($d)),
                    'entries'   => 0,
                    'exits'     => 0,
                    'avg_dwell' => 0,
                ];
            }
            $tIn = $pdo->query("
                SELECT DATE(entry_time) AS dt, COUNT(*) AS cnt
                FROM `{$sessionTable}`
                WHERE status IN ('ACTIVE','COMPLETED') AND entry_time >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
                GROUP BY DATE(entry_time)
            ");
            while ($r = $tIn->fetch()) {
                if (isset($trendMap[$r['dt']])) {
                    $trendMap[$r['dt']]['entries'] = (int)$r['cnt'];
                }
            }
            $tOut = $pdo->query("
                SELECT DATE(exit_time) AS dt, COUNT(*) AS cnt,
                       ROUND(AVG(COALESCE(duration_minutes, TIMESTAMPDIFF(MINUTE, entry_time, exit_time)))) AS avg_d
                FROM `{$sessionTable}`
                WHERE status = 'COMPLETED' AND exit_time >= DATE_SUB(CURDATE(), INTERVAL 13 DAY)
                GROUP BY DATE(exit_time)
            ");
            while ($r = $tOut->fetch()) {
                if (isset($trendMap[$r['dt']])) {
                    $trendMap[$r['dt']]['exits'] = (int)$r['cnt'];
                    $trendMap[$r['dt']]['avg_dwell'] = max(0, (int)($r['avg_d'] ?? 0));
                }
            }
            $dailyTrend = array_values($trendMap);

            // Top retail destinations (for selected range; if today has 0, also check all-time for directory map)
            $destStmt = $pdo->query("
                SELECT destination,
                       COUNT(*) AS visits,
                       ROUND(AVG(COALESCE(duration_minutes, TIMESTAMPDIFF(MINUTE, entry_time, COALESCE(exit_time, NOW()))))) AS avg_dwell
                FROM `{$sessionTable}`
                WHERE status IN ('ACTIVE','COMPLETED')
                  AND destination IS NOT NULL AND TRIM(destination) != ''
                  AND {$entryRangeWhere}
                GROUP BY destination
                ORDER BY visits DESC
                LIMIT 10
            ");
            $destRaw = $destStmt->fetchAll();
            $destTotal = array_sum(array_map(static fn($d) => (int)$d['visits'], $destRaw));
            foreach ($destRaw as $dr) {
                $v = (int)$dr['visits'];
                $destStats[] = [
                    'destination' => (string)$dr['destination'],
                    'visits'      => $v,
                    'avg_dwell'   => max(0, (int)($dr['avg_dwell'] ?? 0)),
                    'share_pct'   => $destTotal > 0 ? round(($v / $destTotal) * 100, 1) : 0.0,
                ];
            }

            // All-time visit counts per store for Tenant Directory intelligence
            $allDestStmt = $pdo->query("
                SELECT destination, COUNT(*) AS visits
                FROM `{$sessionTable}`
                WHERE status IN ('ACTIVE','COMPLETED') AND destination IS NOT NULL AND TRIM(destination) != ''
                GROUP BY destination
            ");
            while ($r = $allDestStmt->fetch()) {
                $destVisitMap[strtolower(trim((string)$r['destination']))] = (int)$r['visits'];
            }

            // Entry channel mix (selected range)
            $emStmt = $pdo->query("
                SELECT COALESCE(NULLIF(LOWER(entry_method), ''), 'alpr') AS method, COUNT(*) AS cnt
                FROM `{$sessionTable}`
                WHERE status IN ('ACTIVE','COMPLETED') AND {$entryRangeWhere}
                GROUP BY method
            ");
            while ($r = $emStmt->fetch()) {
                $m = (string)$r['method'];
                if (isset($entryMethods[$m])) {
                    $entryMethods[$m] += (int)$r['cnt'];
                } else {
                    $entryMethods['manual'] += (int)$r['cnt'];
                }
            }

            // Dwell duration bands (completed sessions in selected range)
            $bandRow = $pdo->query("
                SELECT
                    SUM(CASE WHEN d < 30 THEN 1 ELSE 0 END) AS b1,
                    SUM(CASE WHEN d >= 30 AND d < 60 THEN 1 ELSE 0 END) AS b2,
                    SUM(CASE WHEN d >= 60 AND d <= 120 THEN 1 ELSE 0 END) AS b3,
                    SUM(CASE WHEN d > 120 AND d <= 240 THEN 1 ELSE 0 END) AS b4,
                    SUM(CASE WHEN d > 240 THEN 1 ELSE 0 END) AS b5
                FROM (
                    SELECT COALESCE(duration_minutes, TIMESTAMPDIFF(MINUTE, entry_time, exit_time)) AS d
                    FROM `{$sessionTable}`
                    WHERE status = 'COMPLETED' AND exit_time IS NOT NULL AND {$exitRangeWhere}
                ) t
            ")->fetch();
            if ($bandRow) {
                $dwellBands = [
                    'under_30' => (int)($bandRow['b1'] ?? 0),
                    '30_60'    => (int)($bandRow['b2'] ?? 0),
                    '60_120'   => (int)($bandRow['b3'] ?? 0),
                    '120_240'  => (int)($bandRow['b4'] ?? 0),
                    'over_240' => (int)($bandRow['b5'] ?? 0),
                ];
            }

            // Active vehicles currently inside basement (longest parked first)
            $snapCols = $isCloudTable
                ? 'entry_snapshot_url, exit_snapshot_url, entry_snapshot_key, exit_snapshot_key'
                : 'entry_snapshot AS entry_snapshot_url, exit_snapshot AS exit_snapshot_url, NULL AS entry_snapshot_key, NULL AS exit_snapshot_key';

            $actStmt = $pdo->query("
                SELECT id, ticket_id, plate_number, driver_name, driver_phone, destination,
                       entry_time, entry_method, notes, {$snapCols},
                       TIMESTAMPDIFF(MINUTE, entry_time, NOW()) AS live_dwell_mins
                FROM `{$sessionTable}`
                WHERE status = 'ACTIVE'
                ORDER BY entry_time ASC
                LIMIT 100
            ");
            foreach ($actStmt->fetchAll() as $a) {
                $mins = max(0, (int)($a['live_dwell_mins'] ?? 0));
                $a['live_dwell_mins'] = $mins;
                $a['dwell_text'] = cloud_fmt_duration($mins);
                $a['formatted_plate'] = cloud_format_plate((string)$a['plate_number']);
                $a['is_overstay'] = $mins >= 120;
                $a['is_long_stay'] = $mins >= ($longStayHours * 60);
                $a['entry_photo_url'] = R2StorageService::resolveDisplayUrl($a['entry_snapshot_url'] ?? null, $a['entry_snapshot_key'] ?? null, $r2Cfg);
                $activeVehicles[] = $a;
            }
            $longestActive = $activeVehicles[0] ?? null;

            // Recent sessions archive (latest 200)
            $recStmt = $pdo->query("
                SELECT id, ticket_id, plate_number, driver_name, driver_phone, destination,
                       entry_time, exit_time, status, duration_minutes, entry_method, exit_method, notes,
                       {$snapCols},
                       TIMESTAMPDIFF(MINUTE, entry_time, COALESCE(exit_time, NOW())) AS calc_dwell_mins,
                       DATE(entry_time) = CURDATE() AS is_entry_today,
                       (exit_time IS NOT NULL AND DATE(exit_time) = CURDATE()) AS is_exit_today
                FROM `{$sessionTable}`
                ORDER BY id DESC
                LIMIT 200
            ");
            foreach ($recStmt->fetchAll() as $s) {
                $dur = $s['duration_minutes'] !== null && $s['duration_minutes'] !== ''
                    ? max(0, (int)$s['duration_minutes'])
                    : max(0, (int)($s['calc_dwell_mins'] ?? 0));
                $s['resolved_dwell_mins'] = $dur;
                $s['dwell_text'] = cloud_fmt_duration($dur);
                $s['formatted_plate'] = cloud_format_plate((string)$s['plate_number']);
                $s['is_overstay'] = ($s['status'] === 'ACTIVE' && $dur >= 120);
                $s['is_long_stay'] = ($s['status'] === 'ACTIVE' && $dur >= ($longStayHours * 60));
                $s['entry_photo_url'] = R2StorageService::resolveDisplayUrl($s['entry_snapshot_url'] ?? null, $s['entry_snapshot_key'] ?? null, $r2Cfg);
                $s['exit_photo_url'] = R2StorageService::resolveDisplayUrl($s['exit_snapshot_url'] ?? null, $s['exit_snapshot_key'] ?? null, $r2Cfg);
                $recentSessions[] = $s;
            }
        } catch (Throwable $e) {
            error_log('CLOUD METRICS SESSION ERR: ' . $e->getMessage());
        }
    }

    $available = max(0, $capacity - $occupied);
    $utilizationPct = (int)min(100, round(($occupied / max(1, $capacity)) * 100));
    $clearanceRatePct = $periodEntries > 0 ? (int)min(100, round(($periodExits / $periodEntries) * 100)) : 0;

    $entryDeltaPct = null;
    if ($yesterdayEntries > 0) {
        $entryDeltaPct = (int)round((($todayEntries - $yesterdayEntries) / $yesterdayEntries) * 100);
    }

    // Peak hour today
    $peakHour = null;
    $peakHourCount = 0;
    foreach ($hourlyEntries as $hr => $cnt) {
        if ($cnt > $peakHourCount) {
            $peakHourCount = $cnt;
            $peakHour = $hr;
        }
    }
    $peakHourLabel = $peakHour !== null
        ? sprintf('%02d:00–%02d:00', $peakHour, ($peakHour + 1) % 24)
        : 'No traffic yet';

    // ------------------------------------------------------------------
    // 5. Cloudflare R2 Media Assets & ANPR Detections
    // ------------------------------------------------------------------
    $r2MediaCount = 0;
    $r2MediaBytes = 0;
    $mediaAssets = [];
    if (cloud_table_exists($pdo, 'cloud_media_assets')) {
        try {
            $mAgg = $pdo->query('SELECT COUNT(*) AS cnt, COALESCE(SUM(size_bytes), 0) AS total_bytes FROM cloud_media_assets')->fetch();
            $r2MediaCount = (int)($mAgg['cnt'] ?? 0);
            $r2MediaBytes = (int)($mAgg['total_bytes'] ?? 0);

            $mRows = $pdo->query('
                SELECT id, entity_type, entity_ref, media_role, storage_provider, object_key,
                       public_url, content_type, size_bytes, captured_at, uploaded_at
                FROM cloud_media_assets
                ORDER BY id DESC
                LIMIT 24
            ')->fetchAll();
            foreach ($mRows as $m) {
                $m['display_url'] = R2StorageService::resolveDisplayUrl($m['public_url'] ?? null, $m['object_key'] ?? null, $r2Cfg);
                $m['size_label'] = cloud_fmt_bytes((int)($m['size_bytes'] ?? 0));
                $mediaAssets[] = $m;
            }
        } catch (Throwable) {}
    }

    $alprDetections = [];
    $alprTodayCount = 0;
    $alprAvgConfidence = 0;
    if (cloud_table_exists($pdo, 'alpr_detections')) {
        try {
            $alprAgg = $pdo->query('
                SELECT COUNT(*) AS cnt, ROUND(AVG(confidence) * 100) AS avg_conf
                FROM alpr_detections
                WHERE DATE(created_at) = CURDATE()
            ')->fetch();
            $alprTodayCount = (int)($alprAgg['cnt'] ?? 0);
            $alprAvgConfidence = (int)($alprAgg['avg_conf'] ?? 0);

            $aRows = $pdo->query('
                SELECT id, camera, plate_raw, plate_clean, confidence, snapshot_path, created_at,
                       TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age_seconds
                FROM alpr_detections
                ORDER BY id DESC
                LIMIT 30
            ')->fetchAll();
            foreach ($aRows as $ar) {
                $ar['formatted_plate'] = cloud_format_plate((string)$ar['plate_clean']);
                $ar['confidence_pct'] = (int)round(min(1.0, max(0.0, (float)$ar['confidence'])) * 100);
                $ar['age_text'] = cloud_fmt_age(isset($ar['age_seconds']) ? (int)$ar['age_seconds'] : null);
                $ar['photo_url'] = R2StorageService::resolveDisplayUrl($ar['snapshot_path'] ?? null, null, $r2Cfg);
                $alprDetections[] = $ar;
            }
        } catch (Throwable) {}
    }

    // ------------------------------------------------------------------
    // 6. Gate Intake Queue (Visitors)
    // ------------------------------------------------------------------
    $visitors = [];
    $visitorStats = ['total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0, 'self_signin' => 0];
    if (cloud_table_exists($pdo, 'visitors')) {
        try {
            $vAgg = $pdo->query("
                SELECT COUNT(*) AS total,
                       SUM(status = 'PENDING') AS pending,
                       SUM(status = 'APPROVED') AS approved,
                       SUM(status = 'REJECTED') AS rejected,
                       SUM(source = 'self_signin') AS self_signin
                FROM visitors
                WHERE created_at >= DATE_SUB(NOW(), INTERVAL 7 DAY)
            ")->fetch();
            if ($vAgg) {
                $visitorStats = [
                    'total'       => (int)($vAgg['total'] ?? 0),
                    'pending'     => (int)($vAgg['pending'] ?? 0),
                    'approved'    => (int)($vAgg['approved'] ?? 0),
                    'rejected'    => (int)($vAgg['rejected'] ?? 0),
                    'self_signin' => (int)($vAgg['self_signin'] ?? 0),
                ];
            }
            $vRows = $pdo->query('
                SELECT id, plate_number, driver_name, driver_phone, destination, source, status,
                       reject_reason, alpr_verified, created_at,
                       TIMESTAMPDIFF(MINUTE, created_at, NOW()) AS wait_minutes
                FROM visitors
                ORDER BY id DESC
                LIMIT 60
            ')->fetchAll();
            foreach ($vRows as $vr) {
                $vr['formatted_plate'] = cloud_format_plate((string)$vr['plate_number']);
                $vr['wait_text'] = cloud_fmt_duration(max(0, (int)($vr['wait_minutes'] ?? 0)));
                $visitors[] = $vr;
            }
        } catch (Throwable) {}
    }

    // ------------------------------------------------------------------
    // 7. Registered Vehicles & Security Watchlist
    // ------------------------------------------------------------------
    $registeredVehicles = [];
    $vehicleCounts = ['total' => 0, 'vip' => 0, 'tenant' => 0, 'staff' => 0, 'frequent' => 0, 'blacklisted' => 0, 'regular' => 0];
    if (cloud_table_exists($pdo, 'registered_vehicles')) {
        try {
            $rvRows = $pdo->query('
                SELECT id, plate_number, owner_name, phone, vehicle_type, category, notes, is_active,
                       visit_count, is_frequent, default_destination, last_visit_at, created_at
                FROM registered_vehicles
                ORDER BY CASE WHEN category = "blacklisted" THEN 0 WHEN category = "vip" THEN 1 ELSE 2 END,
                         is_frequent DESC, visit_count DESC, is_active DESC, plate_number ASC
                LIMIT 200
            ')->fetchAll();
            foreach ($rvRows as $rv) {
                $cat = strtolower((string)($rv['category'] ?? 'regular'));
                $rv['formatted_plate'] = cloud_format_plate((string)$rv['plate_number']);
                $rv['is_frequent_badge'] = (!empty($rv['is_frequent']) || (int)($rv['visit_count'] ?? 0) >= 3);
                $registeredVehicles[] = $rv;
                $vehicleCounts['total']++;
                if (isset($vehicleCounts[$cat])) {
                    $vehicleCounts[$cat]++;
                }
                if ($rv['is_frequent_badge']) {
                    $vehicleCounts['frequent']++;
                }
            }
        } catch (Throwable) {}
    }

    // ------------------------------------------------------------------
    // 8. Mall Tenant & Destination Directory (Dynamic floor counts)
    // ------------------------------------------------------------------
    $destinations = [];
    $floorCounts = [];
    if (cloud_table_exists($pdo, 'destinations')) {
        try {
            $dRows = $pdo->query('
                SELECT id, name, unit_code, floor_level, category, description, sort_order
                FROM destinations
                WHERE is_active = 1
                ORDER BY sort_order ASC, floor_level ASC, name ASC
            ')->fetchAll();
            foreach ($dRows as $d) {
                $fl = trim((string)($d['floor_level'] ?: 'Other'));
                $floorCounts[$fl] = ($floorCounts[$fl] ?? 0) + 1;
                $nameKey = strtolower(trim((string)$d['name']));
                $d['recorded_visits'] = $destVisitMap[$nameKey] ?? 0;
                $destinations[] = $d;
            }
        } catch (Throwable) {}
    }

    // ------------------------------------------------------------------
    // 9. Staff Roster (users) & Cloud Executives (cloud_users)
    // ------------------------------------------------------------------
    $staffUsers = [];
    if (cloud_table_exists($pdo, 'users')) {
        try {
            $staffUsers = $pdo->query('
                SELECT id, username, full_name, role, phone, is_active, last_login_at, created_at
                FROM users
                ORDER BY FIELD(role, "admin", "supervisor", "guard"), is_active DESC, full_name ASC
            ')->fetchAll();
        } catch (Throwable) {}
    }

    $cloudUsers = [];
    if (cloud_table_exists($pdo, 'cloud_users')) {
        try {
            $cloudUsers = $pdo->query('
                SELECT id, username, full_name, role, google_email, is_active, created_at
                FROM cloud_users
                ORDER BY FIELD(role, "executive", "management"), full_name ASC
            ')->fetchAll();
        } catch (Throwable) {}
    }

    // ------------------------------------------------------------------
    // 10. Shifts, Handovers, Extensions & Audit Trail
    // ------------------------------------------------------------------
    $shifts = [];
    if (cloud_table_exists($pdo, 'parking_shifts')) {
        try {
            $hasUsers = cloud_table_exists($pdo, 'users');
            $sql = $hasUsers
                ? 'SELECT ps.*, u.full_name AS guard_name, u.role AS guard_role
                   FROM parking_shifts ps
                   LEFT JOIN users u ON u.id = ps.guard_id
                   ORDER BY ps.id DESC LIMIT 20'
                : 'SELECT ps.*, "Officer" AS guard_name, "guard" AS guard_role
                   FROM parking_shifts ps ORDER BY ps.id DESC LIMIT 20';
            $shifts = $pdo->query($sql)->fetchAll();
        } catch (Throwable) {}
    }

    $signoffs = [];
    $auditEvents = [];
    if (cloud_table_exists($pdo, 'audit_log')) {
        try {
            $hasUsers = cloud_table_exists($pdo, 'users');
            $joinUser = $hasUsers ? 'LEFT JOIN users u ON u.id = a.user_id' : '';
            $actorCol = $hasUsers ? 'COALESCE(u.full_name, "System")' : '"System"';

            $soRows = $pdo->query("
                SELECT a.id, a.action, a.entity, a.entity_id, a.new_value, a.created_at, {$actorCol} AS actor_name
                FROM audit_log a {$joinUser}
                WHERE a.action = 'SUPERVISOR_SHIFT_SIGNOFF'
                ORDER BY a.id DESC
                LIMIT 15
            ")->fetchAll();
            foreach ($soRows as $so) {
                $details = json_decode((string)($so['new_value'] ?? ''), true);
                $so['details'] = is_array($details) ? $details : [];
                $signoffs[] = $so;
            }

            $auditEvents = $pdo->query("
                SELECT a.id, a.action, a.entity, a.entity_id, a.ip, a.created_at, {$actorCol} AS actor_name
                FROM audit_log a {$joinUser}
                ORDER BY a.id DESC
                LIMIT 25
            ")->fetchAll();
        } catch (Throwable) {}
    }

    $openIncidents = [];
    if (cloud_table_exists($pdo, 'parking_actions')) {
        try {
            $openIncidents = $pdo->query('
                SELECT pa.id, pa.session_id, pa.action_type, pa.notes, pa.created_at, pa.resolved_at
                FROM parking_actions pa
                WHERE pa.resolved_at IS NULL
                ORDER BY pa.id DESC
                LIMIT 15
            ')->fetchAll();
        } catch (Throwable) {}
    }

    // ------------------------------------------------------------------
    // 11. Hardware & System Diagnostics (device_health, backups, whatsapp)
    // ------------------------------------------------------------------
    $deviceHealth = [];
    $deviceLabels = [
        'entrance_cam' => ['title' => 'Gate 1 Entrance ANPR Camera', 'endpoint' => $camEntranceIp, 'category' => 'Optical ANPR'],
        'exit_cam'     => ['title' => 'Gate 2 Exit ANPR Camera',     'endpoint' => $camExitIp,     'category' => 'Optical ANPR'],
        'alpr_worker'  => ['title' => 'Dahua ANPR Event Worker',     'endpoint' => $edgeIp,        'category' => 'OCR Pipeline'],
        'printer'      => ['title' => 'Thermal Ticket Printer',      'endpoint' => $settingsMap['printer_name'] ?? 'POS80', 'category' => 'Kiosk I/O'],
        'internet'     => ['title' => 'Mall WAN / Internet Uplink',  'endpoint' => 'NIC-1 Gateway','category' => 'Network'],
        'cloud_sync'   => ['title' => 'Cloud Mirror Sync Engine',    'endpoint' => strtoupper((string)($appCfg['cloud_sync']['transport'] ?? 'auto')), 'category' => 'Cloud Relay'],
    ];
    $devicesHealthy = 0;
    $devicesDegraded = 0;

    if (cloud_table_exists($pdo, 'device_health')) {
        try {
            $dhRows = $pdo->query('
                SELECT device, status, message, last_checked_at,
                       TIMESTAMPDIFF(SECOND, last_checked_at, NOW()) AS age_seconds
                FROM device_health
                ORDER BY FIELD(device, "entrance_cam", "exit_cam", "alpr_worker", "printer", "internet", "cloud_sync"), device ASC
            ')->fetchAll();
            foreach ($dhRows as $dh) {
                $devKey = (string)$dh['device'];
                $meta = $deviceLabels[$devKey] ?? ['title' => strtoupper($devKey), 'endpoint' => 'Edge', 'category' => 'Subsystem'];
                $st = strtoupper((string)$dh['status']);
                if ($st === 'OK') {
                    $devicesHealthy++;
                } else {
                    $devicesDegraded++;
                }
                $dh['title'] = $meta['title'];
                $dh['endpoint'] = $meta['endpoint'];
                $dh['category'] = $meta['category'];
                $dh['age_text'] = cloud_fmt_age(isset($dh['age_seconds']) ? (int)$dh['age_seconds'] : null);
                $deviceHealth[] = $dh;
            }
        } catch (Throwable) {}
    }

    $latestBackup = null;
    if (cloud_table_exists($pdo, 'backups')) {
        try {
            $b = $pdo->query('SELECT filename, size, created_at FROM backups ORDER BY id DESC LIMIT 1')->fetch();
            if ($b) {
                $b['size_label'] = cloud_fmt_bytes((int)($b['size'] ?? 0));
                $latestBackup = $b;
            }
        } catch (Throwable) {}
    }

    $whatsappStats = ['sent' => 0, 'pending' => 0, 'failed' => 0];
    if (cloud_table_exists($pdo, 'whatsapp_queue')) {
        try {
            $w = $pdo->query("
                SELECT SUM(status='sent') AS sent, SUM(status='pending') AS pending, SUM(status='failed') AS failed
                FROM whatsapp_queue
            ")->fetch();
            if ($w) {
                $whatsappStats = [
                    'sent'    => (int)($w['sent'] ?? 0),
                    'pending' => (int)($w['pending'] ?? 0),
                    'failed'  => (int)($w['failed'] ?? 0),
                ];
            }
        } catch (Throwable) {}
    }

    // ------------------------------------------------------------------
    // 12. Executive Situation Assessment & Actionable Alerts
    // ------------------------------------------------------------------
    $alerts = [];
    if (!$edgeOnline && $latestHeartbeat !== null) {
        $alerts[] = [
            'level'   => 'warning',
            'title'   => 'Edge Gateway Sync Stale',
            'detail'  => 'Last heartbeat received ' . cloud_fmt_age($heartbeatAgeSec) . ' from ' . $edgeIp . '.',
            'section' => 'infrastructure',
        ];
    } elseif ($latestHeartbeat === null) {
        $alerts[] = [
            'level'   => 'info',
            'title'   => 'Awaiting First Edge Heartbeat',
            'detail'  => 'No remote edge sync heartbeat has been logged yet. Trigger a sync from Edge PC or click Sync Edge.',
            'section' => 'infrastructure',
        ];
    }
    if ($utilizationPct >= 90) {
        $alerts[] = [
            'level'   => 'critical',
            'title'   => 'Basement Near Full Capacity (' . $utilizationPct . '%)',
            'detail'  => "Only {$available} bay(s) remaining out of {$capacity} total slots.",
            'section' => 'overview',
        ];
    }
    if ($longStayCount > 0) {
        $alerts[] = [
            'level'   => 'critical',
            'title'   => "{$longStayCount} Long-Stay Vehicle(s) Exceeding {$longStayHours}h",
            'detail'  => 'Requires supervisor physical verification or reconciliation sign-off.',
            'section' => 'sessions',
        ];
    } elseif ($overstay2hCount > 0) {
        $alerts[] = [
            'level'   => 'warning',
            'title'   => "{$overstay2hCount} Active Overstay(s) Beyond 2h Free Limit",
            'detail'  => $longestActive ? ('Longest parked: ' . $longestActive['formatted_plate'] . ' (' . $longestActive['dwell_text'] . ').') : 'Review active basement occupancy.',
            'section' => 'sessions',
        ];
    }
    if ($devicesDegraded > 0) {
        $alerts[] = [
            'level'   => 'warning',
            'title'   => "{$devicesDegraded} Hardware Subsystem(s) Reporting Non-OK State",
            'detail'  => 'Inspect Infrastructure & Cloud Sync diagnostics for details.',
            'section' => 'infrastructure',
        ];
    }
    if (count($openIncidents) > 0) {
        $alerts[] = [
            'level'   => 'warning',
            'title'   => count($openIncidents) . ' Unresolved Gate Follow-Up / Incident(s)',
            'detail'  => 'Check Shifts & Audit Trail for open operational escalations.',
            'section' => 'governance',
        ];
    }

    $systemStatus = 'NOMINAL';
    foreach ($alerts as $al) {
        if ($al['level'] === 'critical') {
            $systemStatus = 'CRITICAL';
            break;
        }
        if ($al['level'] === 'warning') {
            $systemStatus = 'ATTENTION';
        }
    }

    return [
        'generated_at' => date('Y-m-d H:i:s'),
        'range'        => $range,
        'range_label'  => $rangeLabel,
        'data_source'  => [
            'table'            => $sessionTable,
            'label'            => $dataSourceLabel,
            'is_cloud_mirror'  => $isCloudTable,
            'unsynced_pending' => $unsyncedCount,
            'r2_enabled'       => $r2Enabled,
            'r2_bucket'        => (string)($r2Cfg['bucket'] ?? 'mombasa-parking-media'),
            'transport'        => strtoupper((string)($appCfg['cloud_sync']['transport'] ?? 'auto')),
        ],
        'edge' => [
            'online'            => $edgeOnline,
            'host'              => $edgeHostName,
            'ip'                => $edgeIp,
            'last_synced_at'    => $lastSyncAt,
            'age_seconds'       => $heartbeatAgeSec,
            'age_text'          => cloud_fmt_age($heartbeatAgeSec),
            'cam_entrance_ip'   => $camEntranceIp,
            'cam_exit_ip'       => $camExitIp,
            'nvr_ip'            => $nvrIp,
            'sync_interval_min' => $syncIntervalMins,
            'heartbeats'        => $heartbeats,
        ],
        'kpis' => [
            'capacity'           => $capacity,
            'occupied'           => $occupied,
            'available'          => $available,
            'utilization_pct'    => $utilizationPct,
            'period_entries'     => $periodEntries,
            'period_exits'       => $periodExits,
            'today_entries'      => $todayEntries,
            'today_exits'        => $todayExits,
            'yesterday_entries'  => $yesterdayEntries,
            'entry_delta_pct'    => $entryDeltaPct,
            'clearance_rate_pct' => $clearanceRatePct,
            'avg_dwell_mins'     => $avgDwellMins,
            'avg_dwell_text'     => cloud_fmt_duration($avgDwellMins),
            'max_dwell_mins'     => $maxDwellMins,
            'max_dwell_text'     => cloud_fmt_duration($maxDwellMins),
            'compliance_2h_pct'  => $compliance2hPct,
            'overstay_2h_count'  => $overstay2hCount,
            'long_stay_count'    => $longStayCount,
            'free_limit_hours'   => $freeLimitHours,
            'long_stay_hours'    => $longStayHours,
            'total_sessions'     => $totalSessions,
            'peak_hour_label'    => $peakHourLabel,
            'peak_hour_count'    => $peakHourCount,
            'longest_active'     => $longestActive,
            'r2_media_count'     => $r2MediaCount,
            'r2_media_bytes'     => $r2MediaBytes,
            'r2_media_size'      => cloud_fmt_bytes($r2MediaBytes),
            'alpr_today_count'   => $alprTodayCount,
            'alpr_avg_conf_pct'  => $alprAvgConfidence,
            'devices_healthy'    => $devicesHealthy,
            'devices_degraded'   => $devicesDegraded,
            'devices_total'      => count($deviceHealth),
        ],
        'status'              => $systemStatus,
        'alerts'              => $alerts,
        'hourly_entries'      => $hourlyEntries,
        'hourly_exits'        => $hourlyExits,
        'daily_trend'         => $dailyTrend,
        'dest_stats'          => $destStats,
        'entry_methods'       => $entryMethods,
        'dwell_bands'         => $dwellBands,
        'active_vehicles'     => $activeVehicles,
        'recent_sessions'     => $recentSessions,
        'media_assets'        => $mediaAssets,
        'alpr_detections'     => $alprDetections,
        'visitors'            => $visitors,
        'visitor_stats'       => $visitorStats,
        'registered_vehicles' => $registeredVehicles,
        'vehicle_counts'      => $vehicleCounts,
        'destinations'        => $destinations,
        'floor_counts'        => $floorCounts,
        'staff_users'         => $staffUsers,
        'cloud_users'         => $cloudUsers,
        'shifts'              => $shifts,
        'signoffs'            => $signoffs,
        'audit_events'        => $auditEvents,
        'open_incidents'      => $openIncidents,
        'device_health'       => $deviceHealth,
        'latest_backup'       => $latestBackup,
        'whatsapp_stats'      => $whatsappStats,
        'system_settings'     => $systemSettings,
    ];
}
