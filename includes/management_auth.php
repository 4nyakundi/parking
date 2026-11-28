<?php
declare(strict_types=1);
require_once __DIR__ . '/session.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/cloud_db.php';
require_once __DIR__ . '/account_security.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/security_mail.php';

function security_cloud_db(): PDO
{
    static $db = null;
    if ($db) return $db;
    $config = require __DIR__ . '/../cloud/config.cloud.php';
    $cfg = get_config()['cloud_portal']['db'] ?? $config['db'];
    $localDb = get_config()['db'];
    $sameAsLocal = (($cfg['host'] ?? '') === ($localDb['host'] ?? ''))
        && ((int)($cfg['port'] ?? 3306) === (int)($localDb['port'] ?? 3306))
        && (($cfg['dbname'] ?? '') === ($localDb['dbname'] ?? ''));
    $db = $sameAsLocal ? get_db() : create_cloud_pdo($cfg);
    require_once __DIR__ . '/../cloud/schema_init.php';
    ensure_cloud_schema($db);
    return $db;
}

function security_context_db(string $context): PDO { return $context === 'cloud' ? security_cloud_db() : get_db(); }

function security_auth_event(string $context, ?int $id, string $event): void
{
    if ($context === 'local') {
        require_once __DIR__ . '/audit.php';
        audit_log($id, $event, 'authentication', $id === null ? null : (string)$id, null, ['peer_ip' => security_peer_ip()]);
    } else { error_log($event . ' context=cloud account=' . (string)$id . ' peer=' . security_peer_ip()); }
}

function security_begin_otp(array $account, string $context, string $method, bool $resend = false, ?callable $send = null, ?string $googleEmail = null): array
{
    if (!in_array($context, ['local', 'cloud'], true)) throw new InvalidArgumentException('Invalid sign-in context.');
    if (empty($account['is_active'])) throw new DomainException('This account is unavailable.');
    if ($context === 'local' && !in_array($account['role'], ['admin', 'supervisor'], true)) throw new DomainException('Guards must sign in with their PIN.');
    $now = time();
    $previous = $_SESSION['pending_auth'] ?? null;
    $stamp = security_account_stamp($account, $context);
    if ($resend && (!$previous || $previous['context'] !== $context || $previous['id'] !== (int)$account['id'] || $previous['started_at'] + 600 < $now)) throw new DomainException('Start sign-in again before requesting another code.');
    if ($resend && !hash_equals((string)($previous['primary_stamp'] ?? ''), $stamp)) throw new DomainException('Your account credentials changed. Start sign-in again.');
    security_rate_reserve("otp-send:{$context}:{$account['id']}", 5);
    if (!$resend) security_clear_session();
    $id = bin2hex(random_bytes(32));
    $code = (string)random_int(100000, 999999);
    $binding = hash('sha256', session_id());
    security_state("otp:{$context}:{$account['id']}", function (&$state) use ($now, $id, $code, $binding, $stamp) {
        if (($state['sent_at'] ?? 0) + 60 > $now) throw new ParkingRateLimit((int)$state['sent_at'] + 60 - $now);
        $state = ['challenge' => $id, 'hash' => password_hash($code, PASSWORD_BCRYPT), 'session' => $binding, 'stamp' => $stamp, 'expires' => $now + 300, 'attempts' => 0, 'sent_at' => $now, 'used' => false, 'delivered' => false];
    });

    // Route OTP directly to the account's assigned Google/Gmail address whenever configured
    $targetEmail = $googleEmail ?? ($resend ? ($previous['google_email'] ?? null) : null);
    if (!$targetEmail) {
        $targetEmail = !empty($account['google_email']) ? trim((string)$account['google_email']) : null;
        if (!$targetEmail) {
            $p = security_profile($context, (int)$account['id']);
            $targetEmail = !empty($p['google_email']) ? trim((string)$p['google_email']) : null;
        }
    }

    if (!empty($targetEmail) && filter_var($targetEmail, FILTER_VALIDATE_EMAIL)) {
        $recipients = [strtolower((string)$targetEmail)];
    } else {
        $recipients = ['admin@mombasamall.co.ke', 'info@mombasamall.co.ke'];
    }

    try {
        ($send ?? 'security_send_otp')($code, $context, $account['full_name'], $recipients);
        security_state("otp:{$context}:{$account['id']}", function (&$state) use ($id) { if (($state['challenge'] ?? '') === $id) $state['delivered'] = true; });
    } catch (Throwable $e) {
        security_state("otp:{$context}:{$account['id']}", function (&$state) use ($id) { if (($state['challenge'] ?? '') === $id) $state['used'] = true; });
        unset($_SESSION['pending_auth']);
        throw $e;
    }
    $_SESSION['pending_auth'] = [
        'id' => (int)$account['id'],
        'context' => $context,
        'challenge' => $id,
        'method' => $method,
        'primary_stamp' => $stamp,
        'started_at' => $resend ? $previous['started_at'] : $now,
        'google_email' => $targetEmail,
    ];
    security_auth_event($context, (int)$account['id'], 'LOGIN_OTP_SENT');
    return ['ok' => true, 'mfa_required' => true, 'expires_in' => 300, 'resend_after' => 60, 'csrf_token' => csrf_token(), 'recipients' => $recipients];
}

function security_verify_otp(PDO $db, string $code): array
{
    $pending = $_SESSION['pending_auth'] ?? null;
    if (!$pending || $pending['started_at'] + 600 < time()) throw new DomainException('Sign-in expired. Start again.');
    $context = $pending['context'];
    $account = security_account($db, $context, $pending['id']);
    $stamp = $account ? security_account_stamp($account, $context) : '';
    $ticket = security_rate_reserve('otp-verify-ip:' . security_peer_ip(), 20);
    $accepted = security_state("otp:{$context}:{$pending['id']}", function (&$state) use ($pending, $code, $stamp, $account) {
        if (!$account || !$account['is_active'] || empty($state['delivered']) || !empty($state['used']) || ($state['attempts'] ?? 5) >= 5 || ($state['expires'] ?? 0) < time()
            || !hash_equals((string)($state['challenge'] ?? ''), $pending['challenge'])
            || !hash_equals((string)($state['session'] ?? ''), hash('sha256', session_id()))
            || !hash_equals((string)($state['stamp'] ?? ''), $stamp)) return false;
        $state['attempts']++;
        if (!preg_match('/^[0-9]{6}$/', $code) || !password_verify($code, $state['hash'])) return false;
        $state['used'] = true;
        return true;
    });
    if (!$accepted) { security_auth_event($context, (int)$pending['id'], 'LOGIN_OTP_FAILED'); throw new DomainException('Code is incorrect, expired, or no longer valid. Start again after five incorrect attempts.'); }
    if ($context === 'local' && !in_array($account['role'], ['admin', 'supervisor'], true)) throw new DomainException('Management access is no longer authorized.');
    security_rate_success([$ticket]);
    security_establish_session($db, $account, $context, true, $pending['method']);
    security_auth_event($context, (int)$account['id'], 'LOGIN_OTP_VERIFIED');
    return $account;
}

function security_establish_session(PDO $db, array $account, string $context, bool $mfa, string $method): void
{
    $mustChange = security_must_change_password($account, $context);
    security_clear_session();
    $now = time();
    if ($context === 'local') {
        require_once __DIR__ . '/parking_operations.php';
        $_SESSION['user_id'] = (int)$account['id'];
        foreach (['username', 'full_name', 'role', 'phone'] as $key) $_SESSION[$key] = $account[$key] ?? '';
        $_SESSION['signed_in_at'] = date('Y-m-d H:i:s');
        if (!$mustChange) {
            $shift = parking_use_current_shift($db, $account, $_SESSION['signed_in_at']);
            $_SESSION['parking_shift_id'] = (int)$shift['id'];
        }
        $_SESSION['auth_stamp'] = security_account_stamp($account, 'local');
        $_SESSION['mfa_verified'] = $mfa;
        $_SESSION['auth_method'] = $method;
        $_SESSION['authenticated_at'] = $now;
        $_SESSION['last_activity'] = $now;
        $_SESSION['must_change_password'] = $mustChange;
        $db->prepare('UPDATE users SET last_login_at=NOW() WHERE id=?')->execute([$account['id']]);
    } else {
        $_SESSION['cloud_user_id'] = (int)$account['id'];
        $_SESSION['cloud_name'] = $account['full_name']; $_SESSION['cloud_role'] = $account['role'];
        $_SESSION['cloud_auth_stamp'] = security_account_stamp($account, 'cloud');
        $_SESSION['cloud_mfa_verified'] = $mfa;
        $_SESSION['cloud_authenticated_at'] = $now; $_SESSION['cloud_last_activity'] = $now;
    }
}

function security_require_cloud(bool $api = true, bool $allowPasswordChange = false): array
{
    $account = null;
    try {
        if (!empty($_SESSION['cloud_user_id'])) $account = security_account(security_cloud_db(), 'cloud', (int)$_SESSION['cloud_user_id']);
        $valid = $account && $account['is_active'] && !empty($_SESSION['cloud_mfa_verified'])
            && !empty($_SESSION['cloud_auth_stamp']) && hash_equals(security_account_stamp($account, 'cloud'), $_SESSION['cloud_auth_stamp'])
            && ($_SESSION['cloud_authenticated_at'] ?? 0) + 28800 > time() && ($_SESSION['cloud_last_activity'] ?? 0) + 900 > time();
    } catch (Throwable $e) {
        http_response_code(503); echo $api ? json_encode(['ok' => false, 'error' => 'Account verification is unavailable.']) : 'Account verification is unavailable.'; exit;
    }
    if (!$valid) {
        security_clear_session();
        if ($api) { http_response_code(401); header('Content-Type: application/json'); echo json_encode(['ok' => false, 'need_login' => true, 'error' => 'Sign in again to continue.']); }
        else header('Location: login.php?notice=session_expired');
        exit;
    }
    $_SESSION['cloud_last_activity'] = time();
    if (!$allowPasswordChange && security_must_change_password($account, 'cloud')) {
        if ($api) { http_response_code(403); echo json_encode(['ok' => false, 'must_change_password' => true, 'error' => 'Change your temporary password before continuing.']); }
        else header('Location: security.php');
        exit;
    }
    return $account;
}
