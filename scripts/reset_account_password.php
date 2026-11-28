<?php
/** Authorized console recovery/reset. Does not bypass email verification. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../includes/management_auth.php';
$context = ($argv[1] ?? '') === 'cloud' ? 'cloud' : 'local';
$username = trim((string)($argv[2] ?? ''));
$password = (string)getenv('PARKING_RESET_PASSWORD');
try {
    security_validate_password($password);
    if ($username === '') throw new InvalidArgumentException('Supply the context and existing username.');
    $db = security_context_db($context); $table = $context === 'cloud' ? 'cloud_users' : 'users';
    $db->beginTransaction();
    $q = $db->prepare("SELECT * FROM {$table} WHERE username=? FOR UPDATE"); $q->execute([$username]); $account = $q->fetch(PDO::FETCH_ASSOC);
    if (!$account || ($context === 'local' && !in_array($account['role'], ['admin', 'supervisor'], true))) throw new InvalidArgumentException('Management account not found.');
    $db->prepare("UPDATE {$table} SET password_hash=?, must_change_password=1 WHERE id=?")->execute([password_hash($password, PASSWORD_BCRYPT), $account['id']]);
    $db->commit();
    security_state("profile:{$context}:{$account['id']}", function (&$state) { $state['must_change_password'] = true; $state['version'] = (int)($state['version'] ?? 0) + 1; });
    security_auth_event($context, (int)$account['id'], 'ADMIN_PASSWORD_RESET');
    echo "Password reset. All older sessions are invalid; the account must verify its email code and change the temporary password.\n";
} catch (Throwable $e) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    fwrite(STDERR, $e instanceof LogicException ? $e->getMessage() . "\n" : "Reset could not be confirmed. Check configuration and retry.\n"); exit(1);
} finally { putenv('PARKING_RESET_PASSWORD'); }
