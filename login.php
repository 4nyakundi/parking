<?php
/**
 * Mombasa Mall Basement Parking — Unified Staff & Management Login Platform
 *
 * All non-driver portals (Guard Control Station, Supervisor & Admin Panel,
 * Remote Management Cloud Dashboard, and the Staff Portal Hub) are accessed
 * exclusively through this authenticated login gateway.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

$notice = (string)($_GET['notice'] ?? '');
$requestHost = strtolower((string)preg_replace('/:\d+$/', '', (string)($_SERVER['HTTP_HOST'] ?? '')));
$isLocalEdgeHost = $requestHost === ''
    || in_array($requestHost, ['localhost', '127.0.0.1', '::1'], true)
    || preg_match('/^(10\.|192\.168\.|172\.(1[6-9]|2\d|3[01])\.)/', $requestHost) === 1;
$showGuardPin = $isLocalEdgeHost;
$allowedTabs = $showGuardPin ? ['admin', 'guard', 'cloud'] : ['admin', 'cloud'];
$initialTab = in_array($_GET['tab'] ?? '', $allowedTabs, true) ? (string)$_GET['tab'] : 'admin';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Portal Login — Mombasa Mall Basement Parking</title>
    <link rel="icon" type="image/png" href="assets/img/logo-icon.png">
    <style>
        :root {
            --bg-base: #eef5fc;
            --panel: #ffffff;
            --panel-border: #b0cfec;
            --border-highlight: #116FC7;
            --text-main: #0d2b4e;
            --text-muted: #5a7b9e;
            --accent: #116FC7;
            --accent-hover: #0d5ca8;
            --purple: #6d28d9;
            --purple-hover: #5b21b6;
            --green: #0a6b43;
            --red: #dc2626;
            --shadow: 0 10px 32px rgba(17,111,199,0.12), 0 1px 4px rgba(0,0,0,0.05);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
        body {
            background: var(--bg-base);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            padding: 20px;
        }
        .login-card {
            background: var(--panel);
            border: 1px solid var(--panel-border);
            border-top: 4px solid var(--border-highlight);
            border-radius: 12px;
            padding: 32px 28px 26px;
            width: 100%;
            max-width: 460px;
            box-shadow: var(--shadow);
        }
        .header-meta {
            display: flex; align-items: center; justify-content: space-between;
            margin-bottom: 18px; padding-bottom: 12px; border-bottom: 1px solid #e2e8f0;
        }
        .system-code {
            font-size: 10.5px; font-weight: 800; letter-spacing: 0.12em;
            color: var(--accent); text-transform: uppercase;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
        }
        .sec-badge {
            font-size: 10px; font-weight: 800; color: #15803d;
            background: #f0fdf4; border: 1px solid #bbf7d0;
            padding: 3px 8px; border-radius: 4px; letter-spacing: 0.05em; text-transform: uppercase;
        }
        .brand-block { text-align: center; margin-bottom: 20px; }
        .brand-logo-wrap { display: flex; align-items: center; justify-content: center; gap: 12px; margin-bottom: 12px; }
        .brand-logo-icon { height: 36px; width: auto; object-fit: contain; }
        .brand-logo-wordmark { height: 28px; width: auto; object-fit: contain; }
        .brand-title { font-size: 19px; font-weight: 900; color: var(--accent); margin-bottom: 3px; }
        .brand-subtitle { font-size: 11px; color: var(--text-muted); letter-spacing: 0.06em; text-transform: uppercase; font-weight: 700; }

        .role-tabs {
            display: grid; grid-template-columns: repeat(<?= $showGuardPin ? 3 : 2 ?>, 1fr); gap: 6px;
            background: #f1f5f9; padding: 4px; border-radius: 8px;
            border: 1px solid #dbe6f2; margin-bottom: 20px;
        }
        .role-tab {
            border: none; background: transparent; color: var(--text-muted);
            padding: 9px 6px; border-radius: 6px; font-size: 11.5px; font-weight: 800;
            cursor: pointer; transition: all 0.15s; text-transform: uppercase; letter-spacing: 0.04em;
        }
        .role-tab:hover { color: var(--accent); }
        .role-tab.active {
            background: #ffffff; color: var(--accent);
            box-shadow: 0 1px 4px rgba(17,111,199,0.16);
        }
        .role-tab[data-tab="cloud"].active { color: var(--purple); }

        .notice-banner {
            background: #eff6ff; border: 1px solid #bfdbfe; color: #1e40af;
            padding: 10px 14px; border-radius: 6px; font-size: 12px; font-weight: 600;
            margin-bottom: 16px; display: flex; align-items: center; gap: 8px;
        }
        .notice-banner.success { background: #f0fdf4; border-color: #bbf7d0; color: #15803d; }

        .err-banner {
            background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c;
            padding: 11px 14px; border-radius: 6px; font-size: 12.5px; font-weight: 600;
            margin-bottom: 16px; line-height: 1.4;
        }
        .err-banner.status-ok {
            background: #eff6ff; border-color: #bfdbfe; color: #1e40af;
        }

        .form-group { margin-bottom: 16px; text-align: left; }
        label {
            display: block; font-size: 11px; font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.05em; color: var(--text-muted); margin-bottom: 6px;
        }
        .input-control {
            width: 100%; padding: 11px 14px; background: #fff;
            border: 1.5px solid var(--panel-border); border-radius: 6px;
            color: var(--text-main); font-size: 14px; font-weight: 500; outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .input-control:focus { border-color: var(--accent); box-shadow: 0 0 0 3px rgba(17,111,199,0.14); }
        .btn-submit {
            width: 100%; padding: 13px; background: var(--accent); color: #fff;
            border: none; border-radius: 6px; font-size: 12.5px; font-weight: 800;
            text-transform: uppercase; letter-spacing: 0.08em; cursor: pointer;
            margin-top: 4px; transition: background 0.15s, transform 0.1s;
            box-shadow: 0 2px 8px rgba(17,111,199,0.25);
        }
        .btn-submit:hover { background: var(--accent-hover); }
        .btn-submit.cloud-btn { background: var(--purple); box-shadow: 0 2px 8px rgba(109,40,217,0.25); }
        .btn-submit.cloud-btn:hover { background: var(--purple-hover); }

        .auth-divider { position: relative; text-align: center; margin: 20px 0 14px; }
        .auth-divider::before {
            content: ''; position: absolute; left: 0; top: 50%; width: 100%; height: 1px; background: #e2e8f0;
        }
        .auth-divider span {
            position: relative; background: #fff; padding: 0 12px;
            font-size: 10.5px; font-weight: 800; letter-spacing: 0.1em; color: #64748b; text-transform: uppercase;
        }
        .btn-google {
            width: 100%; padding: 11px 16px; background: #fff; border: 1.5px solid #cbd5e1;
            border-radius: 6px; color: #1e293b; font-size: 13.5px; font-weight: 700;
            cursor: pointer; display: flex; align-items: center; justify-content: center; gap: 10px;
            transition: all 0.15s ease; box-shadow: 0 1px 3px rgba(0,0,0,0.06);
        }
        .btn-google:hover { background: #f8fafc; border-color: #94a3b8; transform: translateY(-1px); }
        .google-auth-note {
            display: flex; align-items: center; gap: 6px; font-size: 11px; color: #64748b;
            margin-top: 10px; line-height: 1.4;
        }
        .google-auth-note svg { color: var(--accent); flex-shrink: 0; }

        /* Guard PIN keypad */
        .pin-display {
            display: flex; justify-content: center; gap: 10px; margin: 14px 0 18px;
        }
        .pin-dot {
            width: 14px; height: 14px; border-radius: 50%;
            border: 2px solid var(--panel-border); background: #f8fbff; transition: all 0.15s;
        }
        .pin-dot.filled { background: var(--accent); border-color: var(--accent); transform: scale(1.1); }
        .keypad-grid {
            display: grid; grid-template-columns: repeat(3, 1fr); gap: 8px;
        }
        .key-btn {
            height: 48px; border-radius: 8px; border: 1px solid #cbd5e1;
            background: #f8fafc; color: var(--text-main); font-size: 17px; font-weight: 800;
            cursor: pointer; transition: all 0.12s;
        }
        .key-btn:hover { background: #eff6ff; border-color: var(--accent); color: var(--accent); }
        .key-btn:active { transform: scale(0.97); }
        .key-btn.action-key { font-size: 12px; color: #b91c1c; background: #fef2f2; border-color: #fecaca; }
        .key-btn.enter-key { font-size: 12px; background: var(--accent); color: #fff; border-color: var(--accent); }

        /* OTP Form */
        .otp-verification-form { text-align: center; }
        .otp-header { margin-bottom: 18px; }
        .otp-icon {
            width: 46px; height: 46px; border-radius: 50%;
            background: #eff6ff; color: var(--accent);
            display: inline-flex; align-items: center; justify-content: center;
            margin-bottom: 8px; border: 1px solid #bfdbfe;
        }
        .otp-title { font-size: 15px; font-weight: 800; margin-bottom: 4px; }
        .otp-desc { font-size: 12px; color: var(--text-muted); line-height: 1.4; }
        .otp-code-input {
            letter-spacing: 8px; text-align: center; font-size: 22px; font-weight: 900;
            font-family: ui-monospace, Menlo, Consolas, monospace; padding: 12px; color: var(--accent);
        }
        .otp-actions { display: flex; align-items: center; justify-content: space-between; margin-top: 14px; gap: 10px; }
        .btn-secondary {
            background: #f1f5f9; border: 1px solid #cbd5e1; color: #334155;
            padding: 8px 12px; border-radius: 5px; font-size: 11.5px; font-weight: 700; cursor: pointer;
        }
        .btn-link {
            background: none; border: none; color: var(--accent);
            font-size: 11.5px; font-weight: 700; cursor: pointer; text-decoration: underline; padding: 6px;
        }
        .card-footer {
            margin-top: 22px; padding-top: 14px; border-top: 1px solid #e2e8f0;
            text-align: center; font-size: 11.5px; color: #64748b; line-height: 1.6;
        }
        .card-footer a { color: var(--accent); text-decoration: none; font-weight: 700; }
        .card-footer a:hover { text-decoration: underline; }
    </style>
</head>
<body>
    <div class="login-card">
        <div class="header-meta">
            <span class="system-code">MOMBASA-MALL // STAFF GATE</span>
            <span class="sec-badge">LOGIN REQUIRED</span>
        </div>

        <div class="brand-block">
            <div class="brand-logo-wrap">
                <img src="./assets/img/logo-icon.png" alt="Mombasa Mall" class="brand-logo-icon">
                <img src="./assets/img/logo-wordmark.png" alt="Mombasa Mall" class="brand-logo-wordmark">
            </div>
            <h1 class="brand-title">Staff &amp; Management Login</h1>
            <p class="brand-subtitle"><?= $showGuardPin ? 'Guard, Admin &amp; Cloud Panel Access Gateway' : 'Admin, Supervisor &amp; Cloud Panel Access Gateway' ?></p>
        </div>

        <?php if ($notice === 'logged_out'): ?>
            <div class="notice-banner success">Signed out successfully.</div>
        <?php elseif ($notice === 'session_expired'): ?>
            <div class="notice-banner">Your session expired. Sign in again to access staff panels.</div>
        <?php endif; ?>

        <div class="role-tabs" role="tablist" aria-label="Select access portal">
            <button type="button" class="role-tab <?= $initialTab === 'admin' ? 'active' : '' ?>" data-tab="admin" role="tab">Admin / Sup</button>
            <?php if ($showGuardPin): ?>
            <button type="button" class="role-tab <?= $initialTab === 'guard' ? 'active' : '' ?>" data-tab="guard" role="tab">Guard PIN</button>
            <?php endif; ?>
            <button type="button" class="role-tab <?= $initialTab === 'cloud' ? 'active' : '' ?>" data-tab="cloud" role="tab">Cloud Panel</button>
        </div>

        <div id="portalAuthMessage" class="err-banner" hidden aria-live="polite"></div>

        <!-- Management / Cloud Login Form -->
        <div id="managementPanel" <?= $initialTab === 'guard' ? 'hidden' : '' ?>>
            <form id="portalMgmtForm" data-context="<?= $initialTab === 'cloud' ? 'cloud' : 'local' ?>">
                <div class="form-group">
                    <label for="portalUsername">System Username</label>
                    <input class="input-control" id="portalUsername" name="username" autocomplete="username" placeholder="e.g. admin, supervisor, or management" required>
                </div>
                <div class="form-group">
                    <label for="portalPassword">Password</label>
                    <input class="input-control" id="portalPassword" name="password" type="password" autocomplete="current-password" placeholder="Enter system password" required>
                </div>
                <button class="btn-submit <?= $initialTab === 'cloud' ? 'cloud-btn' : '' ?>" id="portalMgmtSubmit" type="submit">
                    <?= $initialTab === 'cloud' ? 'Continue to Cloud Verification &rarr;' : 'Continue to Verification &rarr;' ?>
                </button>
            </form>

            <div id="portalGoogleWrap">
                <div class="auth-divider"><span>OR CONTINUE WITH</span></div>
                <button class="btn-google" id="portalGoogleBtn" type="button">
                    <svg viewBox="0 0 18 18" width="18" height="18" aria-hidden="true">
                        <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844c-.209 1.125-.843 2.078-1.796 2.717v2.258h2.908c1.702-1.567 2.684-3.874 2.684-6.616z"/>
                        <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.258c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332C2.438 15.983 5.482 18 9 18z"/>
                        <path fill="#FBBC05" d="M3.964 10.707c-.18-.54-.282-1.117-.282-1.707s.102-1.167.282-1.707V4.961H.957C.347 6.175 0 7.55 0 9s.347 2.825.957 4.039l3.007-2.332z"/>
                        <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0 5.482 0 2.438 2.017.957 4.961L3.964 7.293C4.672 5.166 6.656 3.58 9 3.58z"/>
                    </svg>
                    <span>Sign in with Google</span>
                </button>
                <div class="google-auth-note">
                    <svg viewBox="0 0 24 24" width="13" height="13" stroke="currentColor" fill="none" stroke-width="2.5"><path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"/></svg>
                    <span>Verified Google account + 6-digit email verification code required.</span>
                </div>
            </div>

            <form id="portalOtpForm" class="otp-verification-form" hidden>
                <div class="otp-header">
                    <div class="otp-icon">
                        <svg viewBox="0 0 24 24" width="22" height="22" stroke="currentColor" fill="none" stroke-width="2"><path d="M4 4h16c1.1 0 2 .9 2 2v12c0 1.1-.9 2-2 2H4c-1.1 0-2-.9-2-2V6c0-1.1.9-2 2-2z"/><polyline points="22,6 12,13 2,6"/></svg>
                    </div>
                    <h2 class="otp-title">Email Security Verification</h2>
                    <p class="otp-desc">Enter the 6-digit verification code sent to your authorized mailbox.</p>
                </div>
                <div class="form-group">
                    <label for="portalOtpCode">Verification Code</label>
                    <input class="input-control otp-code-input" id="portalOtpCode" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" placeholder="000000" required>
                </div>
                <button class="btn-submit" type="submit">Verify &amp; Open Portal &rarr;</button>
                <div class="otp-actions">
                    <button class="btn-secondary" id="portalResendBtn" type="button">Resend Code</button>
                    <button class="btn-link" id="portalRestartBtn" type="button">Use Another Account</button>
                </div>
            </form>
        </div>

        <?php if ($showGuardPin): ?>
        <!-- Guard PIN Login Panel (Local Gate Station LAN Only) -->
        <div id="guardPanel" <?= $initialTab === 'guard' ? '' : 'hidden' ?>>
            <p style="text-align:center; font-size:12px; color:var(--text-muted); font-weight:600; margin-bottom:4px;">
                Enter your 4&ndash;6 digit Guard Station PIN
            </p>
            <div class="pin-display" id="guardPinDots">
                <div class="pin-dot"></div><div class="pin-dot"></div><div class="pin-dot"></div>
                <div class="pin-dot"></div><div class="pin-dot"></div><div class="pin-dot"></div>
            </div>
            <div class="keypad-grid" id="guardKeypad">
                <button type="button" class="key-btn" data-val="1">1</button>
                <button type="button" class="key-btn" data-val="2">2</button>
                <button type="button" class="key-btn" data-val="3">3</button>
                <button type="button" class="key-btn" data-val="4">4</button>
                <button type="button" class="key-btn" data-val="5">5</button>
                <button type="button" class="key-btn" data-val="6">6</button>
                <button type="button" class="key-btn" data-val="7">7</button>
                <button type="button" class="key-btn" data-val="8">8</button>
                <button type="button" class="key-btn" data-val="9">9</button>
                <button type="button" class="key-btn action-key" data-val="clear">CLR</button>
                <button type="button" class="key-btn" data-val="0">0</button>
                <button type="button" class="key-btn enter-key" data-val="enter">ENTER</button>
            </div>
        </div>
        <?php endif; ?>

        <div class="card-footer">
            Authorized Mombasa Mall Personnel Only.<br>
            <a href="./driver/">&larr; Back to Driver Self Sign-In</a>
        </div>
    </div>

    <script type="module" src="./assets/js/google-login.js?v=<?= filemtime(__DIR__ . '/assets/js/google-login.js') ?>"></script>
    <script>
    (() => {
        const tabs = document.querySelectorAll('.role-tab');
        const mgmtPanel = document.getElementById('managementPanel');
        const guardPanel = document.getElementById('guardPanel');
        const mgmtForm = document.getElementById('portalMgmtForm');
        const mgmtBtn = document.getElementById('portalMgmtSubmit');
        const googleWrap = document.getElementById('portalGoogleWrap');
        const googleBtn = document.getElementById('portalGoogleBtn');
        const otpForm = document.getElementById('portalOtpForm');
        const otpInput = document.getElementById('portalOtpCode');
        const resendBtn = document.getElementById('portalResendBtn');
        const restartBtn = document.getElementById('portalRestartBtn');
        const msgEl = document.getElementById('portalAuthMessage');

        let activeTab = '<?= $initialTab ?>';
        let csrf = '';
        let busy = false;
        let resendAt = 0;
        let guardPin = '';

        function showMessage(text, isError = false) {
            msgEl.hidden = false;
            msgEl.textContent = text;
            msgEl.className = isError ? 'err-banner' : 'err-banner status-ok';
            msgEl.setAttribute('role', isError ? 'alert' : 'status');
        }
        function clearMessage() { msgEl.hidden = true; msgEl.textContent = ''; }

        function setTab(tab) {
            activeTab = tab;
            clearMessage();
            tabs.forEach(t => t.classList.toggle('active', t.dataset.tab === tab));
            const isGuard = tab === 'guard' && Boolean(guardPanel);
            if (guardPanel) guardPanel.hidden = !isGuard;
            mgmtPanel.hidden = isGuard;
            if (!isGuard) {
                const isCloud = tab === 'cloud';
                mgmtForm.dataset.context = isCloud ? 'cloud' : 'local';
                mgmtForm.hidden = false;
                googleWrap.hidden = false;
                otpForm.hidden = true;
                mgmtBtn.classList.toggle('cloud-btn', isCloud);
                mgmtBtn.innerHTML = isCloud ? 'Continue to Cloud Verification &rarr;' : 'Continue to Verification &rarr;';
                document.getElementById('portalUsername').focus();
            }
        }
        tabs.forEach(t => t.addEventListener('click', () => setTab(t.dataset.tab)));

        async function apiPost(path, body, withCsrf = false) {
            const headers = {'Content-Type': 'application/json'};
            if (withCsrf) headers['X-CSRF-Token'] = csrf;
            const res = await fetch('./api/auth/' + path, {method: 'POST', headers, body: JSON.stringify(body), cache: 'no-store'});
            const json = await res.json();
            if (!res.ok || !json.ok) throw new Error(json.error || 'Authentication failed.');
            return json;
        }

        function enterOtp(result) {
            csrf = result.csrf_token;
            mgmtForm.hidden = true;
            googleWrap.hidden = true;
            otpForm.hidden = false;
            document.getElementById('portalPassword').value = '';
            resendAt = Date.now() + (result.resend_after || 60) * 1000;
            const rec = (result.recipients && result.recipients.length)
                ? result.recipients.join(' and ')
                : 'admin@mombasamall.co.ke and info@mombasamall.co.ke';
            showMessage('Verification code sent to ' + rec + '. It expires in 5 minutes.', false);
            otpInput.value = '';
            otpInput.focus();
        }

        async function submitManagement(method) {
            if (busy) return;
            const context = mgmtForm.dataset.context || 'local';
            const username = document.getElementById('portalUsername').value.trim();
            if (method !== 'google' && !username) { showMessage('Enter your system username first.', true); return; }
            busy = true;
            try {
                const body = {context, type: method};
                if (username) body.username = username;
                if (method === 'google') {
                    if (!window.parkingGoogleToken) throw new Error('Google sign-in is still loading. Please retry.');
                    body.id_token = await window.parkingGoogleToken();
                } else {
                    body.password = document.getElementById('portalPassword').value;
                }
                const result = await apiPost('login.php', body);
                if (result.mfa_required) enterOtp(result);
                else throw new Error('Email verification is required before access is granted.');
            } catch (err) {
                showMessage(err.message, true);
            } finally { busy = false; }
        }

        mgmtForm.addEventListener('submit', e => { e.preventDefault(); submitManagement('password'); });
        googleBtn.addEventListener('click', () => submitManagement('google'));

        otpForm.addEventListener('submit', async e => {
            e.preventDefault();
            if (busy) return;
            busy = true;
            try {
                const context = mgmtForm.dataset.context || 'local';
                const result = await apiPost('verify-otp.php', {code: otpInput.value.trim()}, true);
                if (result.next === 'security.php') {
                    location.href = context === 'cloud' ? './cloud/security.php' : './admin/security.php';
                } else {
                    location.href = context === 'cloud' ? './cloud/index.php' : './index.php?portal=1';
                }
            } catch (err) {
                showMessage(err.message, true);
            } finally { busy = false; }
        });

        resendBtn.addEventListener('click', async () => {
            if (busy) return;
            if (Date.now() < resendAt) {
                showMessage('Wait ' + Math.ceil((resendAt - Date.now()) / 1000) + ' seconds before resending.', false);
                return;
            }
            busy = true;
            try { enterOtp(await apiPost('verify-otp.php', {action: 'resend'}, true)); }
            catch (err) { showMessage(err.message, true); }
            finally { busy = false; }
        });

        restartBtn.addEventListener('click', async () => {
            if (busy) return;
            try { await apiPost('verify-otp.php', {action: 'cancel'}, true); } catch (_) {}
            location.reload();
        });

        // Guard PIN keypad
        function updatePinDots() {
            const dots = document.querySelectorAll('#guardPinDots .pin-dot');
            dots.forEach((d, idx) => d.classList.toggle('filled', idx < guardPin.length));
        }
        async function submitGuardPin() {
            if (busy || guardPin.length < 4) {
                showMessage('Enter at least 4 digits for your guard PIN.', true);
                return;
            }
            busy = true;
            try {
                await apiPost('login.php', {context: 'local', type: 'pin', pin: guardPin});
                location.href = './guard/';
            } catch (err) {
                guardPin = '';
                updatePinDots();
                showMessage(err.message, true);
            } finally { busy = false; }
        }
        const guardKeypadEl = document.getElementById('guardKeypad');
        if (guardKeypadEl) {
            guardKeypadEl.addEventListener('click', e => {
                const btn = e.target.closest('.key-btn');
                if (!btn) return;
                const val = btn.dataset.val;
                if (val === 'clear') { guardPin = ''; updatePinDots(); clearMessage(); }
                else if (val === 'enter') { submitGuardPin(); }
                else if (guardPin.length < 6) { guardPin += val; updatePinDots(); }
            });
            document.addEventListener('keydown', e => {
                if (activeTab !== 'guard') return;
                if (/^[0-9]$/.test(e.key)) {
                    e.preventDefault();
                    clearMessage();
                    if (guardPin.length < 6) { guardPin += e.key; updatePinDots(); }
                }
                else if (e.key === 'Backspace') { e.preventDefault(); clearMessage(); guardPin = guardPin.slice(0, -1); updatePinDots(); }
                else if (e.key === 'Enter') { e.preventDefault(); submitGuardPin(); }
            });
        }
    })();
    </script>
</body>
</html>
