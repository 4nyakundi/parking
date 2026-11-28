<?php
/**
 * Mombasa Mall Basement Parking - Admin & Supervisor Login
 * Clean Light Executive Access Gateway
 */
require_once __DIR__ . '/../includes/session.php';

// If already authenticated with verified 2FA as supervisor or admin, proceed directly to dashboard
if (!empty($_SESSION['user_id']) && !empty($_SESSION['mfa_verified']) && !empty($_SESSION['auth_stamp']) && in_array($_SESSION['role'] ?? '', ['supervisor', 'admin'], true)) {
    header('Location: index.php');
    exit;
}

$notice = $_GET['notice'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Facility Control Login — Mombasa Mall Parking</title>
    <style>
        :root {
            --bg-base: #f0f5fa;
            --panel: #ffffff;
            --panel-border: #b0cfec;
            --border-highlight: #116FC7;
            --text-main: #0d2b4e;
            --text-muted: #5a7b9e;
            --accent: #116FC7;
            --accent-hover: #0d5ca8;
            --input-bg: #ffffff;
            --input-border: #b0cfec;
            --red: #dc2626;
            --green: #0a6b43;
            --shadow: 0 8px 30px rgba(17,111,199,0.12), 0 1px 3px rgba(0,0,0,0.05);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
        body {
            background: var(--bg-base);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .login-card {
            background: var(--panel);
            border: 1px solid var(--panel-border);
            border-top: 4px solid var(--border-highlight);
            border-radius: 12px;
            padding: 36px 32px;
            width: 100%;
            max-width: 440px;
            box-shadow: var(--shadow);
        }
        .header-meta {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-bottom: 22px;
            padding-bottom: 12px;
            border-bottom: 1px solid #e2e8f0;
        }
        .system-code {
            font-size: 10.5px;
            font-weight: 800;
            letter-spacing: 0.12em;
            color: var(--accent);
            text-transform: uppercase;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }
        .sec-badge {
            font-size: 10px;
            font-weight: 800;
            color: #15803d;
            background: #f0fdf4;
            border: 1px solid #bbf7d0;
            padding: 3px 8px;
            border-radius: 4px;
            letter-spacing: 0.05em;
            text-transform: uppercase;
        }
        .brand-block {
            text-align: center;
            margin-bottom: 24px;
        }
        .brand-logo-wrap {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 12px;
            margin-bottom: 16px;
        }
        .brand-logo-icon {
            height: 38px;
            width: auto;
            object-fit: contain;
        }
        .brand-logo-wordmark {
            height: 30px;
            width: auto;
            object-fit: contain;
        }
        .brand-title {
            font-size: 19px;
            font-weight: 900;
            letter-spacing: -0.01em;
            color: var(--accent);
            margin-bottom: 3px;
        }
        .brand-subtitle {
            font-size: 11px;
            color: var(--text-muted);
            letter-spacing: 0.06em;
            text-transform: uppercase;
            font-weight: 700;
        }
        .notice-banner {
            background: #eff6ff;
            border: 1px solid #bfdbfe;
            color: #1e40af;
            padding: 10px 14px;
            border-radius: 6px;
            font-size: 12px;
            font-weight: 600;
            margin-bottom: 20px;
            display: flex;
            align-items: center;
            gap: 10px;
        }
        .notice-tag {
            font-size: 9.5px;
            font-weight: 800;
            background: #116FC7;
            color: #fff;
            padding: 2px 6px;
            border-radius: 3px;
            letter-spacing: 0.06em;
            text-transform: uppercase;
        }
        .form-group {
            margin-bottom: 18px;
            text-align: left;
        }
        label {
            display: block;
            font-size: 11.5px;
            font-weight: 700;
            text-transform: uppercase;
            letter-spacing: 0.05em;
            color: var(--text-muted);
            margin-bottom: 6px;
        }
        .input-wrap {
            position: relative;
            display: flex;
            align-items: center;
        }
        .input-control {
            width: 100%;
            padding: 11px 14px;
            background: var(--input-bg);
            border: 1.5px solid var(--input-border);
            border-radius: 6px;
            color: var(--text-main);
            font-size: 14px;
            font-weight: 500;
            outline: none;
            transition: border-color 0.15s, box-shadow 0.15s;
        }
        .input-control:focus {
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(17,111,199,0.15);
        }
        .input-control::placeholder {
            color: #94a3b8;
            font-weight: 400;
            font-size: 13px;
        }
        .btn-submit {
            width: 100%;
            padding: 13px;
            background: var(--accent);
            color: #ffffff;
            border: none;
            border-radius: 6px;
            font-size: 12.5px;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: 0.08em;
            cursor: pointer;
            margin-top: 6px;
            transition: background 0.15s, transform 0.1s, box-shadow 0.15s;
            box-shadow: 0 2px 8px rgba(17,111,199,0.25);
        }
        .btn-submit:hover {
            background: var(--accent-hover);
            box-shadow: 0 4px 12px rgba(17,111,199,0.35);
        }
        .btn-submit:active {
            transform: scale(0.99);
        }
        .err-banner {
            background: #fef2f2;
            border: 1px solid #fecaca;
            color: #b91c1c;
            padding: 11px 14px;
            border-radius: 6px;
            font-size: 12.5px;
            font-weight: 600;
            margin-bottom: 20px;
            line-height: 1.4;
        }

        /* Divider & Google Section */
        .auth-divider {
            position: relative;
            text-align: center;
            margin: 22px 0 16px;
        }
        .auth-divider::before {
            content: '';
            position: absolute;
            left: 0;
            top: 50%;
            width: 100%;
            height: 1px;
            background: #e2e8f0;
        }
        .auth-divider span {
            position: relative;
            background: #ffffff;
            padding: 0 12px;
            font-size: 10.5px;
            font-weight: 800;
            letter-spacing: 0.1em;
            color: #64748b;
            text-transform: uppercase;
        }
        .btn-google {
            width: 100%;
            padding: 11px 16px;
            background: #ffffff;
            border: 1.5px solid #cbd5e1;
            border-radius: 6px;
            color: #1e293b;
            font-size: 13.5px;
            font-weight: 700;
            cursor: pointer;
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 10px;
            transition: all 0.15s ease;
            box-shadow: 0 1px 3px rgba(0,0,0,0.06);
        }
        .btn-google:hover {
            background: #f8fafc;
            border-color: #94a3b8;
            box-shadow: 0 2px 8px rgba(0,0,0,0.10);
            transform: translateY(-1px);
        }
        .btn-google:active {
            transform: scale(0.99);
        }
        .google-icon {
            flex-shrink: 0;
        }
        .google-auth-note {
            display: flex;
            align-items: center;
            gap: 6px;
            font-size: 11px;
            color: #64748b;
            margin-top: 10px;
            line-height: 1.4;
            text-align: left;
        }
        .google-auth-note svg {
            color: var(--accent);
            flex-shrink: 0;
        }

        /* OTP Screen */
        .otp-verification-form {
            text-align: center;
        }
        .otp-header {
            margin-bottom: 20px;
        }
        .otp-icon {
            width: 48px;
            height: 48px;
            border-radius: 50%;
            background: #eff6ff;
            color: var(--accent);
            display: inline-flex;
            align-items: center;
            justify-content: center;
            margin-bottom: 10px;
            border: 1px solid #bfdbfe;
        }
        .otp-title {
            font-size: 15px;
            font-weight: 800;
            color: var(--text-main);
            margin-bottom: 4px;
        }
        .otp-desc {
            font-size: 12px;
            color: var(--text-muted);
            line-height: 1.4;
        }
        .otp-code-input {
            letter-spacing: 8px;
            text-align: center;
            font-size: 22px;
            font-weight: 900;
            font-family: ui-monospace, Menlo, Consolas, monospace;
            padding: 12px;
            color: var(--accent);
        }
        .otp-actions {
            display: flex;
            align-items: center;
            justify-content: space-between;
            margin-top: 14px;
            gap: 10px;
        }
        .btn-secondary {
            background: #f1f5f9;
            border: 1px solid #cbd5e1;
            color: #334155;
            padding: 8px 12px;
            border-radius: 5px;
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
            transition: all 0.15s;
        }
        .btn-secondary:hover {
            background: #e2e8f0;
            color: #0f172a;
        }
        .btn-link {
            background: none;
            border: none;
            color: var(--accent);
            font-size: 11.5px;
            font-weight: 700;
            cursor: pointer;
            text-decoration: underline;
            padding: 6px;
        }
        .btn-link:hover {
            color: var(--accent-hover);
        }

        .card-footer {
            margin-top: 26px;
            padding-top: 16px;
            border-top: 1px solid #e2e8f0;
            text-align: center;
            font-size: 11px;
            color: #64748b;
            line-height: 1.5;
        }
        .card-footer a {
            color: var(--accent);
            text-decoration: none;
            font-weight: 700;
        }
        .card-footer a:hover {
            text-decoration: underline;
        }
    </style>
</head>
<body>

    <div class="login-card">
        <div class="header-meta">
            <span class="system-code">MOMBASA-MALL // GATEWAY</span>
            <span class="sec-badge">RESTRICTED ACCESS</span>
        </div>

        <div class="brand-block">
            <div class="brand-logo-wrap">
                <img src="../assets/img/logo-icon.png" alt="Mombasa Mall" class="brand-logo-icon">
                <img src="../assets/img/logo-wordmark.png" alt="Mombasa Mall" class="brand-logo-wordmark">
            </div>
            <h1 class="brand-title">Facility Control Center</h1>
            <p class="brand-subtitle">Supervisor &amp; Administrator Access</p>
        </div>

        <?php if ($notice === 'switch_role'): ?>
            <div class="notice-banner">
                <span class="notice-tag">NOTICE</span>
                <span>Switched from Guard session. Authenticate as Supervisor or Admin.</span>
            </div>
        <?php elseif ($notice === 'session_expired'): ?>
            <div class="notice-banner">
                <span class="notice-tag">NOTICE</span>
                <span>Session expired. Please re-authenticate to continue.</span>
            </div>
        <?php elseif ($notice === 'logged_out'): ?>
            <div class="notice-banner" style="background:#f0fdf4; border-color:#bbf7d0; color:#15803d;">
                <span class="notice-tag" style="background:#16a34a;">SUCCESS</span>
                <span>Logged out successfully.</span>
            </div>
        <?php endif; ?>

        <?php $portalContext = 'local'; require __DIR__ . '/../includes/management_login_form.php'; ?>

        <div class="card-footer">
            Security &amp; Facility Operations Personnel Only.<br>
            <a href="../login.php">All Staff Portals</a> &bull; <a href="../driver/">Driver Self Sign-In</a>
        </div>
    </div>

</body>
</html>
