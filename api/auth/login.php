<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../includes/management_auth.php';
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405); header('Allow: POST'); echo json_encode(['ok' => false, 'error' => 'Use POST to sign in.']); exit;
}
$input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$context = ($input['context'] ?? 'local') === 'cloud' ? 'cloud' : 'local';
$isPin = $context === 'local' && (($input['type'] ?? '') === 'pin' || (!empty($input['pin']) && empty($input['username'])));
$reservations = [];
try {
    $reservations[] = security_rate_reserve('login-ip:' . security_peer_ip(), 20);
    $db = security_context_db($context);
    if ($isPin) {
        $reservations[] = security_rate_reserve('login-pin:' . security_peer_ip(), 5);
        $pin = (string)($input['pin'] ?? ''); $matches = [];
        if (preg_match('/^[0-9]{4,6}$/', $pin)) {
            foreach ($db->query('SELECT * FROM users WHERE is_active=1 AND pin_hash IS NOT NULL')->fetchAll() as $account) if (password_verify($pin, $account['pin_hash'])) $matches[] = $account;
        }
        if (count($matches) !== 1 || $matches[0]['role'] !== 'guard') throw new DomainException('PIN sign-in is unavailable for these credentials. Guards: check your PIN. Management: use username and password.');
        security_establish_session($db, $matches[0], 'local', false, 'pin');
        security_auth_event('local', (int)$matches[0]['id'], 'LOGIN_PIN');
        security_rate_success($reservations);
        echo json_encode(['ok' => true, 'csrf_token' => csrf_token(), 'data' => ['id' => (int)$matches[0]['id'], 'role' => 'guard', 'full_name' => $matches[0]['full_name']]]); exit;
    }
    $table = $context === 'cloud' ? 'cloud_users' : 'users';
    $username = trim((string)($input['username'] ?? ''));
    $query = $db->prepare("SELECT * FROM {$table} WHERE username=? AND is_active=1 LIMIT 1");
    $query->execute([$username]); $account = $query->fetch(PDO::FETCH_ASSOC);
    if ($account) $reservations[] = security_rate_reserve(($context === 'cloud' ? 'cloud-' : '') . 'login-user-id:' . (int)$account['id'], 5);
    $method = ($input['type'] ?? 'password') === 'google' ? 'google' : 'password';
    $googleEmail = null;
    if ($method === 'google') {
        require_once __DIR__ . '/../../includes/google_signin.php';
        $identity = security_verify_google_token((string)($input['id_token'] ?? ''));
        if (!$account && empty($username)) {
            $account = security_find_account_by_google_email($db, $context, $identity['email']);
            if ($account) $reservations[] = security_rate_reserve(($context === 'cloud' ? 'cloud-' : '') . 'login-user-id:' . (int)$account['id'], 5);
        }
        $portalLabel = $context === 'cloud' ? 'Cloud Panel' : 'Admin / Supervisor';
        if ($account && $context === 'local' && !in_array($account['role'] ?? '', ['admin', 'supervisor'], true)) {
            throw new DomainException('This Google account (' . htmlspecialchars($identity['email']) . ') does not have Admin / Supervisor permission. Only the System Administrator can grant access to this portal.');
        }
        if (!$account || !security_google_is_linked($account, $context, $identity)) {
            throw new DomainException('This Google account (' . htmlspecialchars($identity['email']) . ') is not authorized for ' . $portalLabel . ' access. Only the System Administrator can authorize emails and grant portal permissions.');
        }
        $googleEmail = !empty($account['google_email']) ? (string)$account['google_email'] : (string)$identity['email'];
    } elseif (!$account || ($context === 'local' && !in_array($account['role'] ?? '', ['admin', 'supervisor'], true)) || empty($account['password_hash']) || !password_verify((string)($input['password'] ?? ''), $account['password_hash'])) {
        throw new DomainException('Invalid username or password.');
    }
    $result = security_begin_otp($account, $context, $method, false, null, $googleEmail);
    security_rate_success($reservations);
    echo json_encode($result);
} catch (ParkingRateLimit $e) {
    http_response_code(429); header('Retry-After: ' . $e->retryAfter);
    security_auth_event($context, null, 'LOGIN_THROTTLED');
    echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'retry_after' => $e->retryAfter]);
} catch (Throwable $e) {
    $known = $e instanceof LogicException;
    if (!$known && $reservations) {
        try { security_rate_success($reservations); } catch (Throwable) {}
    }
    http_response_code($known ? 401 : 503);
    security_auth_event($context, null, 'LOGIN_FAILED');
    error_log('LOGIN: ' . get_class($e) . ': ' . $e->getMessage());
    $fallbackError = $isPin
        ? 'Guard PIN sign-in is temporarily unavailable. Please retry or contact your administrator.'
        : 'Sign-in is unavailable. Check the security email configuration or contact your administrator.';
    echo json_encode(['ok' => false, 'error' => $known ? $e->getMessage() : $fallbackError]);
}
