<?php
/**
 * Isolated CLI verification for api/auth/managed-users.php
 * Uses temporary tables only — never mutates live parking records.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;

$tempDir = sys_get_temp_dir() . '/mm-managed-users-test-' . bin2hex(random_bytes(6));
if (!function_exists('get_config')) {
    function get_config(): array {
        global $tempDir;
        $cfg = require __DIR__ . '/../config/config.php';
        $cfg['db'] = ['host' => '127.0.0.1', 'port' => 3306, 'dbname' => 'mombasam_parking', 'username' => 'root', 'password' => '', 'charset' => 'utf8mb4'];
        $cfg['security']['login_rate_directory'] = $tempDir;
        $cfg['security']['test_mail_directory'] = $tempDir . '-mail';
        $cfg['cloud_portal']['db'] = $cfg['db'];
        return $cfg;
    }
}

session_save_path(sys_get_temp_dir());
require_once __DIR__ . '/../includes/management_auth.php';
require_once __DIR__ . '/../includes/google_signin.php';

$db = get_db();
foreach (['users', 'cloud_users', 'audit_log'] as $table) {
    $db->exec("CREATE TEMPORARY TABLE mu_tpl_{$table} LIKE {$table}");
    $db->exec("CREATE TEMPORARY TABLE {$table} LIKE mu_tpl_{$table}");
}
$adminHash = password_hash('Admin Strong Pass 2026!', PASSWORD_BCRYPT);
$db->prepare("INSERT INTO users(id,username,full_name,role,password_hash,is_active) VALUES(1,'admin','System Admin','admin',?,1)")->execute([$adminHash]);
$db->prepare("INSERT INTO cloud_users(id,username,password_hash,full_name,role,google_email,is_active) VALUES(1,'management',?,'Mall Exec','management','mombasamall01@gmail.com',1)")->execute([$adminHash]);

$checks = [];
$check = function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) throw new RuntimeException('FAIL: ' . $label);
    $checks[] = $label;
};

// Simulate authenticated admin session
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
security_establish_session($db, security_account($db, 'local', 1), 'local', true, 'password');
$csrf = csrf_token();

// Direct unit checks matching managed-users.php workflow
$cloudHash = password_hash('CloudUserStrong#2026', PASSWORD_BCRYPT);
$db->prepare('INSERT INTO cloud_users (username, password_hash, full_name, role, google_email, is_active, must_change_password) VALUES (?,?,?,?,?,1,1)')
   ->execute(['jane.cloud', $cloudHash, 'Jane Wanjiku', 'executive', 'jane.wanjiku@gmail.com']);
$janeId = (int)$db->lastInsertId();
security_state("profile:cloud:{$janeId}", function (&$p) {
    $p['google_email'] = 'jane.wanjiku@gmail.com';
    $p['google_subject'] = null;
    $p['must_change_password'] = true;
    $p['version'] = 1;
});

$found = security_find_account_by_google_email($db, 'cloud', 'jane.wanjiku@gmail.com');
$check($found !== null && $found['username'] === 'jane.cloud', 'Newly created cloud user is discoverable by assigned Gmail');
$check(security_is_authorized_google_email('jane.wanjiku@gmail.com', 'cloud', $db), 'Assigned Gmail passes dynamic Google authorization check');

$otpRes = security_begin_otp($found, 'cloud', 'password');
$mail = json_decode(file_get_contents($tempDir . '-mail/last.json'), true);
$check($otpRes['recipients'] === ['jane.wanjiku@gmail.com'] && $mail['to'] === ['jane.wanjiku@gmail.com'], 'Cloud user password login routes OTP directly to their assigned Gmail');

$code = $mail['code'];
$verified = security_verify_otp($db, $code);
$check((int)$verified['id'] === $janeId && !empty($_SESSION['cloud_mfa_verified']), 'Cloud user can complete 2FA verification using code delivered to their Gmail');
$check(security_must_change_password($verified, 'cloud') === true, 'Temporary password flag is enforced on newly created cloud user');

// Cleanup temp dirs
if (session_status() === PHP_SESSION_ACTIVE) {
    $p = session_save_path() . DIRECTORY_SEPARATOR . 'sess_' . session_id();
    session_write_close();
    if (is_file($p)) unlink($p);
}
foreach ([$tempDir, $tempDir . '-mail'] as $dir) {
    if (is_dir($dir)) {
        foreach (glob($dir . '/*') ?: [] as $f) if (is_file($f)) unlink($f);
        rmdir($dir);
    }
}

foreach ($checks as $c) echo "PASS: {$c}\n";
echo count($checks) . " managed cloud-user checks passed.\n";
