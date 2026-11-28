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
            max-width: 660px;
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
        .sec-card h2 {
            font-size: 16px;
            font-weight: 800;
            color: var(--text-main);
            margin-bottom: 4px;
            display: flex;
            align-items: center;
            gap: 8px;
        }
        .sec-card-desc {
            font-size: 12.5px;
            color: var(--text-sub);
            margin-bottom: 18px;
            line-height: 1.5;
        }

        .form-group {
            margin-bottom: 16px;
        }
        label {
            display: block;
            font-size: 11.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--text-sub);
            margin-bottom: 6px;
        }
        input {
            width: 100%;
            padding: 11px 14px;
            background: #ffffff;
            border: 1.5px solid var(--border);
            border-radius: 6px;
            font-size: 14px;
            color: var(--text-main);
            font-family: inherit;
            outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        input:focus {
            border-color: var(--blue);
            box-shadow: 0 0 0 3px rgba(17,111,199,0.15);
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

        #securityMessage {
            padding: 12px 16px;
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            border-radius: 6px;
            font-size: 12.5px;
            font-weight: 600;
            margin-bottom: 18px;
            line-height: 1.4;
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
        .nav-links {
            display: flex;
            gap: 12px;
            margin-top: 10px;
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

        <!-- Password Change Card -->
        <section class="sec-card">
            <h2>Change System Password</h2>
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
                Google Authentication
            </h2>
            
            <?php if (!empty($profile['google_subject'])): ?>
                <div class="google-status-pill linked">
                    &#10003; Authorized &amp; Linked: <?= $escape((string)$profile['google_email']) ?>
                </div>
            <?php else: ?>
                <div class="google-status-pill unlinked">
                    &#9679; Google Sign-In is not currently linked
                </div>
            <?php endif; ?>

            <p class="sec-card-desc">
                Connect your administrator-verified Google Account. When logging in with Google, two-step email verification is still enforced.
            </p>

            <div class="form-group">
                <label for="googlePassword">Confirm Current System Password</label>
                <input id="googlePassword" type="password" autocomplete="current-password" placeholder="Confirm your password to authorize changes">
            </div>

            <div style="display:flex; gap:10px; flex-wrap:wrap;">
                <button type="button" id="linkGoogle" class="btn-action google">
                    <svg viewBox="0 0 18 18" width="16" height="16">
                        <path fill="#4285F4" d="M17.64 9.2c0-.637-.057-1.251-.164-1.84H9v3.481h4.844c-.209 1.125-.843 2.078-1.796 2.717v2.258h2.908c1.702-1.567 2.684-3.874 2.684-6.616z"/>
                        <path fill="#34A853" d="M9 18c2.43 0 4.467-.806 5.956-2.184l-2.908-2.258c-.806.54-1.837.86-3.048.86-2.344 0-4.328-1.584-5.036-3.711H.957v2.332C2.438 15.983 5.482 18 9 18z"/>
                        <path fill="#FBBC05" d="M3.964 10.707c-.18-.54-.282-1.117-.282-1.707s.102-1.167.282-1.707V4.961H.957C.347 6.175 0 7.55 0 9s.347 2.825.957 4.039l3.007-2.332z"/>
                        <path fill="#EA4335" d="M9 3.58c1.321 0 2.508.454 3.44 1.345l2.582-2.58C13.463.891 11.426 0 9 0 5.482 0 2.438 2.017.957 4.961L3.964 7.293C4.672 5.166 6.656 3.58 9 3.58z"/>
                    </svg>
                    Link Verified Google Account
                </button>
                <?php if (!empty($profile['google_subject'])): ?>
                    <button type="button" class="btn-action secondary" id="unlinkGoogle">Remove Google Account</button>
                <?php endif; ?>
            </div>
        </section>
        <?php endif; ?>

        <div class="nav-links">
            <a href="index.php">&larr; Return to Dashboard</a>
            <span style="color:var(--border);">&bull;</span>
            <a href="<?= $portalContext === 'cloud' ? 'login.php?logout=1' : '../api/auth/logout.php' ?>">Sign Out</a>
            <span style="color:var(--border);">&bull;</span>
            <a href="../index.php">Main Portal</a>
        </div>
    </main>

    <script>window.parkingSecurityContext=<?= json_encode($portalContext) ?>;</script>
    <script src="../assets/js/account-security.js?v=<?= filemtime(__DIR__.'/../assets/js/account-security.js') ?>" defer></script>
    <script type="module" src="../assets/js/google-login.js?v=<?= filemtime(__DIR__.'/../assets/js/google-login.js') ?>"></script>
</body>
</html>
