<?php
declare(strict_types=1);
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/management_auth.php';
$user = $portalContext === 'cloud' ? security_require_cloud(false, true) : require_auth(false, true);
if ($portalContext === 'local' && !in_array($user['role'], ['admin', 'supervisor'], true)) { http_response_code(403); exit; }
$db = security_context_db($portalContext);
$account = security_account($db, $portalContext, (int)$user['id']);
$forced = security_must_change_password($account, $portalContext);
$profile = security_profile($portalContext, (int)$user['id']);
$isSystemAdmin = security_is_system_admin($account ?: $user, $portalContext);
$canManageUsers = !$forced && $isSystemAdmin;
$ownGoogleEmail = strtolower(trim((string)($account['google_email'] ?? $profile['google_email'] ?? '')));
$title = $portalContext === 'cloud' ? 'Cloud Executive Account Security' : 'Facility Admin Account Security';
$escape = fn(string $value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="<?= $escape(csrf_token()) ?>">
    <title><?= $escape($title) ?> — Mombasa Mall</title>
    <style>
        :root {
            --bg: #f0f5fa;
            --card: #ffffff;
            --border: #b0cfec;
            --border-l: #d0e5f5;
            --blue: #116FC7;
            --blue-hover: #0d5ca8;
            --purple: #6d28d9;
            --text-main: #0d2b4e;
            --text-sub: #2e5c8a;
            --text-mut: #6b92b8;
            --green: #15803d;
            --amber: #b45309;
            --red: #dc2626;
            --font: system-ui, -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            --shadow: 0 4px 20px rgba(17,111,199,0.08), 0 1px 3px rgba(0,0,0,0.04);
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            background: var(--bg);
            color: var(--text-main);
            font-family: var(--font);
            font-size: 14px;
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            padding: 32px 16px;
        }
        main {
            width: 100%;
            max-width: <?= $canManageUsers ? '860px' : '660px' ?>;
        }
        .header-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-top: 4px solid var(--blue);
            border-radius: 10px;
            padding: 22px 26px;
            margin-bottom: 20px;
            box-shadow: var(--shadow);
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            flex-wrap: wrap;
        }
        .brand-wrap {
            display: flex;
            align-items: center;
            gap: 14px;
        }
        .logo-icon { height: 38px; width: auto; object-fit: contain; }
        .logo-wm { height: 26px; width: auto; object-fit: contain; }
        .divider-v { width: 1px; height: 30px; background: var(--border-l); }
        .header-titles h1 {
            font-size: 18px;
            font-weight: 800;
            color: var(--blue);
            line-height: 1.2;
        }
        .header-titles p {
            font-size: 11.5px;
            color: var(--text-mut);
            font-weight: 600;
            text-transform: uppercase;
            letter-spacing: 0.05em;
        }

        .user-chip {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            padding: 6px 12px;
            border-radius: 6px;
            text-align: right;
            flex-shrink: 0;
        }
        .user-chip-name { font-size: 12px; font-weight: 800; color: var(--blue); }
        .user-chip-role { font-size: 10px; font-weight: 700; color: var(--text-mut); text-transform: uppercase; }

        .sec-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 24px;
            margin-bottom: 20px;
            box-shadow: var(--shadow);
        }
        .sec-card.admin-users-card {
            border-top: 3px solid var(--purple);
        }
        .sec-card h2 {
            font-size: 16px;
            font-weight: 800;
            color: var(--text-main);
            margin-bottom: 4px;
            display: flex;
            align-items: center;
            gap: 8px;
            flex-wrap: wrap;
        }
        .sec-card-desc {
            font-size: 12.5px;
            color: var(--text-sub);
            margin-bottom: 18px;
            line-height: 1.5;
        }

        .form-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
        }
        .form-group {
            margin-bottom: 16px;
        }
        .form-grid .form-group {
            margin-bottom: 0;
        }
        .form-group.full {
            grid-column: 1 / -1;
        }
        label {
            display: block;
            font-size: 11px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--text-sub);
            margin-bottom: 6px;
        }
        input, select {
            width: 100%;
            padding: 10px 13px;
            background: #ffffff;
            border: 1.5px solid var(--border);
            border-radius: 6px;
            font-size: 13.5px;
            color: var(--text-main);
            font-family: inherit;
            outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        input:focus, select:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(17,111,199,0.15);
        }
        .field-hint {
            font-size: 11.5px;
            color: var(--text-mut);
            margin-top: 5px;
            line-height: 1.4;
        }
        .pw-row {
            display: flex;
            gap: 8px;
            align-items: stretch;
        }
        .pw-row input { flex: 1; }
        .btn-mini {
            background: #f1f5f9;
            border: 1.5px solid var(--border);
            color: var(--text-sub);
            border-radius: 6px;
            padding: 0 12px;
            font-size: 11px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            cursor: pointer;
            white-space: nowrap;
            transition: all 0.15s;
        }
        .btn-mini:hover { background: #e0f2fe; border-color: var(--blue); color: var(--blue); }
        .check-row {
            display: flex;
            align-items: center;
            gap: 8px;
            font-size: 12.5px;
            color: var(--text-sub);
            font-weight: 600;
            margin-top: 2px;
            cursor: pointer;
            text-transform: none;
            letter-spacing: 0;
        }
        .check-row input[type=checkbox] {
            width: 16px;
            height: 16px;
            accent-color: var(--blue);
            cursor: pointer;
        }

        .btn-action, button[type=submit] {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 8px;
            background: var(--blue);
            color: #ffffff;
            border: none;
            border-radius: 6px;
            padding: 11px 20px;
            font-size: 12.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            cursor: pointer;
            transition: all 0.15s;
            box-shadow: 0 2px 8px rgba(17,111,199,0.20);
            text-decoration: none;
        }
        .btn-action:hover, button[type=submit]:hover {
            background: var(--blue-hover);
        }
        .btn-action.secondary {
            background: #ffffff;
            color: #b91c1c;
            border: 1px solid #fca5a5;
            box-shadow: none;
        }
        .btn-action.secondary:hover {
            background: #fef2f2;
        }
        .btn-action.neutral {
            background: #f8fafc;
            color: var(--text-sub);
            border: 1px solid var(--border);
            box-shadow: none;
        }
        .btn-action.neutral:hover {
            background: #eef5fc;
            border-color: var(--blue);
        }
        .btn-action.google {
            background: #ffffff;
            color: #1e293b;
            border: 1.5px solid #cbd5e1;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
        }
        .btn-action.google:hover {
            background: #f8fafc;
            border-color: #94a3b8;
        }

        .google-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 6px 12px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 700;
            margin-bottom: 12px;
        }
        .google-status-pill.linked {
            background: #f0fdf4;
            color: #15803d;
            border: 1px solid #bbf7d0;
        }
        .google-status-pill.unlinked {
            background: #fffbeb;
            color: #b45309;
            border: 1px solid #fde68a;
        }

        #securityMessage, #managedUsersMsg {
            padding: 12px 16px;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            border-radius: 6px;
            font-size: 12.5px;
            font-weight: 600;
            margin-bottom: 16px;
            line-height: 1.4;
        }
        #securityMessage.err, #managedUsersMsg.err {
            background: #fef2f2;
            border-color: #fecaca;
            color: #b91c1c;
        }
        #securityMessage.ok, #managedUsersMsg.ok {
            background: #f0fdf4;
            border-color: #bbf7d0;
            color: #15803d;
        }
        #forcedNotice {
            padding: 12px 16px;
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #b91c1c;
            border-radius: 6px;
            font-size: 12.5px;
            font-weight: 600;
            margin-bottom: 18px;
            line-height: 1.4;
        }

        /* Managed Users Form & Table */
        .user-form-box {
            background: #f8fbff;
            border: 1px solid var(--border-l);
            border-radius: 8px;
            padding: 18px;
            margin-bottom: 20px;
        }
        .user-form-head {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 14px;
            gap: 10px;
        }
        .mode-pill {
            font-size: 10.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.06em;
            padding: 3px 9px;
            border-radius: 4px;
            background: #ede9fe;
            color: var(--purple);
            border: 1px solid #ddd6fe;
        }
        .scope-tabs {
            display: flex;
            gap: 6px;
            margin-bottom: 12px;
            flex-wrap: wrap;
        }
        .scope-tab {
            background: #f1f5f9;
            border: 1px solid var(--border);
            color: var(--text-sub);
            border-radius: 6px;
            padding: 6px 12px;
            font-size: 11.5px;
            font-weight: 800;
            cursor: pointer;
            transition: all 0.15s;
        }
        .scope-tab.active {
            background: var(--blue);
            border-color: var(--blue);
            color: #ffffff;
        }
        .table-wrap {
            overflow-x: auto;
            border: 1px solid var(--border-l);
            border-radius: 8px;
        }
        table.users-table {
            width: 100%;
            border-collapse: collapse;
            font-size: 12.5px;
        }
        table.users-table th {
            text-align: left;
            background: #f5f9fe;
            color: var(--text-mut);
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            padding: 10px 12px;
            border-bottom: 1px solid var(--border-l);
        }
        table.users-table td {
            padding: 11px 12px;
            border-bottom: 1px solid #edf2f7;
            vertical-align: middle;
        }
        table.users-table tr:last-child td { border-bottom: none; }
        .badge {
            display: inline-block;
            padding: 2px 7px;
            border-radius: 4px;
            font-size: 10px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.04em;
            white-space: nowrap;
        }
        .badge.cloud { background: #f5f3ff; color: #6d28d9; border: 1px solid #ddd6fe; }
        .badge.local { background: #eff6ff; color: #1d4ed8; border: 1px solid #bfdbfe; }
        .badge.active { background: #f0fdf4; color: #15803d; border: 1px solid #bbf7d0; }
        .badge.disabled { background: #fef2f2; color: #b91c1c; border: 1px solid #fecaca; }
        .badge.otp { background: #ecfeff; color: #0e7490; border: 1px solid #a5f3fc; }
        .badge.warn { background: #fffbeb; color: #b45309; border: 1px solid #fde68a; }
        .row-actions {
            display: flex;
            gap: 6px;
            justify-content: flex-end;
            flex-wrap: wrap;
        }
        .btn-row {
            padding: 5px 10px;
            border-radius: 5px;
            font-size: 11px;
            font-weight: 700;
            cursor: pointer;
            border: 1px solid var(--border);
            background: #ffffff;
            color: var(--text-sub);
            transition: all 0.15s;
        }
        .btn-row:hover { border-color: var(--blue); color: var(--blue); background: #eff6ff; }
        .btn-row.danger { color: #b91c1c; border-color: #fca5a5; }
        .btn-row.danger:hover { background: #fef2f2; }
        .btn-row.restore { color: #15803d; border-color: #86efac; }
        .btn-row.restore:hover { background: #f0fdf4; }

        .nav-links {
            display: flex;
            gap: 12px;
            margin-top: 10px;
            flex-wrap: wrap;
        }
        .nav-links a {
            color: var(--blue);
            text-decoration: none;
            font-size: 12px;
            font-weight: 700;
        }
        .nav-links a:hover {
            text-decoration: underline;
        }

        @media (max-width: 640px) {
            .form-grid { grid-template-columns: 1fr; }
            .pw-row { flex-wrap: wrap; }
            .btn-mini { padding: 8px 12px; }
        }
    </style>
</head>
<body>
    <main>
        <div class="header-card">
            <div class="brand-wrap">
                <img src="../assets/img/logo-icon.png" alt="Mombasa Mall" class="logo-icon">
                <div class="divider-v"></div>
                <img src="../assets/img/logo-wordmark.png" alt="Mombasa Mall" class="logo-wm">
                <div class="divider-v"></div>
                <div class="header-titles">
                    <h1>Account Security</h1>
                    <p><?= $escape($title) ?></p>
                </div>
            </div>
            <div class="user-chip">
                <div class="user-chip-name"><?= $escape($account['full_name']) ?></div>
                <div class="user-chip-role"><?= $escape($user['role'] ?? 'Admin') ?></div>
            </div>
        </div>

        <?php if ($forced): ?>
            <div id="forcedNotice">
                <strong>Password Change Required:</strong> You are currently using a temporary password. All other account services are locked until you set a permanent password.
            </div>
        <?php endif; ?>

        <div id="securityMessage" role="status" hidden></div>

        <?php if ($canManageUsers): ?>
        <!-- Admin Cloud & System Users Management Card -->
        <section class="sec-card admin-users-card" id="managedUsersSection">
            <h2>
                <svg viewBox="0 0 24 24" width="18" height="18" stroke="currentColor" fill="none" stroke-width="2.2"><path d="M17 21v-2a4 4 0 0 0-4-4H5a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M23 21v-2a4 4 0 0 0-3-3.87"/><path d="M16 3.13a4 4 0 0 1 0 7.75"/></svg>
                System Admin &mdash; Google Email Authorization &amp; Portal Permissions
            </h2>
            <p class="sec-card-desc">
                Only the <strong>System Administrator</strong> authorizes Gmail accounts and grants portal access for <strong>Admin</strong>, <strong>Supervisor</strong>, or <strong>Cloud Panel</strong>.
                Authorized users can sign in with their password or <strong>Sign in with Google</strong> strictly on the portal(s) granted below, with 6-digit OTP verification routed to their approved Gmail.
            </p>

            <div id="managedUsersMsg" role="status" hidden></div>

            <div class="user-form-box">
                <div class="user-form-head">
                    <strong id="muFormTitle" style="font-size:13.5px; color:var(--text-main);">Add New Cloud / System User</strong>
                    <span class="mode-pill" id="muModeBadge">New Account</span>
                </div>

                <form id="managedUserForm">
                    <input type="hidden" id="muId" value="0">
                    <div class="form-grid">
                        <div class="form-group">
                            <label for="muScope">Grant Portal Permission</label>
                            <select id="muScope">
                                <option value="local" selected>Admin / Supervisor Portal (Facility Control)</option>
                                <option value="cloud">Cloud Panel (Executive Cloud Dashboard)</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="muRole">Account Role</label>
                            <select id="muRole">
                                <option value="supervisor">Supervisor (Operations &amp; Oversight)</option>
                                <option value="admin">Administrator (Full System Authority)</option>
                            </select>
                        </div>

                        <div class="form-group">
                            <label for="muFullName">Full Name</label>
                            <input id="muFullName" type="text" maxlength="100" placeholder="e.g. Jane Wanjiku" required>
                        </div>

                        <div class="form-group">
                            <label for="muUsername">System Username</label>
                            <input id="muUsername" type="text" maxlength="50" autocomplete="off" placeholder="e.g. jane.cloud" required>
                        </div>

                        <div class="form-group full">
                            <label for="muGoogleEmail">Authorized Gmail Address (Google Sign-In &amp; OTP Delivery)</label>
                            <input id="muGoogleEmail" type="email" maxlength="150" autocomplete="off" placeholder="e.g. jane.wanjiku@gmail.com" required>
                            <p class="field-hint">
                                This Gmail address authorizes <strong>Sign in with Google</strong> for this account and receives the 6-digit 2FA OTP verification code on every login.
                            </p>
                        </div>

                        <div class="form-group full">
                            <label for="muPassword">Password (12+ Characters)</label>
                            <div class="pw-row">
                                <input id="muPassword" type="password" minlength="12" maxlength="72" autocomplete="new-password" placeholder="Enter strong password (min 12 characters)">
                                <button type="button" class="btn-mini" id="muGenPassword">Generate Strong</button>
                                <button type="button" class="btn-mini" id="muTogglePw">Show</button>
                            </div>
                            <p class="field-hint" id="muPasswordHint">
                                Required for new accounts. When editing an existing user, leave blank to keep their current password.
                            </p>
                        </div>

                        <div class="form-group full">
                            <label class="check-row">
                                <input type="checkbox" id="muMustChange" checked>
                                <span>Require user to set their own permanent password on next sign-in</span>
                            </label>
                        </div>
                    </div>

                    <div style="display:flex; gap:10px; margin-top:16px; flex-wrap:wrap;">
                        <button type="submit" class="btn-action" id="muSubmitBtn">Create User Account &rarr;</button>
                        <button type="button" class="btn-action neutral" id="muCancelEdit" hidden>Cancel Edit</button>
                    </div>
                </form>
            </div>

            <div class="scope-tabs" id="muFilterTabs">
                <button type="button" class="scope-tab active" data-filter="all">All Authorized Users (<span id="muCountAll">0</span>)</button>
                <button type="button" class="scope-tab" data-filter="local">Admin / Supervisors (<span id="muCountLocal">0</span>)</button>
                <button type="button" class="scope-tab" data-filter="cloud">Cloud Panel (<span id="muCountCloud">0</span>)</button>
            </div>

            <div class="table-wrap">
                <table class="users-table">
                    <thead>
                        <tr>
                            <th>User Account</th>
                            <th>Portal &amp; Role</th>
                            <th>Authorized Gmail &amp; OTP</th>
                            <th>Status</th>
                            <th style="text-align:right;">Actions</th>
                        </tr>
                    </thead>
                    <tbody id="managedUsersBody">
                        <tr><td colspan="5" style="text-align:center; padding:18px; color:var(--text-mut);">Loading managed accounts...</td></tr>
                    </tbody>
                </table>
            </div>
        </section>
        <?php endif; ?>

        <!-- Password Change Card -->
        <section class="sec-card">
            <h2>Change Your System Password</h2>
            <p class="sec-card-desc">Must be at least 12 characters. Updating your password immediately terminates all existing sessions for security.</p>
            <form id="passwordChange">
                <div class="form-group">
                    <label for="currentPassword">Current System Password</label>
                    <input id="currentPassword" type="password" autocomplete="current-password" placeholder="Enter current password" required>
                </div>
                <div class="form-group">
                    <label for="newPassword">New Password (12+ Characters)</label>
                    <input id="newPassword" type="password" autocomplete="new-password" minlength="12" placeholder="Enter new strong password" required>
                </div>
                <div class="form-group">
                    <label for="confirmPassword">Confirm New Password</label>
                    <input id="confirmPassword" type="password" autocomplete="new-password" minlength="12" placeholder="Repeat new password" required>
                </div>
                <button type="submit" class="btn-action">Update Password &amp; Sign Out &rarr;</button>
            </form>
        </section>

        <?php if (!$forced): ?>
        <!-- Google Sign-In Card -->
        <section class="sec-card">
            <h2>
                <svg viewBox="0 0 18 18" width="18" height="18">
                    <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844c-.209 1.125-.843 2.078-1.796 2.717v2.258h2.908c1.702-1.567 2.684-3.874 2.684-6.616z"/>
                    <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.258c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332C2.438 15.983 5.482 18 9 18z"/>
                    <path fill="#FBBC05" d="M3.964 10.707c-.18-.54-.282-1.117-.282-1.707s.102-1.167.282-1.707V4.961H.957C.347 6.175 0 7.55 0 9s.347 2.825.957 4.039l3.007-2.332z"/>
                    <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0 5.482 0 2.438 2.017.957 4.961L3.964 7.293C4.672 5.166 6.656 3.58 9 3.58z"/>
                </svg>
                Your Google Authentication
            </h2>

            <?php if (!empty($profile['google_subject'])): ?>
                <div class="google-status-pill linked">
                    &#10003; Verified &amp; Linked: <?= $escape((string)$profile['google_email']) ?>
                </div>
            <?php elseif ($ownGoogleEmail !== ''): ?>
                <div class="google-status-pill linked">
                    &#10003; Authorized Gmail (Google Sign-In &amp; OTP Ready): <?= $escape($ownGoogleEmail) ?>
                </div>
            <?php else: ?>
                <div class="google-status-pill unlinked">
                    &#9679; Google Sign-In is not currently linked
                </div>
            <?php endif; ?>

            <p class="sec-card-desc">
                <?php if ($ownGoogleEmail !== ''): ?>
                    Your Gmail address has been pre-authorized by the <strong>System Administrator</strong>. Confirm your password below to bind Google Sign-In to this device/account.
                <?php else: ?>
                    Google Sign-In emails are authorized exclusively by the <strong>System Administrator</strong>. Contact your System Administrator to authorize your Gmail address and portal permissions.
                <?php endif; ?>
            </p>

            <?php if ($ownGoogleEmail !== '' || $isSystemAdmin): ?>
            <div class="form-group">
                <label for="googlePassword">Confirm Current System Password</label>
                <input id="googlePassword" type="password" autocomplete="current-password" placeholder="Confirm your password to verify Google Sign-In">
            </div>

            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <?php if ($ownGoogleEmail !== ''): ?>
                <button type="button" id="linkGoogle" class="btn-action google">
                    <svg viewBox="0 0 18 18" width="16" height="16">
                        <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844c-.209 1.125-.843 2.078-1.796 2.717v2.258h2.908c1.702-1.567 2.684-3.874 2.684-6.616z"/>
                        <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.258c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332C2.438 15.983 5.482 18 9 18z"/>
                        <path fill="#FBBC05" d="M3.964 10.707c-.18-.54-.282-1.117-.282-1.707s.102-1.167.282-1.707V4.961H.957C.347 6.175 0 7.55 0 9s.347 2.825.957 4.039l3.007-2.332z"/>
                        <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0 5.482 0 2.438 2.017.957 4.961L3.964 7.293C4.672 5.166 6.656 3.58 9 3.58z"/>
                    </svg>
                    Verify &amp; Link Authorized Google Account
                </button>
                <?php endif; ?>
                <?php if ($isSystemAdmin && (!empty($profile['google_subject']) || $ownGoogleEmail !== '')): ?>
                    <button type="button" class="btn-action secondary" id="unlinkGoogle">Remove Google Account</button>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>

        <div class="nav-links">
            <a href="index.php">&larr; Return to Dashboard</a>
            <span style="color:var(--border);">&bull;</span>
            <a href="../index.php?portal=1">Staff Portal Hub</a>
            <span style="color:var(--border);">&bull;</span>
            <a href="<?= $portalContext === 'cloud' ? 'login.php?logout=1' : '../api/auth/logout.php?redirect=../../login.php?notice=logged_out' ?>">Sign Out</a>
        </div>
    </main>

    <script>
        window.parkingSecurityContext = <?= json_encode($portalContext) ?>;
        window.parkingCanManageUsers = <?= json_encode($canManageUsers) ?>;
        window.parkingCurrentUserId = <?= json_encode((int)$user['id']) ?>;
    </script>
    <script src="../assets/js/account-security.js?v=<?= filemtime(__DIR__.'/../assets/js/account-security.js') ?>" defer></script>
    <script type="module" src="../assets/js/google-login.js?v=<?= filemtime(__DIR__.'/../assets/js/google-login.js') ?>"></script>
</body>
</html>
