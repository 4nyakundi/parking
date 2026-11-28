(() => {
    let busy = false;
    const message = document.getElementById('securityMessage');
    const csrfToken = () => document.querySelector('meta[name=csrf-token]')?.content || '';

    function show(text, kind = '') {
        if (!message) return;
        message.hidden = false;
        message.textContent = text;
        message.className = kind;
    }

    async function request(path, body) {
        const response = await fetch('../api/auth/' + path, {
            method: 'POST',
            cache: 'no-store',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
            body: JSON.stringify({ ...body, context: window.parkingSecurityContext }),
        });
        const result = await response.json();
        if (!response.ok || !result.ok) throw new Error(result.error || 'The change could not be completed.');
        return result;
    }

    // -------------------------------------------------------------
    // 1. Self-service password change
    // -------------------------------------------------------------
    document.getElementById('passwordChange')?.addEventListener('submit', async event => {
        event.preventDefault();
        if (busy) return;
        const password = document.getElementById('newPassword').value;
        if (password !== document.getElementById('confirmPassword').value) {
            show('The new passwords do not match.', 'err');
            return;
        }
        busy = true;
        try {
            const result = await request('change-password.php', {
                old_password: document.getElementById('currentPassword').value,
                new_password: password,
            });
            show(result.message, 'ok');
            location.href = 'login.php?notice=password_changed';
        } catch (error) {
            show(error.message, 'err');
        } finally {
            busy = false;
        }
    });

    // -------------------------------------------------------------
    // 2. Self-service Google link / unlink
    // -------------------------------------------------------------
    async function updateGoogle(unlink) {
        if (busy) return;
        busy = true;
        try {
            const password = document.getElementById('googlePassword').value;
            if (!password) throw new Error('Enter your current system password first.');
            const body = { password, action: unlink ? 'unlink' : 'link' };
            if (!unlink) {
                if (!window.parkingGoogleToken) throw new Error('Google sign-in is still loading. Please retry.');
                body.id_token = await window.parkingGoogleToken();
            }
            const result = await request('google-link.php', body);
            show(result.message, 'ok');
            location.href = 'login.php';
        } catch (error) {
            show(error.message, 'err');
        } finally {
            busy = false;
        }
    }
    document.getElementById('linkGoogle')?.addEventListener('click', () => updateGoogle(false));
    document.getElementById('unlinkGoogle')?.addEventListener('click', () => updateGoogle(true));

    // -------------------------------------------------------------
    // 3. Admin Cloud & System User Access Management
    // -------------------------------------------------------------
    const muSection = document.getElementById('managedUsersSection');
    if (!muSection || !window.parkingCanManageUsers) return;

    const muForm = document.getElementById('managedUserForm');
    const muMsg = document.getElementById('managedUsersMsg');
    const muId = document.getElementById('muId');
    const muScope = document.getElementById('muScope');
    const muRole = document.getElementById('muRole');
    const muFullName = document.getElementById('muFullName');
    const muUsername = document.getElementById('muUsername');
    const muGoogleEmail = document.getElementById('muGoogleEmail');
    const muPassword = document.getElementById('muPassword');
    const muMustChange = document.getElementById('muMustChange');
    const muSubmitBtn = document.getElementById('muSubmitBtn');
    const muCancelEdit = document.getElementById('muCancelEdit');
    const muFormTitle = document.getElementById('muFormTitle');
    const muModeBadge = document.getElementById('muModeBadge');
    const muBody = document.getElementById('managedUsersBody');

    let cloudUsers = [];
    let localUsers = [];
    let activeFilter = 'cloud';
    let muBusy = false;

    const ROLE_OPTIONS = {
        cloud: [
            { value: 'management', label: 'Management (Full Cloud Access)' },
            { value: 'executive', label: 'Executive (Cloud Viewer)' },
        ],
        local: [
            { value: 'supervisor', label: 'Supervisor (Operations & Oversight)' },
            { value: 'admin', label: 'Administrator (Full Facility Control)' },
        ],
    };

    function showMuMsg(text, kind = '') {
        muMsg.hidden = false;
        muMsg.textContent = text;
        muMsg.className = kind;
    }

    function escapeHtml(value) {
        return String(value ?? '').replace(/[&<>"']/g, ch => (
            { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[ch]
        ));
    }

    function syncRoleDropdown(scope, selectedRole = null) {
        const opts = ROLE_OPTIONS[scope] || ROLE_OPTIONS.cloud;
        muRole.innerHTML = opts.map(o => `<option value="${o.value}">${escapeHtml(o.label)}</option>`).join('');
        if (selectedRole && opts.some(o => o.value === selectedRole)) {
            muRole.value = selectedRole;
        }
    }

    muScope.addEventListener('change', () => syncRoleDropdown(muScope.value));
    syncRoleDropdown(muScope.value);

    // Password generator (16-char strong password)
    document.getElementById('muGenPassword')?.addEventListener('click', () => {
        const charset = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789@#%-_!';
        const arr = new Uint32Array(16);
        crypto.getRandomValues(arr);
        let pwd = 'Mm9#';
        for (let i = 0; i < 12; i++) pwd += charset[arr[i] % charset.length];
        muPassword.value = pwd;
        muPassword.type = 'text';
        const toggleBtn = document.getElementById('muTogglePw');
        if (toggleBtn) toggleBtn.textContent = 'Hide';
        showMuMsg('Generated a strong 16-character password. Copy it safely before saving.', '');
    });

    document.getElementById('muTogglePw')?.addEventListener('click', event => {
        const isHidden = muPassword.type === 'password';
        muPassword.type = isHidden ? 'text' : 'password';
        event.currentTarget.textContent = isHidden ? 'Hide' : 'Show';
    });

    function resetMuForm() {
        muId.value = '0';
        muScope.disabled = window.parkingSecurityContext === 'cloud';
        muScope.value = 'cloud';
        syncRoleDropdown('cloud', 'management');
        muFullName.value = '';
        muUsername.value = '';
        muGoogleEmail.value = '';
        muPassword.value = '';
        muPassword.type = 'password';
        muPassword.required = true;
        const toggleBtn = document.getElementById('muTogglePw');
        if (toggleBtn) toggleBtn.textContent = 'Show';
        muMustChange.checked = true;
        muFormTitle.textContent = 'Add New Cloud / System User';
        muModeBadge.textContent = 'New Account';
        muSubmitBtn.innerHTML = 'Create User Account &rarr;';
        muCancelEdit.hidden = true;
    }

    function startEditUser(item) {
        muId.value = String(item.id);
        muScope.value = item.account_scope;
        muScope.disabled = true; // Keep scope fixed while editing an existing record
        syncRoleDropdown(item.account_scope, item.role);
        muFullName.value = item.full_name || '';
        muUsername.value = item.username || '';
        muGoogleEmail.value = item.google_email || '';
        muPassword.value = '';
        muPassword.type = 'password';
        muPassword.required = false;
        muMustChange.checked = Boolean(item.must_change_password);
        muFormTitle.textContent = `Editing @${item.username}`;
        muModeBadge.textContent = item.account_scope === 'cloud' ? 'Edit Cloud User' : 'Edit Admin/Sup';
        muSubmitBtn.innerHTML = 'Save Account Changes &rarr;';
        muCancelEdit.hidden = false;
        muFullName.focus();
        muSection.scrollIntoView({ behavior: 'smooth', block: 'start' });
    }

    muCancelEdit?.addEventListener('click', () => {
        resetMuForm();
        muMsg.hidden = true;
    });

    function renderUsersTable() {
        const countCloud = document.getElementById('muCountCloud');
        const countLocal = document.getElementById('muCountLocal');
        const countAll = document.getElementById('muCountAll');
        if (countCloud) countCloud.textContent = String(cloudUsers.length);
        if (countLocal) countLocal.textContent = String(localUsers.length);
        if (countAll) countAll.textContent = String(cloudUsers.length + localUsers.length);

        const list = activeFilter === 'cloud'
            ? cloudUsers
            : (activeFilter === 'local' ? localUsers : [...cloudUsers, ...localUsers]);

        if (!list.length) {
            muBody.innerHTML = '<tr><td colspan="5" style="text-align:center; padding:18px; color:var(--text-mut);">No accounts found in this category yet.</td></tr>';
            return;
        }

        muBody.innerHTML = list.map(u => {
            const isSelf = u.account_scope === window.parkingSecurityContext && u.id === window.parkingCurrentUserId;
            const scopeBadge = u.account_scope === 'cloud'
                ? '<span class="badge cloud">Cloud</span>'
                : '<span class="badge local">Facility</span>';
            const statusBadge = u.is_active
                ? '<span class="badge active">Active</span>'
                : '<span class="badge disabled">Disabled</span>';
            const tempBadge = u.must_change_password
                ? ' <span class="badge warn" title="User must change password at next sign-in">Temp PW</span>'
                : '';
            const emailCell = u.google_email
                ? `<div style="font-weight:700; color:var(--text-main);">${escapeHtml(u.google_email)}</div>
                   <div style="margin-top:3px;"><span class="badge otp">${u.google_linked ? 'Google Linked &bull; OTP' : 'Google &amp; OTP Ready'}</span></div>`
                : `<span style="color:var(--text-mut); font-size:11.5px;">Not assigned (OTP &rarr; mall mailboxes)</span>`;

            const toggleBtn = isSelf
                ? '<span style="font-size:11px; color:var(--text-mut); font-weight:700;">Current</span>'
                : `<button type="button" class="btn-row ${u.is_active ? 'danger' : 'restore'}" data-toggle="${u.account_scope}:${u.id}">
                       ${u.is_active ? 'Disable' : 'Enable'}
                   </button>`;

            return `<tr>
                <td>
                    <div style="font-weight:800; color:var(--text-main);">${escapeHtml(u.full_name)}${tempBadge}</div>
                    <div style="font-size:11.5px; color:var(--text-mut); font-family:ui-monospace,Consolas,monospace;">@${escapeHtml(u.username)}</div>
                </td>
                <td>
                    <div>${scopeBadge}</div>
                    <div style="margin-top:3px; font-size:11.5px; font-weight:700; color:var(--text-sub); text-transform:capitalize;">${escapeHtml(u.role)}</div>
                </td>
                <td>${emailCell}</td>
                <td>${statusBadge}</td>
                <td>
                    <div class="row-actions">
                        <button type="button" class="btn-row" data-edit="${u.account_scope}:${u.id}">Edit</button>
                        ${toggleBtn}
                    </div>
                </td>
            </tr>`;
        }).join('');
    }

    async function loadManagedUsers() {
        try {
            const res = await fetch(`../api/auth/managed-users.php?action=list&context=${encodeURIComponent(window.parkingSecurityContext)}`, { cache: 'no-store' });
            const json = await res.json();
            if (!res.ok || !json.ok) throw new Error(json.error || 'Could not load managed accounts.');
            cloudUsers = Array.isArray(json.cloud_users) ? json.cloud_users : [];
            localUsers = Array.isArray(json.local_users) ? json.local_users : [];
            renderUsersTable();
        } catch (err) {
            muBody.innerHTML = `<tr><td colspan="5" style="text-align:center; padding:18px; color:var(--red); font-weight:600;">${escapeHtml(err.message)}</td></tr>`;
        }
    }

    document.getElementById('muFilterTabs')?.addEventListener('click', e => {
        const btn = e.target.closest('.scope-tab');
        if (!btn) return;
        activeFilter = btn.dataset.filter || 'cloud';
        document.querySelectorAll('#muFilterTabs .scope-tab').forEach(b => b.classList.toggle('active', b === btn));
        renderUsersTable();
    });

    muBody.addEventListener('click', async e => {
        const editBtn = e.target.closest('[data-edit]');
        if (editBtn) {
            const [scope, idStr] = editBtn.dataset.edit.split(':');
            const id = Number(idStr);
            const pool = scope === 'cloud' ? cloudUsers : localUsers;
            const found = pool.find(u => u.id === id);
            if (found) startEditUser(found);
            return;
        }
        const toggleBtn = e.target.closest('[data-toggle]');
        if (toggleBtn && !muBusy) {
            const [scope, idStr] = toggleBtn.dataset.toggle.split(':');
            muBusy = true;
            try {
                const result = await request('managed-users.php', {
                    action: 'toggle_active',
                    account_scope: scope,
                    id: Number(idStr),
                });
                showMuMsg(result.message, 'ok');
                await loadManagedUsers();
            } catch (err) {
                showMuMsg(err.message, 'err');
            } finally {
                muBusy = false;
            }
        }
    });

    muForm.addEventListener('submit', async e => {
        e.preventDefault();
        if (muBusy) return;
        const id = Number(muId.value || '0');
        const password = muPassword.value;
        if (id === 0 && password.length < 12) {
            showMuMsg('Initial password must be at least 12 characters long.', 'err');
            muPassword.focus();
            return;
        }
        muBusy = true;
        try {
            const payload = {
                action: 'save',
                id,
                account_scope: muScope.value,
                role: muRole.value,
                full_name: muFullName.value.trim(),
                username: muUsername.value.trim(),
                google_email: muGoogleEmail.value.trim(),
                password,
                must_change_password: muMustChange.checked,
            };
            const result = await request('managed-users.php', payload);
            showMuMsg(result.message, 'ok');
            activeFilter = payload.account_scope;
            document.querySelectorAll('#muFilterTabs .scope-tab').forEach(b => b.classList.toggle('active', b.dataset.filter === activeFilter));
            resetMuForm();
            await loadManagedUsers();
        } catch (err) {
            showMuMsg(err.message, 'err');
        } finally {
            muBusy = false;
        }
    });

    resetMuForm();
    loadManagedUsers();
})();
