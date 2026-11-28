<?php
/** Authentication endpoint regressions use connection-local temporary tables. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
session_save_path(sys_get_temp_dir());
require_once __DIR__ . '/../includes/management_auth.php';
$db = get_db();
foreach (['users','parking_shifts','parking_sessions','audit_log','system_settings'] as $table) {
    $db->exec("CREATE TEMPORARY TABLE mfa_api_template_{$table} LIKE {$table}");
    $db->exec("CREATE TEMPORARY TABLE {$table} LIKE mfa_api_template_{$table}");
}
$db->exec("CREATE TEMPORARY TABLE cloud_users(id INT PRIMARY KEY, username VARCHAR(50), full_name VARCHAR(100), role VARCHAR(20), password_hash VARCHAR(255), is_active TINYINT DEFAULT 1, must_change_password TINYINT DEFAULT 0)");
$db->exec("INSERT INTO users(id,username,full_name,role,is_active) VALUES(1,'endpoint-admin','Endpoint Admin','admin',1),(2,'endpoint-supervisor','Endpoint Supervisor','supervisor',1),(3,'endpoint-guard','Endpoint Guard','guard',1)");
$password = 'Old Test Password 123!'; $new = 'New Test Password 456!';
$db->prepare('UPDATE users SET password_hash=? WHERE id IN(1,2)')->execute([password_hash($password, PASSWORD_BCRYPT)]);
$db->prepare("INSERT INTO cloud_users(id,username,full_name,role,password_hash,is_active) VALUES(10,'endpoint-cloud','Cloud Manager','management',?,1)")->execute([password_hash($password, PASSWORD_BCRYPT)]);
$db->exec("INSERT INTO system_settings(`key`, value) VALUES('capacity','60')");
require_once __DIR__ . '/security_test_session.php';
$_SERVER['REQUEST_METHOD'] = 'POST'; $_SERVER['REMOTE_ADDR'] = 'endpoint-test-' . bin2hex(random_bytes(8));
$_POST = []; $_GET = []; $_SESSION = [];
$case = $argv[1] ?? 'password_change'; $endpoint = 'auth/change-password.php'; $expected = 200; $success = true;
$cloud = str_starts_with($case, 'cloud_');
$account = security_account($db, $cloud ? 'cloud' : 'local', $cloud ? 10 : 1);
if ($cloud) security_establish_session($db, $account, 'cloud', true, 'password');
else { $_SESSION['user_id'] = 1; security_test_stamp_session($db); }
$_SESSION['csrf_token'] = 'endpoint-csrf'; $_SERVER['HTTP_X_CSRF_TOKEN'] = 'endpoint-csrf';
$_POST = ['old_password' => $password, 'new_password' => $new, 'context' => $cloud ? 'cloud' : 'local'];
$oldStamp = $cloud ? $_SESSION['cloud_auth_stamp'] : $_SESSION['auth_stamp'];
switch ($case) {
    case 'password_change': case 'cloud_password_change': break;
    case 'password_csrf': $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wrong'; $expected = 403; $success = false; break;
    case 'password_get': $_SERVER['REQUEST_METHOD'] = 'GET'; $expected = 405; $success = false; break;
    case 'password_short': $_POST['new_password'] = 'short'; $expected = 422; $success = false; break;
    case 'password_long': $_POST['new_password'] = str_repeat('x', 73); $expected = 422; $success = false; break;
    case 'password_same': $_POST['new_password'] = $password; $expected = 422; $success = false; break;
    case 'password_wrong_current': $_POST['old_password'] = 'wrong'; $expected = 422; $success = false; break;
    case 'forced_change_allowed':
        $db->exec('UPDATE users SET must_change_password=1 WHERE id=1'); security_test_stamp_session($db); break;
    case 'forced_dashboard_blocked':
        $db->exec('UPDATE users SET must_change_password=1 WHERE id=1'); security_test_stamp_session($db);
        $endpoint = 'admin/settings.php'; $_GET = ['action' => 'get']; $expected = 403; $success = false; break;
    case 'forced_firebase_token_blocked':
        $db->exec('UPDATE users SET must_change_password=1 WHERE id=1'); security_test_stamp_session($db);
        $endpoint = 'auth/firebase-token.php'; $expected = 403; $success = false; break;
    case 'password_reset_revoked':
        $db->prepare('UPDATE users SET password_hash=? WHERE id=1')->execute([password_hash($new, PASSWORD_BCRYPT)]);
        $endpoint = 'auth/me.php'; $expected = 401; $success = false; break;
    case 'pin_reset_revoked':
        $db->prepare('UPDATE users SET pin_hash=? WHERE id=1')->execute([password_hash('729041', PASSWORD_BCRYPT)]);
        $endpoint = 'auth/me.php'; $expected = 401; $success = false; break;
    case 'legacy_session_revoked': unset($_SESSION['auth_stamp']); $endpoint = 'auth/me.php'; $expected = 401; $success = false; break;
    case 'management_mfa_required': $_SESSION['mfa_verified'] = false; $endpoint = 'auth/me.php'; $expected = 401; $success = false; break;
    case 'management_idle_timeout': $_SESSION['last_activity'] = time() - 901; $endpoint = 'auth/me.php'; $expected = 401; $success = false; break;
    case 'management_absolute_timeout': $_SESSION['authenticated_at'] = time() - 28801; $endpoint = 'auth/me.php'; $expected = 401; $success = false; break;
    case 'cloud_reset_revoked':
        $db->prepare('UPDATE cloud_users SET password_hash=? WHERE id=10')->execute([password_hash($new, PASSWORD_BCRYPT)]);
        $endpoint = '../cloud/api/export_csv.php'; $expected = 401; $success = false; break;
    case 'cloud_deactivated': $db->exec('UPDATE cloud_users SET is_active=0 WHERE id=10'); $endpoint = '../cloud/api/export_csv.php'; $expected = 401; $success = false; break;
    case 'cloud_legacy_session': unset($_SESSION['cloud_auth_stamp']); $endpoint = '../cloud/api/export_csv.php'; $expected = 401; $success = false; break;
    case 'cloud_mfa_required': $_SESSION['cloud_mfa_verified'] = false; $endpoint = '../cloud/api/export_csv.php'; $expected = 401; $success = false; break;
    case 'cloud_idle_timeout': $_SESSION['cloud_last_activity'] = time() - 901; $endpoint = '../cloud/api/export_csv.php'; $expected = 401; $success = false; break;
    case 'cloud_absolute_timeout': $_SESSION['cloud_authenticated_at'] = time() - 28801; $endpoint = '../cloud/api/export_csv.php'; $expected = 401; $success = false; break;
    case 'cloud_forced_blocked':
        $db->exec('UPDATE cloud_users SET must_change_password=1 WHERE id=10');
        $_SESSION['cloud_auth_stamp'] = security_account_stamp(security_account($db, 'cloud', 10), 'cloud');
        $endpoint = '../cloud/api/export_csv.php'; $expected = 403; $success = false; break;
    case 'cloud_sync_method': $endpoint = '../cloud/api/trigger_sync.php'; $_SERVER['REQUEST_METHOD'] = 'GET'; $expected = 405; $success = false; break;
    case 'cloud_sync_csrf': $endpoint = '../cloud/api/trigger_sync.php'; $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wrong'; $expected = 403; $success = false; break;
    case 'otp_verify': case 'otp_csrf': case 'otp_wrong':
        $endpoint = 'auth/verify-otp.php'; security_begin_otp($account, 'local', 'password');
        $code = json_decode(file_get_contents(get_config()['security']['test_mail_directory'] . '/last.json'), true)['code'];
        $_SERVER['HTTP_X_CSRF_TOKEN'] = csrf_token(); $_POST = ['code' => $code];
        if ($case === 'otp_csrf') { $_SERVER['HTTP_X_CSRF_TOKEN'] = 'wrong'; $expected = 403; $success = false; }
        if ($case === 'otp_wrong') { $_POST['code'] = '000000'; $expected = 401; $success = false; }
        break;
    case 'admin_reset_forces_change':
        $endpoint = 'admin/users.php'; $_GET = ['action' => 'save']; $_POST = ['id' => 2, 'full_name' => 'Endpoint Supervisor', 'role' => 'supervisor', 'username' => 'endpoint-supervisor', 'password' => $new]; break;
    default: throw new RuntimeException('Unknown management endpoint case.');
}
ob_start();
register_shutdown_function(function () use ($db, $case, $expected, $success, $cloud, $new, $password, $oldStamp) {
    $output = ob_get_clean(); $json = json_decode($output, true); $status = http_response_code() ?: 200;
    $good = is_array($json) && $status === $expected && !empty($json['ok']) === $success;
    if (in_array($case, ['password_change','forced_change_allowed','cloud_password_change'], true)) {
        $account = security_account($db, $cloud ? 'cloud' : 'local', $cloud ? 10 : 1);
        $good = $good && password_verify($new, $account['password_hash']) && !hash_equals($oldStamp, security_account_stamp($account, $cloud ? 'cloud' : 'local'))
            && !security_must_change_password($account, $cloud ? 'cloud' : 'local') && empty($_SESSION['user_id']) && empty($_SESSION['cloud_user_id']);
    }
    if (in_array($case, ['password_csrf','password_get','password_short','password_long','password_same','password_wrong_current'], true)) $good = $good && password_verify($password, security_account($db, 'local', 1)['password_hash']);
    if ($case === 'otp_verify') $good = $good && $_SESSION['user_id'] === 1 && $_SESSION['mfa_verified'];
    if (in_array($case, ['otp_csrf','otp_wrong'], true)) $good = $good && empty($_SESSION['user_id']);
    if ($case === 'admin_reset_forces_change') { $account = security_account($db, 'local', 2); $good = $good && $account['must_change_password'] && password_verify($new, $account['password_hash']); }
    if (session_status() === PHP_SESSION_ACTIVE) { $path = session_save_path() . DIRECTORY_SEPARATOR . 'sess_' . session_id(); session_write_close(); if (is_file($path)) unlink($path); }
    foreach ([get_config()['security']['login_rate_directory'], get_config()['security']['test_mail_directory']] as $directory) if (is_dir($directory)) { foreach (glob($directory . '/*') ?: [] as $path) if (is_file($path)) unlink($path); rmdir($directory); }
    echo ($good ? 'PASS: ' : 'FAIL: ') . $case . ' with temporary tables' . PHP_EOL;
    if (!$good) { echo 'HTTP ' . $status . ': ' . substr($output, 0, 1000) . PHP_EOL; exit(1); }
});
require __DIR__ . '/../api/' . $endpoint;
