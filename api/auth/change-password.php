<?php
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/management_auth.php';
require_once __DIR__ . '/../../includes/admin_actions.php';
$input = json_decode(file_get_contents('php://input'), true) ?? $_POST;
$context = ($input['context'] ?? 'local') === 'cloud' ? 'cloud' : 'local';
$user = $context === 'cloud' ? security_require_cloud(true, true) : require_auth(true, true);
admin_require_mutation('change_password', ['change_password']);
try {
    if ($context === 'local' && !in_array($user['role'], ['admin', 'supervisor'], true)) throw new DomainException('Only management accounts use passwords.');
    $new = (string)($input['new_password'] ?? '');
    security_validate_password($new);
    $ticket = security_rate_reserve("credential-check:{$context}:{$user['id']}", 5);
    $db = security_context_db($context); $table = $context === 'cloud' ? 'cloud_users' : 'users';
    $db->beginTransaction();
    $query = $db->prepare("SELECT * FROM {$table} WHERE id=? FOR UPDATE"); $query->execute([$user['id']]); $account = $query->fetch(PDO::FETCH_ASSOC);
    if (!$account || empty($account['password_hash']) || !password_verify((string)($input['old_password'] ?? ''), $account['password_hash'])) throw new DomainException('Current password is incorrect.');
    if (password_verify($new, $account['password_hash'])) throw new InvalidArgumentException('Choose a password different from the current password.');
    $sql = "UPDATE {$table} SET password_hash=?, must_change_password=0 WHERE id=?";
    $db->prepare($sql)->execute([password_hash($new, PASSWORD_BCRYPT), $user['id']]);
    $db->commit();
    security_state("profile:{$context}:{$user['id']}", function (&$state) { $state['must_change_password'] = false; $state['version'] = (int)($state['version'] ?? 0) + 1; });
    security_rate_success([$ticket]);
    security_auth_event($context, (int)$user['id'], 'CHANGE_PASSWORD');
    security_clear_session();
    echo json_encode(['ok' => true, 'need_login' => true, 'message' => 'Password updated. All existing sessions have ended. Sign in with your new password and email code.']);
} catch (ParkingRateLimit $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    http_response_code(429); header('Retry-After: ' . $e->retryAfter); echo json_encode(['ok' => false, 'error' => $e->getMessage()]);
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    http_response_code($e instanceof LogicException ? 422 : 503);
    error_log('PASSWORD CHANGE: ' . get_class($e));
    echo json_encode(['ok' => false, 'error' => $e instanceof LogicException ? $e->getMessage() : 'Could not confirm the password change. Sign in again or contact your administrator.']);
}
