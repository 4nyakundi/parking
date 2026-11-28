<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../includes/management_auth.php';
require_once __DIR__ . '/../../includes/admin_actions.php';
admin_require_mutation('verify', ['verify']);
try {
    $input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
    $pending = $_SESSION['pending_auth'] ?? null;
    if (!$pending) throw new DomainException('Start sign-in before entering a code.');
    $db = security_context_db($pending['context']);
    $account = security_account($db, $pending['context'], $pending['id']);
    if (!$account || !$account['is_active']) throw new DomainException('This account is unavailable.');
    $action = $input['action'] ?? 'verify';
    if ($action === 'resend') { echo json_encode(security_begin_otp($account, $pending['context'], $pending['method'], true, null, $pending['google_email'] ?? null)); exit; }
    if ($action === 'cancel') { unset($_SESSION['pending_auth']); echo json_encode(['ok' => true]); exit; }
    $account = security_verify_otp($db, (string)($input['code'] ?? ''));
    $mustChange = security_must_change_password($account, $pending['context']);
    echo json_encode(['ok' => true, 'data' => ['role' => $account['role'], 'must_change_password' => $mustChange], 'next' => $mustChange ? 'security.php' : 'index.php']);
} catch (ParkingRateLimit $e) { http_response_code(429); header('Retry-After: ' . $e->retryAfter); echo json_encode(['ok' => false, 'error' => $e->getMessage(), 'retry_after' => $e->retryAfter]); }
catch (Throwable $e) { http_response_code($e instanceof LogicException ? 401 : 503); error_log('OTP VERIFY: ' . get_class($e)); echo json_encode(['ok' => false, 'error' => $e instanceof LogicException ? $e->getMessage() : 'Verification is temporarily unavailable.']); }
