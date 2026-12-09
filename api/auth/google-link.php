<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/management_auth.php';
require_once __DIR__ . '/../../includes/admin_actions.php';
require_once __DIR__ . '/../../includes/google_signin.php';
$input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$context = ($input['context'] ?? 'local') === 'cloud' ? 'cloud' : 'local';
$user = $context === 'cloud' ? security_require_cloud() : require_role(['admin', 'supervisor']);
admin_require_mutation('link', ['link']);
try {
    $ticket = security_rate_reserve("credential-check:{$context}:{$user['id']}", 5);
    $account = security_account(security_context_db($context), $context, (int)$user['id']);
    if (!$account || empty($account['password_hash']) || !password_verify((string)($input['password'] ?? ''), $account['password_hash'])) throw new DomainException('Current password is incorrect.');
    $unlink = ($input['action'] ?? 'link') === 'unlink';
    $isSysAdmin = security_is_system_admin($account, $context);
    $authorizedEmail = strtolower(trim((string)($account['google_email'] ?? security_profile($context, (int)$user['id'])['google_email'] ?? '')));
    if ($authorizedEmail === '' && (string)($account['username'] ?? '') === 'admin') $authorizedEmail = 'mombasamall01@gmail.com';
    if ($unlink && !$isSysAdmin) {
        throw new DomainException('Only the System Administrator can remove or revoke an authorized Google email.');
    }
    if (!$unlink && $authorizedEmail === '') {
        throw new DomainException('No Google email has been authorized for this account yet. Only the System Administrator can authorize and assign Google Sign-In emails.');
    }
    $identity = $unlink ? null : security_verify_google_token((string)($input['id_token'] ?? ''), null, $authorizedEmail);
    if (security_ensure_google_column(security_context_db($context), $context)) {
        $table = $context === 'cloud' ? 'cloud_users' : 'users';
        security_context_db($context)->prepare("UPDATE {$table} SET google_email = ? WHERE id = ?")->execute([$unlink ? null : $identity['email'], $user['id']]);
    }
    security_state("profile:{$context}:{$user['id']}", function (&$profile) use ($identity) {
        $profile['google_subject'] = $identity['subject'] ?? null; $profile['google_email'] = $identity['email'] ?? null;
        $profile['version'] = (int)($profile['version'] ?? 0) + 1;
    });
    security_rate_success([$ticket]);
    security_auth_event($context, (int)$user['id'], $unlink ? 'GOOGLE_UNLINKED' : 'GOOGLE_LINKED');
    security_clear_session();
    echo json_encode(['ok' => true, 'need_login' => true, 'message' => $unlink ? 'Google sign-in removed. Sign in again.' : 'Google sign-in linked. Sign in again to continue.']);
} catch (ParkingRateLimit $e) { http_response_code(429); echo json_encode(['ok' => false, 'error' => $e->getMessage()]); }
catch (Throwable $e) { http_response_code($e instanceof LogicException ? 422 : 503); echo json_encode(['ok' => false, 'error' => $e instanceof LogicException ? $e->getMessage() : 'Google sign-in could not be updated.']); }
