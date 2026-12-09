<?php
/**
 * Mombasa Mall Basement Parking — Main Entrance & Authenticated Staff Portal Hub
 *
 * Default entrance (/parking/) always routes directly to Driver Self Sign-In
 * so QR code scans and direct visitors land immediately on the sign-in form.
 * The staff/management portal menu (?portal=1) is strictly gated behind login.
 */
declare(strict_types=1);

require_once __DIR__ . '/includes/session.php';

$portalRequested = isset($_GET['portal']) || isset($_GET['hub']) || isset($_GET['staff']) || isset($_GET['admin']);

// Main entrance page: always launch Driver Self Sign-In for all visitors
if (!$portalRequested) {
    header('Cache-Control: no-store');
    header('Location: ./driver/');
    exit;
}

require_once __DIR__ . '/includes/management_auth.php';

$localUser = null;
$cloudUser = null;

// Verify local staff/management session strictly against database and credential stamp
if (!empty($_SESSION['user_id']) && !empty($_SESSION['auth_stamp'])) {
    try {
        $account = security_account(get_db(), 'local', (int)$_SESSION['user_id']);
        $role = $account['role'] ?? '';
        $isManagement = in_array($role, ['admin', 'supervisor'], true);
        $idleLimit = $role === 'guard' ? (int)(get_config()['security']['guard_idle_timeout'] ?? 900) : 900;
        $validLocal = $account
            && !empty($account['is_active'])
            && hash_equals(security_account_stamp($account, 'local'), (string)$_SESSION['auth_stamp'])
            && (!$isManagement || !empty($_SESSION['mfa_verified']))
            && ((int)($_SESSION['authenticated_at'] ?? 0) + 28800 > time())
            && ((int)($_SESSION['last_activity'] ?? 0) + $idleLimit > time());
        if ($validLocal) {
            if ($isManagement && security_must_change_password($account, 'local')) {
                header('Location: ./admin/security.php');
                exit;
            }
            $_SESSION['last_activity'] = time();
            $localUser = $account;
        }
    } catch (Throwable) {
        $localUser = null;
    }
}

// Verify cloud management session strictly against cloud_users and credential stamp
if (!$localUser && !empty($_SESSION['cloud_user_id']) && !empty($_SESSION['cloud_auth_stamp'])) {
    try {
        $cloudAccount = security_account(security_cloud_db(), 'cloud', (int)$_SESSION['cloud_user_id']);
        $validCloud = $cloudAccount
            && !empty($cloudAccount['is_active'])
            && !empty($_SESSION['cloud_mfa_verified'])
            && hash_equals(security_account_stamp($cloudAccount, 'cloud'), (string)$_SESSION['cloud_auth_stamp'])
            && ((int)($_SESSION['cloud_authenticated_at'] ?? 0) + 28800 > time())
            && ((int)($_SESSION['cloud_last_activity'] ?? 0) + 900 > time());
        if ($validCloud) {
            if (security_must_change_password($cloudAccount, 'cloud')) {
                header('Location: ./cloud/security.php');
                exit;
            }
            $_SESSION['cloud_last_activity'] = time();
            $cloudUser = $cloudAccount;
        }
    } catch (Throwable) {
        $cloudUser = null;
    }
}

// Gate the entire portal menu behind the Staff Login Platform
if (!$localUser && !$cloudUser) {
    header('Location: ./login.php');
    exit;
}

$isLocalManagement = $localUser && in_array($localUser['role'] ?? '', ['admin', 'supervisor'], true);
$isGuard           = $localUser && ($localUser['role'] ?? '') === 'guard';
$isCloud           = $cloudUser !== null;

$displayUser = $localUser
    ? ($localUser['full_name'] ?: ($localUser['username'] ?? 'Staff'))
    : ($cloudUser['full_name'] ?: ($cloudUser['username'] ?? 'Executive'));
$displayRole = $localUser
    ? strtoupper((string)$localUser['role'])
    : ('CLOUD ' . strtoupper((string)($cloudUser['role'] ?? 'MANAGEMENT')));
$primaryDash = $isLocalManagement ? './admin/index.php' : ($isGuard ? './guard/' : './cloud/index.php');
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Staff Portal Hub — Mombasa Mall Basement Parking</title>
    <style>
        :root {
            --bg:        #eef5fc;
            --panel:     #ffffff;
            --card:      #ffffff;
            --card-alt:  #f5f9fe;
            --border:    #b0cfec;
            --border-l:  #d0e5f5;
            --blue:      #116FC7;
            --blue-mid:  #609FDA;
            --blue-light:#B0CFEC;
            --blue-dim:  rgba(17,111,199,0.08);
            --blue-hover:#0d5ca8;
            --green:     #0a6b43;
            --green-lt:  #0d8b58;
            --amber:     #d97706;
            --purple:    #6d28d9;
            --text:      #0d2b4e;
            --text-sub:  #2e5c8a;
            --text-mut:  #6b92b8;
            --font:      system-ui, -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, sans-serif;
        }
        *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; font-family: var(--font); }
        html, body { height: 100%; }
        body {
            background: var(--bg);
            color: var(--text);
            min-height: 100%;
            display: flex;
            flex-direction: column;
        }
        .sys-bar {
            background: var(--blue);
            box-shadow: 0 2px 8px rgba(17,111,199,0.25);
            padding: 0 32px;
            height: 58px;
            display: flex;
            align-items: center;
            justify-content: space-between;
        }
        .sys-bar-brand { display: flex; align-items: center; gap: 14px; }
        .sys-bar-brand img.icon { height: 32px; width: auto; object-fit: contain; filter: brightness(0) invert(1); }
        .sys-bar-brand img.wm   { height: 24px; width: auto; object-fit: contain; filter: brightness(0) invert(1); opacity: 0.85; }
        .divider-v { width: 1px; height: 24px; background: rgba(255,255,255,0.25); }
        .sys-bar-title {
            font-size: 11px; font-weight: 800; text-transform: uppercase;
            letter-spacing: 0.12em; color: rgba(255,255,255,0.92);
        }
        .sys-bar-right {
            display: flex; align-items: center; gap: 16px;
            font-size: 11px; color: rgba(255,255,255,0.8); font-weight: 600;
        }
        .sys-badge {
            background: rgba(255,255,255,0.18);
            border: 1px solid rgba(255,255,255,0.30);
            border-radius: 4px; padding: 3px 10px;
            font-size: 10px; font-weight: 800; text-transform: uppercase;
            letter-spacing: 0.08em; color: #fff;
        }
        .portal-body {
            flex: 1; display: flex; align-items: center; justify-content: center;
            padding: 36px 20px;
        }
        .portal-wrapper { width: 100%; max-width: 720px; }
        .portal-hero {
            margin-bottom: 20px;
            display: flex; align-items: center; gap: 24px;
            padding: 24px 28px;
            background: #fff;
            border: 1px solid var(--border);
            border-top: 4px solid var(--blue);
            border-radius: 10px;
            box-shadow: 0 2px 12px rgba(17,111,199,0.10);
        }
        .portal-hero img.hero-logo { height: 56px; width: auto; object-fit: contain; flex-shrink: 0; }
        .portal-hero-text h1 {
            font-size: 20px; font-weight: 900; color: var(--blue);
            letter-spacing: -0.01em; line-height: 1.2;
        }
        .portal-hero-text p {
            font-size: 12px; color: var(--text-sub); margin-top: 4px;
            text-transform: uppercase; letter-spacing: 0.07em; font-weight: 600;
        }
        .sys-status-strip { display: flex; gap: 16px; margin-top: 12px; flex-wrap: wrap; }
        .status-chip { display: flex; align-items: center; gap: 6px; font-size: 11px; color: var(--text-sub); font-weight: 600; }
        .dot { width: 7px; height: 7px; border-radius: 50%; background: var(--green-lt); }
        .dot.blue { background: var(--blue); }
        .active-session-banner {
            background: #f0fdf4;
            border: 1px solid #86efac;
            border-left: 4px solid var(--green-lt);
            border-radius: 8px;
            padding: 12px 18px;
            margin-bottom: 22px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 16px;
            box-shadow: 0 1px 4px rgba(10,107,67,0.08);
        }
        .active-session-text { font-size: 12.5px; color: #166534; }
        .active-session-text strong { color: #14532d; font-weight: 800; }
        .active-session-actions { display: flex; align-items: center; gap: 10px; }
        .btn-session-dash {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px 14px; border-radius: 5px;
            font-size: 11.5px; font-weight: 700; text-decoration: none;
            background: var(--blue); color: #fff; border: 1px solid var(--blue);
            transition: all 0.15s;
        }
        .btn-session-dash:hover { background: var(--blue-hover); }
        .btn-session-logout {
            display: inline-flex; align-items: center; gap: 6px;
            padding: 6px 12px; border-radius: 5px;
            font-size: 11.5px; font-weight: 700; text-decoration: none;
            background: #fff; color: #dc2626; border: 1px solid #fca5a5;
            transition: all 0.15s;
        }
        .btn-session-logout:hover { background: #fef2f2; }
        .portal-group { margin-bottom: 22px; }
        .portal-group-label {
            font-size: 9.5px; font-weight: 800; text-transform: uppercase;
            letter-spacing: 0.16em; color: var(--text-mut);
            margin-bottom: 8px; padding-bottom: 5px;
            border-bottom: 1px solid var(--border);
            display: flex; align-items: center; justify-content: space-between;
        }
        .portal-links { display: flex; flex-direction: column; gap: 8px; }
        .portal-link {
            background: #fff;
            border: 1px solid var(--border);
            border-left-width: 4px;
            border-radius: 8px;
            padding: 14px 18px;
            text-decoration: none;
            color: var(--text);
            display: flex; align-items: center; justify-content: space-between;
            gap: 16px;
            box-shadow: 0 1px 3px rgba(17,111,199,0.06);
            transition: all 0.15s;
        }
        .portal-link:hover {
            box-shadow: 0 3px 12px rgba(17,111,199,0.14);
            border-color: var(--blue-mid);
            transform: translateY(-1px);
        }
        .portal-link.guard  { border-left-color: var(--blue); }
        .portal-link.driver { border-left-color: var(--blue-mid); }
        .portal-link.admin  { border-left-color: var(--green-lt); }
        .portal-link.cloud  { border-left-color: var(--purple); }
        .portal-link.sec    { border-left-color: var(--amber); }
        .portal-link.util   { border-left-color: var(--border); }
        .portal-link-inner { flex: 1; }
        .portal-link-title {
            display: block; font-size: 14px; font-weight: 800;
            letter-spacing: 0.01em; margin-bottom: 2px;
        }
        .portal-link.guard  .portal-link-title { color: var(--blue); }
        .portal-link.driver .portal-link-title { color: var(--blue-mid); }
        .portal-link.admin  .portal-link-title { color: var(--green-lt); }
        .portal-link.cloud  .portal-link-title { color: var(--purple); }
        .portal-link.sec    .portal-link-title { color: #b45309; }
        .portal-link.util   .portal-link-title { color: var(--text-sub); }
        .portal-link-sub { font-size: 11.5px; color: var(--text-mut); font-weight: 500; }
        .portal-link-meta { display: flex; align-items: center; gap: 10px; flex-shrink: 0; }
        .portal-badge {
            display: inline-block; padding: 3px 8px;
            font-size: 10px; font-weight: 700; text-transform: uppercase;
            letter-spacing: 0.05em; border-radius: 4px;
            background: #f1f5f9; color: var(--text-sub);
            border: 1px solid var(--border); white-space: nowrap;
        }
        .portal-link.admin  .portal-badge { background: #f0fdf4; color: #166534; border-color: #bbf7d0; }
        .portal-link.cloud  .portal-badge { background: #f5f3ff; color: #6b21a8; border-color: #ddd6fe; }
        .portal-link.sec    .portal-badge { background: #fffbeb; color: #92400e; border-color: #fde68a; }
        .portal-link.guard  .portal-badge { background: #eff6ff; color: #1d4ed8; border-color: #bfdbfe; }
        .portal-link.driver .portal-badge { background: #f0f9ff; color: #0369a1; border-color: #bae6fd; }
        .portal-arrow {
            width: 18px; height: 18px; stroke: var(--blue-light); fill: none;
            stroke-width: 2.5; stroke-linecap: round; stroke-linejoin: round;
            flex-shrink: 0; transition: stroke 0.15s;
        }
        .portal-link:hover .portal-arrow { stroke: var(--blue); }
        .sys-footer {
            background: #fff; border-top: 1px solid var(--border);
            padding: 12px 32px;
            display: flex; justify-content: space-between; align-items: center;
            font-size: 11px; color: var(--text-mut); font-weight: 600;
        }
        .sys-footer img { height: 18px; width: auto; object-fit: contain; opacity: 0.5; }
        @media (max-width: 640px) {
            .sys-bar { padding: 0 14px; height: 50px; }
            .sys-bar-brand img.wm, .divider-v, .sys-bar-right span:first-child { display: none; }
            .sys-bar-title { font-size: 10px; }
            .portal-body { padding: 18px 12px; }
            .portal-hero { flex-direction: column; text-align: center; padding: 18px 16px; gap: 12px; }
            .active-session-banner { flex-direction: column; align-items: flex-start; gap: 10px; }
            .portal-badge { display: none; }
            .sys-footer { padding: 10px 14px; flex-direction: column; gap: 6px; text-align: center; font-size: 10px; }
        }
    </style>
</head>
<body>

    <header class="sys-bar">
        <div class="sys-bar-brand">
            <img src="assets/img/logo-icon.png" alt="Mombasa Mall" class="icon">
            <div class="divider-v"></div>
            <img src="assets/img/logo-wordmark.png" alt="Mombasa Mall" class="wm">
            <div class="divider-v"></div>
            <span class="sys-bar-title">Authenticated Staff Portal Hub</span>
        </div>
        <div class="sys-bar-right">
            <span>Mombasa, Kenya</span>
            <span class="sys-badge">60 Slots</span>
            <span id="sysTime" style="font-family:'Courier New',monospace; font-size:13px; color:rgba(255,255,255,0.9);"></span>
        </div>
    </header>

    <main class="portal-body">
        <div class="portal-wrapper">

            <div class="portal-hero">
                <img src="assets/img/logo-wordmark.png" alt="Mombasa Mall" class="hero-logo">
                <div class="portal-hero-text">
                    <h1>Mombasa Mall Basement Parking</h1>
                    <p>Authorized Staff &amp; Management Control Hub</p>
                    <div class="sys-status-strip">
                        <div class="status-chip"><div class="dot"></div> Verified Session</div>
                        <div class="status-chip"><div class="dot blue"></div> Protected Access</div>
                    </div>
                </div>
            </div>

            <div class="active-session-banner">
                <div class="active-session-text">
                    Signed in as <strong><?= htmlspecialchars($displayUser) ?></strong>
                    (<?= htmlspecialchars($displayRole) ?>)
                </div>
                <div class="active-session-actions">
                    <a href="<?= htmlspecialchars($primaryDash) ?>" class="btn-session-dash">
                        Open Primary Console &rarr;
                    </a>
                    <a href="./api/auth/logout.php?redirect=../../login.php?notice=logged_out" class="btn-session-logout">
                        Sign Out
                    </a>
                </div>
            </div>

            <div class="portal-group">
                <div class="portal-group-label">
                    <span>Operational Portals</span>
                    <span>Authorized Access</span>
                </div>
                <div class="portal-links">
                    <?php if ($isLocalManagement || $isGuard): ?>
                    <a href="./guard/" class="portal-link guard">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Guard Control Station</span>
                            <span class="portal-link-sub">Entrance approval, live roster, exit clearing, thermal ticket printing</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Gate Operations</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                    <?php endif; ?>

                    <a href="./driver/" class="portal-link driver">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Driver Self Sign-In (Main Entrance)</span>
                            <span class="portal-link-sub">Public QR check-in page shown to arriving mall motorists</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Public QR Page</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                </div>
            </div>

            <?php if ($isLocalManagement || $isCloud): ?>
            <div class="portal-group">
                <div class="portal-group-label">
                    <span>Management &amp; Cloud Portals</span>
                    <span>2FA &amp; Google Verified</span>
                </div>
                <div class="portal-links">
                    <?php if ($isLocalManagement): ?>
                    <a href="./admin/index.php" class="portal-link admin">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Supervisor &amp; Admin Panel</span>
                            <span class="portal-link-sub">Sessions, audit logs, reports, backups, user management, system settings</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Active Session</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                    <a href="./cloud/login.php" class="portal-link cloud">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Remote Management Cloud Dashboard</span>
                            <span class="portal-link-sub">Executive cloud mirror fed live from the on-premise Edge PC</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Cloud Login</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                    <a href="./admin/security.php" class="portal-link sec">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Account Security &amp; Google Verification</span>
                            <span class="portal-link-sub">Change password, link verified Google account, manage 2FA credentials</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Self-Service</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                    <?php elseif ($isCloud): ?>
                    <a href="./cloud/index.php" class="portal-link cloud">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Remote Management Cloud Dashboard</span>
                            <span class="portal-link-sub">Executive cloud mirror fed live from the on-premise Edge PC</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Active Session</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                    <a href="./cloud/security.php" class="portal-link sec">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Cloud Account Security &amp; Google Link</span>
                            <span class="portal-link-sub">Change password and manage your authorized Google verification</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Self-Service</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                    <a href="./admin/login.php" class="portal-link admin">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Supervisor &amp; Admin Panel</span>
                            <span class="portal-link-sub">Sign in with facility supervisor/admin credentials</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Admin Login</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                    <?php endif; ?>
                </div>
            </div>

            <div class="portal-group">
                <div class="portal-group-label">
                    <span>Utilities &amp; Printables</span>
                    <span>Entrance QR Signage</span>
                </div>
                <div class="portal-links">
                    <a href="./driver/poster.html" class="portal-link util" target="_blank" rel="noopener">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Printable QR Billboard Poster</span>
                            <span class="portal-link-sub">A3/A4 printable entrance QR poster pointing to Driver Self Sign-In</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Printable A3/A4</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                </div>
            </div>
            <?php else: ?>
            <div class="portal-group">
                <div class="portal-group-label">
                    <span>Management Access</span>
                    <span>Requires Management Sign-In</span>
                </div>
                <div class="portal-links">
                    <a href="./login.php" class="portal-link admin">
                        <div class="portal-link-inner">
                            <span class="portal-link-title">Switch to Supervisor / Admin / Cloud Login</span>
                            <span class="portal-link-sub">Sign in with management credentials or verified Google account + email 2FA</span>
                        </div>
                        <div class="portal-link-meta">
                            <span class="portal-badge">Management Login</span>
                            <svg class="portal-arrow" viewBox="0 0 24 24"><polyline points="9 18 15 12 9 6"/></svg>
                        </div>
                    </a>
                </div>
            </div>
            <?php endif; ?>

        </div>
    </main>

    <footer class="sys-footer">
        <span>Mombasa Mall Basement Parking v4.0 &mdash; Jomo Kenyatta Avenue, Mombasa, Kenya</span>
        <img src="assets/img/logo-icon.png" alt="Mombasa Mall">
    </footer>

    <script>
        (function clock() {
            const el = document.getElementById('sysTime');
            if (el) el.textContent = new Date().toLocaleTimeString('en-GB', { hour12: false });
            setTimeout(clock, 1000);
        })();
    </script>
</body>
</html>
