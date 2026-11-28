<?php
declare(strict_types=1);

function security_otp_email(string $code, string $portal, string $operator): array
{
    if (!preg_match('/^[0-9]{6}$/', $code)) throw new InvalidArgumentException('Invalid verification code.');
    $escape = fn(string $value) => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $portal = $portal === 'cloud' ? 'Cloud Management' : 'Admin Portal';
    $subject = "{$portal}: your Mombasa Mall verification code";
    $plain = "MOMBASA MALL PARKING\n{$portal} sign-in verification\n\nHello {$operator},\n\nYour verification code is: {$code}\n\nThis code expires in 5 minutes and can be used once. Enter it only on the Mombasa Mall Parking sign-in page you opened. Do not forward this email or share the code.\n\nIf you did not request this sign-in, do not approve it. Contact the mall's system administrator to review your account.\n\nMombasa Mall Parking Security\n";
    $name = $escape($operator); $title = $escape($portal);
    $html = <<<HTML
<!doctype html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"></head>
<body style="margin:0;background:#edf2f7;color:#122c46;font-family:Arial,sans-serif"><table role="presentation" width="100%" cellpadding="0" cellspacing="0"><tr><td align="center" style="padding:32px 16px">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:560px;background:#fff;border:1px solid #d8e2ec;border-radius:12px"><tr><td style="padding:28px;background:#102c48;color:#fff"><div style="font-size:12px;letter-spacing:2px;font-weight:bold">MOMBASA MALL PARKING</div><h1 style="margin:12px 0 0;font-size:23px">Verify your sign-in</h1><p style="margin:8px 0 0;color:#bcd6ee">{$title}</p></td></tr>
<tr><td style="padding:28px"><p>Hello {$name},</p><p>Enter this code on the sign-in page you opened:</p><p style="padding:20px;background:#edf6ff;border:1px solid #c1def7;border-radius:8px;text-align:center;font-size:36px;font-weight:bold;letter-spacing:8px;color:#116fc7">{$code}</p><p><strong>Expires in 5 minutes · One use only</strong></p><p style="font-size:14px;line-height:1.6">Do not forward this email or share the code. If you did not request this sign-in, do not approve it. Contact the mall's system administrator to review your account.</p></td></tr><tr><td style="padding:20px 28px;border-top:1px solid #e2e8f0;color:#61758a;font-size:12px">Mombasa Mall Parking Security<br>This is an automated security email.</td></tr></table></td></tr></table></body></html>
HTML;
    return compact('subject', 'plain', 'html');
}

function security_send_otp(string $code, string $portal, string $operator, array|string|null $recipients = null): void
{
    $mail = security_otp_email($code, $portal, $operator);
    if (empty($recipients)) {
        $recipients = ['admin@mombasamall.co.ke', 'info@mombasamall.co.ke'];
    } elseif (is_string($recipients)) {
        $recipients = [$recipients];
    }
    $config = get_config();
    // CLI-only isolated tests; never an HTTP-accessible delivery bypass.
    if (PHP_SAPI === 'cli' && !empty($config['security']['test_mail_directory'])) {
        $directory = $config['security']['test_mail_directory'];
        if (!is_dir($directory)) mkdir($directory, 0700, true);
        file_put_contents($directory . '/last.json', json_encode($mail + ['to' => $recipients, 'code' => $code], JSON_THROW_ON_ERROR));
        return;
    }
    security_deliver_email($mail, $recipients);
}

function security_mailer(array $transport, array $settings): PHPMailer\PHPMailer\PHPMailer
{
    require_once __DIR__ . '/../vendor/autoload.php';
    if (empty($transport['host']) || empty($transport['username']) || empty($transport['password']) || empty($transport['from'])) throw new RuntimeException('Sender credentials are not configured.');
    $sender = new PHPMailer\PHPMailer\PHPMailer(true);
    $sender->isSMTP();
    $sender->Host = $transport['host']; $sender->Port = (int)($transport['port'] ?? 587);
    $sender->SMTPAuth = true; $sender->Timeout = 8;
    $sender->SMTPSecure = ($transport['encryption'] ?? '') === 'ssl' ? PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_SMTPS : PHPMailer\PHPMailer\PHPMailer::ENCRYPTION_STARTTLS;
    $sender->Username = $transport['username'];
    $sender->Password = strtolower($transport['host']) === 'smtp.gmail.com'
        ? preg_replace('/\s+/', '', $transport['password']) : $transport['password'];
    $sender->CharSet = 'UTF-8';
    $sender->setFrom($transport['from'], $settings['from_name'] ?? 'Mombasa Mall Parking Security');
    return $sender;
}

function security_deliver_email(array $mail, array $recipients): void
{
    $settings = is_file(__DIR__ . '/../config/mail.local.php') ? require __DIR__ . '/../config/mail.local.php' : [];
    foreach ($settings['transports'] ?? [] as $transport) {
        if (empty($transport['host']) || empty($transport['username']) || empty($transport['password']) || empty($transport['from'])) continue;
        try {
            $sender = security_mailer($transport, $settings);
            foreach ($recipients as $recipient) $sender->addAddress($recipient);
            $sender->Subject = $mail['subject']; $sender->isHTML(true); $sender->Body = $mail['html']; $sender->AltBody = $mail['plain'];
            $sender->send();
            return;
        } catch (Throwable $e) { error_log('SECURITY EMAIL: configured SMTP transport failed.'); }
    }
    throw new RuntimeException('Verification email could not be sent. Contact the system administrator; access has not been granted.');
}
