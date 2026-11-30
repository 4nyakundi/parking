/**
 * Mombasa Mall Basement Parking — Executive Cloud Operations Console Script
 * Manages section routing, Chart.js executive analytics (Light + Dark NOC),
 * combined multi-criteria table filters, R2 photo lightbox, live telemetry
 * auto-refresh, and remote edge synchronization.
 */

(function () {
    'use strict';

    const boot = window.CLOUD_DASHBOARD_BOOT || {};
    const charts = {};
    let autoRefreshTimer = null;
    let autoRefreshEnabled = true;

    const sectionMeta = {
        overview:       { group: 'Command',        title: 'Executive Operations Overview' },
        sessions:       { group: 'Operations',     title: 'Synchronized Traffic & Sessions Archive' },
        media:          { group: 'Optical & R2',   title: 'Cloudflare R2 Media Vault & ANPR Telemetry' },
        visitors:       { group: 'Operations',     title: 'Gate Intake & Mobile QR Queue' },
        vehicles:       { group: 'Registry',       title: 'Vehicle Registry & Security Watchlist' },
        tenants:        { group: 'Facility',       title: 'Mombasa Mall Tenant & Retail Directory' },
        governance:     { group: 'Governance',     title: 'Shifts, Staff Roster & Audit Trail' },
        infrastructure: { group: 'Telemetry',      title: 'Hardware Diagnostics & Cloud Architecture' },
        settings:       { group: 'Configuration',  title: 'System Policy & Synchronized Settings' },
    };

    // ------------------------------------------------------------------
    // 1. Navigation & Responsive Sidebar Drawer
    // ------------------------------------------------------------------
    function switchSection(sectionId, pushHash) {
        if (!sectionMeta[sectionId]) sectionId = 'overview';

        document.querySelectorAll('.nav-item[data-section]').forEach(btn => {
            btn.classList.toggle('active', btn.getAttribute('data-section') === sectionId);
        });
        document.querySelectorAll('.console-section').forEach(sec => {
            sec.classList.toggle('active', sec.id === 'sec-' + sectionId);
        });

        const meta = sectionMeta[sectionId];
        const titleEl = document.getElementById('topbarTitle');
        const groupEl = document.getElementById('topbarGroup');
        if (titleEl) titleEl.textContent = meta.title;
        if (groupEl) groupEl.textContent = meta.group;

        if (pushHash !== false) {
            try {
                history.replaceState(null, '', '#' + sectionId);
            } catch (_) {}
        }

        closeSidebar();
        window.scrollTo({ top: 0, behavior: 'smooth' });
    }

    function toggleSidebar() {
        const sb = document.getElementById('consoleSidebar');
        const bd = document.getElementById('sidebarBackdrop');
        if (!sb || !bd) return;
        const open = sb.classList.toggle('open');
        bd.classList.toggle('open', open);
    }

    function closeSidebar() {
        const sb = document.getElementById('consoleSidebar');
        const bd = document.getElementById('sidebarBackdrop');
        if (sb) sb.classList.remove('open');
        if (bd) bd.classList.remove('open');
    }

    // ------------------------------------------------------------------
    // 2. Theme Management (Light Executive / Dark NOC) + Chart Re-theming
    // ------------------------------------------------------------------
    function getThemePalette() {
        const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
        return {
            isDark,
            text:        isDark ? '#b2c6df' : '#334e6f',
            muted:       isDark ? '#7992b1' : '#647c99',
            grid:        isDark ? 'rgba(148, 163, 184, 0.12)' : 'rgba(11, 31, 58, 0.07)',
            tooltipBg:   isDark ? '#060d17' : '#0b192c',
            tooltipText: '#f8fafc',
            blue:        isDark ? '#3898ec' : '#116fc7',
            blueFill:    isDark ? 'rgba(56, 152, 236, 0.22)' : 'rgba(17, 111, 199, 0.14)',
            green:       isDark ? '#10b981' : '#059669',
            greenFill:   isDark ? 'rgba(16, 185, 129, 0.20)' : 'rgba(5, 150, 105, 0.14)',
            amber:       isDark ? '#f59e0b' : '#d97706',
            indigo:      isDark ? '#818cf8' : '#4f46e5',
            cyan:        isDark ? '#38bdf8' : '#0284c7',
        };
    }

    function applyTheme(theme) {
        const next = theme === 'dark' ? 'dark' : 'light';
        document.documentElement.setAttribute('data-theme', next);
        try {
            localStorage.setItem('mm_cloud_theme', next);
        } catch (_) {}
        const label = document.getElementById('themeBtnLabel');
        if (label) {
            label.textContent = next === 'dark' ? 'Light Executive' : 'Dark NOC';
        }
        rebuildCharts();
    }

    function toggleTheme() {
        const cur = document.documentElement.getAttribute('data-theme') || 'light';
        applyTheme(cur === 'dark' ? 'light' : 'dark');
    }

    // ------------------------------------------------------------------
    // 3. Executive Chart.js Suite
    // ------------------------------------------------------------------
    function destroyCharts() {
        Object.keys(charts).forEach(k => {
            if (charts[k] && typeof charts[k].destroy === 'function') {
                charts[k].destroy();
            }
            delete charts[k];
        });
    }

    function rebuildCharts() {
        if (!window.Chart) return;
        destroyCharts();

        const p = getThemePalette();
        const monoFont = '"JetBrains Mono", ui-monospace, SFMono-Regular, Menlo, Consolas, monospace';

        // Chart 1: Today's Hourly Vehicle Flow (Arrivals vs Departures)
        const hourlyEl = document.getElementById('chartHourlyFlow');
        if (hourlyEl) {
            const labels = [];
            for (let h = 0; h < 24; h++) {
                labels.push(String(h).padStart(2, '0') + ':00');
            }
            charts.hourly = new Chart(hourlyEl, {
                type: 'bar',
                data: {
                    labels,
                    datasets: [
                        {
                            type: 'bar',
                            label: 'Arrivals (Gate 1)',
                            data: boot.hourlyEntries || [],
                            backgroundColor: p.blue,
                            borderRadius: 4,
                            maxBarThickness: 18,
                            order: 2,
                        },
                        {
                            type: 'line',
                            label: 'Departures (Gate 2)',
                            data: boot.hourlyExits || [],
                            borderColor: p.green,
                            backgroundColor: p.greenFill,
                            fill: true,
                            tension: 0.32,
                            borderWidth: 2.2,
                            pointRadius: 2.5,
                            pointHoverRadius: 5,
                            order: 1,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'end',
                            labels: {
                                color: p.text,
                                boxWidth: 10,
                                boxHeight: 10,
                                usePointStyle: true,
                                font: { size: 11, weight: '600' },
                            },
                        },
                        tooltip: {
                            backgroundColor: p.tooltipBg,
                            titleColor: p.tooltipText,
                            bodyColor: p.tooltipText,
                            padding: 10,
                            cornerRadius: 6,
                        },
                    },
                    scales: {
                        y: {
                            beginAtZero: true,
                            ticks: { color: p.muted, precision: 0, font: { family: monoFont, size: 10 } },
                            grid: { color: p.grid },
                        },
                        x: {
                            ticks: { color: p.muted, maxRotation: 0, autoSkipPadding: 14, font: { family: monoFont, size: 10 } },
                            grid: { display: false },
                        },
                    },
                },
            });
        }

        // Chart 2: 14-Day Traffic Volume & Average Dwell Trend
        const trendEl = document.getElementById('chartDailyTrend');
        if (trendEl && Array.isArray(boot.dailyTrend)) {
            charts.trend = new Chart(trendEl, {
                type: 'bar',
                data: {
                    labels: boot.dailyTrend.map(d => d.label),
                    datasets: [
                        {
                            type: 'bar',
                            label: 'Vehicle Entries',
                            data: boot.dailyTrend.map(d => d.entries),
                            backgroundColor: p.blue,
                            borderRadius: 4,
                            maxBarThickness: 22,
                            yAxisID: 'y',
                            order: 2,
                        },
                        {
                            type: 'line',
                            label: 'Avg Dwell (mins)',
                            data: boot.dailyTrend.map(d => d.avg_dwell),
                            borderColor: p.amber,
                            backgroundColor: 'transparent',
                            borderWidth: 2.2,
                            tension: 0.3,
                            pointRadius: 3,
                            pointBackgroundColor: p.amber,
                            yAxisID: 'y1',
                            order: 1,
                        },
                    ],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: {
                            position: 'top',
                            align: 'end',
                            labels: {
                                color: p.text,
                                boxWidth: 10,
                                usePointStyle: true,
                                font: { size: 11, weight: '600' },
                            },
                        },
                        tooltip: {
                            backgroundColor: p.tooltipBg,
                            titleColor: p.tooltipText,
                            bodyColor: p.tooltipText,
                            padding: 10,
                            cornerRadius: 6,
                        },
                    },
                    scales: {
                        y: {
                            type: 'linear',
                            position: 'left',
                            beginAtZero: true,
                            ticks: { color: p.muted, precision: 0, font: { family: monoFont, size: 10 } },
                            grid: { color: p.grid },
                        },
                        y1: {
                            type: 'linear',
                            position: 'right',
                            beginAtZero: true,
                            ticks: {
                                color: p.amber,
                                font: { family: monoFont, size: 10 },
                                callback: v => v + 'm',
                            },
                            grid: { drawOnChartArea: false },
                        },
                        x: {
                            ticks: { color: p.muted, font: { family: monoFont, size: 10 } },
                            grid: { display: false },
                        },
                    },
                },
            });
        }

        // Chart 3: Top Mall Retail Destinations (Horizontal Bar — REAL DATA ONLY)
        const destEl = document.getElementById('chartTopDestinations');
        if (destEl && Array.isArray(boot.destStats) && boot.destStats.length > 0) {
            const top8 = boot.destStats.slice(0, 8);
            charts.dest = new Chart(destEl, {
                type: 'bar',
                data: {
                    labels: top8.map(d => d.destination.length > 26 ? d.destination.slice(0, 25) + '…' : d.destination),
                    datasets: [{
                        label: 'Vehicle Visits',
                        data: top8.map(d => d.visits),
                        backgroundColor: p.cyan,
                        borderRadius: 4,
                        maxBarThickness: 18,
                    }],
                },
                options: {
                    indexAxis: 'y',
                    responsive: true,
                    maintainAspectRatio: false,
                    plugins: {
                        legend: { display: false },
                        tooltip: {
                            backgroundColor: p.tooltipBg,
                            titleColor: p.tooltipText,
                            bodyColor: p.tooltipText,
                            callbacks: {
                                afterLabel: ctx => {
                                    const item = top8[ctx.dataIndex];
                                    return item ? 'Avg dwell: ' + item.avg_dwell + ' mins (' + item.share_pct + '% share)' : '';
                                },
                            },
                        },
                    },
                    scales: {
                        x: {
                            beginAtZero: true,
                            ticks: { color: p.muted, precision: 0, font: { family: monoFont, size: 10 } },
                            grid: { color: p.grid },
                        },
                        y: {
                            ticks: { color: p.text, font: { size: 11, weight: '600' } },
                            grid: { display: false },
                        },
                    },
                },
            });
        }

        // Chart 4: Entry Channel Mix Doughnut
        const chanEl = document.getElementById('chartEntryChannels');
        if (chanEl && boot.entryMethods) {
            const m = boot.entryMethods;
            const vals = [m.self_signin || 0, m.alpr || 0, m.manual || 0];
            const total = vals.reduce((a, b) => a + b, 0);
            charts.channel = new Chart(chanEl, {
                type: 'doughnut',
                data: {
                    labels: ['Mobile QR Self Check-In', 'Dahua ANPR Auto', 'Guard Manual'],
                    datasets: [{
                        data: total > 0 ? vals : [1],
                        backgroundColor: total > 0 ? [p.green, p.blue, p.amber] : [p.grid],
                        borderWidth: 0,
                        hoverOffset: 4,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    cutout: '68%',
                    plugins: {
                        legend: { display: false },
                        tooltip: { enabled: total > 0 },
                    },
                },
            });
        }
    }

    // ------------------------------------------------------------------
    // 4. Combined Non-Clobbering Table Filters
    // ------------------------------------------------------------------
    const sessionFilterState = { status: 'all', method: 'all', query: '' };

    function applySessionFilters() {
        const rows = document.querySelectorAll('#cloudSessionsTable tbody tr[data-row="session"]');
        let visible = 0;
        rows.forEach(tr => {
            const st = tr.getAttribute('data-status') || '';
            const over = tr.getAttribute('data-overstay') === '1';
            const longStay = tr.getAttribute('data-longstay') === '1';
            const exitToday = tr.getAttribute('data-exittoday') === '1';
            const method = tr.getAttribute('data-method') || '';
            const search = tr.getAttribute('data-search') || '';

            let matchStatus = true;
            if (sessionFilterState.status === 'active') matchStatus = st === 'active';
            else if (sessionFilterState.status === 'completed') matchStatus = st === 'completed';
            else if (sessionFilterState.status === 'exited_today') matchStatus = st === 'completed' && exitToday;
            else if (sessionFilterState.status === 'overstay') matchStatus = over;
            else if (sessionFilterState.status === 'longstay') matchStatus = longStay;

            const matchMethod = sessionFilterState.method === 'all' || method === sessionFilterState.method;
            const matchQuery = !sessionFilterState.query || search.includes(sessionFilterState.query);

            const show = matchStatus && matchMethod && matchQuery;
            tr.style.display = show ? '' : 'none';
            if (show) visible++;
        });

        const countEl = document.getElementById('sessionsVisibleCount');
        if (countEl) countEl.textContent = String(visible);

        const exportLink = document.getElementById('sessionsExportLink');
        if (exportLink) {
            const exportStatus = sessionFilterState.status === 'exited_today' ? 'completed' :
                (sessionFilterState.status === 'longstay' ? 'overstay' : sessionFilterState.status);
            exportLink.href = 'api/export_csv.php?status=' + encodeURIComponent(exportStatus) +
                '&range=' + encodeURIComponent(boot.range || 'all');
        }
    }

    function setSessionStatusFilter(status) {
        sessionFilterState.status = status;
        document.querySelectorAll('#sec-sessions .filter-pill[data-sfilter]').forEach(p => {
            p.classList.toggle('active', p.getAttribute('data-sfilter') === status);
        });
        applySessionFilters();
    }

    function setSessionMethodFilter(method) {
        sessionFilterState.method = method || 'all';
        applySessionFilters();
    }

    function setSessionSearch(query) {
        sessionFilterState.query = (query || '').toLowerCase().trim();
        applySessionFilters();
    }

    // Vehicle Registry combined filters
    const vehicleFilterState = { cat: 'all', query: '' };

    function applyVehicleFilters() {
        const rows = document.querySelectorAll('#cloudVehiclesTable tbody tr[data-row="vehicle"]');
        let visible = 0;
        rows.forEach(tr => {
            const cat = tr.getAttribute('data-category') || '';
            const freq = tr.getAttribute('data-frequent') === '1';
            const search = tr.getAttribute('data-search') || '';

            let matchCat = true;
            if (vehicleFilterState.cat === 'frequent') matchCat = freq;
            else if (vehicleFilterState.cat !== 'all') matchCat = cat === vehicleFilterState.cat;

            const matchQuery = !vehicleFilterState.query || search.includes(vehicleFilterState.query);
            const show = matchCat && matchQuery;
            tr.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        const countEl = document.getElementById('vehiclesVisibleCount');
        if (countEl) countEl.textContent = String(visible);
    }

    function setVehicleCategoryFilter(cat) {
        vehicleFilterState.cat = cat;
        document.querySelectorAll('#sec-vehicles .filter-pill[data-vfilter]').forEach(p => {
            p.classList.toggle('active', p.getAttribute('data-vfilter') === cat);
        });
        applyVehicleFilters();
    }

    function setVehicleSearch(query) {
        vehicleFilterState.query = (query || '').toLowerCase().trim();
        applyVehicleFilters();
    }

    // Tenant Directory combined filters
    const tenantFilterState = { floor: 'all', query: '' };

    function applyTenantFilters() {
        const rows = document.querySelectorAll('#cloudTenantsTable tbody tr[data-row="tenant"]');
        let visible = 0;
        rows.forEach(tr => {
            const fl = tr.getAttribute('data-floor') || '';
            const search = tr.getAttribute('data-search') || '';
            const matchFloor = tenantFilterState.floor === 'all' || fl === tenantFilterState.floor;
            const matchQuery = !tenantFilterState.query || search.includes(tenantFilterState.query);
            const show = matchFloor && matchQuery;
            tr.style.display = show ? '' : 'none';
            if (show) visible++;
        });
        const countEl = document.getElementById('tenantsVisibleCount');
        if (countEl) countEl.textContent = String(visible);
    }

    function setTenantFloorFilter(floor) {
        tenantFilterState.floor = floor;
        document.querySelectorAll('#sec-tenants .filter-pill[data-ffloor]').forEach(p => {
            p.classList.toggle('active', p.getAttribute('data-ffloor') === floor);
        });
        applyTenantFilters();
    }

    function setTenantSearch(query) {
        tenantFilterState.query = (query || '').toLowerCase().trim();
        applyTenantFilters();
    }

    // ------------------------------------------------------------------
    // 5. Live East Africa Time Clock & Background Telemetry Poll
    // ------------------------------------------------------------------
    function startLiveClock() {
        const el = document.getElementById('liveEatClock');
        if (!el) return;
        const fmt = () => {
            try {
                const now = new Date();
                const parts = new Intl.DateTimeFormat('en-GB', {
                    timeZone: 'Africa/Nairobi',
                    hour: '2-digit',
                    minute: '2-digit',
                    second: '2-digit',
                    hour12: false,
                }).format(now);
                el.textContent = parts + ' EAT';
            } catch (_) {
                el.textContent = new Date().toTimeString().slice(0, 8) + ' EAT';
            }
        };
        fmt();
        setInterval(fmt, 1000);
    }

    async function pollLiveTelemetry() {
        if (!autoRefreshEnabled || document.hidden) return;
        try {
            const res = await fetch('api/dashboard_data.php?range=' + encodeURIComponent(boot.range || 'today'), {
                headers: { 'Accept': 'application/json' },
                cache: 'no-store',
            });
            if (!res.ok) return;
            const json = await res.json();
            if (!json || !json.ok || !json.kpis) return;

            const k = json.kpis;
            const setText = (id, val) => {
                const n = document.getElementById(id);
                if (n) n.textContent = String(val);
            };
            setText('kpiOccupiedVal', k.occupied);
            setText('kpiAvailableSub', k.available + ' free bays');
            setText('kpiUtilBadge', k.utilization_pct + '%');
            setText('kpiEntriesVal', k.period_entries);
            setText('kpiExitsVal', k.period_exits);
            setText('kpiClearanceSub', k.clearance_rate_pct + '% clearance');
            setText('kpiDwellVal', k.avg_dwell_text);
            setText('kpiOverstayVal', k.overstay_2h_count);
            setText('kpiR2CountVal', k.r2_media_count);
            setText('bayPctBig', k.utilization_pct + '%');
            setText('sidebarLastSyncAge', json.edge.age_text);
            setText('lastRefreshedStamp', 'Updated ' + new Date().toTimeString().slice(0, 8));

            const bar = document.getElementById('kpiOccupancyBar');
            if (bar) bar.style.width = k.utilization_pct + '%';
        } catch (_) {
            // Silent retry on next interval
        }
    }

    function toggleAutoRefresh() {
        autoRefreshEnabled = !autoRefreshEnabled;
        const btn = document.getElementById('autoRefreshLabel');
        const dot = document.getElementById('autoRefreshDot');
        if (btn) btn.textContent = autoRefreshEnabled ? 'Live 30s' : 'Paused';
        if (dot) {
            dot.classList.toggle('online', autoRefreshEnabled);
            dot.classList.toggle('offline', !autoRefreshEnabled);
        }
        showToast(autoRefreshEnabled ? 'Live telemetry auto-refresh enabled (30s interval).' : 'Live telemetry auto-refresh paused.', 'info');
    }

    // ------------------------------------------------------------------
    // 6. Remote Edge Sync Action
    // ------------------------------------------------------------------
    async function triggerEdgeSync() {
        const btn = document.getElementById('btnSyncEdge');
        const txt = document.getElementById('syncEdgeLabel');
        if (btn) {
            btn.disabled = true;
            btn.classList.add('is-loading');
        }
        if (txt) txt.textContent = 'Syncing…';
        showToast('Initiating signed synchronization with Edge Gateway…', 'info');

        try {
            const res = await fetch('api/trigger_sync.php', {
                method: 'POST',
                headers: {
                    'X-CSRF-Token': boot.csrfToken || '',
                    'Accept': 'application/json',
                },
            });
            const json = await res.json();
            if (json && json.ok) {
                showToast(json.message || 'Edge synchronization completed successfully.', 'success');
                setTimeout(() => window.location.reload(), 1200);
            } else {
                showToast((json && json.error) || 'Synchronization returned a warning.', 'warn');
            }
        } catch (_) {
            showToast('Unable to reach Edge Sync endpoint. Verify connectivity.', 'error');
        } finally {
            if (btn) {
                btn.disabled = false;
                btn.classList.remove('is-loading');
            }
            if (txt) txt.textContent = 'Sync Edge';
        }
    }

    // ------------------------------------------------------------------
    // 7. Photo Lightbox Modal & Toast
    // ------------------------------------------------------------------
    function openPhotoModal(url, caption, subtext) {
        const modal = document.getElementById('cloudPhotoModal');
        const img = document.getElementById('cloudPhotoImg');
        const cap = document.getElementById('cloudPhotoCaption');
        const sub = document.getElementById('cloudPhotoSub');
        const openLink = document.getElementById('cloudPhotoOpenRaw');
        if (!modal || !img) return;
        img.src = url;
        if (cap) cap.textContent = caption || 'Vehicle Snapshot';
        if (sub) sub.textContent = subtext || 'Cloudflare R2 Evidence Vault';
        if (openLink) openLink.href = url;
        modal.classList.add('open');
    }

    function closePhotoModal() {
        const modal = document.getElementById('cloudPhotoModal');
        const img = document.getElementById('cloudPhotoImg');
        if (modal) modal.classList.remove('open');
        if (img) img.src = '';
    }

    let toastTimer = null;
    function showToast(msg, type) {
        const el = document.getElementById('cloudToast');
        if (!el) return;
        el.textContent = msg;
        el.className = 'cloud-toast show ' + (type ? 'toast-' + type : '');
        if (toastTimer) clearTimeout(toastTimer);
        toastTimer = setTimeout(() => el.classList.remove('show'), 4200);
    }

    // ------------------------------------------------------------------
    // 8. Expose API & Initialize on DOMContentLoaded
    // ------------------------------------------------------------------
    window.CloudConsole = {
        switchSection,
        toggleSidebar,
        closeSidebar,
        toggleTheme,
        toggleAutoRefresh,
        triggerEdgeSync,
        setSessionStatusFilter,
        setSessionMethodFilter,
        setSessionSearch,
        setVehicleCategoryFilter,
        setVehicleSearch,
        setTenantFloorFilter,
        setTenantSearch,
        openPhotoModal,
        closePhotoModal,
        printBrief: () => window.print(),
    };

    document.addEventListener('keydown', e => {
        if (e.key === 'Escape') {
            closePhotoModal();
            closeSidebar();
        }
    });

    window.addEventListener('DOMContentLoaded', () => {
        let savedTheme = 'light';
        try {
            savedTheme = localStorage.getItem('mm_cloud_theme') || 'light';
        } catch (_) {}
        applyTheme(savedTheme);

        const hashSection = (window.location.hash || '').replace(/^#/, '');
        if (hashSection && sectionMeta[hashSection]) {
            switchSection(hashSection, false);
        }

        startLiveClock();
        autoRefreshTimer = setInterval(pollLiveTelemetry, 30000);
    });
})();
