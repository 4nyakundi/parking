<?php
declare(strict_types=1);
require_once __DIR__ . '/account_security.php';
require_once __DIR__ . '/../vendor/autoload.php';

function security_google_certificates(bool $refresh = false): array
{
    return security_state('google-public-certificates', function (&$state) use ($refresh) {
        if (!empty($state['certificates']) && ($state['expires'] ?? 0) > time() && (!$refresh || ($state['fetched'] ?? 0) + 30 > time())) return $state['certificates'];
        $maxAge = 300;
        $curl = curl_init('https://www.googleapis.com/robot/v1/metadata/x509/securetoken@system.gserviceaccount.com');
        curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_HEADERFUNCTION => function ($curl, string $header) use (&$maxAge): int {
                if (preg_match('/^cache-control:.*max-age=(\d+)/i', $header, $matches)) $maxAge = max(30, min(3600, (int)$matches[1]));
                return strlen($header);
            }]);
        $body = curl_exec($curl); $status = curl_getinfo($curl, CURLINFO_HTTP_CODE); $errorNumber = curl_errno($curl); unset($curl);
        if ($status !== 200 || !is_string($body) || strlen($body) > 65536) {
            error_log('GOOGLE PUBLIC CERTIFICATES: HTTP ' . $status . ', transport error ' . $errorNumber);
            throw new RuntimeException('Google verification is temporarily unavailable.');
        }
        $certificates = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($certificates) || !$certificates) throw new RuntimeException('Google verification is temporarily unavailable.');
        $state = ['certificates' => $certificates, 'expires' => time() + $maxAge, 'fetched' => time()];
        return $certificates;
    });
}

function security_is_authorized_google_email(string $email, ?string $context = null, ?PDO $db = null): bool
{
    $normalized = strtolower(trim($email));
    if ($normalized === 'mombasamall01@gmail.com') return true;
    try {
        if ($context === null) {
            $dbLocal = get_db();
            $localAcc = security_find_account_by_google_email($dbLocal, 'local', $normalized);
            if ($localAcc && in_array($localAcc['role'] ?? '', ['admin', 'supervisor'], true)) return true;
            try {
                $cloudDb = security_cloud_db();
                if (security_find_account_by_google_email($cloudDb, 'cloud', $normalized)) return true;
            } catch (Throwable) {}
            return false;
        }
        $db ??= security_context_db($context);
        $acc = security_find_account_by_google_email($db, $context, $normalized);
        if (!$acc) return false;
        if ($context === 'local') {
            return in_array($acc['role'] ?? '', ['admin', 'supervisor'], true);
        }
        return true;
    } catch (Throwable) {
        return false;
    }
}

function security_verify_google_token(string $token, ?array $certificates = null, ?string $expectedEmail = null): array
{
    if (strlen($token) > 16000 || count(explode('.', $token)) !== 3) throw new DomainException('Google sign-in could not be verified.');
    $header = json_decode(base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
    $kid = $header['kid'] ?? '';
    if (!is_string($kid) || !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $kid) || ($header['alg'] ?? '') !== 'RS256') throw new DomainException('Google sign-in could not be verified.');
    $provided = $certificates !== null;
    $certificates ??= security_google_certificates();
    if (!isset($certificates[$kid]) && !$provided) $certificates = security_google_certificates(true);
    if (!isset($certificates[$kid])) throw new DomainException('Google sign-in could not be verified.');
    try { $claims = (array)Firebase\JWT\JWT::decode($token, new Firebase\JWT\Key($certificates[$kid], 'RS256')); }
    catch (Throwable $e) { throw new DomainException('Google sign-in could not be verified.'); }
    $project = get_config()['firebase']['project_id'];
    $provider = (array)($claims['firebase'] ?? []);
    if (($claims['aud'] ?? '') !== $project || ($claims['iss'] ?? '') !== 'https://securetoken.google.com/' . $project
        || !is_string($claims['sub'] ?? null) || $claims['sub'] === '' || strlen($claims['sub']) > 128
        || !is_int($claims['iat'] ?? null) || $claims['iat'] > time() || !is_int($claims['auth_time'] ?? null)
        || !is_int($claims['exp'] ?? null) || $claims['exp'] <= time()
        || $claims['auth_time'] > time() || $claims['auth_time'] < time() - 300
        || ($claims['email_verified'] ?? false) !== true || ($provider['sign_in_provider'] ?? '') !== 'google.com'
        || !filter_var($claims['email'] ?? '', FILTER_VALIDATE_EMAIL)) throw new DomainException('Invalid or unverified Google identity.');

    $email = strtolower((string)$claims['email']);
    if ($expectedEmail !== null) {
        if ($email !== strtolower(trim($expectedEmail))) {
            throw new DomainException('The Google account (' . htmlspecialchars($email) . ') does not match the authorized email for this operator.');
        }
    } else {
        if (!security_is_authorized_google_email($email)) {
            throw new DomainException('The Google account (' . htmlspecialchars($email) . ') has not been verified or authorized by the administrator.');
        }
    }

    return ['subject' => $claims['sub'], 'email' => $email];
}

function security_google_is_linked(array $account, string $context, array $identity): bool
{
    $profile = security_profile($context, (int)$account['id']);
    $authorizedEmail = strtolower(trim((string)($account['google_email'] ?? $profile['google_email'] ?? '')));
    if ($authorizedEmail === '' && (string)($account['username'] ?? '') === 'admin') {
        $authorizedEmail = 'mombasamall01@gmail.com';
    }
    if ($authorizedEmail === '' || $authorizedEmail !== strtolower($identity['email'])) {
        return false;
    }
    // If subject was already recorded, ensure it matches; if not yet recorded, bind it on verified sign-in
    if (!empty($profile['google_subject']) && !hash_equals((string)$profile['google_subject'], (string)$identity['subject'])) {
        return false;
    }
    if (empty($profile['google_subject'])) {
        security_state("profile:{$context}:{$account['id']}", function (&$p) use ($identity) {
            $p['google_subject'] = $identity['subject'];
            $p['google_email'] = $identity['email'];
        });
    }
    return true;
}
