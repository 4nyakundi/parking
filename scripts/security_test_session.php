<?php
/** Tests explicitly simulate a completed sign-in; never loaded by application endpoints. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../includes/account_security.php';
function security_test_stamp_session(PDO $db): void
{
    if (empty($_SESSION['user_id'])) return;
    $q = $db->prepare('SELECT * FROM users WHERE id=?'); $q->execute([$_SESSION['user_id']]); $account = $q->fetch(PDO::FETCH_ASSOC);
    if (!$account) return;
    $_SESSION['auth_stamp'] = security_account_stamp($account);
    $_SESSION['mfa_verified'] = in_array($account['role'], ['admin', 'supervisor'], true);
    $_SESSION['authenticated_at'] = time();
    $_SESSION['last_activity'] ??= time();
}
