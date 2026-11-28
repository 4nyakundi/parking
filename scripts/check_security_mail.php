<?php
/** Verify private SMTP credentials without exposing them; optionally send a marked test. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit; }
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../includes/security_mail.php';
$settings = is_file(__DIR__ . '/../config/mail.local.php') ? require __DIR__ . '/../config/mail.local.php' : [];
$connected = false;
foreach ($settings['transports'] ?? [] as $index => $transport) {
    $label = $index === 0 ? 'Mall mail server' : 'Gmail backup';
    if (empty($transport['password'])) { echo $label . ": private password is not configured.\n"; continue; }
    try {
        $mailer = security_mailer($transport, $settings);
        $mailer->smtpConnect();
        $mailer->smtpClose();
        echo $label . ": encrypted connection and authentication succeeded.\n";
        $connected = true;
    } catch (Throwable $e) {
        echo $label . ": encrypted connection or authentication failed. Private credentials were not displayed.\n";
    }
}
if (!$connected) exit(1);
if (in_array('--send-test', $argv, true)) {
    $mail = security_otp_email('123456', 'local', 'Mail setup test');
    $mail['subject'] = '[TEST] Mombasa Mall Parking security email';
    $mail['plain'] = "DELIVERY TEST ONLY. This sample code cannot grant access.\n\n" . $mail['plain'];
    $mail['html'] = str_replace('<p>Hello ', '<p><strong>DELIVERY TEST ONLY — this sample code cannot grant access.</strong></p><p>Hello ', $mail['html']);
    try {
        security_deliver_email($mail, ['admin@mombasamall.co.ke', 'info@mombasamall.co.ke']);
        echo "Marked test email accepted by the mail server for both requested recipients.\n";
    } catch (Throwable $e) { fwrite(STDERR, "Test delivery failed. Check the private sender configuration.\n"); exit(1); }
}
