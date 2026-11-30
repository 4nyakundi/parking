<?php
/**
 * Mombasa Mall Basement Parking — Executive Cloud Operations Console
 * Industrial-grade remote facility telemetry, occupancy intelligence,
 * R2 visual audit vault, tenant footfall analytics, and governance mirror.
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/management_auth.php';
require_once __DIR__ . '/includes/cloud_metrics.php';

$cloudUser = security_require_cloud(false);
$cfg = require __DIR__ . '/config.cloud.php';
$pdo = security_cloud_db();

$range = strtolower(trim((string)($_GET['range'] ?? 'today')));
if (!in_array($range, ['today', '7d', '30d', 'all'], true)) {
    $range = 'today';
}

$data = cloud_collect_dashboard_data($pdo, $cfg, $range);
$k = $data['kpis'];
$edge = $data['edge'];
$src = $data['data_source'];
$alerts = $data['alerts'];

$e = static fn($v): string => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

// Executive user initials
$userFullName = trim((string)($cloudUser['full_name'] ?? 'Property Executive'));
$userRole = strtoupper((string)($cloudUser['role'] ?? 'MANAGEMENT'));
$nameParts = preg_split('/\s+/', $userFullName) ?: ['PE'];
$initials = strtoupper(substr($nameParts[0], 0, 1) . (isset($nameParts[1]) ? substr($nameParts[1], 0, 1) : substr($nameParts[0], 1, 1)));

// Helper for dwell band percentages
$dwellBandTotal = max(1, array_sum($data['dwell_bands']));
$dwellBandDefs = [
    'under_30' => ['label' => 'Under 30 min (Quick Errand)',   'color' => 'var(--green)'],
    '30_60'    => ['label' => '30 – 60 min (Standard Visit)',  'color' => 'var(--cyan)'],
    '60_120'   => ['label' => '1 – 2 hrs (Full Mall Shop)',    'color' => 'var(--brand)'],
    '120_240'  => ['label' => '2 – 4 hrs (Extended Stay)',     'color' => 'var(--amber)'],
    'over_240' => ['label' => 'Over 4 hrs (Long Stay)',        'color' => 'var(--red)'],
];

// Build 60-bay occupancy visual slot array from active vehicles
$baySlots = [];
$activeCount = count($data['active_vehicles']);
for ($i = 0; $i < $k['capacity']; $i++) {
    if ($i < $activeCount) {
        $av = $data['active_vehicles'][$i];
        $state = $av['is_long_stay'] ? 'longstay' : ($av['is_overstay'] ? 'overstay' : 'occupied');
        $tip = sprintf(
            'Bay %02d — %s (%s) • %s • Parked %s',
            $i + 1,
            $av['formatted_plate'],
            $av['driver_name'] ?: 'Driver',
            $av['destination'] ?: 'Mall Store',
            $av['dwell_text']
        );
        $baySlots[] = ['num' => $i + 1, 'state' => $state, 'title' => $tip];
    } else {
        $baySlots[] = ['num' => $i + 1, 'state' => 'free', 'title' => sprintf('Bay %02d — Available', $i + 1)];
    }
}

$statusClass = strtolower($data['status']);
$statusBadgeText = match ($data['status']) {
    'CRITICAL'  => 'ACTION REQUIRED',
    'ATTENTION' => 'MONITORING ALERTS',
    default     => 'ALL SYSTEMS NOMINAL',
};

$channelTotal = max(1, array_sum($data['entry_methods']));
$bootPayload = [
    'range'         => $range,
    'csrfToken'     => csrf_token(),
    'hourlyEntries' => array_values($data['hourly_entries']),
    'hourlyExits'   => array_values($data['hourly_exits']),
    'dailyTrend'    => $data['daily_trend'],
    'destStats'     => $data['dest_stats'],
    'entryMethods'  => $data['entry_methods'],
];
?>
<!DOCTYPE html>
<html lang="en" data-theme="light">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Executive Cloud Operations Console — Mombasa Mall Basement Parking</title>
    <link rel="stylesheet" href="css/cloud.css?v=<?= filemtime(__DIR__ . '/css/cloud.css') ?>">
</head>
<body class="cloud-console">
<div class="console-shell">

    <!-- ====================================================================
         LEFT INDUSTRIAL NAVIGATION SIDEBAR
         ==================================================================== -->
    <aside class="console-sidebar" id="consoleSidebar" aria-label="Primary Navigation">
        <div class="sidebar-brand">
            <div class="sidebar-brand-row">
                <img src="../assets/img/logo-icon.png" alt="Mombasa Mall" class="sidebar-brand-icon">
                <div class="sidebar-brand-text">
                    <h1>Mombasa Mall</h1>
                    <p>Cloud Command Console</p>
                </div>
            </div>
            <div class="sidebar-wordmark-bar">
                <img src="../assets/img/logo-wordmark.png" alt="Mombasa Mall">
                <span class="sidebar-env-tag"><?= $e($src['is_cloud_mirror'] ? 'CLOUD MIRROR' : 'LIVE DB') ?></span>
            </div>
        </div>

        <!-- Edge Gateway Live Telemetry Card -->
        <div class="sidebar-telemetry">
            <div class="telemetry-head">
                <span class="telemetry-status <?= $edge['online'] ? 'online' : 'offline' ?>">
                    <span class="led-dot <?= $edge['online'] ? 'online' : 'offline' ?>"></span>
                    <?= $edge['online'] ? 'EDGE ONLINE' : 'EDGE STANDBY' ?>
                </span>
                <span class="mono" style="font-size:10px; color:#94a3b8;" id="sidebarLastSyncAge"><?= $e($edge['age_text']) ?></span>
            </div>
            <div class="telemetry-meta">
                <div>
                    Gateway IP
                    <strong title="<?= $e($edge['host']) ?>"><?= $e($edge['ip']) ?></strong>
                </div>
                <div>
                    R2 Storage
                    <strong><?= $src['r2_enabled'] ? ($k['r2_media_count'] . ' assets') : 'Standby' ?></strong>
                </div>
            </div>
        </div>

        <nav class="sidebar-nav">
            <div class="nav-group-label">Executive Command</div>
            <button type="button" class="nav-item active" data-section="overview" onclick="CloudConsole.switchSection('overview')">
                <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="9" rx="1"/><rect x="14" y="3" width="7" height="5" rx="1"/><rect x="14" y="12" width="7" height="9" rx="1"/><rect x="3" y="16" width="7" height="5" rx="1"/></svg>
                <span class="nav-item-label">Executive Overview</span>
                <span class="nav-pill <?= $k['utilization_pct'] >= 85 ? 'alert' : 'ok' ?>"><?= $k['utilization_pct'] ?>%</span>
            </button>

            <div class="nav-group-label">Live Operations</div>
            <button type="button" class="nav-item" data-section="sessions" onclick="CloudConsole.switchSection('sessions')">
                <svg viewBox="0 0 24 24"><path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z"/><polyline points="14 2 14 8 20 8"/><line x1="16" y1="13" x2="8" y2="13"/><line x1="16" y1="17" x2="8" y2="17"/></svg>
                <span class="nav-item-label">Sessions &amp; Archive</span>
                <span class="nav-pill"><?= count($data['recent_sessions']) ?></span>
            </button>

            <button type="button" class="nav-item" data-section="media" onclick="CloudConsole.switchSection('media')">
                <svg viewBox="0 0 24 24"><path d="M23 19a2 2 0 0 1-2 2H3a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h4l2-3h6l2 3h4a2 2 0 0 1 2 2z"/><circle cx="12" cy="13" r="4"/></svg>
                <span class="nav-item-label">R2 Vault &amp; ANPR</span>
                <span class="nav-pill"><?= $k['r2_media_count'] ?></span>
            </button>

            <button type="button" class="nav-item" data-section="visitors" onclick="CloudConsole.switchSection('visitors')">
                <svg viewBox="0 0 24 24"><polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/></svg>
                <span class="nav-item-label">Gate Intake Queue</span>
                <span class="nav-pill <?= $data['visitor_stats']['pending'] > 0 ? 'alert' : '' ?>"><?= $data['visitor_stats']['pending'] ?></span>
            </button>

            <div class="nav-group-label">Facility &amp; Registry</div>
            <button type="button" class="nav-item" data-section="vehicles" onclick="CloudConsole.switchSection('vehicles')">
                <svg viewBox="0 0 24 24"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                <span class="nav-item-label">Vehicle Watchlist</span>
                <span class="nav-pill <?= $data['vehicle_counts']['blacklisted'] > 0 ? 'alert' : '' ?>"><?= $data['vehicle_counts']['total'] ?></span>
            </button>

            <button type="button" class="nav-item" data-section="tenants" onclick="CloudConsole.switchSection('tenants')">
                <svg viewBox="0 0 24 24"><path d="M3 9l9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
                <span class="nav-item-label">Tenant Directory</span>
                <span class="nav-pill"><?= count($data['destinations']) ?></span>
            </button>

            <div class="nav-group-label">Governance &amp; Systems</div>
            <button type="button" class="nav-item" data-section="governance" onclick="CloudConsole.switchSection('governance')">
                <svg viewBox="0 0 24 24"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                <span class="nav-item-label">Shifts, Staff &amp; Audit</span>
                <span class="nav-pill"><?= count($data['staff_users']) ?></span>
            </button>

            <button type="button" class="nav-item" data-section="infrastructure" onclick="CloudConsole.switchSection('infrastructure')">
                <svg viewBox="0 0 24 24"><rect x="2" y="2" width="20" height="8" rx="2"/><rect x="2" y="14" width="20" height="8" rx="2"/><line x1="6" y1="6" x2="6.01" y2="6"/><line x1="6" y1="18" x2="6.01" y2="18"/></svg>
                <span class="nav-item-label">Hardware &amp; Sync</span>
                <span class="nav-pill <?= $k['devices_degraded'] > 0 ? 'alert' : 'ok' ?>"><?= $k['devices_healthy'] ?>/<?= $k['devices_total'] ?></span>
            </button>

            <button type="button" class="nav-item" data-section="settings" onclick="CloudConsole.switchSection('settings')">
                <svg viewBox="0 0 24 24"><circle cx="12" cy="12" r="3"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 0 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 0 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 0 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 0 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"/></svg>
                <span class="nav-item-label">Policy &amp; Settings</span>
            </button>

            <div class="nav-group-label">Linked Portals</div>
            <a href="../admin/" target="_blank" rel="noopener" class="nav-item">
                <svg viewBox="0 0 24 24"><path d="M18 13v6a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V8a2 2 0 0 1 2-2h6"/><polyline points="15 3 21 3 21 9"/><line x1="10" y1="14" x2="21" y2="3"/></svg>
                <span class="nav-item-label">Edge Admin Portal</span>
            </a>
            <a href="../guard/" target="_blank" rel="noopener" class="nav-item">
                <svg viewBox="0 0 24 24"><rect x="2" y="3" width="20" height="14" rx="2"/><line x1="8" y1="21" x2="16" y2="21"/><line x1="12" y1="17" x2="12" y2="21"/></svg>
                <span class="nav-item-label">Guard Kiosk</span>
            </a>
        </nav>

        <div class="sidebar-footer">
            <div class="exec-user-card">
                <div class="exec-avatar"><?= $e($initials) ?></div>
                <div class="exec-user-info">
                    <strong title="<?= $e($userFullName) ?>"><?= $e($userFullName) ?></strong>
                    <span><?= $e($userRole) ?> ACCESS</span>
                </div>
            </div>
            <div class="sidebar-footer-links">
                <a href="security.php" class="sidebar-mini-btn">Security</a>
                <a href="login.php?logout=1" class="sidebar-mini-btn danger">Sign Out</a>
            </div>
        </div>
    </aside>

    <div class="sidebar-backdrop" id="sidebarBackdrop" onclick="CloudConsole.closeSidebar()"></div>

    <!-- ====================================================================
         MAIN WORKSPACE STAGE
         ==================================================================== -->
    <main class="console-main">

        <!-- Sticky Command Topbar -->
        <header class="command-topbar">
            <div class="topbar-left">
                <button type="button" class="mobile-menu-btn" onclick="CloudConsole.toggleSidebar()" aria-label="Toggle navigation">
                    <svg viewBox="0 0 24 24" width="18" height="18" stroke="currentColor" fill="none" stroke-width="2"><line x1="3" y1="6" x2="21" y2="6"/><line x1="3" y1="12" x2="21" y2="12"/><line x1="3" y1="18" x2="21" y2="18"/></svg>
                </button>
                <div class="topbar-title-block">
                    <div class="topbar-breadcrumb">
                        <span>MOMBASA MALL // BASEMENT 60-BAY</span>
                        <span>&bull;</span>
                        <span id="topbarGroup">Command</span>
                    </div>
                    <div class="topbar-title" id="topbarTitle">Executive Operations Overview</div>
                </div>
            </div>

            <div class="topbar-right">
                <!-- Reporting Window Selector -->
                <div class="range-segmented" role="group" aria-label="Reporting window">
                    <?php foreach (['today' => 'Today', '7d' => '7D', '30d' => '30D', 'all' => 'All'] as $rKey => $rText): ?>
                        <a href="?range=<?= $rKey ?>" class="range-btn <?= $range === $rKey ? 'active' : '' ?>"><?= $rText ?></a>
                    <?php endforeach; ?>
                </div>

                <!-- Live Clock -->
                <div class="clock-chip" title="East Africa Time (Africa/Nairobi)">
                    <span class="led-dot online" id="autoRefreshDot"></span>
                    <span id="liveEatClock">--:--:-- EAT</span>
                </div>

                <!-- Auto-Refresh Toggle -->
                <button type="button" class="btn btn-outline" onclick="CloudConsole.toggleAutoRefresh()" title="Toggle 30-second live telemetry polling">
                    <span id="autoRefreshLabel">Live 30s</span>
                </button>

                <!-- Sync Edge Button -->
                <button type="button" class="btn btn-sync" id="btnSyncEdge" onclick="CloudConsole.triggerEdgeSync()" title="Push latest on-premise Edge transactions to Cloud Mirror">
                    <svg viewBox="0 0 24 24"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
                    <span id="syncEdgeLabel">Sync Edge</span>
                </button>

                <!-- Executive Print Brief -->
                <button type="button" class="btn btn-outline" onclick="CloudConsole.printBrief()" title="Print or save PDF Executive Brief for Director / Management">
                    <svg viewBox="0 0 24 24"><polyline points="6 9 6 2 18 2 18 9"/><path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2"/><rect x="6" y="14" width="12" height="8"/></svg>
                    <span>Executive Brief</span>
                </button>

                <!-- Theme Toggle -->
                <button type="button" class="btn btn-outline" onclick="CloudConsole.toggleTheme()" title="Switch Light Executive / Dark NOC theme">
                    <span id="themeBtnLabel">Dark NOC</span>
                </button>
            </div>
        </header>

        <div class="console-stage">

            <!-- Formal Boardroom Print Header (visible only when printing / exporting PDF) -->
            <div class="print-brief-header">
                <div style="display:flex; align-items:center; gap:12px;">
                    <img src="../assets/img/logo-icon.png" alt="Mombasa Mall" style="height:36px;">
                    <div>
                        <div style="font-size:16px; font-weight:900; color:#0b1f3a;">MOMBASA MALL — BASEMENT PARKING EXECUTIVE BRIEF</div>
                        <div style="font-size:11px; color:#475569;">Remote Cloud Operations Mirror &bull; Reporting Window: <?= $e($data['range_label']) ?></div>
                    </div>
                </div>
                <div style="text-align:right; font-family:monospace; font-size:10.5px; color:#334155;">
                    <div>Generated: <?= $e($data['generated_at']) ?> EAT</div>
                    <div>Prepared for: Property Management &amp; Directors</div>
                    <div>Operator: <?= $e($userFullName) ?></div>
                </div>
            </div>

            <!-- ============================================================
                 SECTION 1: EXECUTIVE OPERATIONS OVERVIEW
                 ============================================================ -->
            <section id="sec-overview" class="console-section active">

                <!-- Executive Situation Status Ribbon -->
                <div class="situation-bar status-<?= $e($statusClass) ?>">
                    <div class="situation-main">
                        <span class="situation-badge <?= $e($statusClass) ?>">
                            <span class="led-dot <?= $data['status'] === 'NOMINAL' ? 'online' : ($data['status'] === 'CRITICAL' ? 'offline' : 'warn') ?>"></span>
                            <?= $e($statusBadgeText) ?>
                        </span>
                        <div class="situation-summary">
                            <strong><?= $e($data['range_label']) ?></strong> &mdash;
                            <strong><?= $k['occupied'] ?>/<?= $k['capacity'] ?></strong> bays occupied (<?= $k['utilization_pct'] ?>%),
                            <strong><?= $k['period_entries'] ?></strong> vehicle arrivals,
                            <strong><?= $k['devices_healthy'] ?>/<?= $k['devices_total'] ?></strong> hardware subsystems healthy.
                        </div>
                    </div>
                    <div class="situation-meta">
                        <span class="meta-kv">Source: <strong><?= $e($src['label']) ?></strong></span>
                        <span class="meta-kv">Transport: <strong><?= $e($src['transport']) ?></strong></span>
                        <span class="meta-kv" id="lastRefreshedStamp">Snapshot <?= $e(substr($data['generated_at'], 11, 8)) ?> EAT</span>
                    </div>
                </div>

                <!-- Actionable Executive Alerts (Rendered only when real alerts exist) -->
                <?php if (!empty($alerts)): ?>
                    <div class="alerts-grid no-print">
                        <?php foreach ($alerts as $al): ?>
                            <div class="alert-tile level-<?= $e($al['level']) ?>">
                                <div>
                                    <div class="alert-tile-title"><?= $e($al['title']) ?></div>
                                    <div class="alert-tile-desc"><?= $e($al['detail']) ?></div>
                                </div>
                                <button type="button" class="btn btn-outline btn-sm" onclick="CloudConsole.switchSection('<?= $e($al['section']) ?>')">Inspect</button>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <!-- 6 Industrial Executive KPI Telemetry Cards -->
                <div class="kpi-grid">
                    <!-- KPI 1: Live Occupancy -->
                    <div class="kpi-tile" style="--kpi-accent: <?= $k['utilization_pct'] >= 90 ? 'var(--red)' : ($k['utilization_pct'] >= 75 ? 'var(--amber)' : 'var(--brand)') ?>;">
                        <div class="kpi-head">
                            <span class="kpi-label">Live Occupancy</span>
                            <span class="kpi-tag <?= $k['utilization_pct'] >= 90 ? 'down' : ($k['utilization_pct'] >= 75 ? 'warn' : 'up') ?>" id="kpiUtilBadge"><?= $k['utilization_pct'] ?>%</span>
                        </div>
                        <div class="kpi-value-row">
                            <span class="kpi-value" id="kpiOccupiedVal"><?= $k['occupied'] ?></span>
                            <span class="kpi-denom">/ <?= $k['capacity'] ?> bays</span>
                        </div>
                        <div class="kpi-mini-bar">
                            <span id="kpiOccupancyBar" style="width:<?= $k['utilization_pct'] ?>%; background:<?= $k['utilization_pct'] >= 90 ? 'var(--red)' : ($k['utilization_pct'] >= 75 ? 'var(--amber)' : 'var(--brand)') ?>;"></span>
                        </div>
                        <div class="kpi-foot">
                            <span id="kpiAvailableSub"><?= $k['available'] ?> free bays</span>
                            <strong>Basement B1</strong>
                        </div>
                    </div>

                    <!-- KPI 2: Period Arrivals -->
                    <div class="kpi-tile" style="--kpi-accent: var(--cyan);">
                        <div class="kpi-head">
                            <span class="kpi-label"><?= $range === 'today' ? "Today's Arrivals" : 'Period Arrivals' ?></span>
                            <?php if ($range === 'today' && $k['entry_delta_pct'] !== null): ?>
                                <span class="kpi-tag <?= $k['entry_delta_pct'] >= 0 ? 'up' : 'down' ?>">
                                    <?= ($k['entry_delta_pct'] >= 0 ? '+' : '') . $k['entry_delta_pct'] ?>% vs yday
                                </span>
                            <?php else: ?>
                                <span class="kpi-tag">Gate 1</span>
                            <?php endif; ?>
                        </div>
                        <div class="kpi-value-row">
                            <span class="kpi-value" id="kpiEntriesVal"><?= number_format($k['period_entries']) ?></span>
                            <span class="kpi-denom">vehicles</span>
                        </div>
                        <div class="kpi-foot">
                            <span>Peak: <?= $e($k['peak_hour_label']) ?></span>
                            <strong><?= $k['peak_hour_count'] ?>/hr</strong>
                        </div>
                    </div>

                    <!-- KPI 3: Departures & Clearance -->
                    <div class="kpi-tile" style="--kpi-accent: var(--green);">
                        <div class="kpi-head">
                            <span class="kpi-label"><?= $range === 'today' ? "Today's Exits" : 'Period Exits' ?></span>
                            <span class="kpi-tag up" id="kpiClearanceSub"><?= $k['clearance_rate_pct'] ?>% clearance</span>
                        </div>
                        <div class="kpi-value-row">
                            <span class="kpi-value" id="kpiExitsVal"><?= number_format($k['period_exits']) ?></span>
                            <span class="kpi-denom">cleared</span>
                        </div>
                        <div class="kpi-foot">
                            <span>Gate 2 Exit</span>
                            <strong><?= number_format($k['total_sessions']) ?> total</strong>
                        </div>
                    </div>

                    <!-- KPI 4: Average Customer Dwell -->
                    <div class="kpi-tile" style="--kpi-accent: var(--indigo);">
                        <div class="kpi-head">
                            <span class="kpi-label">Avg Shopper Dwell</span>
                            <span class="kpi-tag up"><?= $k['compliance_2h_pct'] ?>% &le;2h</span>
                        </div>
                        <div class="kpi-value-row">
                            <span class="kpi-value" id="kpiDwellVal"><?= $e($k['avg_dwell_text']) ?></span>
                        </div>
                        <div class="kpi-foot">
                            <span>Max stay: <?= $e($k['max_dwell_text']) ?></span>
                            <strong>Free: <?= $k['free_limit_hours'] ?>h</strong>
                        </div>
                    </div>

                    <!-- KPI 5: Overstay & Long-Stay Watch -->
                    <div class="kpi-tile" style="--kpi-accent: <?= $k['long_stay_count'] > 0 ? 'var(--red)' : ($k['overstay_2h_count'] > 0 ? 'var(--amber)' : 'var(--green)') ?>;">
                        <div class="kpi-head">
                            <span class="kpi-label">Active Overstays</span>
                            <span class="kpi-tag <?= $k['long_stay_count'] > 0 ? 'down' : ($k['overstay_2h_count'] > 0 ? 'warn' : 'up') ?>">
                                <?= $k['long_stay_count'] ?> &ge;<?= $k['long_stay_hours'] ?>h
                            </span>
                        </div>
                        <div class="kpi-value-row">
                            <span class="kpi-value" id="kpiOverstayVal"><?= $k['overstay_2h_count'] ?></span>
                            <span class="kpi-denom">&gt;2h limit</span>
                        </div>
                        <div class="kpi-foot">
                            <?php if ($k['longest_active']): ?>
                                <span>Longest: <?= $e($k['longest_active']['formatted_plate']) ?></span>
                                <strong><?= $e($k['longest_active']['dwell_text']) ?></strong>
                            <?php else: ?>
                                <span>All active stays nominal</span>
                                <strong>Clear</strong>
                            <?php endif; ?>
                        </div>
                    </div>

                    <!-- KPI 6: Cloud & R2 Evidence Integrity -->
                    <div class="kpi-tile" style="--kpi-accent: var(--brand);">
                        <div class="kpi-head">
                            <span class="kpi-label">Cloud &amp; R2 Vault</span>
                            <span class="kpi-tag <?= $src['r2_enabled'] ? 'up' : '' ?>"><?= $src['r2_enabled'] ? 'R2 ACTIVE' : 'R2 STANDBY' ?></span>
                        </div>
                        <div class="kpi-value-row">
                            <span class="kpi-value" id="kpiR2CountVal"><?= number_format($k['r2_media_count']) ?></span>
                            <span class="kpi-denom">photos</span>
                        </div>
                        <div class="kpi-foot">
                            <span>Vault size: <?= $e($k['r2_media_size']) ?></span>
                            <strong><?= $src['unsynced_pending'] ?> queued</strong>
                        </div>
                    </div>
                </div>

                <!-- Primary Analytics Row: Hourly Flow + 60-Bay Live Basement Matrix -->
                <div class="grid-2-1">
                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Today's Hourly Gate Traffic (Arrivals vs Departures)</div>
                                <div class="panel-sub">Real-time Gate 1 entries against Gate 2 clearances (00:00–23:00 EAT)</div>
                            </div>
                            <span class="panel-chip brand">Peak: <?= $e($k['peak_hour_label']) ?></span>
                        </div>
                        <div class="panel-body">
                            <div class="chart-stage">
                                <canvas id="chartHourlyFlow"></canvas>
                            </div>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Live <?= $k['capacity'] ?>-Bay Basement Matrix</div>
                                <div class="panel-sub">Hover any occupied bay for plate, destination &amp; dwell</div>
                            </div>
                            <span class="panel-chip <?= $k['utilization_pct'] >= 90 ? 'red' : ($k['utilization_pct'] >= 75 ? 'amber' : 'green') ?>">
                                <?= $k['available'] ?> Available
                            </span>
                        </div>
                        <div class="panel-body">
                            <div class="bay-summary-top">
                                <div class="bay-big-pct" id="bayPctBig" style="color:<?= $k['utilization_pct'] >= 90 ? 'var(--red)' : ($k['utilization_pct'] >= 75 ? 'var(--amber)' : 'var(--brand)') ?>;">
                                    <?= $k['utilization_pct'] ?>%
                                </div>
                                <div class="mono" style="font-size:12px; color:var(--text-secondary); font-weight:700;">
                                    <?= $k['occupied'] ?> OCCUPIED &bull; <?= $k['available'] ?> FREE
                                </div>
                            </div>
                            <div class="bay-matrix" role="img" aria-label="60-bay live occupancy grid">
                                <?php foreach ($baySlots as $slot): ?>
                                    <div class="bay-cell <?= $slot['state'] ?>" title="<?= $e($slot['title']) ?>">
                                        <?= sprintf('%02d', $slot['num']) ?>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                            <div class="bay-legend">
                                <span class="bay-legend-item"><span class="bay-swatch free"></span>Free (<?= $k['available'] ?>)</span>
                                <span class="bay-legend-item"><span class="bay-swatch occupied"></span>&lt;2h (<?= max(0, $k['occupied'] - $k['overstay_2h_count']) ?>)</span>
                                <span class="bay-legend-item"><span class="bay-swatch overstay"></span>&ge;2h (<?= max(0, $k['overstay_2h_count'] - $k['long_stay_count']) ?>)</span>
                                <span class="bay-legend-item"><span class="bay-swatch longstay"></span>&ge;<?= $k['long_stay_hours'] ?>h (<?= $k['long_stay_count'] ?>)</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Secondary Executive Analytics Row: 14-Day Trend + Top Mall Retail Destinations -->
                <div class="grid-2">
                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">14-Day Vehicle Throughput &amp; Dwell Trend</div>
                                <div class="panel-sub">Daily entry volume (bars) correlated with average shopping duration (line)</div>
                            </div>
                            <span class="panel-chip">Rolling 14 Days</span>
                        </div>
                        <div class="panel-body">
                            <div class="chart-stage">
                                <canvas id="chartDailyTrend"></canvas>
                            </div>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Top Retail Destinations — Footfall &amp; Dwell</div>
                                <div class="panel-sub">Highest-drawing Mombasa Mall anchor tenants (<?= $e($data['range_label']) ?>)</div>
                            </div>
                            <span class="panel-chip brand"><?= count($data['dest_stats']) ?> Active Stores</span>
                        </div>
                        <div class="panel-body">
                            <?php if (empty($data['dest_stats'])): ?>
                                <div class="empty-state">
                                    <strong>No destination visits recorded in this period</strong>
                                    <p>Switch the reporting window to 7D, 30D, or All Time — or sync the Edge Gateway to pull latest mall traffic.</p>
                                </div>
                            <?php else: ?>
                                <div class="chart-stage">
                                    <canvas id="chartTopDestinations"></canvas>
                                </div>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <!-- Third Analytics Row: Entry Channels + Dwell Bands + Top Tenant Table -->
                <div class="grid-3">
                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Gate Entry Channel Mix</div>
                                <div class="panel-sub">Automation vs manual intake split</div>
                            </div>
                        </div>
                        <div class="panel-body">
                            <div class="channel-grid">
                                <div style="height:145px; position:relative;">
                                    <canvas id="chartEntryChannels"></canvas>
                                </div>
                                <div class="channel-legend">
                                    <div class="channel-row">
                                        <span class="channel-label"><span class="channel-dot" style="background:var(--green);"></span>Mobile QR</span>
                                        <span class="channel-count"><?= $data['entry_methods']['self_signin'] ?> (<?= round(($data['entry_methods']['self_signin'] / $channelTotal) * 100) ?>%)</span>
                                    </div>
                                    <div class="channel-row">
                                        <span class="channel-label"><span class="channel-dot" style="background:var(--brand);"></span>Dahua ANPR</span>
                                        <span class="channel-count"><?= $data['entry_methods']['alpr'] ?> (<?= round(($data['entry_methods']['alpr'] / $channelTotal) * 100) ?>%)</span>
                                    </div>
                                    <div class="channel-row">
                                        <span class="channel-label"><span class="channel-dot" style="background:var(--amber);"></span>Guard Manual</span>
                                        <span class="channel-count"><?= $data['entry_methods']['manual'] ?> (<?= round(($data['entry_methods']['manual'] / $channelTotal) * 100) ?>%)</span>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Dwell Duration Distribution</div>
                                <div class="panel-sub">Completed visits grouped by stay length</div>
                            </div>
                            <span class="panel-chip green"><?= $k['compliance_2h_pct'] ?>% Within 2h</span>
                        </div>
                        <div class="panel-body">
                            <div class="metric-bars">
                                <?php foreach ($dwellBandDefs as $bKey => $bDef):
                                    $cnt = (int)($data['dwell_bands'][$bKey] ?? 0);
                                    $pct = array_sum($data['dwell_bands']) > 0 ? round(($cnt / $dwellBandTotal) * 100) : 0;
                                ?>
                                    <div class="metric-bar-row">
                                        <div class="metric-bar-meta">
                                            <span class="metric-bar-name"><?= $e($bDef['label']) ?></span>
                                            <span class="metric-bar-val"><?= $cnt ?> (<?= $pct ?>%)</span>
                                        </div>
                                        <div class="metric-track">
                                            <div class="metric-fill" style="width:<?= $pct ?>%; background:<?= $bDef['color'] ?>;"></div>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Currently Inside Basement</div>
                                <div class="panel-sub">Longest parked active vehicles (live watchlist)</div>
                            </div>
                            <button type="button" class="btn btn-outline btn-sm no-print" onclick="CloudConsole.switchSection('sessions'); CloudConsole.setSessionStatusFilter('active');">All Active</button>
                        </div>
                        <div class="table-scroll">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Plate</th>
                                        <th>Destination</th>
                                        <th>Dwell</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($data['active_vehicles'])): ?>
                                        <tr><td colspan="3"><div class="empty-state" style="padding:22px 10px;"><strong>Basement currently clear</strong><p>0 active vehicles parked.</p></div></td></tr>
                                    <?php else: ?>
                                        <?php foreach (array_slice($data['active_vehicles'], 0, 6) as $av): ?>
                                            <tr>
                                                <td>
                                                    <span class="plate-ke"><span class="ke-tag">KE</span><?= $e($av['formatted_plate']) ?></span>
                                                </td>
                                                <td>
                                                    <div class="cell-primary"><?= $e($av['destination'] ?: 'Mall Visitor') ?></div>
                                                    <div class="cell-sub"><?= $e($av['driver_name']) ?></div>
                                                </td>
                                                <td>
                                                    <span class="tag <?= $av['is_long_stay'] ? 'tag-critical' : ($av['is_overstay'] ? 'tag-overstay' : 'tag-active') ?>">
                                                        <?= $e($av['dwell_text']) ?>
                                                    </span>
                                                </td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Live Gate Traffic Feed (Latest 10) -->
                <div class="panel panel-mb">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Live Gate Transaction Feed (Latest 10)</div>
                            <div class="panel-sub">Real-time mirrored stream from Gate 1 Entrance and Gate 2 Exit</div>
                        </div>
                        <div style="display:flex; gap:8px;" class="no-print">
                            <a href="api/export_csv.php?status=all&amp;range=<?= $e($range) ?>" class="btn btn-outline btn-sm">Export CSV</a>
                            <button type="button" class="btn btn-primary btn-sm" onclick="CloudConsole.switchSection('sessions')">Open Full Archive &rarr;</button>
                        </div>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Ticket ID</th>
                                    <th>Plate</th>
                                    <th>Driver &amp; Contact</th>
                                    <th>Destination</th>
                                    <th>Entry Time</th>
                                    <th>Exit Time</th>
                                    <th>Dwell</th>
                                    <th>Method</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['recent_sessions'])): ?>
                                    <tr><td colspan="9"><div class="empty-state"><strong>No parking sessions synchronized yet</strong><p>Once Gate 1 admits vehicles and the Edge Gateway syncs, live sessions appear here automatically.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach (array_slice($data['recent_sessions'], 0, 10) as $s): ?>
                                        <tr>
                                            <td class="mono" style="font-weight:700;"><?= $e($s['ticket_id']) ?></td>
                                            <td><span class="plate-ke"><span class="ke-tag">KE</span><?= $e($s['formatted_plate']) ?></span></td>
                                            <td>
                                                <div class="cell-primary"><?= $e($s['driver_name']) ?></div>
                                                <div class="cell-sub mono"><?= $e($s['driver_phone']) ?></div>
                                            </td>
                                            <td><?= $e($s['destination']) ?></td>
                                            <td class="mono" style="font-size:11.5px;"><?= $e($s['entry_time']) ?></td>
                                            <td class="mono" style="font-size:11.5px;"><?= $s['exit_time'] ? $e($s['exit_time']) : '<span style="color:var(--green);font-weight:700;">Inside Now</span>' ?></td>
                                            <td class="mono" style="font-weight:700; color:<?= $s['resolved_dwell_mins'] > 120 ? 'var(--red)' : 'var(--text-primary)' ?>;"><?= $e($s['dwell_text']) ?></td>
                                            <td><span class="tag tag-muted"><?= $e(str_replace('_', ' ', (string)($s['entry_method'] ?? 'alpr'))) ?></span></td>
                                            <td>
                                                <?php if ($s['is_long_stay']): ?>
                                                    <span class="tag tag-critical">LONG STAY</span>
                                                <?php elseif ($s['is_overstay']): ?>
                                                    <span class="tag tag-overstay">OVERSTAY</span>
                                                <?php else: ?>
                                                    <span class="tag tag-<?= strtolower($e($s['status'])) ?>"><?= $e($s['status']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ============================================================
                 SECTION 2: ALL SESSIONS & TRAFFIC ARCHIVE
                 ============================================================ -->
            <section id="sec-sessions" class="console-section">
                <div class="panel">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Synchronized Parking Sessions Archive</div>
                            <div class="panel-sub">Showing <strong id="sessionsVisibleCount"><?= count($data['recent_sessions']) ?></strong> of <?= count($data['recent_sessions']) ?> most recent mirrored records (<?= number_format($k['total_sessions']) ?> total stored)</div>
                        </div>
                        <a href="api/export_csv.php?status=all&amp;range=<?= $e($range) ?>" id="sessionsExportLink" class="btn btn-primary">
                            <svg viewBox="0 0 24 24"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
                            <span>Export Excel CSV</span>
                        </a>
                    </div>

                    <div class="filter-bar">
                        <div class="pill-group">
                            <button type="button" class="filter-pill active" data-sfilter="all" onclick="CloudConsole.setSessionStatusFilter('all')">All (<?= count($data['recent_sessions']) ?>)</button>
                            <button type="button" class="filter-pill" data-sfilter="active" onclick="CloudConsole.setSessionStatusFilter('active')">Inside Now (<?= $k['occupied'] ?>)</button>
                            <button type="button" class="filter-pill" data-sfilter="exited_today" onclick="CloudConsole.setSessionStatusFilter('exited_today')">Exited Today (<?= $k['today_exits'] ?>)</button>
                            <button type="button" class="filter-pill" data-sfilter="completed" onclick="CloudConsole.setSessionStatusFilter('completed')">All Completed</button>
                            <button type="button" class="filter-pill" data-sfilter="overstay" onclick="CloudConsole.setSessionStatusFilter('overstay')">Overstay &gt;2h (<?= $k['overstay_2h_count'] ?>)</button>
                            <button type="button" class="filter-pill" data-sfilter="longstay" onclick="CloudConsole.setSessionStatusFilter('longstay')">Long Stay &ge;<?= $k['long_stay_hours'] ?>h (<?= $k['long_stay_count'] ?>)</button>
                        </div>

                        <div style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
                            <select class="select-inline" onchange="CloudConsole.setSessionMethodFilter(this.value)" aria-label="Filter by entry method">
                                <option value="all">All Methods</option>
                                <option value="self_signin">Mobile QR</option>
                                <option value="alpr">Dahua ANPR</option>
                                <option value="manual">Guard Manual</option>
                            </select>
                            <div class="search-box">
                                <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                                <input type="text" placeholder="Search plate, ticket, driver, store…" oninput="CloudConsole.setSessionSearch(this.value)">
                            </div>
                        </div>
                    </div>

                    <div class="table-scroll">
                        <table class="data-table" id="cloudSessionsTable">
                            <thead>
                                <tr>
                                    <th>Ticket ID</th>
                                    <th>Plate</th>
                                    <th>Driver &amp; Phone</th>
                                    <th>Destination</th>
                                    <th>Entry</th>
                                    <th>Exit</th>
                                    <th>Dwell</th>
                                    <th>R2 Evidence</th>
                                    <th>Method</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['recent_sessions'])): ?>
                                    <tr><td colspan="10"><div class="empty-state"><strong>No records available</strong><p>Trigger an Edge sync to mirror vehicle sessions.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach ($data['recent_sessions'] as $s):
                                        $methodClean = strtolower((string)($s['entry_method'] ?? 'alpr'));
                                        $searchHay = strtolower($s['ticket_id'] . ' ' . $s['plate_number'] . ' ' . $s['formatted_plate'] . ' ' . $s['driver_name'] . ' ' . $s['driver_phone'] . ' ' . $s['destination']);
                                    ?>
                                        <tr data-row="session"
                                            data-status="<?= strtolower($e($s['status'])) ?>"
                                            data-overstay="<?= $s['is_overstay'] ? '1' : '0' ?>"
                                            data-longstay="<?= $s['is_long_stay'] ? '1' : '0' ?>"
                                            data-exittoday="<?= !empty($s['is_exit_today']) ? '1' : '0' ?>"
                                            data-method="<?= $e($methodClean) ?>"
                                            data-search="<?= $e($searchHay) ?>">
                                            <td class="mono" style="font-weight:700;"><?= $e($s['ticket_id']) ?></td>
                                            <td><span class="plate-ke"><span class="ke-tag">KE</span><?= $e($s['formatted_plate']) ?></span></td>
                                            <td>
                                                <div class="cell-primary"><?= $e($s['driver_name']) ?></div>
                                                <div class="cell-sub mono"><?= $e($s['driver_phone']) ?></div>
                                            </td>
                                            <td><?= $e($s['destination']) ?></td>
                                            <td class="mono" style="font-size:11.5px;"><?= $e($s['entry_time']) ?></td>
                                            <td class="mono" style="font-size:11.5px;"><?= $s['exit_time'] ? $e($s['exit_time']) : '<span style="color:var(--green);font-weight:700;">Inside</span>' ?></td>
                                            <td class="mono" style="font-weight:700; color:<?= $s['resolved_dwell_mins'] > 120 ? 'var(--red)' : 'var(--text-primary)' ?>;">
                                                <?= $e($s['dwell_text']) ?>
                                            </td>
                                            <td>
                                                <?php if ($s['entry_photo_url'] || $s['exit_photo_url']): ?>
                                                    <div style="display:flex; gap:5px;">
                                                        <?php if ($s['entry_photo_url']): ?>
                                                            <button type="button" class="btn btn-outline btn-sm"
                                                                onclick="CloudConsole.openPhotoModal(<?= $e(json_encode($s['entry_photo_url'])) ?>, <?= $e(json_encode($s['formatted_plate'] . ' — Gate 1 Entry')) ?>, <?= $e(json_encode($s['ticket_id'] . ' • ' . $s['entry_time'])) ?>)">Entry</button>
                                                        <?php endif; ?>
                                                        <?php if ($s['exit_photo_url']): ?>
                                                            <button type="button" class="btn btn-outline btn-sm"
                                                                onclick="CloudConsole.openPhotoModal(<?= $e(json_encode($s['exit_photo_url'])) ?>, <?= $e(json_encode($s['formatted_plate'] . ' — Gate 2 Exit')) ?>, <?= $e(json_encode($s['ticket_id'] . ' • ' . ($s['exit_time'] ?? ''))) ?>)">Exit</button>
                                                        <?php endif; ?>
                                                    </div>
                                                <?php else: ?>
                                                    <span style="color:var(--text-muted); font-size:11px;">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td><span class="tag tag-muted"><?= $e(str_replace('_', ' ', $methodClean)) ?></span></td>
                                            <td>
                                                <?php if ($s['is_long_stay']): ?>
                                                    <span class="tag tag-critical">LONG STAY</span>
                                                <?php elseif ($s['is_overstay']): ?>
                                                    <span class="tag tag-overstay">OVERSTAY</span>
                                                <?php else: ?>
                                                    <span class="tag tag-<?= strtolower($e($s['status'])) ?>"><?= $e($s['status']) ?></span>
                                                <?php endif; ?>
                                            </td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ============================================================
                 SECTION 3: CLOUDFLARE R2 MEDIA VAULT & ANPR TELEMETRY
                 ============================================================ -->
            <section id="sec-media" class="console-section">
                <div class="kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));">
                    <div class="kpi-tile" style="--kpi-accent: var(--brand);">
                        <div class="kpi-head"><span class="kpi-label">R2 Object Storage</span><span class="kpi-tag <?= $src['r2_enabled'] ? 'up' : '' ?>"><?= $src['r2_enabled'] ? 'ACTIVE' : 'STANDBY' ?></span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= number_format($k['r2_media_count']) ?></span><span class="kpi-denom">assets</span></div>
                        <div class="kpi-foot"><span>Bucket</span><strong class="mono"><?= $e($src['r2_bucket']) ?></strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--cyan);">
                        <div class="kpi-head"><span class="kpi-label">Stored Footprint</span><span class="kpi-tag">Optimized JPEG</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $e($k['r2_media_size']) ?></span></div>
                        <div class="kpi-foot"><span>SHA-256 Deduplicated</span><strong>Zero egress</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--green);">
                        <div class="kpi-head"><span class="kpi-label">ANPR Reads Today</span><span class="kpi-tag">Dahua ITC</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= number_format($k['alpr_today_count']) ?></span><span class="kpi-denom">plates</span></div>
                        <div class="kpi-foot"><span>Entrance &amp; Exit</span><strong>Dual Camera</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--indigo);">
                        <div class="kpi-head"><span class="kpi-label">Avg OCR Confidence</span><span class="kpi-tag up">Threshold 70%</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $k['alpr_avg_conf_pct'] ?>%</span></div>
                        <div class="kpi-foot"><span>Today's detections</span><strong>Automated</strong></div>
                    </div>
                </div>

                <!-- R2 Photo Vault Grid -->
                <div class="panel panel-mb">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Cloudflare R2 Visual Evidence Vault</div>
                            <div class="panel-sub">Latest gate and ANPR snapshots mirrored from the basement cameras</div>
                        </div>
                        <span class="panel-chip brand"><?= count($data['media_assets']) ?> Latest Captures</span>
                    </div>
                    <div class="panel-body">
                        <?php if (empty($data['media_assets'])): ?>
                            <div class="empty-state">
                                <strong>No R2 snapshots cataloged yet</strong>
                                <p>When Cloudflare R2 sync is enabled and cameras capture entry/exit plates, thumbnails appear here with signed URLs.</p>
                            </div>
                        <?php else: ?>
                            <div class="media-grid">
                                <?php foreach ($data['media_assets'] as $m): ?>
                                    <div class="media-card">
                                        <div class="media-thumb" onclick="CloudConsole.openPhotoModal(<?= $e(json_encode($m['display_url'] ?: '')) ?>, <?= $e(json_encode($m['entity_ref'] . ' — ' . strtoupper((string)$m['media_role']))) ?>, <?= $e(json_encode(($m['captured_at'] ?: $m['uploaded_at']) . ' • ' . $m['size_label'])) ?>)">
                                            <?php if (!empty($m['display_url'])): ?>
                                                <img src="<?= $e($m['display_url']) ?>" alt="<?= $e($m['entity_ref']) ?>" loading="lazy">
                                            <?php endif; ?>
                                            <span class="media-thumb-role"><?= $e(str_replace('_', ' ', (string)$m['media_role'])) ?></span>
                                        </div>
                                        <div class="media-meta">
                                            <strong><?= $e($m['entity_ref'] ?: $m['object_key']) ?></strong>
                                            <span class="mono"><?= $e($m['captured_at'] ?: $m['uploaded_at']) ?> &bull; <?= $e($m['size_label']) ?></span>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                </div>

                <!-- Recent ANPR Camera OCR Feed -->
                <div class="panel">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Recent Dahua ANPR OCR Detections</div>
                            <div class="panel-sub">Optical plate recognition log synced from Gate 1 (<?= $e($edge['cam_entrance_ip']) ?>) &amp; Gate 2 (<?= $e($edge['cam_exit_ip']) ?>)</div>
                        </div>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Camera</th>
                                    <th>Recognized Plate</th>
                                    <th>Raw OCR</th>
                                    <th>Confidence</th>
                                    <th>Snapshot</th>
                                    <th>Captured At</th>
                                    <th>Age</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['alpr_detections'])): ?>
                                    <tr><td colspan="7"><div class="empty-state"><strong>No ANPR detections recorded</strong><p>Entrance and exit camera OCR reads will stream here once synchronized.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach ($data['alpr_detections'] as $det): ?>
                                        <tr>
                                            <td><span class="tag <?= $det['camera'] === 'entrance' ? 'tag-active' : 'tag-completed' ?>"><?= strtoupper($e($det['camera'])) ?></span></td>
                                            <td><span class="plate-ke"><span class="ke-tag">KE</span><?= $e($det['formatted_plate']) ?></span></td>
                                            <td class="mono" style="color:var(--text-muted);"><?= $e($det['plate_raw']) ?></td>
                                            <td>
                                                <div class="conf-wrap">
                                                    <div class="conf-bar"><span style="width:<?= $det['confidence_pct'] ?>%; background:<?= $det['confidence_pct'] >= 85 ? 'var(--green)' : ($det['confidence_pct'] >= 70 ? 'var(--amber)' : 'var(--red)') ?>;"></span></div>
                                                    <span class="mono" style="font-weight:700; font-size:11.5px;"><?= $det['confidence_pct'] ?>%</span>
                                                </div>
                                            </td>
                                            <td>
                                                <?php if (!empty($det['photo_url'])): ?>
                                                    <button type="button" class="btn btn-outline btn-sm" onclick="CloudConsole.openPhotoModal(<?= $e(json_encode($det['photo_url'])) ?>, <?= $e(json_encode($det['formatted_plate'] . ' — ANPR ' . strtoupper((string)$det['camera']))) ?>, <?= $e(json_encode($det['created_at'])) ?>)">View</button>
                                                <?php else: ?>
                                                    <span style="color:var(--text-muted);">—</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="mono" style="font-size:11.5px;"><?= $e($det['created_at']) ?></td>
                                            <td class="mono" style="color:var(--text-muted); font-size:11.5px;"><?= $e($det['age_text']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ============================================================
                 SECTION 4: GATE INTAKE & MOBILE QR QUEUE
                 ============================================================ -->
            <section id="sec-visitors" class="console-section">
                <div class="kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(200px, 1fr));">
                    <div class="kpi-tile" style="--kpi-accent: var(--amber);">
                        <div class="kpi-head"><span class="kpi-label">Awaiting Guard</span><span class="kpi-tag warn">7-Day</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['visitor_stats']['pending'] ?></span><span class="kpi-denom">pending</span></div>
                        <div class="kpi-foot"><span>Gate 1 Queue</span><strong>Live</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--green);">
                        <div class="kpi-head"><span class="kpi-label">Approved</span><span class="kpi-tag up">Admitted</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['visitor_stats']['approved'] ?></span><span class="kpi-denom">vehicles</span></div>
                        <div class="kpi-foot"><span>Last 7 Days</span><strong>Gate 1</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--red);">
                        <div class="kpi-head"><span class="kpi-label">Rejected / Denied</span><span class="kpi-tag">Security</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['visitor_stats']['rejected'] ?></span><span class="kpi-denom">requests</span></div>
                        <div class="kpi-foot"><span>Last 7 Days</span><strong>Audited</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--brand);">
                        <div class="kpi-head"><span class="kpi-label">Mobile QR Check-Ins</span><span class="kpi-tag">Self-Service</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['visitor_stats']['self_signin'] ?></span><span class="kpi-denom">/ <?= $data['visitor_stats']['total'] ?></span></div>
                        <div class="kpi-foot"><span>Digital adoption</span><strong><?= $data['visitor_stats']['total'] > 0 ? round(($data['visitor_stats']['self_signin'] / $data['visitor_stats']['total']) * 100) : 0 ?>%</strong></div>
                    </div>
                </div>

                <div class="panel">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Gate 1 Driver Intake &amp; Mobile QR Queue</div>
                            <div class="panel-sub">Recent driver self-registrations and camera captures awaiting or cleared by gate security</div>
                        </div>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Req #</th>
                                    <th>Plate</th>
                                    <th>Driver</th>
                                    <th>Mobile</th>
                                    <th>Destination</th>
                                    <th>Source</th>
                                    <th>Elapsed</th>
                                    <th>Timestamp</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['visitors'])): ?>
                                    <tr><td colspan="9"><div class="empty-state"><strong>No visitor intake requests recorded</strong><p>QR check-ins submitted by arriving drivers appear here in real time.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach ($data['visitors'] as $v): ?>
                                        <tr>
                                            <td class="mono">#<?= (int)$v['id'] ?></td>
                                            <td><span class="plate-ke"><span class="ke-tag">KE</span><?= $e($v['formatted_plate']) ?></span></td>
                                            <td class="cell-primary"><?= $e($v['driver_name']) ?></td>
                                            <td class="mono"><?= $e($v['driver_phone']) ?></td>
                                            <td><?= $e($v['destination']) ?></td>
                                            <td><span class="tag <?= $v['source'] === 'self_signin' ? 'tag-active' : 'tag-info' ?>"><?= $v['source'] === 'self_signin' ? 'MOBILE QR' : 'ANPR CAM' ?></span></td>
                                            <td class="mono" style="color:var(--text-muted);"><?= $e($v['wait_text']) ?> ago</td>
                                            <td class="mono" style="font-size:11.5px;"><?= $e($v['created_at']) ?></td>
                                            <td><span class="tag tag-<?= strtolower($e($v['status'])) ?>"><?= $e($v['status']) ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ============================================================
                 SECTION 5: VEHICLE REGISTRY & SECURITY WATCHLIST
                 ============================================================ -->
            <section id="sec-vehicles" class="console-section">
                <div class="kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(175px, 1fr));">
                    <div class="kpi-tile" style="--kpi-accent: var(--brand);">
                        <div class="kpi-head"><span class="kpi-label">Total Profiles</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['vehicle_counts']['total'] ?></span></div>
                        <div class="kpi-foot"><span>Registered plates</span><strong>Databank</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--cyan);">
                        <div class="kpi-head"><span class="kpi-label">Frequent Visitors</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['vehicle_counts']['frequent'] ?></span></div>
                        <div class="kpi-foot"><span>&ge;3 visits</span><strong>Repeat</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--amber);">
                        <div class="kpi-head"><span class="kpi-label">VIP &amp; Directors</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['vehicle_counts']['vip'] ?></span></div>
                        <div class="kpi-foot"><span>Priority access</span><strong>VIP</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--indigo);">
                        <div class="kpi-head"><span class="kpi-label">Tenants &amp; Staff</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['vehicle_counts']['tenant'] + $data['vehicle_counts']['staff'] ?></span></div>
                        <div class="kpi-foot"><span>Permitted bays</span><strong>Mall Ops</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--red);">
                        <div class="kpi-head"><span class="kpi-label">Security Watchlist</span><span class="kpi-tag down">ALERT</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $data['vehicle_counts']['blacklisted'] ?></span></div>
                        <div class="kpi-foot"><span>Blacklisted plates</span><strong>Do Not Admit</strong></div>
                    </div>
                </div>

                <div class="panel">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Authorized Vehicles &amp; Security Watchlist</div>
                            <div class="panel-sub">Showing <strong id="vehiclesVisibleCount"><?= count($data['registered_vehicles']) ?></strong> registered vehicle profiles</div>
                        </div>
                    </div>
                    <div class="filter-bar">
                        <div class="pill-group">
                            <button type="button" class="filter-pill active" data-vfilter="all" onclick="CloudConsole.setVehicleCategoryFilter('all')">All (<?= $data['vehicle_counts']['total'] ?>)</button>
                            <button type="button" class="filter-pill" data-vfilter="blacklisted" onclick="CloudConsole.setVehicleCategoryFilter('blacklisted')">Watchlist (<?= $data['vehicle_counts']['blacklisted'] ?>)</button>
                            <button type="button" class="filter-pill" data-vfilter="vip" onclick="CloudConsole.setVehicleCategoryFilter('vip')">VIP (<?= $data['vehicle_counts']['vip'] ?>)</button>
                            <button type="button" class="filter-pill" data-vfilter="frequent" onclick="CloudConsole.setVehicleCategoryFilter('frequent')">Frequent (<?= $data['vehicle_counts']['frequent'] ?>)</button>
                            <button type="button" class="filter-pill" data-vfilter="tenant" onclick="CloudConsole.setVehicleCategoryFilter('tenant')">Tenants (<?= $data['vehicle_counts']['tenant'] ?>)</button>
                            <button type="button" class="filter-pill" data-vfilter="staff" onclick="CloudConsole.setVehicleCategoryFilter('staff')">Staff (<?= $data['vehicle_counts']['staff'] ?>)</button>
                        </div>
                        <div class="search-box">
                            <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <input type="text" placeholder="Search plate, owner, phone, notes…" oninput="CloudConsole.setVehicleSearch(this.value)">
                        </div>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table" id="cloudVehiclesTable">
                            <thead>
                                <tr>
                                    <th>Plate</th>
                                    <th>Owner / Driver</th>
                                    <th>Contact</th>
                                    <th>Classification</th>
                                    <th>Visits</th>
                                    <th>Security Notes</th>
                                    <th>Status</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['registered_vehicles'])): ?>
                                    <tr><td colspan="7"><div class="empty-state"><strong>No vehicle profiles mirrored yet</strong><p>VIP, tenant, staff, frequent visitor, and watchlist entries sync automatically from the Edge Databank.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach ($data['registered_vehicles'] as $rv):
                                        $cat = strtolower((string)($rv['category'] ?? 'regular'));
                                        $vSearch = strtolower($rv['plate_number'] . ' ' . $rv['formatted_plate'] . ' ' . ($rv['owner_name'] ?? '') . ' ' . ($rv['phone'] ?? '') . ' ' . ($rv['notes'] ?? ''));
                                    ?>
                                        <tr data-row="vehicle"
                                            data-category="<?= $e($cat) ?>"
                                            data-frequent="<?= $rv['is_frequent_badge'] ? '1' : '0' ?>"
                                            data-search="<?= $e($vSearch) ?>">
                                            <td><span class="plate-ke"><span class="ke-tag">KE</span><?= $e($rv['formatted_plate']) ?></span></td>
                                            <td class="cell-primary"><?= $e($rv['owner_name'] ?: '—') ?></td>
                                            <td class="mono"><?= $e($rv['phone'] ?: '—') ?></td>
                                            <td>
                                                <span class="tag tag-<?= $e($cat) ?>"><?= strtoupper($e($cat)) ?></span>
                                                <?php if ($rv['is_frequent_badge']): ?>
                                                    <span class="tag tag-info">FREQUENT</span>
                                                <?php endif; ?>
                                            </td>
                                            <td class="mono" style="font-weight:700;"><?= (int)($rv['visit_count'] ?? 0) ?></td>
                                            <td style="font-size:12px; color:var(--text-secondary); max-width:340px;"><?= $e($rv['notes'] ?: '—') ?></td>
                                            <td><span class="tag <?= !empty($rv['is_active']) ? 'tag-active' : 'tag-rejected' ?>"><?= !empty($rv['is_active']) ? 'ACTIVE' : 'REVOKED' ?></span></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ============================================================
                 SECTION 6: MOMBASA MALL TENANT & RETAIL DIRECTORY
                 ============================================================ -->
            <section id="sec-tenants" class="console-section">
                <div class="panel">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Mombasa Mall Retail &amp; Tenant Directory</div>
                            <div class="panel-sub">Showing <strong id="tenantsVisibleCount"><?= count($data['destinations']) ?></strong> active mall destinations across <?= count($data['floor_counts']) ?> floor levels</div>
                        </div>
                    </div>
                    <div class="filter-bar">
                        <div class="pill-group">
                            <button type="button" class="filter-pill active" data-ffloor="all" onclick="CloudConsole.setTenantFloorFilter('all')">All Floors (<?= count($data['destinations']) ?>)</button>
                            <?php foreach ($data['floor_counts'] as $flName => $flCount): ?>
                                <button type="button" class="filter-pill" data-ffloor="<?= $e(strtolower($flName)) ?>" onclick="CloudConsole.setTenantFloorFilter(<?= $e(json_encode(strtolower($flName))) ?>)">
                                    <?= $e($flName) ?> (<?= $flCount ?>)
                                </button>
                            <?php endforeach; ?>
                        </div>
                        <div class="search-box">
                            <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><line x1="21" y1="21" x2="16.65" y2="16.65"/></svg>
                            <input type="text" placeholder="Search tenant, unit code, category…" oninput="CloudConsole.setTenantSearch(this.value)">
                        </div>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table" id="cloudTenantsTable">
                            <thead>
                                <tr>
                                    <th>Unit</th>
                                    <th>Tenant / Facility Name</th>
                                    <th>Floor</th>
                                    <th>Category</th>
                                    <th>Recorded Visits</th>
                                    <th>Description</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['destinations'])): ?>
                                    <tr><td colspan="6"><div class="empty-state"><strong>No tenant directory synced</strong><p>Mall destinations from the primary database will appear here automatically.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach ($data['destinations'] as $d):
                                        $flLow = strtolower(trim((string)($d['floor_level'] ?: 'other')));
                                        $tSearch = strtolower($d['name'] . ' ' . ($d['unit_code'] ?? '') . ' ' . ($d['category'] ?? '') . ' ' . ($d['description'] ?? ''));
                                    ?>
                                        <tr data-row="tenant" data-floor="<?= $e($flLow) ?>" data-search="<?= $e($tSearch) ?>">
                                            <td class="mono" style="font-weight:700; color:var(--brand);"><?= $e($d['unit_code'] ?: '—') ?></td>
                                            <td class="cell-primary"><?= $e($d['name']) ?></td>
                                            <td><span class="tag tag-muted"><?= $e($d['floor_level']) ?></span></td>
                                            <td><?= $e($d['category'] ?: 'Retail') ?></td>
                                            <td class="mono" style="font-weight:700;"><?= number_format((int)$d['recorded_visits']) ?></td>
                                            <td style="font-size:12px; color:var(--text-secondary);"><?= $e($d['description']) ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ============================================================
                 SECTION 7: SHIFTS, STAFF ROSTER & AUDIT TRAIL
                 ============================================================ -->
            <section id="sec-governance" class="console-section">
                <div class="grid-2">
                    <!-- On-Premise Operations Staff Roster -->
                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Security Officers &amp; Edge Admin Roster</div>
                                <div class="panel-sub">Active gate guards, shift supervisors, and facility administrators</div>
                            </div>
                            <span class="panel-chip"><?= count($data['staff_users']) ?> Accounts</span>
                        </div>
                        <div class="table-scroll">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Officer</th>
                                        <th>Role</th>
                                        <th>Last Sign-In</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($data['staff_users'])): ?>
                                        <tr><td colspan="4"><div class="empty-state" style="padding:24px;"><strong>No on-premise staff table mirrored</strong><p>Staff accounts are stored on the primary facility database.</p></div></td></tr>
                                    <?php else: ?>
                                        <?php foreach ($data['staff_users'] as $su): ?>
                                            <tr>
                                                <td>
                                                    <div class="cell-primary"><?= $e($su['full_name']) ?></div>
                                                    <div class="cell-sub mono"><?= $e($su['username'] ?: ('ID #' . $su['id'])) ?></div>
                                                </td>
                                                <td><span class="tag tag-<?= strtolower($e($su['role'])) ?>"><?= strtoupper($e($su['role'])) ?></span></td>
                                                <td class="mono" style="font-size:11.5px; color:var(--text-secondary);"><?= $e($su['last_login_at'] ?: 'Never') ?></td>
                                                <td><span class="tag <?= !empty($su['is_active']) ? 'tag-active' : 'tag-rejected' ?>"><?= !empty($su['is_active']) ? 'ACTIVE' : 'DISABLED' ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <!-- Cloud Executive Portal Accounts -->
                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Cloud Executive &amp; Management Access</div>
                                <div class="panel-sub">Authorized director &amp; manager accounts with OTP/Google 2FA</div>
                            </div>
                            <a href="security.php" class="btn btn-outline btn-sm">Manage Security</a>
                        </div>
                        <div class="table-scroll">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Executive</th>
                                        <th>Role</th>
                                        <th>Google / OTP Email</th>
                                        <th>Status</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($data['cloud_users'])): ?>
                                        <tr><td colspan="4"><div class="empty-state" style="padding:24px;"><strong>No cloud accounts listed</strong></div></td></tr>
                                    <?php else: ?>
                                        <?php foreach ($data['cloud_users'] as $cu): ?>
                                            <tr>
                                                <td>
                                                    <div class="cell-primary"><?= $e($cu['full_name']) ?></div>
                                                    <div class="cell-sub mono"><?= $e($cu['username']) ?></div>
                                                </td>
                                                <td><span class="tag tag-<?= strtolower($e($cu['role'])) ?>"><?= strtoupper($e($cu['role'])) ?></span></td>
                                                <td class="mono" style="font-size:11.5px;"><?= $e($cu['google_email'] ?: 'Default Mall Mail') ?></td>
                                                <td><span class="tag <?= !empty($cu['is_active']) ? 'tag-active' : 'tag-rejected' ?>"><?= !empty($cu['is_active']) ? 'ACTIVE' : 'DISABLED' ?></span></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <!-- Guard Shift Handovers -->
                <div class="panel panel-mb">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Guard Shift Handovers &amp; Physical Deck Counts</div>
                            <div class="panel-sub">Opening, physical verification, and closing vehicle counts recorded per shift</div>
                        </div>
                        <span class="panel-chip"><?= count($data['shifts']) ?> Recorded Shifts</span>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Shift #</th>
                                    <th>Duty Officer</th>
                                    <th>Started</th>
                                    <th>Ended</th>
                                    <th>Opening</th>
                                    <th>Physical Count</th>
                                    <th>Closing</th>
                                    <th>Handover Notes</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['shifts'])): ?>
                                    <tr><td colspan="8"><div class="empty-state"><strong>No shift handover records logged yet</strong><p>Guard shift openings and physical deck reconciliations appear here once logged at the gate.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach ($data['shifts'] as $sh): ?>
                                        <tr>
                                            <td class="mono">#<?= (int)$sh['id'] ?></td>
                                            <td class="cell-primary"><?= $e($sh['guard_name'] ?: 'Guard') ?></td>
                                            <td class="mono" style="font-size:11.5px;"><?= $e($sh['started_at']) ?></td>
                                            <td class="mono" style="font-size:11.5px;"><?= $sh['ended_at'] ? $e($sh['ended_at']) : '<span class="tag tag-active">ON DUTY</span>' ?></td>
                                            <td class="mono" style="font-weight:700;"><?= (int)$sh['opening_count'] ?></td>
                                            <td class="mono" style="font-weight:700;"><?= $sh['physical_count'] !== null ? (int)$sh['physical_count'] : '—' ?></td>
                                            <td class="mono" style="font-weight:700;"><?= $sh['closing_count'] !== null ? (int)$sh['closing_count'] : '—' ?></td>
                                            <td style="font-size:12px; color:var(--text-secondary);"><?= $e($sh['handover_notes'] ?: 'Standard handover') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>

                <!-- Supervisor Sign-Offs & Immutable Audit Trail -->
                <div class="panel">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">Immutable Security &amp; Operations Audit Trail</div>
                            <div class="panel-sub">Permanent, delete-protected operational log (Kenya DPA 2019 compliance)</div>
                        </div>
                        <span class="panel-chip brand">Latest <?= count($data['audit_events']) ?> Events</span>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Timestamp</th>
                                    <th>Actor</th>
                                    <th>Action</th>
                                    <th>Entity</th>
                                    <th>Reference</th>
                                    <th>Source IP</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['audit_events'])): ?>
                                    <tr><td colspan="6"><div class="empty-state"><strong>No audit events mirrored in this database</strong><p>Permanent audit entries record reconciliations, overrides, logins, and backups.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach ($data['audit_events'] as $ev): ?>
                                        <tr>
                                            <td class="mono" style="font-size:11.5px;"><?= $e($ev['created_at']) ?></td>
                                            <td class="cell-primary"><?= $e($ev['actor_name']) ?></td>
                                            <td><span class="tag tag-info"><?= $e($ev['action']) ?></span></td>
                                            <td class="mono"><?= $e($ev['entity']) ?></td>
                                            <td class="mono" style="font-size:11.5px;"><?= $e($ev['entity_id'] ?: '—') ?></td>
                                            <td class="mono" style="font-size:11.5px; color:var(--text-muted);"><?= $e($ev['ip'] ?: '—') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

            <!-- ============================================================
                 SECTION 8: HARDWARE TELEMETRY & CLOUD ARCHITECTURE
                 ============================================================ -->
            <section id="sec-infrastructure" class="console-section">
                <!-- Edge-to-Cloud Architecture Pipeline -->
                <div class="panel panel-mb">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">System Architecture &amp; Synchronization Topology</div>
                            <div class="panel-sub">Offline-first basement gate automation paired with asynchronous cloud mirror &amp; R2 media pipeline</div>
                        </div>
                        <button type="button" class="btn btn-sync btn-sm" onclick="CloudConsole.triggerEdgeSync()">Trigger Sync Now</button>
                    </div>
                    <div class="panel-body">
                        <div class="topology-flow">
                            <div class="topo-box">
                                <div class="topo-step">Stage 01 // Optical Capture</div>
                                <h4>Dahua ANPR &amp; IVSS NVR</h4>
                                <p>Dual ITC413 cameras stream continuous plate OCR events and HD snapshots on isolated CCTV subnet.</p>
                                <div class="topo-endpoint">G1: <?= $e($edge['cam_entrance_ip']) ?> &bull; G2: <?= $e($edge['cam_exit_ip']) ?> &bull; NVR: <?= $e($edge['nvr_ip']) ?></div>
                            </div>
                            <div class="topo-box">
                                <div class="topo-step">Stage 02 // Edge Server</div>
                                <h4><?= $e($edge['host']) ?></h4>
                                <p>Zero-downtime local MySQL, Guard Tablet Kiosks, thermal ticketing, and signed sync worker.</p>
                                <div class="topo-endpoint">Gateway: <?= $e($edge['ip']) ?> &bull; Interval: <?= $edge['sync_interval_min'] ?>m</div>
                            </div>
                            <div class="topo-box">
                                <div class="topo-step">Stage 03 // Cloud Storage</div>
                                <h4>Managed MySQL &amp; Cloudflare R2</h4>
                                <p>HMAC-SHA256 verified session replication plus SigV4 deduplicated vehicle snapshot storage.</p>
                                <div class="topo-endpoint">Transport: <?= $e($src['transport']) ?> &bull; R2: <?= $src['r2_enabled'] ? $e($src['r2_bucket']) : 'Standby' ?></div>
                            </div>
                            <div class="topo-box">
                                <div class="topo-step">Stage 04 // Executive Console</div>
                                <h4>Remote Director Portal</h4>
                                <p>MFA-protected real-time occupancy, dwell analytics, visual audit vault, and boardroom briefs.</p>
                                <div class="topo-endpoint">Last Sync: <?= $e($edge['last_synced_at'] ?: 'Pending') ?></div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- 6 Hardware Subsystem Diagnostic Cards -->
                <div class="hw-grid">
                    <?php if (empty($data['device_health'])): ?>
                        <div class="panel"><div class="empty-state"><strong>No hardware telemetry rows reported yet</strong><p>Edge health probes will populate all 6 facility subsystems after sync.</p></div></div>
                    <?php else: ?>
                        <?php foreach ($data['device_health'] as $dh):
                            $stLow = strtolower((string)$dh['status']);
                        ?>
                            <div class="hw-node">
                                <div class="hw-node-head">
                                    <div>
                                        <div class="hw-node-cat"><?= $e($dh['category']) ?></div>
                                        <div class="hw-node-title"><?= $e($dh['title']) ?></div>
                                    </div>
                                    <span class="tag tag-<?= $stLow === 'ok' ? 'ok' : ($stLow === 'warning' ? 'warning' : 'error') ?>">
                                        <?= $e($dh['status']) ?>
                                    </span>
                                </div>
                                <div class="hw-node-msg"><?= $e($dh['message'] ?: 'Operational') ?></div>
                                <div class="hw-node-foot">
                                    <span><?= $e($dh['endpoint']) ?></span>
                                    <span>Checked <?= $e($dh['age_text']) ?></span>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

                <!-- Backup & WhatsApp Comms + Edge Heartbeat Timeline -->
                <div class="grid-2">
                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Edge Gateway Heartbeat Log</div>
                                <div class="panel-sub">Latest <?= count($edge['heartbeats']) ?> verified transmissions received by Cloud Mirror</div>
                            </div>
                        </div>
                        <div class="table-scroll">
                            <table class="data-table">
                                <thead>
                                    <tr>
                                        <th>Edge Host</th>
                                        <th>Source IP</th>
                                        <th>Batch Size</th>
                                        <th>Received At</th>
                                        <th>Age</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <?php if (empty($edge['heartbeats'])): ?>
                                        <tr><td colspan="5"><div class="empty-state" style="padding:24px;"><strong>No heartbeats logged yet</strong></div></td></tr>
                                    <?php else: ?>
                                        <?php foreach ($edge['heartbeats'] as $hb): ?>
                                            <tr>
                                                <td class="cell-primary"><?= $e($hb['edge_pc']) ?></td>
                                                <td class="mono"><?= $e($hb['ip_address']) ?></td>
                                                <td class="mono" style="font-weight:700;"><?= (int)$hb['records_count'] ?> recs</td>
                                                <td class="mono" style="font-size:11.5px;"><?= $e($hb['last_synced_at']) ?></td>
                                                <td class="mono" style="color:var(--text-muted); font-size:11.5px;"><?= $e(cloud_fmt_age((int)$hb['age_seconds'])) ?></td>
                                            </tr>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </tbody>
                            </table>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-header">
                            <div class="panel-title-wrap">
                                <div class="panel-title">Data Continuity &amp; Notification Health</div>
                                <div class="panel-sub">Nightly backup integrity and WhatsApp ticket dispatch telemetry</div>
                            </div>
                        </div>
                        <div class="panel-body" style="display:flex; flex-direction:column; gap:14px;">
                            <div class="topo-box">
                                <div class="topo-step">Database Continuity</div>
                                <?php if ($data['latest_backup']): ?>
                                    <h4>Latest Verified Backup: <?= $e($data['latest_backup']['size_label']) ?></h4>
                                    <p class="mono" style="font-size:11.5px;"><?= $e($data['latest_backup']['filename']) ?></p>
                                    <div class="topo-endpoint">Created: <?= $e($data['latest_backup']['created_at']) ?></div>
                                <?php else: ?>
                                    <h4>No Backup Record Mirrored</h4>
                                    <p>Automated nightly backups run on the Edge PC via <code>scripts/backup.bat</code>.</p>
                                <?php endif; ?>
                            </div>

                            <div class="topo-box">
                                <div class="topo-step">WhatsApp Cloud API Outbox</div>
                                <h4>Digital Ticket Delivery Queue</h4>
                                <div style="display:flex; gap:10px; margin-top:8px; flex-wrap:wrap;">
                                    <span class="tag tag-ok">Sent: <?= $data['whatsapp_stats']['sent'] ?></span>
                                    <span class="tag tag-pending">Queued: <?= $data['whatsapp_stats']['pending'] ?></span>
                                    <span class="tag <?= $data['whatsapp_stats']['failed'] > 0 ? 'tag-error' : 'tag-muted' ?>">Failed: <?= $data['whatsapp_stats']['failed'] ?></span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- ============================================================
                 SECTION 9: SYSTEM POLICY & SYNCHRONIZED SETTINGS
                 ============================================================ -->
            <section id="sec-settings" class="console-section">
                <div class="kpi-grid" style="grid-template-columns:repeat(auto-fit, minmax(210px, 1fr));">
                    <div class="kpi-tile" style="--kpi-accent: var(--brand);">
                        <div class="kpi-head"><span class="kpi-label">Basement Capacity</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $k['capacity'] ?></span><span class="kpi-denom">bays</span></div>
                        <div class="kpi-foot"><span>Active limit</span><strong>Enforced</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--green);">
                        <div class="kpi-head"><span class="kpi-label">Free Shopper Stay</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $k['free_limit_hours'] ?>h</span><span class="kpi-denom">(120 mins)</span></div>
                        <div class="kpi-foot"><span>Guard roster threshold</span><strong>Policy</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--amber);">
                        <div class="kpi-head"><span class="kpi-label">Long-Stay Escalation</span></div>
                        <div class="kpi-value-row"><span class="kpi-value"><?= $k['long_stay_hours'] ?>h</span></div>
                        <div class="kpi-foot"><span>Supervisor review</span><strong>Reconciliation</strong></div>
                    </div>
                    <div class="kpi-tile" style="--kpi-accent: var(--indigo);">
                        <div class="kpi-head"><span class="kpi-label">Data Protection</span></div>
                        <div class="kpi-value-row"><span class="kpi-value" style="font-size:20px;">DPA 2019</span></div>
                        <div class="kpi-foot"><span>Immutable retention</span><strong>Triggers Active</strong></div>
                    </div>
                </div>

                <div class="panel">
                    <div class="panel-header">
                        <div class="panel-title-wrap">
                            <div class="panel-title">System Configuration Matrix (Read-Only Mirror)</div>
                            <div class="panel-sub">Authoritative operational parameters from <code>system_settings</code> (credentials automatically masked)</div>
                        </div>
                    </div>
                    <div class="table-scroll">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Parameter Key</th>
                                    <th>Configured Value</th>
                                    <th>Purpose</th>
                                    <th>Last Updated</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php if (empty($data['system_settings'])): ?>
                                    <tr><td colspan="4"><div class="empty-state"><strong>No settings table mirrored</strong><p>Operational parameters are managed from the on-premise Edge Admin Console.</p></div></td></tr>
                                <?php else: ?>
                                    <?php foreach ($data['system_settings'] as $st): ?>
                                        <tr>
                                            <td class="mono" style="font-weight:700; color:var(--brand);"><?= $e($st['key']) ?></td>
                                            <td class="mono" style="font-size:12px;"><?= $e($st['value']) ?></td>
                                            <td style="font-size:12px; color:var(--text-secondary);"><?= $e($st['description'] ?: '—') ?></td>
                                            <td class="mono" style="font-size:11.5px; color:var(--text-muted);"><?= $e($st['updated_at'] ?: '—') ?></td>
                                        </tr>
                                    <?php endforeach; ?>
                                <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </section>

        </div><!-- /.console-stage -->
    </main>
</div><!-- /.console-shell -->

<!-- R2 Snapshot Evidence Lightbox Modal -->
<div class="cloud-modal-backdrop" id="cloudPhotoModal" onclick="if (event.target === this) CloudConsole.closePhotoModal();">
    <div class="cloud-modal-card" role="dialog" aria-modal="true" aria-labelledby="cloudPhotoCaption">
        <div class="cloud-modal-head">
            <div>
                <div style="font-weight:800; font-size:14px;" id="cloudPhotoCaption">Vehicle Snapshot</div>
                <div class="mono" style="font-size:11px; color:var(--text-muted);" id="cloudPhotoSub">Cloudflare R2 Evidence Vault</div>
            </div>
            <div style="display:flex; gap:8px;">
                <a href="#" target="_blank" rel="noopener" id="cloudPhotoOpenRaw" class="btn btn-outline btn-sm">Open Full Image &#x2197;</a>
                <button type="button" class="btn btn-primary btn-sm" onclick="CloudConsole.closePhotoModal()">Close</button>
            </div>
        </div>
        <div class="cloud-modal-body">
            <img id="cloudPhotoImg" src="" alt="Vehicle capture snapshot">
        </div>
    </div>
</div>

<!-- Toast Banner -->
<div class="cloud-toast" id="cloudToast" role="status" aria-live="polite"></div>

<!-- Bundled Chart.js & Console Boot -->
<script src="../assets/vendor/chartjs/chart.umd.min.js"></script>
<script>window.CLOUD_DASHBOARD_BOOT = <?= json_encode($bootPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?>;</script>
<script src="js/cloud-dashboard.js?v=<?= filemtime(__DIR__ . '/js/cloud-dashboard.js') ?>"></script>
</body>
</html>
