/**
 * Mombasa Mall Basement Parking - Admin & Supervisor Panel Controller
 * High-Performance SPA: Instant record filtering, zero-crash API handling,
 * Zero-Drift Discrepancy Reconciliation, and Real-Time Cloud Synchronization.
 */

let hourlyChart = null;
let destChart = null;

const STATE_ADMIN = {
    sessionQuickFilter: 'all',
    opsFilter: 'all',
    opsData: null,
    reconcileThreshold: null,
    reconcileMetrics: {},
    searchDebounceTimer: null,
    currentSessionPage: 1
};

// Global safe API client with session guard
function apiFetch(url, options = {}) { return AdminTransport.request(url, options); }

document.addEventListener('DOMContentLoaded', () => {
    // 1. Navigation routing
    document.querySelectorAll('.sidebar-nav .nav-link').forEach(link => {
        link.addEventListener('click', (e) => {
            e.preventDefault();
            const section = link.getAttribute('data-section');
            if (section) navigateTo(section);
        });
    });

    // 2. Initialize Overview on load (or deep link hash)
    const hash = window.location.hash.replace('#', '');
    if (hash && document.getElementById(`sec-${hash}`)) {
        navigateTo(hash);
    } else {
        navigateTo('overview');
    }

    // 3. Periodic refresh for live stats
    AdminTransport.schedule(async () => {
        const active = document.querySelector('.section-content.active')?.id;
        if (active === 'sec-overview') { const ok = await loadOverviewStats(); await loadHourlyChart(); return ok; }
        if (active === 'sec-operations') return loadAdminOperations();
        if (active === 'sec-cloud') return loadCloudSyncStatus();
        if (active === 'sec-health') return loadHealthStatus();
        return true;
    });

    // 4. Bind instant debounced search on Sessions inputs
    const pInput = document.getElementById('filterPlate');
    const tInput = document.getElementById('filterTicket');
    [pInput, tInput].forEach(inp => {
        if (inp) {
            inp.addEventListener('input', () => {
                clearTimeout(STATE_ADMIN.searchDebounceTimer);
                STATE_ADMIN.searchDebounceTimer = setTimeout(() => {
                    loadSessions(1);
                }, 280);
            });
        }
    });
});

function navigateTo(sectionId) {
    document.querySelectorAll('.nav-link').forEach(l => {
        l.classList.toggle('active', l.getAttribute('data-section') === sectionId);
    });

    document.querySelectorAll('.section-content').forEach(s => {
        s.classList.toggle('active', s.id === `sec-${sectionId}`);
    });

    const titles = {
        operations: 'Shifts, Overstays & Follow-ups',
        overview: 'Management Operations Overview',
        sessions: 'Active & Historical Parking Sessions',
        visitors: 'Driver Self-Check-in Digital Requests',
        vehicles: 'Authorized & Blacklisted Vehicle Registry',
        users: 'Security Personnel & System User Accounts',
        destinations: 'Mall Tenant & Store Destination Directory',
        reports: 'Operational Analytics & Dwell Time Reports',
        audit: 'Permanent Immutable Audit Trail',
        reconcile: 'Discrepancy Reconciliation & Zero-Drift Deck Auditor',
        cloud: 'Edge & Cloud Mirror Synchronization',
        settings: 'System Configuration & Hardware Settings',
        backups: 'Database Backup & Recovery Manager',
        health: 'Hardware Diagnostics & Service Health',
        dpa: 'Data Protection & Privacy Compliance'
    };
    const titleEl = document.getElementById('topNavTitle');
    if (titleEl && titles[sectionId]) {
        titleEl.textContent = titles[sectionId];
    }

    // Load data for section smoothly
    switch (sectionId) {
        case 'operations':
            loadAdminOperations();
            break;
        case 'overview':
            loadOverviewStats();
            loadHourlyChart();
            break;
        case 'sessions':
            loadSessions(1);
            break;
        case 'visitors':
            loadVisitors(1);
            break;
        case 'vehicles':
            loadVehicles();
            break;
        case 'users':
            loadUsers();
            break;
        case 'destinations':
            loadDestinations();
            break;
        case 'reports':
            loadReports();
            break;
        case 'audit':
            loadAuditLogs(1);
            break;
        case 'reconcile':
            loadReconcileList(STATE_ADMIN.reconcileThreshold ?? null);
            break;
        case 'cloud':
            loadCloudSyncStatus();
            break;
        case 'settings':
            loadSettings();
            break;
        case 'backups':
            loadBackups();
            break;
        case 'health':
            loadHealthStatus();
            break;
    }
}

// --------------------------------------------------------------------
// 1. OVERVIEW SECTION
// --------------------------------------------------------------------
async function loadOverviewStats() {
    const json = await apiFetch('../api/admin/overview.php');
    if (json.stale) return;
    if (json.ok) AdminTools.renderOverview(json.data);
    return json.ok;
}

async function loadHourlyChart() {
    const json = await apiFetch('../api/stats/hourly.php');
    if (json.stale) return;
    if (json.ok && json.data && window.Chart) {
        const ctx = document.getElementById('chartHourlyTraffic');
        if (!ctx) return;

        if (hourlyChart) {
            hourlyChart.data.labels = json.data.labels;
            hourlyChart.data.datasets[0].data = json.data.entries;
            hourlyChart.data.datasets[1].data = json.data.exits;
            hourlyChart.update();
        } else {
            hourlyChart = new Chart(ctx, {
                type: 'bar',
                data: {
                    labels: json.data.labels,
                    datasets: [
                        {
                            label: 'Vehicles Entered',
                            data: json.data.entries,
                            backgroundColor: '#116FC7',
                            borderColor: '#0d5ca8',
                            borderRadius: 4,
                        },
                        {
                            label: 'Vehicles Exited',
                            data: json.data.exits,
                            backgroundColor: '#609FDA',
                            borderColor: '#3a87d0',
                            borderRadius: 4,
                        }
                    ]
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    scales: {
                        y: { 
                            beginAtZero: true, 
                            grid: { color: '#d0e5f5' },
                            ticks: { color: '#2e5c8a', font: { weight: '600' } }
                        },
                        x: { 
                            grid: { color: 'transparent' },
                            ticks: { color: '#2e5c8a', font: { weight: '600' } }
                        }
                    },
                    plugins: {
                        legend: { 
                            labels: { color: '#0d2b4e', font: { weight: '700' } } 
                        }
                    }
                }
            });
        }
    }
    return json.ok;
}

// --------------------------------------------------------------------
// 2. ALL SESSIONS SECTION
// --------------------------------------------------------------------
function setSessionQuickFilter(type) {
    if (document.getElementById('filterIssue')) document.getElementById('filterIssue').value='';
    STATE_ADMIN.sessionQuickFilter = type;
    document.querySelectorAll('#sessionsFilterPills .filter-pill-btn').forEach(b => {
        b.classList.toggle('active', b.getAttribute('data-sfilter') === type);
    });

    const statusEl = document.getElementById('filterStatus');
    const fromEl = document.getElementById('filterDateFrom');
    const toEl = document.getElementById('filterDateTo');

    const todayStr = new Date().toISOString().split('T')[0];

    if (type === 'active') {
        if (statusEl) statusEl.value = 'ACTIVE';
        if (fromEl) fromEl.value = '';
        if (toEl) toEl.value = '';
    } else if (type === 'completed') {
        if (statusEl) statusEl.value = 'COMPLETED';
        if (fromEl) fromEl.value = '';
        if (toEl) toEl.value = '';
    } else if (type === 'today') {
        if (statusEl) statusEl.value = '';
        if (fromEl) fromEl.value = todayStr;
        if (toEl) toEl.value = todayStr;
    } else {
        if (statusEl) statusEl.value = '';
        if (fromEl) fromEl.value = '';
        if (toEl) toEl.value = '';
    }

    loadSessions(1);
}

async function loadSessions(page = 1) {
    STATE_ADMIN.currentSessionPage = page;
    const plate = document.getElementById('filterPlate')?.value || '';
    const ticket = document.getElementById('filterTicket')?.value || '';
    const status = document.getElementById('filterStatus')?.value || '';
    const dateFrom = document.getElementById('filterDateFrom')?.value || '';
    const dateTo = document.getElementById('filterDateTo')?.value || '';

    const tbody = document.getElementById('sessionsTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="8" style="text-align:center; padding:24px; color:#64748b;"><span class="table-spinner"></span> Loading session records...</td></tr>`;
    }

    const url = `../api/admin/sessions.php?page=${page}&limit=15&plate=${encodeURIComponent(plate)}&ticket=${encodeURIComponent(ticket)}&status=${encodeURIComponent(status)}&date_from=${dateFrom}&date_to=${dateTo}&issue=${encodeURIComponent(document.getElementById('filterIssue')?.value || '')}`;
    const json = await apiFetch(url);
    if (json.stale) return;

    if (!tbody) return;

    if (!json.ok) { AdminTools.listError(tbody, json.error); return; }
    if (!json.data || !Array.isArray(json.data.sessions) || json.data.sessions.length === 0) {
        tbody.innerHTML = `<tr><td colspan="8" style="text-align:center; padding:32px; color:#64748b; font-weight:600;">No matching parking records found for current filters.</td></tr>`;
        const pag = document.getElementById('sessionsPagination');
        if (pag) pag.innerHTML = '';
        return;
    }

    tbody.innerHTML = '';
    json.data.sessions.forEach(s => {
        const tr = document.createElement('tr');
        const isInside = (s.status === 'ACTIVE');
        const durText = s.duration_text || (isInside ? 'Inside' : '');
        tr.innerHTML = `
            <td><strong style="color:var(--blue);">${escapeHtml(s.ticket_id)}</strong></td>
            <td><span style="display:inline-block; font-family:monospace; font-size:12px; font-weight:800; background:#eef5fc; color:#0d2b4e; border:1px solid #b0cfec; border-radius:4px; padding:2px 8px; letter-spacing:0.04em;">${escapeHtml(s.formatted_plate || s.plate_number)}</span></td>
            <td>${escapeHtml(s.driver_name || 'Visitor')}</td>
            <td>${escapeHtml(s.destination || 'Mall Store')}</td>
            <td>${escapeHtml(s.entry_time)}</td>
            <td>${s.exit_time ? escapeHtml(s.exit_time) : '<span class="badge active">Inside Now</span>'}</td>
            <td><span class="badge ${isInside ? 'active' : 'completed'}">${escapeHtml(s.status)}</span></td>
            <td>
                <button type="button" class="btn-primary" style="padding:5px 12px; font-size:12px;" onclick="viewSessionDetail(${s.id})">Inspect</button>
            </td>
        `;
        tbody.appendChild(tr);
    });

    // Pagination info
    const pag = document.getElementById('sessionsPagination');
    if (pag && json.data.pages) {
        pag.innerHTML = `
            <span style="font-size:12px; color:var(--text-sub); font-weight:700;">Page ${json.data.page} of ${json.data.pages} (${json.data.total} total sessions)</span>
            <div>
                ${json.data.page > 1 ? `<button class="btn-primary" style="padding:4px 10px; margin-right:6px;" onclick="loadSessions(${page - 1})">← Prev</button>` : ''}
                ${json.data.page < json.data.pages ? `<button class="btn-primary" style="padding:4px 10px;" onclick="loadSessions(${page + 1})">Next →</button>` : ''}
            </div>
        `;
    }
}

async function viewSessionDetail(sessionId) {
    const json = await apiFetch(`../api/admin/sessions.php?action=detail&id=${sessionId}`);
    if (json.stale) return;
    if (json.ok && json.data && json.data.session) {
        const s = json.data.session;
        document.getElementById('detTicketId').textContent = s.ticket_id;
        document.getElementById('detPlate').textContent = s.plate_number;
        document.getElementById('detDriver').textContent = `${s.driver_name} (${s.driver_phone || 'None'})`;
        document.getElementById('detDest').textContent = s.destination;
        document.getElementById('detEntry').textContent = s.entry_time;
        document.getElementById('detExit').textContent = s.exit_time || 'Still Inside';
        document.getElementById('detStatus').textContent = s.status;
        document.getElementById('detApprover').textContent = s.approved_by_name || 'System';
        document.getElementById('detNotes').value = s.notes || '';
        document.getElementById('btnSaveNotes').setAttribute('data-id', s.id);

        // Audit Trail
        const auditList = document.getElementById('detAuditTrail');
        if (auditList) {
            auditList.innerHTML = '';
            if (Array.isArray(json.data.audits) && json.data.audits.length > 0) {
                json.data.audits.forEach(a => {
                    const li = document.createElement('li');
                    li.style.marginBottom = '6px';
                    li.innerHTML = `<strong>${escapeHtml(a.created_at)}</strong>: ${escapeHtml(a.action)} by <em>${escapeHtml(a.user_name || 'System')}</em>`;
                    auditList.appendChild(li);
                });
            } else {
                auditList.innerHTML = '<li>No audit entries for this session.</li>';
            }
        }

        document.getElementById('sessionDetailModal').classList.add('open');
    }
}

async function saveSessionNotes() {
    const id = document.getElementById('btnSaveNotes').getAttribute('data-id');
    const notes = document.getElementById('detNotes').value.trim();

    const json = await apiFetch('../api/admin/sessions.php?action=update_notes', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ session_id: id, notes: notes })
    });
    if (json.stale) return;
    if (json.ok) {
        closeAdminModal('sessionDetailModal');
        loadSessions(STATE_ADMIN.currentSessionPage);
    } else {
        alert(json.error || 'Failed to save notes.');
    }
}

function exportSessionsCsv() {
    const from = document.getElementById('filterDateFrom')?.value || '';
    const to = document.getElementById('filterDateTo')?.value || '';
    const params = new URLSearchParams({type:'export_csv',date_from:from,date_to:to,plate:document.getElementById('filterPlate').value,ticket:document.getElementById('filterTicket').value,status:document.getElementById('filterStatus').value,issue:document.getElementById('filterIssue')?.value || ''});
    window.location.href = `../api/admin/reports.php?${params}`;
}

// --------------------------------------------------------------------
// 3. VISITORS HISTORY
// --------------------------------------------------------------------
async function loadVisitors(page = 1) {
    const tbody = document.getElementById('visitorsTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:24px; color:#64748b;">Loading visitor requests...</td></tr>`;
    }

    const json = await apiFetch(`../api/admin/visitors.php?page=${page}&status=${encodeURIComponent(document.getElementById('visitorStatusFilter')?.value || '')}`);
    if (json.stale) return;
    if (json.ok) AdminTools.pagination(tbody,json.data,loadVisitors);
    if (!tbody) return;

    if (!json.ok) { AdminTools.listError(tbody, json.error); return; }
    if (!json.data || !Array.isArray(json.data.visitors) || json.data.visitors.length === 0) {
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:30px; color:#64748b;">No driver self-signin requests recorded yet.</td></tr>`;
        return;
    }

    tbody.innerHTML = '';
    json.data.visitors.forEach(v => {
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td><span style="display:inline-block; font-family:monospace; font-size:12px; font-weight:800; background:#eef5fc; color:#0d2b4e; border:1px solid #b0cfec; border-radius:4px; padding:2px 8px; letter-spacing:0.04em;">${escapeHtml(v.formatted_plate || v.plate_number)}</span></td>
            <td><strong>${escapeHtml(v.driver_name || 'Visitor')}</strong></td>
            <td>${escapeHtml(v.driver_phone || 'N/A')}</td>
            <td>${escapeHtml(v.destination || 'Mall Store')}</td>
            <td>${escapeHtml(v.created_at)}</td>
            <td><span class="badge ${v.status === 'APPROVED' ? 'active' : (v.status === 'REJECTED' ? 'blacklisted' : 'staff')}">${escapeHtml(v.status)}</span></td>
            <td>${escapeHtml(v.handled_by_name || 'Pending')}</td>
        `;
        tbody.appendChild(tr);
    });
}

// --------------------------------------------------------------------
// 4. REGISTERED VEHICLES
// --------------------------------------------------------------------
async function loadVehicles(page = 1) {
    const tbody = document.getElementById('vehiclesTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:24px; color:#64748b;">Loading vehicle registry...</td></tr>`;
    }

    const json = await apiFetch(`../api/admin/vehicles.php?action=list&page=${page}`);
    if (json.stale) return;
    if (json.ok && json.pagination) AdminTools.pagination(tbody,json.pagination,loadVehicles);
    if (!tbody) return;

    if (!json.ok) { AdminTools.listError(tbody, json.error); return; }
    if (!json.data || !Array.isArray(json.data) || json.data.length === 0) {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:30px; color:#64748b;">No registered vehicles in database.</td></tr>`;
        return;
    }

    tbody.innerHTML = '';
    json.data.forEach(v => {
        const tr = document.createElement('tr');
        const isFreq = v.is_frequent || ((v.visit_count || 0) >= 3);
        const categoryBadge = ['blacklisted','vip','staff','tenant'].includes(v.category) ? `<span class="badge ${v.category}">${escapeHtml(v.category.toUpperCase())}</span>` : isFreq
            ? `<span class="badge" style="background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; font-weight:800;">⚡ FREQUENT CLIENT</span>`
            : `<span class="badge ${v.category}">${escapeHtml((v.category || 'REGULAR').toUpperCase())}</span>`;

        tr.innerHTML = `
            <td><span style="display:inline-block; font-family:monospace; font-size:12px; font-weight:800; background:#eef5fc; color:#0d2b4e; border:1px solid #b0cfec; border-radius:4px; padding:2px 8px; letter-spacing:0.04em;">${escapeHtml(v.formatted_plate || v.plate_number)}</span></td>
            <td><strong>${escapeHtml(v.owner_name || 'Owner not recorded')}</strong><br><small>Saved driver: ${escapeHtml(v.driver_name || 'Not confirmed')}</small>${v.profile_archived ? '<br><small>Profile archived</small>' : ''}</td>
            <td>${escapeHtml(v.phone || 'N/A')}</td>
            <td>${categoryBadge}</td>
            <td><strong style="color:${isFreq ? '#1d4ed8' : '#334155'}; font-size:13px;">${v.visit_count || 0}</strong> <span style="font-size:11px; color:#64748b;">visits</span></td>
            <td><span style="font-size:12px; color:#0369a1; font-weight:600;">${escapeHtml(v.default_destination || 'None')}</span></td>
            <td>
                <button type="button" class="btn-primary" style="padding:4px 10px; font-size:12px;" data-edit-vehicle="${Number(v.id)}">Edit</button>
                <button type="button" class="btn-primary" onclick="openBankProfile(${v.id})">Profile / History</button>
                <button type="button" class="btn-primary ${v.is_active ? 'btn-danger' : 'btn-success'}" style="padding:4px 10px; font-size:12px; margin-left:4px;" onclick="toggleVehicleActive(${v.id})">
                    ${v.is_active ? 'Deactivate' : 'Activate'}
                </button>
            </td>
        `;
        tr.querySelector('[data-edit-vehicle]')?.addEventListener('click', () => openVehicleModal(v));
        tbody.appendChild(tr);
    });
}

function openVehicleModal(v = null) {
    document.getElementById('vehId').value = v ? v.id : '0';
    document.getElementById('vehPlate').value = v ? v.plate_number : '';
    document.getElementById('vehOwner').value = v ? v.owner_name : '';
    document.getElementById('vehPhone').value = v ? v.raw_phone || '' : '';
    document.getElementById('vehType').value = v ? v.vehicle_type : 'car';
    document.getElementById('vehCategory').value = v ? v.category : 'regular';
    document.getElementById('vehNotes').value = v ? v.notes : '';

    document.getElementById('vehicleModal').classList.add('open');
}

async function saveVehicle() {
    const payload = {
        id: document.getElementById('vehId').value,
        plate_number: document.getElementById('vehPlate').value,
        owner_name: document.getElementById('vehOwner').value,
        phone: document.getElementById('vehPhone').value,
        vehicle_type: document.getElementById('vehType').value,
        category: document.getElementById('vehCategory').value,
        notes: document.getElementById('vehNotes').value,
    };

    const json = await apiFetch('../api/admin/vehicles.php?action=save', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(payload)
    });
    if (json.stale) return;
    if (json.ok) {
        closeAdminModal('vehicleModal');
        loadVehicles();
    } else {
        alert(json.error || 'Failed to save vehicle');
    }
}

async function toggleVehicleActive(id) {
    if (!confirm('Change active status of this vehicle?')) return;
    const json = await apiFetch('../api/admin/vehicles.php?action=toggle_active', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: id })
    });
    if (json.ok) loadVehicles(); else alert(json.error || 'Vehicle status was not changed.');
}

// --------------------------------------------------------------------
// 5. USERS & ROLES
// --------------------------------------------------------------------
// 5. SECURITY PERSONNEL & GUARDS MANAGEMENT
// --------------------------------------------------------------------
let _allUsersCache = [];
let _userRoleFilter = 'all';

async function loadUsers() {
    const tbody = document.getElementById('usersTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:28px; color:#64748b;">Loading personnel roster...</td></tr>`;
    }

    const json = await apiFetch('../api/admin/users.php?action=list');
    if (json.stale) return;
    if (!tbody) return;

    if (!json.ok) { AdminTools.listError(tbody, json.error); return; }
    _allUsersCache = Array.isArray(json.data) ? json.data : [];

    updateUsersKpisAndFilters();
    renderUsersTable();
}

function updateUsersKpisAndFilters() {
    const users = _allUsersCache;
    const total = users.length;
    const guards = users.filter(u => u.role === 'guard');
    const activeGuards = guards.filter(u => u.is_active).length;
    const onDutyGuards = guards.filter(u => u.on_duty).length;
    const supervisors = users.filter(u => u.role === 'supervisor');
    const admins = users.filter(u => u.role === 'admin');
    const googleLinked = users.filter(u => Boolean(u.google_email)).length;

    const elStaffTotal = document.getElementById('kpiStaffTotal');
    if (elStaffTotal) elStaffTotal.textContent = total;

    const elGuardsActive = document.getElementById('kpiGuardsActive');
    if (elGuardsActive) elGuardsActive.textContent = activeGuards;

    const elGuardsOnDuty = document.getElementById('kpiGuardsOnDuty');
    if (elGuardsOnDuty) elGuardsOnDuty.textContent = `${onDutyGuards} on active shift`;

    const elMgmtTotal = document.getElementById('kpiManagementTotal');
    if (elMgmtTotal) elMgmtTotal.textContent = supervisors.length + admins.length;

    const elGoogleLinked = document.getElementById('kpiGoogleLinked');
    if (elGoogleLinked) elGoogleLinked.textContent = googleLinked;

    const elCountAll = document.getElementById('countFilterAll');
    if (elCountAll) elCountAll.textContent = total;

    const elCountGuards = document.getElementById('countFilterGuards');
    if (elCountGuards) elCountGuards.textContent = guards.length;

    const elCountSup = document.getElementById('countFilterSupervisors');
    if (elCountSup) elCountSup.textContent = supervisors.length;

    const elCountAdm = document.getElementById('countFilterAdmins');
    if (elCountAdm) elCountAdm.textContent = admins.length;
}

function setUserRoleFilter(role, btn) {
    _userRoleFilter = role;
    const group = document.getElementById('userRoleFilterGroup');
    if (group) {
        group.querySelectorAll('button').forEach(b => {
            b.style.background = '#fff';
            b.style.color = 'var(--text-sub)';
            b.style.border = '1px solid var(--border)';
        });
        if (btn) {
            btn.style.background = 'var(--blue)';
            btn.style.color = '#fff';
            btn.style.border = 'none';
        }
    }
    renderUsersTable();
}

function filterUsersTable() {
    renderUsersTable();
}

function renderUsersTable() {
    const tbody = document.getElementById('usersTableBody');
    if (!tbody) return;

    const search = (document.getElementById('userSearchInput')?.value || '').toLowerCase().trim();
    const statusFilter = document.getElementById('userStatusFilter')?.value || 'all';
    const isAdmin = document.body.dataset.userRole === 'admin';

    let filtered = _allUsersCache.filter(u => {
        if (_userRoleFilter !== 'all' && u.role !== _userRoleFilter) return false;
        if (statusFilter === 'active' && !u.is_active) return false;
        if (statusFilter === 'inactive' && u.is_active) return false;
        if (search) {
            const name = (u.full_name || '').toLowerCase();
            const user = (u.username || '').toLowerCase();
            const phone = (u.phone || '').toLowerCase();
            const rawPhone = (u.raw_phone || '').toLowerCase();
            const google = (u.google_email || '').toLowerCase();
            if (!name.includes(search) && !user.includes(search) && !phone.includes(search) && !rawPhone.includes(search) && !google.includes(search)) {
                return false;
            }
        }
        return true;
    });

    tbody.innerHTML = '';
    if (filtered.length === 0) {
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:32px; color:#64748b;">
            No personnel found matching your filter.
            <div style="margin-top:8px;"><button class="btn-primary" style="padding:4px 12px; font-size:12px;" onclick="openUserModal()">+ Register Personnel</button></div>
        </td></tr>`;
        return;
    }

    filtered.forEach(u => {
        const tr = document.createElement('tr');
        const canManage = isAdmin || u.role === 'guard';

        const roleBadge = u.role === 'admin'
            ? `<span class="badge vip" style="font-size:11px;">&#9819; ADMIN</span>`
            : (u.role === 'supervisor'
                ? `<span class="badge" style="background:#e0f2fe; color:#0369a1; border:1px solid #bae6fd; font-size:11px;">&#128100; SUPERVISOR</span>`
                : `<span class="badge active" style="background:#fef3c7; color:#92400e; border:1px solid #fde68a; font-size:11px;">&#128110; GUARD</span>`);

        const initials = (u.full_name || 'U').split(' ').map(n => n[0]).slice(0, 2).join('').toUpperCase();

        const authMethods = [];
        if (u.role === 'guard') {
            authMethods.push(u.has_pin
                ? `<span class="badge" style="background:#ecfdf5; color:#065f46; font-size:10px;">✓ PIN Set</span>`
                : `<span class="badge danger" style="font-size:10px;">! Missing PIN</span>`);
        } else {
            authMethods.push(u.has_password
                ? `<span class="badge" style="background:#ecfdf5; color:#065f46; font-size:10px;">✓ Password Set</span>`
                : `<span class="badge danger" style="font-size:10px;">! Password Missing</span>`);
        }

        if (u.google_email) {
            authMethods.push(`<span class="badge" style="background:#eff6ff; color:#1d4ed8; border:1px solid #bfdbfe; font-size:10px; display:inline-block; margin-top:2px;" title="Verified Google sign-in: ${escapeHtml(u.google_email)}">✓ Google: ${escapeHtml(u.google_email)}</span>`);
        }

        const dutyStatus = u.on_duty
            ? `<span class="badge active" style="background:#dcfce7; color:#15803d; font-size:10.5px; font-weight:800; border:1px solid #bbf7d0;">● ON DUTY</span>`
            : (u.is_active
                ? `<span class="badge active" style="font-size:11px;">Active</span>`
                : `<span class="badge danger" style="font-size:11px;">Inactive</span>`);

        const actionsHtml = canManage ? `
            <div style="display:flex; justify-content:flex-end; gap:6px;">
                <button class="btn-primary" style="padding:4px 10px; font-size:12px;" data-edit-user="${Number(u.id)}">Edit</button>
                <button class="btn-primary ${u.is_active ? 'btn-danger' : 'btn-success'}" style="padding:4px 10px; font-size:12px;" onclick="toggleUserActive(${u.id}, '${escapeHtml(u.full_name)}', ${u.is_active ? 1 : 0})">
                    ${u.is_active ? 'Deactivate' : 'Activate'}
                </button>
            </div>
        ` : `<div style="text-align:right;"><span style="color:var(--text-mut); font-size:12px; font-weight:600;">Admin Only</span></div>`;

        tr.innerHTML = `
            <td>
                <div style="display:flex; align-items:center; gap:10px;">
                    <div style="width:32px; height:32px; border-radius:50%; background:#e2e8f0; color:#334155; font-size:11px; font-weight:800; display:flex; align-items:center; justify-content:center; flex-shrink:0;">${initials}</div>
                    <div>
                        <strong style="color:var(--text-main); font-size:13.5px;">${escapeHtml(u.full_name)}</strong>
                        <div style="font-size:11px; color:var(--text-sub);">${escapeHtml(u.phone || 'No phone recorded')}</div>
                    </div>
                </div>
            </td>
            <td>${roleBadge}</td>
            <td>
                ${u.username
                    ? `<code style="background:#f1f5f9; padding:2px 6px; border-radius:4px; font-weight:700; color:var(--blue); font-size:12px;">${escapeHtml(u.username)}</code>`
                    : `<span style="color:#64748b; font-size:11.5px;">Tablet Keypad</span>`}
            </td>
            <td>${authMethods.join(' ')}</td>
            <td>${dutyStatus}</td>
            <td style="font-size:11.5px; color:var(--text-sub);">${escapeHtml(u.last_login_at || 'Never')}</td>
            <td>${actionsHtml}</td>
        `;

        tr.querySelector('[data-edit-user]')?.addEventListener('click', () => openUserModal(u));
        tbody.appendChild(tr);
    });
}

function onUserRoleChange() {
    const role = document.getElementById('userRole').value;
    const isGuard = role === 'guard';
    const fieldUserPin = document.getElementById('fieldUserPin');
    const fieldUserUsername = document.getElementById('fieldUserUsername');
    const fieldUserPassword = document.getElementById('fieldUserPassword');
    const fieldUserGoogle = document.getElementById('fieldUserGoogle');
    const roleNotice = document.getElementById('roleNotice');

    if (fieldUserPin) fieldUserPin.hidden = !isGuard;
    if (fieldUserUsername) fieldUserUsername.hidden = isGuard;
    if (fieldUserPassword) fieldUserPassword.hidden = isGuard;
    if (fieldUserGoogle) fieldUserGoogle.hidden = isGuard;

    if (roleNotice) {
        if (isGuard) {
            roleNotice.textContent = 'Guards sign in via 4–6 digit PIN on the tablet keypad at entry/exit gates.';
        } else {
            roleNotice.textContent = 'Management accounts sign in via web portal with username/password or verified Google, followed by 2-step email code.';
        }
    }
}

function toggleFieldVisibility(inputId, btn) {
    const field = document.getElementById(inputId);
    if (!field) return;
    if (field.type === 'password') {
        field.type = 'text';
        if (btn) btn.textContent = 'HIDE';
    } else {
        field.type = 'password';
        if (btn) btn.textContent = 'SHOW';
    }
}

function openUserModal(u = null) {
    const isEdit = Boolean(u && u.id);
    document.getElementById('userModalTitle').textContent = isEdit ? `Edit Staff: ${u.full_name}` : 'Register Guard / Management Staff';
    document.getElementById('userId').value = isEdit ? u.id : '0';
    document.getElementById('userFullName').value = isEdit ? u.full_name : '';
    document.getElementById('userUsername').value = isEdit ? (u.username || '') : '';
    document.getElementById('userRole').value = isEdit ? u.role : 'guard';
    document.getElementById('userPhone').value = isEdit ? (u.raw_phone || '') : '';
    document.getElementById('userPin').value = '';
    document.getElementById('userPassword').value = '';
    document.getElementById('userGoogleEmail').value = isEdit ? (u.google_email || '') : '';

    const alertBox = document.getElementById('userModalAlert');
    if (alertBox) {
        alertBox.style.display = 'none';
        alertBox.textContent = '';
    }

    const supervisor = document.body.dataset.userRole !== 'admin';
    document.getElementById('userRole').disabled = supervisor;
    if (supervisor) document.getElementById('userRole').value = 'guard';

    onUserRoleChange();
    document.getElementById('userModal').classList.add('open');
}

async function saveUser() {
    const alertBox = document.getElementById('userModalAlert');
    const showAlert = (msg, isErr = true) => {
        if (!alertBox) { alert(msg); return; }
        alertBox.style.display = 'block';
        alertBox.style.background = isErr ? '#fef2f2' : '#ecfdf5';
        alertBox.style.color = isErr ? '#991b1b' : '#065f46';
        alertBox.style.border = `1px solid ${isErr ? '#fca5a5' : '#a7f3d0'}`;
        alertBox.textContent = msg;
    };

    const id = document.getElementById('userId').value;
    const fullName = document.getElementById('userFullName').value.trim();
    const role = document.getElementById('userRole').value;
    const username = document.getElementById('userUsername').value.trim();
    const phone = document.getElementById('userPhone').value.trim();
    const pin = document.getElementById('userPin').value.trim();
    const password = document.getElementById('userPassword').value;
    const googleEmail = document.getElementById('userGoogleEmail').value.trim();

    if (!fullName) {
        showAlert('Please enter the staff member\'s full name.');
        document.getElementById('userFullName').focus();
        return;
    }

    if (role === 'guard' && id === '0' && !pin) {
        showAlert('Please enter a 4 to 6-digit PIN for this new guard.');
        document.getElementById('userPin').focus();
        return;
    }

    if (role !== 'guard' && !username) {
        showAlert('Management accounts require a system username.');
        document.getElementById('userUsername').focus();
        return;
    }

    if (role !== 'guard' && id === '0' && !password) {
        showAlert('Management accounts require an initial password (at least 12 characters).');
        document.getElementById('userPassword').focus();
        return;
    }

    const btn = document.getElementById('btnSaveUser');
    const originalText = btn ? btn.textContent : '';
    if (btn) { btn.disabled = true; btn.textContent = 'Saving...'; }

    const payload = {
        id,
        full_name: fullName,
        username,
        role,
        phone,
        pin,
        password,
        google_email: googleEmail,
    };

    try {
        const json = await apiFetch('../api/admin/users.php?action=save', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });
        if (json.stale) return;
        if (json.ok) {
            closeAdminModal('userModal');
            loadUsers();
        } else {
            showAlert(json.error || 'Failed to save staff account.');
        }
    } catch (err) {
        showAlert('Network error while saving user. Please retry.');
    } finally {
        if (btn) { btn.disabled = false; btn.textContent = originalText; }
    }
}

async function toggleUserActive(id, name, isCurrentlyActive) {
    const actionVerb = isCurrentlyActive ? 'deactivate' : 'activate';
    if (!confirm(`Are you sure you want to ${actionVerb} ${name}?`)) return;

    const json = await apiFetch('../api/admin/users.php?action=toggle_active', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ id: id })
    });
    if (json.stale) return;
    if (json.ok) {
        loadUsers();
    } else {
        alert(json.error || 'Failed to toggle account status.');
    }
}

// --------------------------------------------------------------------
// 6. DESTINATIONS
// --------------------------------------------------------------------
async function loadDestinations() {
    const tbody = document.getElementById('destinationsTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:24px; color:#64748b;">Loading destination directory...</td></tr>`;
    }

    const json = await apiFetch('../api/admin/destinations.php?action=list');
    if (json.stale) return;
    if (!tbody) return;

    if (!json.ok) { AdminTools.listError(tbody, json.error); return; }
    if (!json.data || !Array.isArray(json.data) || json.data.length === 0) {
        tbody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:30px; color:#64748b;">No store destinations found.</td></tr>`;
        return;
    }

    tbody.innerHTML = '';
    json.data.forEach(d => {
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td><strong>${escapeHtml(d.unit_code)}</strong> ${escapeHtml(d.name)}</td>
            <td><span class="badge staff">${escapeHtml(d.floor_level)}</span></td>
            <td>${escapeHtml(d.category || 'Retail')}</td>
            <td>${Number(d.sort_order)}</td>
            <td><span class="badge ${d.is_active ? 'active' : 'danger'}">${d.is_active ? 'Active' : 'Inactive'}</span></td>
            <td><button class="btn-primary" data-edit-destination="${Number(d.id)}">Edit</button></td>
        `;
        tr.querySelector('[data-edit-destination]')?.addEventListener('click', () => openDestinationModal(d));
        tbody.appendChild(tr);
    });
}

// --------------------------------------------------------------------
// 7. REPORTS
// --------------------------------------------------------------------
async function loadReports() {
    const params = new URLSearchParams({ date_from:document.getElementById('repDateFrom').value, date_to:document.getElementById('repDateTo').value });
    const json = await apiFetch(`../api/admin/reports.php?${params}`);
    if (json.stale) return;
    if (!json.ok) return;
    AdminTools.renderReport(json.data);
}

// --------------------------------------------------------------------
// 8. AUDIT LOG
// --------------------------------------------------------------------
async function loadAuditLogs(page = 1) {
    const tbody = document.getElementById('auditTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:24px; color:#64748b;">Loading audit entries...</td></tr>`;
    }

    const json = await apiFetch(`../api/admin/audit.php?page=${page}&action_filter=${encodeURIComponent(document.getElementById('auditActionFilter')?.value || '')}&entity_filter=${encodeURIComponent(document.getElementById('auditEntityFilter')?.value || '')}`);
    if (json.stale) return;
    if (json.ok) AdminTools.pagination(tbody,json.data,loadAuditLogs);
    if (!tbody) return;

    if (!json.ok) { AdminTools.listError(tbody, json.error); return; }
    if (!json.data || !Array.isArray(json.data.logs) || json.data.logs.length === 0) {
        tbody.innerHTML = `<tr><td colspan="6" style="text-align:center; padding:30px; color:#64748b;">No audit logs recorded yet.</td></tr>`;
        return;
    }

    tbody.innerHTML = '';
    json.data.logs.forEach(l => {
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td>${escapeHtml(l.created_at)}</td>
            <td><strong>${escapeHtml(l.user_name || 'System')}</strong> <span style="font-size:11px; color:#64748b;">(${escapeHtml(l.user_role || 'auto')})</span></td>
            <td><span class="badge active">${escapeHtml(l.action)}</span></td>
            <td>${escapeHtml(l.entity)} (#${escapeHtml(l.entity_id || '-')})</td>
            <td><code style="font-size:11.5px; color:var(--text-sub); background:#eef5fc; padding:2px 6px; border-radius:4px; border:1px solid #b0cfec;">${escapeHtml(JSON.stringify(l.new_value || l.old_value || {}))}</code></td>
            <td>${escapeHtml(l.ip || 'Local')}</td>
        `;
        tbody.appendChild(tr);
    });
}

// --------------------------------------------------------------------
// 9. SUPERVISOR RECONCILE & ZERO-DRIFT AUDITOR
// --------------------------------------------------------------------
function setReconcileThreshold(hours, btnEl) {
    STATE_ADMIN.reconcileThreshold = hours;
    document.querySelectorAll('.filter-pill-btn[data-rthresh]').forEach(b => b.classList.remove('active'));
    if (btnEl) btnEl.classList.add('active');
    loadReconcileList(hours);
}

async function loadReconcileList(threshold = null) {
    const tbody = document.getElementById('reconcileTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:24px; color:#64748b;">Scanning active deck sessions...</td></tr>`;
    }

    const json = await apiFetch(`../api/admin/reconcile.php?action=list&hours=${threshold ?? ''}`);
    if (json.stale) return;
    if (!tbody) return;

    // Update Supervisor Telemetry Strip
    if (json.ok && json.metrics) {
        STATE_ADMIN.reconcileMetrics = json.metrics;
        threshold = Number(json.metrics.threshold_applied); STATE_ADMIN.reconcileThreshold = threshold;
        const setVal = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = String(v); };
        setVal('recSystemActive', json.metrics.total_active);
        setVal('recExtended4h', json.metrics.extended_4h);
        setVal('recOverstay8h', json.metrics.overstay_8h);
        setVal('recOverridesToday', json.metrics.overrides_today);

        calculateDeckDelta(); // Recalculate with current physical count
    }

    if (!json.ok) { AdminTools.listError(tbody, json.error); return; }
    if (!json.data || !Array.isArray(json.data) || json.data.length === 0) {
        const threshText = threshold > 0 ? `active longer than ${threshold} hours` : 'currently inside';
        tbody.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:32px; color:#059669; font-weight:700;">No sessions match this review filter (${threshText}). Compare the physical count separately.</td></tr>`;
        return;
    }

    tbody.innerHTML = '';
    json.data.forEach(s => {
        const tr = document.createElement('tr');
        const hours = Number(s.hours_active || 0);
        const badgeClass = hours >= 12 ? 'danger' : (hours >= 8 ? 'blacklisted' : 'staff');
        const urgencyLabel = hours >= 12 ? 'Review ≥12h' : (hours >= 8 ? 'Long stay ≥8h' : 'Active');

        tr.innerHTML = `
            <td><span style="display:inline-block; font-family:monospace; font-size:12px; font-weight:800; background:#eef5fc; color:#0d2b4e; border:1px solid #b0cfec; border-radius:4px; padding:2px 8px; letter-spacing:0.04em;">${escapeHtml(s.formatted_plate || s.plate_number)}</span></td>
            <td><strong style="color:var(--blue);">${escapeHtml(s.ticket_id)}</strong></td>
            <td><strong>${escapeHtml(s.driver_name)}</strong> &bull; <span style="color:var(--blue);">${escapeHtml(s.destination)}</span></td>
            <td>${escapeHtml(s.entry_time)}</td>
            <td><strong style="color:#d97706;">${escapeHtml(s.dwell_text)}</strong></td>
            <td><span class="badge ${badgeClass}">${urgencyLabel}</span></td>
            <td>
                <button type="button" class="btn-primary btn-warning" style="padding:5px 12px; font-size:12px;" onclick="openReconcileModal(${s.id}, '${escapeHtml(s.plate_number)}', '${escapeHtml(s.ticket_id)}')">
                    Force Close &amp; Clear
                </button>
            </td>
        `;
        tbody.appendChild(tr);
    });
}

function calculateDeckDelta() {
    const input = document.getElementById('deckPhysicalCount');
    const badge = document.getElementById('deckDeltaBadge');
    if (!input || !badge) return;

    const physical = parseInt(input.value, 10);
    if (isNaN(physical) || physical < 0) {
        badge.style.display = 'none';
        return;
    }

    if (!Number.isInteger(STATE_ADMIN.reconcileMetrics.total_active)) { badge.style.display='none'; return; }
    const system = STATE_ADMIN.reconcileMetrics.total_active;
    const delta = system - physical;

    badge.style.display = 'inline-flex';
    if (delta === 0) {
        badge.className = 'delta-badge balanced';
        badge.innerHTML = `<span>ZERO DRIFT: Deck matched (${physical} cars)</span>`;
    } else if (delta > 0) {
        badge.className = 'delta-badge variance-pos';
        badge.innerHTML = `<span>VARIANCE: +${delta} More system sessions (Physical: ${physical} | System: ${system})</span>`;
    } else {
        badge.className = 'delta-badge variance-neg';
        badge.innerHTML = `<span>VARIANCE: ${Math.abs(delta)} More physical vehicles (Physical: ${physical} | System: ${system})</span>`;
    }
}

function openReconcileModal(sessionId, plate, ticketId) {
    document.getElementById('recSessionId').value = String(sessionId);
    document.getElementById('recPlateNumber').textContent = plate;
    document.getElementById('recTicketId').textContent = ticketId;
    document.getElementById('recReasonInput').value = '';

    document.querySelectorAll('.rec-preset-btn').forEach(b => b.classList.remove('selected'));
    document.getElementById('reconcileJustificationModal').classList.add('open');
}

function selectRecPreset(btn) {
    document.querySelectorAll('.rec-preset-btn').forEach(b => b.classList.remove('selected'));
    btn.classList.add('selected');
    document.getElementById('recReasonInput').value = btn.textContent.trim();
}

async function submitReconcileForceClose() {
    const sId = document.getElementById('recSessionId').value;
    const reason = document.getElementById('recReasonInput').value.trim();
    if(!reason){alert('Choose a verification reason or enter your own.');return;}

    const btn = document.getElementById('btnConfirmReconcile');
    btn.disabled = true;
    btn.textContent = 'Clearing...';

    const json = await apiFetch('../api/admin/reconcile.php?action=force_close', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ session_id: sId, reason: reason })
    });
    if (json.stale) return;

    btn.disabled = false;
    btn.textContent = 'Confirm Reconciliation';

    if (json.ok) {
        closeAdminModal('reconcileJustificationModal');
        loadReconcileList(STATE_ADMIN.reconcileThreshold ?? null);
    } else {
        alert(json.error || 'Failed to reconcile session');
    }
}

function openShiftSignoffModal() {
    const input = document.getElementById('signoffPhysicalCount');
    const pVal = document.getElementById('deckPhysicalCount')?.value || '';
    if (input && pVal) input.value = pVal;
    document.getElementById('shiftSignoffModal').classList.add('open');
}

async function submitShiftSignoff() {
    const raw = document.getElementById('signoffPhysicalCount').value.trim();
    if (!/^\d+$/.test(raw)) { alert('Enter the physical vehicle count, including 0 for an empty basement.'); return; }
    const physical = Number(raw);
    const notes = document.getElementById('signoffNotes').value.trim();
    const system = STATE_ADMIN.reconcileMetrics.total_active || 0;

    const btn = document.getElementById('btnConfirmSignoff');
    btn.disabled = true;
    btn.textContent = 'Signing Off...';

    const json = await apiFetch('../api/admin/reconcile.php?action=shift_signoff', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
            physical_count: physical,
            system_count: system,
            notes: notes
        })
    });
    if (json.stale) return;

    btn.disabled = false;
    btn.textContent = 'Complete & Record Sign-Off';

    if (json.ok) {
        alert(json.message || 'Shift sign-off recorded successfully.');
        closeAdminModal('shiftSignoffModal');
    } else {
        alert(json.error || 'Failed to record sign-off.');
    }
}

// --------------------------------------------------------------------
// 10. CLOUD SYNCHRONIZATION
// --------------------------------------------------------------------
async function loadCloudSyncStatus() {
    const json = await apiFetch('../api/admin/cloud_sync.php?action=status');
    if (json.stale) return;
    if (json.ok && json.data) {
        const d = json.data;
        const setTxt = (id, v) => { const el = document.getElementById(id); if (el) el.textContent = v; };
        
        setTxt('cloudConnStatus', !d.enabled ? 'DISABLED' : d.health_status === 'OK' ? 'ONLINE' : (d.health_status || 'UNKNOWN'));
        setTxt('cloudPendingCount', d.unsynced_count);
        setTxt('cloudLastSync', d.last_synced_at || 'No confirmed sync');
        
        const sub = document.getElementById('cloudConnSub');
        if (sub) sub.textContent = `${d.synced_count} of ${d.total_sessions} sessions synced; ${d.total_vehicles} vehicle profiles; ${d.batch_size} records every ${d.interval_minutes} min; ${d.hmac_enabled ? 'HMAC-SHA256' : 'Standard'}`;
    }
    return json.ok;
}

async function triggerManualCloudSync() {
    const btn = document.getElementById('btnTriggerCloudSync');
    const consoleBox = document.getElementById('cloudSyncConsole');

    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Syncing Records...';
    }
    if (consoleBox) {
        consoleBox.style.display = 'block';
        consoleBox.textContent = `[${new Date().toLocaleTimeString()}] Initiating Edge PC to Cloud Mirror sync handshake...\n`;
    }

    const json = await apiFetch('../api/admin/cloud_sync.php?action=trigger', { method: 'POST' });
    if (json.stale) return;

    if (btn) {
        btn.disabled = false;
        btn.innerHTML = `<svg viewBox="0 0 24 24" width="14" height="14" stroke="currentColor" fill="none" stroke-width="2.5" style="vertical-align:-2px; margin-right:6px;"><path d="M21.5 2v6h-6M21.34 15.57a10 10 0 1 1-.57-8.38l5.67-5.67"/></svg>Trigger Sync Now`;
    }

    if (consoleBox) {
        if (json.ok) {
            consoleBox.textContent += (json.log || `[${new Date().toLocaleTimeString()}] Sync successful: ${json.session_count || 0} session(s), ${json.vehicle_count || 0} vehicle profile(s).`);
        } else {
            consoleBox.textContent += `[${new Date().toLocaleTimeString()}] [ERROR] Sync failed: ${json.error || 'Connection error'}`;
        }
    }

    loadCloudSyncStatus();
}

// --------------------------------------------------------------------
// 11. SYSTEM SETTINGS
// --------------------------------------------------------------------
const ADMIN_SETTING_FIELDS = { setCapacity:'capacity',setOverstay:'overstay_hours',setMallName:'mall_name',setPrinterName:'printer_name',setPrinterWidth:'printer_paper_width',setAlprConf:'alpr_confidence_threshold',setAlprDebounce:'alpr_debounce_seconds',setCloudUrl:'cloud_sync_url' };
async function loadSettings() {
    const json = await apiFetch('../api/admin/settings.php?action=get');
    if (json.stale) return;
    if (json.ok) for (const [id,key] of Object.entries(ADMIN_SETTING_FIELDS)) document.getElementById(id).value = json.data[key] ?? '';
}
async function saveSettings() {
    const settings = Object.fromEntries(Object.entries(ADMIN_SETTING_FIELDS).map(([id,key]) => [key,document.getElementById(id).value]));
    const json = await apiFetch('../api/admin/settings.php?action=update', {method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({settings})});
    if (json.stale) return;
    if (json.ok) { alert('Settings saved successfully.'); await loadSettings(); } else alert(json.error || 'Settings could not be saved.');
}

// --------------------------------------------------------------------
// 12. DATABASE BACKUPS
// --------------------------------------------------------------------
async function loadBackups() {
    const tbody = document.getElementById('backupsTableBody');
    if (tbody) {
        tbody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:24px; color:#64748b;">Loading backup archives...</td></tr>`;
    }

    const json = await apiFetch('../api/admin/backups.php?action=list');
    if (json.stale) return;
    if (!tbody) return;

    if (!json.ok) { AdminTools.listError(tbody, json.error); return; }
    if (!json.data || !Array.isArray(json.data) || json.data.length === 0) {
        tbody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:30px; color:#64748b;">No database backups created yet.</td></tr>`;
        return;
    }

    tbody.innerHTML = '';
    json.data.forEach(b => {
        const tr = document.createElement('tr');
        tr.innerHTML = `
            <td><strong>${escapeHtml(b.filename)}</strong></td>
            <td>${(b.size / 1024).toFixed(1)} KB</td>
            <td>${escapeHtml(b.created_at)}</td>
            <td>${escapeHtml(b.created_by_name || 'Nightly Auto')}</td>
            <td>
                <a href="../api/admin/backups.php?action=download&id=${b.id}" class="btn-primary" style="padding:4px 10px; font-size:12px; text-decoration:none;">Download</a>
            </td>
        `;
        tbody.appendChild(tr);
    });
}

async function triggerBackupNow() {
    const btn = document.getElementById('btnBackupNow');
    if (btn) {
        btn.disabled = true;
        btn.textContent = 'Creating Backup...';
    }

    const json = await apiFetch('../api/admin/backups.php?action=create', { method: 'POST' });
    if (json.stale) return;
    if (btn) {
        btn.disabled = false;
        btn.innerHTML = `<svg viewBox="0 0 24 24" width="13" height="13" stroke="currentColor" fill="none" stroke-width="2" style="vertical-align:-2px; margin-right:4px;"><polyline points="8 17 12 21 16 17"/><line x1="12" y1="12" x2="12" y2="21"/><path d="M20.88 18.09A5 5 0 0 0 18 9h-1.26A8 8 0 1 0 3 16.29"/></svg>Backup Database Now`;
    }

    if (json.ok) {
        alert((json.data.message || 'Backup generated successfully.') + '\n' + (json.data.external_copy || 'External copy not confirmed.'));
        loadBackups();
    } else {
        alert(json.error || 'Backup creation failed.');
    }
}

// --------------------------------------------------------------------
// 13. HARDWARE & HEALTH
// --------------------------------------------------------------------
async function loadHealthStatus() {
    const json = await apiFetch('../api/health.php');
    if (json.stale) return;
    if (json.ok && json.devices) {
        const dev = json.devices;
        const setDev = (id, obj) => {
            const el = document.getElementById(id);
            if (el && obj) el.textContent = `${id==='healthPrinter' && obj.status==='OK' ? 'Last job OK' : obj.status} · ${obj.message} · ${obj.last_checked_at || 'No device report timestamp'}`;
        };
        setDev('healthDb', dev.database);
        setDev('healthPrinter', dev.printer);
        setDev('healthCamIn', dev.entrance_cam);
        setDev('healthCamOut', dev.exit_cam);
        setDev('healthWorker', dev.alpr_worker);
        setDev('healthInternet', dev.internet);
        setDev('healthCloud', dev.cloud_sync);
    }
    return json.ok;
}

function closeAdminModal(modalId) {
    const modal = document.getElementById(modalId);
    if (modal) modal.classList.remove('open');
}

function escapeHtml(str) {
    if (str === null || str === undefined) return '';
    return String(str)
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#039;');
}

// --------------------------------------------------------------------
// 14. OPERATIONS, CRISIS & INCIDENTS CONTROLLER
// --------------------------------------------------------------------

async function loadAdminOperations() {
    const json = await apiFetch('../api/admin/incidents.php?action=list');
    if (json.stale) return;
    if (!json.ok || !json.data) {
        const body = document.getElementById('opsTableBody');
        if (body) body.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:24px; color:#ef4444;">${escapeHtml(json.error || 'Failed to load operations.')}</td></tr>`;
        return false;
    }

    const data = json.data;
    STATE_ADMIN.opsData = data;

    // 1. Update KPIs
    const kpi = data.kpi || {};
    const setKpi = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = String(val ?? 0); };
    setKpi('opsKpiIncidents', kpi.open_incidents);
    setKpi('opsKpiClamped', kpi.clamped_count);
    setKpi('opsKpiExtensions', kpi.active_extensions);
    setKpi('opsKpiBlacklisted', kpi.blacklisted_count);

    // 2. Handle Crisis Banner
    const banner = document.getElementById('adminCrisisBanner');
    if (banner) {
        if (data.crisis && data.crisis.is_active) {
            banner.style.display = 'flex';
            const title = document.getElementById('adminCrisisTitle');
            const msg = document.getElementById('adminCrisisMsg');
            const meta = document.getElementById('adminCrisisMeta');
            if (title) title.textContent = `🚨 SECURITY CRISIS BROADCAST ACTIVE [${data.crisis.severity || 'CRITICAL'}]`;
            if (msg) msg.textContent = data.crisis.message || '';
            if (meta) meta.textContent = `Broadcast by ${data.crisis.broadcast_by || 'Command'} at ${data.crisis.timestamp || ''}`;
        } else {
            banner.style.display = 'none';
        }
    }

    renderOpsTable();
    return true;
}

function setOpsFilter(filter) {
    STATE_ADMIN.opsFilter = filter;
    document.querySelectorAll('#opsFilterPills .filter-pill-btn').forEach(btn => {
        btn.classList.toggle('active', btn.getAttribute('data-ofilter') === filter);
    });
    renderOpsTable();
}

function filterOpsTable() {
    renderOpsTable();
}

function renderOpsTable() {
    const body = document.getElementById('opsTableBody');
    if (!body || !STATE_ADMIN.opsData) return;

    const filter = STATE_ADMIN.opsFilter || 'all';
    const query = (document.getElementById('opsSearchInput')?.value || '').trim().toLowerCase();
    const incidents = STATE_ADMIN.opsData.incidents || [];
    const extensions = STATE_ADMIN.opsData.extensions || [];
    const blacklisted = STATE_ADMIN.opsData.blacklisted || [];

    // Build unified operational items
    let items = [];

    // 1. From parking_actions (incidents, clampings, follow-ups, extensions recorded)
    incidents.forEach(inc => {
        const isOpen = !inc.resolved_at && ['incident', 'clamped', 'security_concern', 'theft_attempt', 'damage'].includes(inc.action_type);
        items.push({
            id: inc.id,
            timestamp: inc.created_at,
            plate: inc.plate_number || 'SUBJECT / GENERAL',
            driver: inc.driver_name || '',
            ticket: inc.ticket_id || '',
            session_id: inc.session_id,
            session_status: inc.session_status,
            category: inc.action_type,
            notes: inc.notes,
            reported_by: inc.reported_by || 'Staff',
            authorized_by: inc.authorized_by || '',
            resolved_at: inc.resolved_at,
            resolved_by: inc.resolved_by,
            resolution_notes: inc.resolution_notes,
            is_open: isOpen,
            source: 'action'
        });
    });

    // 2. Active extensions if not already present
    if (filter === 'all' || filter === 'extensions') {
        extensions.forEach(ext => {
            const exists = items.some(i => i.session_id === ext.session_id && i.category === 'time_extended');
            if (!exists) {
                items.push({
                    id: 'ext-' + ext.session_id,
                    timestamp: ext.updated_at || ext.entry_time,
                    plate: ext.plate_number || 'VEHICLE',
                    driver: ext.driver_name || '',
                    ticket: ext.ticket_id || '',
                    session_id: ext.session_id,
                    session_status: 'ACTIVE',
                    category: 'extension',
                    notes: `Extra time granted until ${ext.approved_until}. Reason: ${ext.reason}`,
                    reported_by: ext.approved_by || 'Supervisor',
                    authorized_by: ext.approved_by || 'Supervisor',
                    is_open: false,
                    is_active_extension: true,
                    source: 'extension'
                });
            }
        });
    }

    // 3. Blacklisted registry items
    if (filter === 'all' || filter === 'blacklisted') {
        blacklisted.forEach(bl => {
            const exists = items.some(i => i.plate === bl.plate_number && i.category === 'blacklisted');
            if (!exists) {
                items.push({
                    id: 'bl-' + bl.id,
                    timestamp: bl.updated_at || 'Registered',
                    plate: bl.plate_number,
                    driver: bl.driver_name || bl.owner_name || '',
                    ticket: '',
                    session_id: 0,
                    category: 'blacklisted',
                    notes: bl.notes || 'Flagged for security restrictions',
                    reported_by: 'Registry',
                    authorized_by: 'Security Command',
                    is_open: true,
                    is_blacklist_record: true,
                    source: 'blacklist'
                });
            }
        });
    }

    // Filter by Pill
    if (filter === 'incidents') {
        items = items.filter(i => i.is_open && ['incident', 'security_concern', 'theft_attempt', 'damage'].includes(i.category));
    } else if (filter === 'clamped') {
        items = items.filter(i => i.category === 'clamped' && !i.resolved_at);
    } else if (filter === 'extensions') {
        items = items.filter(i => i.category === 'extension' || i.category === 'time_extended');
    } else if (filter === 'blacklisted') {
        items = items.filter(i => i.category === 'blacklisted' || i.is_blacklist_record);
    } else if (filter === 'resolved') {
        items = items.filter(i => i.resolved_at || i.category === 'clamp_released');
    }

    // Filter by Search Query
    if (query) {
        items = items.filter(i => {
            return (i.plate && i.plate.toLowerCase().includes(query)) ||
                   (i.driver && i.driver.toLowerCase().includes(query)) ||
                   (i.notes && i.notes.toLowerCase().includes(query)) ||
                   (i.ticket && i.ticket.toLowerCase().includes(query)) ||
                   (i.reported_by && i.reported_by.toLowerCase().includes(query));
        });
    }

    const badgeEl = document.getElementById('opsCountBadge');
    if (badgeEl) badgeEl.textContent = `Showing ${items.length} records`;

    if (!items.length) {
        body.innerHTML = `<tr><td colspan="7" style="text-align:center; padding:32px; color:var(--text-sub);">No operational incidents matching the selected criteria.</td></tr>`;
        return;
    }

    body.innerHTML = items.map(item => {
        let catBadge = '';
        if (item.category === 'incident' || item.category === 'security_concern' || item.category === 'theft_attempt' || item.category === 'damage') {
            catBadge = `<span class="badge-tag badge-incident">${escapeHtml(item.category.replace('_', ' '))}</span>`;
        } else if (item.category === 'clamped') {
            catBadge = `<span class="badge-tag badge-clamped">CLAMPED</span>`;
        } else if (item.category === 'clamp_released') {
            catBadge = `<span class="badge-tag badge-resolved">CLAMP RELEASED</span>`;
        } else if (item.category === 'extension' || item.category === 'time_extended') {
            catBadge = `<span class="badge-tag badge-extension">EXTRA TIME</span>`;
        } else if (item.category === 'blacklisted') {
            catBadge = `<span class="badge-tag badge-blacklist">BLACKLISTED</span>`;
        } else {
            catBadge = `<span class="badge-tag badge-active">${escapeHtml(item.category.replace('_', ' '))}</span>`;
        }

        let statusBadge = '';
        if (item.resolved_at) {
            statusBadge = `<span class="badge-tag badge-resolved">RESOLVED</span><div style="font-size:10px; color:var(--text-sub); margin-top:2px;">by ${escapeHtml(item.resolved_by || 'Staff')}</div>`;
        } else if (item.is_open) {
            statusBadge = `<span class="badge-tag badge-open">OPEN CASE</span>`;
        } else if (item.is_active_extension) {
            statusBadge = `<span class="badge-tag badge-active">ACTIVE EXT</span>`;
        } else {
            statusBadge = `<span class="badge-tag" style="background:#f3f4f6; color:#4b5563;">RECORDED</span>`;
        }

        let actionBtns = '';
        if (!item.resolved_at && item.source === 'action' && ['incident', 'clamped', 'security_concern', 'theft_attempt', 'damage'].includes(item.category)) {
            actionBtns += `<button type="button" class="btn-micro btn-micro-resolve" onclick="openResolveModal(${item.id}, '${escapeHtml(item.category)}', '${escapeHtml(item.plate)}')">Resolve</button>`;
        }
        if (item.plate && item.plate !== 'SUBJECT / GENERAL') {
            actionBtns += `<button type="button" class="btn-micro btn-micro-extend" title="Add extra time" onclick="openAddTimeModal('${escapeHtml(item.plate)}')">+Time</button>`;
            if (item.is_blacklist_record || item.category === 'blacklisted') {
                actionBtns += `<button type="button" class="btn-micro btn-micro-unblacklist" title="Lift restriction" onclick="unblacklistVehicle('${escapeHtml(item.plate)}')">Unflag</button>`;
            } else {
                actionBtns += `<button type="button" class="btn-micro btn-micro-blacklist" title="Add to blacklist" onclick="openBlacklistModal('${escapeHtml(item.plate)}')">Flag</button>`;
            }
        }

        const dateStr = item.timestamp ? item.timestamp.substring(5, 16) : '--';

        return `<tr>
            <td style="white-space:nowrap; font-size:12px; font-weight:600;">${escapeHtml(dateStr)}</td>
            <td>
                <strong style="font-family:monospace; font-size:13px; color:#0f172a;">${escapeHtml(item.plate)}</strong>
                ${item.driver ? `<div style="font-size:11px; color:var(--text-sub);">${escapeHtml(item.driver)}</div>` : ''}
                ${item.ticket ? `<div style="font-size:10px; color:#64748b;">Ticket #${escapeHtml(item.ticket)}</div>` : ''}
            </td>
            <td>${catBadge}</td>
            <td style="max-width:320px; font-size:12px; line-height:1.4;">
                <div style="word-break:break-word;">${escapeHtml(item.notes)}</div>
                ${item.resolution_notes ? `<div style="margin-top:4px; padding:4px 8px; background:#f0fdf4; border-left:2px solid #22c55e; font-size:11px; color:#15803d;"><strong>Outcome:</strong> ${escapeHtml(item.resolution_notes)}</div>` : ''}
            </td>
            <td style="font-size:11px; color:var(--text-sub);">
                <div><strong>By:</strong> ${escapeHtml(item.reported_by)}</div>
                ${item.authorized_by ? `<div><strong>Auth:</strong> ${escapeHtml(item.authorized_by)}</div>` : ''}
            </td>
            <td>${statusBadge}</td>
            <td style="text-align:right; white-space:nowrap;">${actionBtns}</td>
        </tr>`;
    }).join('');
}

// Modal Openers
function openReportIncidentModal(plate = '') {
    const modal = document.getElementById('adminIncidentModal');
    if (!modal) return;
    const targetInput = document.getElementById('incTarget');
    if (targetInput) targetInput.value = plate || '';
    document.getElementById('incNotes').value = '';
    modal.classList.add('open');
    if (plate) document.getElementById('incNotes').focus();
    else targetInput.focus();
}

function openAddTimeModal(plate = '') {
    const modal = document.getElementById('adminAddTimeModal');
    if (!modal) return;
    const plateInput = document.getElementById('extPlate');
    if (plateInput) plateInput.value = plate || '';
    document.getElementById('extReason').value = '';
    modal.classList.add('open');
    if (plate) document.getElementById('extReason').focus();
    else plateInput.focus();
}

function openBlacklistModal(plate = '') {
    const modal = document.getElementById('adminBlacklistModal');
    if (!modal) return;
    const plateInput = document.getElementById('blPlate');
    if (plateInput) plateInput.value = plate || '';
    document.getElementById('blReason').value = '';
    modal.classList.add('open');
    if (plate) document.getElementById('blReason').focus();
    else plateInput.focus();
}

function openCrisisModal() {
    const modal = document.getElementById('adminCrisisModal');
    if (modal) {
        document.getElementById('crisisMessage').value = '';
        modal.classList.add('open');
        document.getElementById('crisisMessage').focus();
    }
}

function openResolveModal(actionId, type, plate) {
    const modal = document.getElementById('adminResolveModal');
    if (!modal) return;
    document.getElementById('resolveActionId').value = String(actionId);
    document.getElementById('resolveNotes').value = '';
    const summary = document.getElementById('resolveTargetSummary');
    if (summary) {
        summary.innerHTML = `Resolving: <strong>${escapeHtml(type.replace('_', ' ').toUpperCase())}</strong> on <strong>${escapeHtml(plate || 'Session')}</strong> (Action #${actionId})`;
    }
    modal.classList.add('open');
    document.getElementById('resolveNotes').focus();
}

// Form Handlers
async function submitIncident(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitInc');
    if (btn) btn.disabled = true;

    try {
        const payload = {
            plate_number: document.getElementById('incTarget').value.trim(),
            type: document.getElementById('incType').value,
            notes: document.getElementById('incNotes').value.trim()
        };

        const res = await apiFetch('../api/admin/incidents.php?action=create_incident', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        if (res.ok) {
            closeAdminModal('adminIncidentModal');
            await loadAdminOperations();
        } else {
            alert(res.error || 'Failed to submit incident.');
        }
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function submitAddTime(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitAddTime');
    if (btn) btn.disabled = true;

    try {
        const payload = {
            plate_number: document.getElementById('extPlate').value.trim(),
            minutes: parseInt(document.getElementById('extMinutes').value, 10),
            reason: document.getElementById('extReason').value.trim()
        };

        const res = await apiFetch('../api/admin/incidents.php?action=extend_time', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        if (res.ok) {
            closeAdminModal('adminAddTimeModal');
            await loadAdminOperations();
        } else {
            alert(res.error || 'Failed to approve extension.');
        }
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function submitBlacklist(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitBlacklist');
    if (btn) btn.disabled = true;

    try {
        const payload = {
            plate_number: document.getElementById('blPlate').value.trim(),
            driver_name: document.getElementById('blName').value.trim(),
            driver_phone: document.getElementById('blPhone').value.trim(),
            reason: document.getElementById('blReason').value.trim()
        };

        const res = await apiFetch('../api/admin/incidents.php?action=blacklist', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        if (res.ok) {
            closeAdminModal('adminBlacklistModal');
            await loadAdminOperations();
        } else {
            alert(res.error || 'Failed to flag vehicle to blacklist.');
        }
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function unblacklistVehicle(plate) {
    if (!confirm(`Are you sure you want to lift the blacklist restriction for ${plate}?`)) return;

    const res = await apiFetch('../api/admin/incidents.php?action=unblacklist', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ plate_number: plate, reason: 'Restriction lifted by supervisor' })
    });

    if (res.ok) {
        await loadAdminOperations();
    } else {
        alert(res.error || 'Failed to lift restriction.');
    }
}

async function submitCrisisBroadcast(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitCrisis');
    if (btn) btn.disabled = true;

    try {
        const payload = {
            severity: document.getElementById('crisisSeverity').value,
            message: document.getElementById('crisisMessage').value.trim()
        };

        const res = await apiFetch('../api/admin/incidents.php?action=crisis_broadcast', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        if (res.ok) {
            closeAdminModal('adminCrisisModal');
            await loadAdminOperations();
        } else {
            alert(res.error || 'Failed to broadcast crisis alert.');
        }
    } finally {
        if (btn) btn.disabled = false;
    }
}

async function clearCrisisBroadcast() {
    if (!confirm('Are you sure you want to stand down and clear the active crisis alert?')) return;

    const res = await apiFetch('../api/admin/incidents.php?action=clear_crisis', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({})
    });

    if (res.ok) {
        await loadAdminOperations();
    } else {
        alert(res.error || 'Failed to clear crisis alert.');
    }
}

async function submitResolveIncident(e) {
    e.preventDefault();
    const btn = document.getElementById('btnSubmitResolve');
    if (btn) btn.disabled = true;

    try {
        const payload = {
            action_id: parseInt(document.getElementById('resolveActionId').value, 10),
            resolution_notes: document.getElementById('resolveNotes').value.trim()
        };

        const res = await apiFetch('../api/admin/incidents.php?action=resolve', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(payload)
        });

        if (res.ok) {
            closeAdminModal('adminResolveModal');
            await loadAdminOperations();
        } else {
            alert(res.error || 'Failed to resolve incident.');
        }
    } finally {
        if (btn) btn.disabled = false;
    }
}
