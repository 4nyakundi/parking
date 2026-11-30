<?php
require_once __DIR__ . '/../includes/management_auth.php';
if (isset($_GET['logout'])) {
    security_clear_session();
    header('Location: login.php?notice=logged_out');
    exit;
}
if (!empty($_SESSION['cloud_user_id']) && !empty($_SESSION['cloud_mfa_verified']) && !empty($_SESSION['cloud_auth_stamp'])) { header('Location: index.php'); exit; }
$notice = $_GET['notice'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cloud Executive Access - Mombasa Mall</title>
    <style>
        :root {
            --bg-base: #0b192c;
            --bg-accent: #102542;
            --panel: #ffffff;
            --panel-border: #d5dfe9;
            --border-highlight: #116fc7;
            --text-main: #0b1f3a;
            --text-muted: #526b88;
            --accent: #116fc7;
            --accent-hover: #0d5aa3;
            --input-bg: #f8fafc;
            --input-border: #cbd5e1;
            --shadow: 0 24px 60px rgba(4, 12, 24, 0.45), 0 2px 8px rgba(4, 12, 24, 0.25);
        }
        * { box-sizing: border-box; margin: 0; padding: 0; font-family: "Inter", -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial, sans-serif; }
        body {
            background: radial-gradient(circle at top right, #16355e 0%, #0b192c 52%, #07111f 100%);
            color: var(--text-main);
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 24px;
        }
        .login-card {
            background: var(--panel);
            border: 1px solid rgba(213, 223, 233, 0.9);
            border-top: 4px solid var(--border-highlight);
            border-radius: 12px;
            padding: 34px 32px;
            width: 100%;
            max-width: 448px;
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
            color: var(--border-highlight);
            text-transform: uppercase;
            font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
        }
        .tls-badge {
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
            background: var(--accent);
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
            background: #ffffff;
            border-color: var(--accent);
            box-shadow: 0 0 0 3px rgba(17, 111, 199, 0.16);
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
            box-shadow: 0 2px 10px rgba(17, 111, 199, 0.28);
        }
        .btn-submit:hover {
            background: var(--accent-hover);
            box-shadow: 0 4px 14px rgba(17, 111, 199, 0.38);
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
            <span class="system-code">MOMBASA-MALL // CLOUD-GW</span>
            <span class="tls-badge"><?= !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off' ? 'TLS ENCRYPTED' : 'SECURE SESSION' ?></span>
        </div>

        <div class="brand-block">
            <div class="brand-logo-wrap">
                <img src="../assets/img/logo-icon.png" alt="Mombasa Mall" class="brand-logo-icon">
                <img src="../assets/img/logo-wordmark.png" alt="Mombasa Mall" class="brand-logo-wordmark">
            </div>
            <h1 class="brand-title">Remote Cloud Control</h1>
            <p class="brand-subtitle">Executive Command &amp; Property Mirror</p>
        </div>

        <?php if ($notice === 'logged_out'): ?>
            <div class="notice-banner" style="background:#f0fdf4; border-color:#bbf7d0; color:#15803d;">
                <span class="notice-tag" style="background:#16a34a;">SUCCESS</span>
                <span>Logged out successfully.</span>
            </div>
        <?php endif; ?>

        <?php $portalContext = 'cloud'; require __DIR__ . '/../includes/management_login_form.php'; ?>

        <div class="card-footer">
            Restricted Property Management Access.<br>
            All remote queries and synchronization actions are audited &bull; <a href="../login.php">All Staff Portals</a> &bull; <a href="../driver/">Driver Sign-In</a>
        </div>
    </div>
</body>
</html>
