<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') exit;
session_save_path(sys_get_temp_dir());
require_once __DIR__ . '/../includes/management_auth.php';
require_once __DIR__ . '/../includes/google_signin.php';
$db = get_db();
foreach (['users', 'parking_shifts', 'parking_sessions', 'audit_log'] as $table) {
    $db->exec("CREATE TEMPORARY TABLE mfa_template_{$table} LIKE {$table}");
    $db->exec("CREATE TEMPORARY TABLE {$table} LIKE mfa_template_{$table}");
}
$db->exec("INSERT INTO users(id,username,full_name,role,is_active) VALUES(1,'mfa-admin','MFA Admin','admin',1),(2,'mfa-supervisor','MFA Supervisor','supervisor',1),(3,'mfa-guard','MFA Guard','guard',1)");
$db->prepare('UPDATE users SET password_hash=? WHERE id IN(1,2)')->execute([password_hash('Strong Test Password 123!', PASSWORD_BCRYPT)]);
$db->prepare('UPDATE users SET pin_hash=? WHERE id=3')->execute([password_hash('618325', PASSWORD_BCRYPT)]);
$checks = [];
function mfa_check(bool $value, string $label): void { global $checks; if (!$value) throw new RuntimeException($label); $checks[] = $label; }
function mfa_reject(callable $call, string $label): void { try { $call(); } catch (LogicException|ParkingRateLimit $e) { mfa_check(true, $label); return; } throw new RuntimeException($label); }
function mfa_account(PDO $db, int $id = 1): array { return security_account($db, 'local', $id); }
function mfa_start(PDO $db, int $id): string {
    $_SERVER['REMOTE_ADDR'] = 'mfa-test-' . bin2hex(random_bytes(8));
    security_state('otp:local:' . $id, function (&$state) { $state['sent_at'] = 0; });
    security_begin_otp(mfa_account($db, $id), 'local', 'password');
    return json_decode(file_get_contents(get_config()['security']['test_mail_directory'] . '/last.json'), true)['code'];
}
ob_start();
try {
    $_SERVER['REMOTE_ADDR'] = 'mfa-test-' . bin2hex(random_bytes(8));
    $result = security_begin_otp(mfa_account($db), 'local', 'password');
    $outbox = json_decode(file_get_contents(get_config()['security']['test_mail_directory'] . '/last.json'), true);
    $code = $outbox['code']; $pending = $_SESSION['pending_auth'];
    mfa_check($result['mfa_required'] && empty($_SESSION['user_id']), 'Correct primary credentials do not grant access before the email code');
    mfa_check($outbox['to'] === ['admin@mombasamall.co.ke', 'info@mombasamall.co.ke'], 'The same code is addressed to both requested mailboxes');
    mfa_check(str_contains($outbox['html'], $code) && str_contains($outbox['plain'], $code), 'HTML and plain-text email templates contain the verification code');
    mfa_check(!array_key_exists('code', $_SESSION['pending_auth']), 'The browser session does not store the plaintext code');
    $state = security_state('otp:local:1', function (&$value) { return $value; });
    mfa_check(password_verify($code, $state['hash']) && !isset($state['code']), 'The production challenge stores a password hash, not a plaintext code');
    mfa_reject(fn() => security_verify_otp($db, '000000'), 'An incorrect email code does not establish a session');
    security_verify_otp($db, $code);
    mfa_check($_SESSION['user_id'] === 1 && $_SESSION['mfa_verified'], 'A correct code establishes an authenticated management session');
    mfa_check(!empty($_SESSION['parking_shift_id']), 'Successful two-step sign-in retains the management shift workflow');
    $_SESSION['pending_auth'] = $pending;
    mfa_reject(fn() => security_verify_otp($db, $code), 'A consumed email code cannot be replayed');
    $code = mfa_start($db, 2);
    mfa_reject(fn() => security_begin_otp(mfa_account($db, 2), 'local', 'password', true), 'Code resends have a sixty-second cooldown');
    for ($i = 0; $i < 5; $i++) mfa_reject(fn() => security_verify_otp($db, '000000'), 'Incorrect code attempt ' . ($i + 1) . ' is rejected');
    mfa_reject(fn() => security_verify_otp($db, $code), 'Five incorrect attempts invalidate the challenge even for the correct code');
    $code = mfa_start($db, 1);
    security_state('otp:local:1', function (&$state) { $state['expires'] = time() - 1; });
    mfa_reject(fn() => security_verify_otp($db, $code), 'Expired codes are rejected');
    $code = mfa_start($db, 2);
    session_regenerate_id(true);
    mfa_reject(fn() => security_verify_otp($db, $code), 'A code cannot be redeemed from a different browser session');
    $code = mfa_start($db, 1);
    $oldStamp = security_account_stamp(mfa_account($db));
    $db->prepare('UPDATE users SET password_hash=? WHERE id=1')->execute([password_hash('A Reset Password 456!', PASSWORD_BCRYPT)]);
    mfa_check(!hash_equals($oldStamp, security_account_stamp(mfa_account($db))), 'Password resets revoke every older session fingerprint');
    mfa_reject(fn() => security_begin_otp(mfa_account($db), 'local', 'password', true), 'A password reset cannot be bypassed by resending a code from an older sign-in');
    mfa_reject(fn() => security_verify_otp($db, $code), 'A credential reset invalidates an outstanding email code');
    $guard = mfa_account($db, 3); $oldStamp = security_account_stamp($guard);
    $db->prepare('UPDATE users SET pin_hash=? WHERE id=3')->execute([password_hash('729041', PASSWORD_BCRYPT)]);
    mfa_check(!hash_equals($oldStamp, security_account_stamp(mfa_account($db, 3))), 'PIN resets invalidate all existing guard sessions');
    security_validate_password('A Secure Password 123!');
    mfa_reject(fn() => security_validate_password('short'), 'Password creation and changes enforce the same minimum length');
    mfa_reject(fn() => security_validate_password(str_repeat('x', 73)), 'Passwords exceeding bcrypt’s supported length are rejected');
    $db->exec('UPDATE users SET must_change_password=1 WHERE id=2');
    $code = mfa_start($db, 2); security_verify_otp($db, $code);
    mfa_check($_SESSION['must_change_password'] === true && empty($_SESSION['parking_shift_id']), 'Temporary-password sign-in is restricted before any shift is started');
    $options = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA, 'config' => 'C:/xampp/php/extras/ssl/openssl.cnf'];
    $key = openssl_pkey_new($options); openssl_pkey_export($key, $private, null, $options); $public = openssl_pkey_get_details($key)['key'];
    $now = time(); $project = get_config()['firebase']['project_id'];
    $claims = ['iss' => 'https://securetoken.google.com/' . $project, 'aud' => $project, 'sub' => 'google-fixture-user', 'iat' => $now - 1, 'exp' => $now + 300, 'auth_time' => $now - 1, 'email' => 'mombasamall01@gmail.com', 'email_verified' => true, 'firebase' => ['sign_in_provider' => 'google.com']];
    $encode = fn(array $data) => Firebase\JWT\JWT::encode($data, $private, 'RS256', 'fixture-key');
    $identity = security_verify_google_token($encode($claims), ['fixture-key' => $public]);
    mfa_check($identity['email'] === 'mombasamall01@gmail.com', 'A correctly signed, fresh token for the approved Google account is accepted');
    foreach (['wrong audience' => ['aud' => 'another-project'], 'another mailbox' => ['email' => 'someone@example.com'], 'unverified email' => ['email_verified' => false], 'stale sign-in' => ['auth_time' => $now - 601], 'expired token' => ['exp' => $now - 10], 'custom staff token' => ['firebase' => ['sign_in_provider' => 'custom']]] as $label => $changes) {
        mfa_reject(fn() => security_verify_google_token($encode(array_replace($claims, $changes)), ['fixture-key' => $public]), 'Google verification rejects ' . $label);
    }
    mfa_check(!security_google_is_linked(mfa_account($db), 'local', $identity), 'Google sign-in cannot create or access an unlinked account');
    $oldStamp = security_account_stamp(mfa_account($db));
    security_state('profile:local:1', function (&$profile) use ($identity) { $profile['google_subject'] = $identity['subject']; $profile['google_email'] = $identity['email']; $profile['version'] = 1; });
    mfa_check(security_google_is_linked(mfa_account($db), 'local', $identity), 'Only an explicitly linked Google identity matches an existing account');
    mfa_check(!hash_equals($oldStamp, security_account_stamp(mfa_account($db))), 'Changing the Google link also signs out older sessions');
    security_state('otp:local:1', function (&$state) { $state['sent_at'] = 0; });
    $googleResult = security_begin_otp(mfa_account($db), 'local', 'google', false, null, 'mombasamall01@gmail.com');
    $googleOutbox = json_decode(file_get_contents(get_config()['security']['test_mail_directory'] . '/last.json'), true);
    mfa_check($googleResult['recipients'] === ['mombasamall01@gmail.com'], 'Google login returns assigned Google email as recipient');
    mfa_check($googleOutbox['to'] === ['mombasamall01@gmail.com'], 'Google login routes OTP exclusively to the assigned Google account');
    security_state('profile:local:2', function (&$profile) { $profile['google_email'] = 'supervisor.otp@gmail.com'; });
    security_state('otp:local:2', function (&$state) { $state['sent_at'] = 0; });
    $pwdWithGmail = security_begin_otp(mfa_account($db, 2), 'local', 'password');
    $pwdGmailOutbox = json_decode(file_get_contents(get_config()['security']['test_mail_directory'] . '/last.json'), true);
    mfa_check($pwdWithGmail['recipients'] === ['supervisor.otp@gmail.com'] && $pwdGmailOutbox['to'] === ['supervisor.otp@gmail.com'], 'Password login routes OTP directly to the account assigned Gmail when configured');
    $email = security_otp_email('123456', 'cloud', '<script>unsafe</script>');
    mfa_check(!str_contains($email['html'], '<script>') && str_contains($email['subject'], 'Cloud Management'), 'The cloud email template escapes display names and identifies the portal');
    security_state('otp:local:1', function (&$state) { $state['sent_at'] = 0; });
    try { security_begin_otp(mfa_account($db), 'local', 'password', false, function () { throw new RuntimeException('Simulated SMTP failure'); }); throw new LogicException('Delivery failure was ignored'); }
    catch (RuntimeException $e) { mfa_check(empty($_SESSION['pending_auth']) && empty($_SESSION['user_id']), 'Email delivery failure never grants access or leaves a usable pending sign-in'); }
} finally {
    ob_end_clean();
    if (session_status() === PHP_SESSION_ACTIVE) { $path = session_save_path() . DIRECTORY_SEPARATOR . 'sess_' . session_id(); session_write_close(); if (is_file($path)) unlink($path); }
    foreach ([get_config()['security']['login_rate_directory'], get_config()['security']['test_mail_directory']] as $directory) {
        if (is_dir($directory)) { foreach (glob($directory . '/*') ?: [] as $path) if (is_file($path)) unlink($path); rmdir($directory); }
    }
}
foreach ($checks as $label) echo 'PASS: ' . $label . PHP_EOL;
echo count($checks) . " management authentication checks passed.\n";
