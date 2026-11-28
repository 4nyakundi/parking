<?php
declare(strict_types=1);
require_once __DIR__ . '/security.php';

function security_directory(): string
{
    return get_config()['security']['login_rate_directory'] ?? __DIR__ . '/../storage/security';
}

/** One lock guards each profile/challenge through a complete read/modify/write. */
function security_state(string $key, callable $mutate): mixed
{
    $directory = security_directory();
    if (!is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) throw new RuntimeException('Security storage is unavailable.');
    $handle = @fopen($directory . '/' . hash('sha256', $key) . '.state', 'c+');
    if (!$handle) throw new RuntimeException('Security storage is unavailable.');
    try {
        if (!flock($handle, LOCK_EX)) throw new RuntimeException('Security storage is unavailable.');
        $raw = stream_get_contents($handle);
        $state = $raw === '' ? [] : json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $result = $mutate($state);
        $encoded = json_encode($state, JSON_THROW_ON_ERROR);
        rewind($handle);
        if (!ftruncate($handle, 0) || fwrite($handle, $encoded) !== strlen($encoded) || !fflush($handle)) throw new RuntimeException('Security state could not be saved.');
        return $result;
    } finally { flock($handle, LOCK_UN); fclose($handle); }
}

function security_profile(string $context, int $id): array
{
    return security_state("profile:{$context}:{$id}", function (&$state) { return $state; });
}

/** Changing a stored credential hash immediately invalidates every older session. */
function security_account_stamp(array $account, string $context = 'local'): string
{
    $profile = security_profile($context, (int)$account['id']);
    return hash('sha256', json_encode([
        $context, (int)$account['id'], $account['username'] ?? '', $account['role'],
        $account['password_hash'] ?? null, $account['pin_hash'] ?? null, (bool)$account['is_active'],
        (bool)($account['must_change_password'] ?? false), (int)($profile['version'] ?? 0),
    ], JSON_THROW_ON_ERROR));
}

function security_must_change_password(array $account, string $context): bool
{
    if ($context === 'local' && $account['role'] === 'guard') return false;
    return !empty($account['must_change_password']) || !empty(security_profile($context, (int)$account['id'])['must_change_password']);
}

function security_validate_password(string $password): void
{
    if (mb_strlen($password) < 12 || strlen($password) > 72) throw new InvalidArgumentException('Use a password with at least 12 characters and no more than 72 bytes.');
}

function security_ensure_google_column(PDO $db, string $context): bool
{
    static $checked = [];
    $table = $context === 'cloud' ? 'cloud_users' : 'users';
    if (isset($checked[$table])) return $checked[$table];
    try {
        $hasCol = (bool)$db->query("SHOW COLUMNS FROM {$table} LIKE 'google_email'")->fetch();
        if (!$hasCol) {
            $after = $context === 'cloud' ? 'role' : 'phone';
            $db->exec("ALTER TABLE {$table} ADD COLUMN `google_email` VARCHAR(150) NULL DEFAULT NULL AFTER `{$after}`");
            $hasCol = true;
        }
        return $checked[$table] = $hasCol;
    } catch (Throwable) {
        return $checked[$table] = false;
    }
}

function security_find_account_by_google_email(PDO $db, string $context, string $email): ?array
{
    $table = $context === 'cloud' ? 'cloud_users' : 'users';
    $normalized = strtolower(trim($email));
    if ($normalized === '') return null;
    security_ensure_google_column($db, $context);
    try {
        $stmt = $db->prepare("SELECT * FROM {$table} WHERE LOWER(google_email) = ? AND is_active = 1 LIMIT 1");
        $stmt->execute([$normalized]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return $row;
    } catch (Throwable) {}

    // Fallback: check profile state storage
    try {
        $stmt = $db->query("SELECT * FROM {$table} WHERE is_active = 1");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $p = security_profile($context, (int)$row['id']);
            if (strtolower(trim((string)($p['google_email'] ?? ''))) === $normalized) {
                return $row;
            }
        }
    } catch (Throwable) {}

    // If mombasamall01@gmail.com, default to active admin/management if no specific account matched
    if ($normalized === 'mombasamall01@gmail.com') {
        try {
            $q = $db->query("SELECT * FROM {$table} WHERE is_active = 1 AND (role = 'admin' OR role = 'management') ORDER BY id ASC LIMIT 1");
            return $q->fetch(PDO::FETCH_ASSOC) ?: null;
        } catch (Throwable) {}
    }
    return null;
}

function security_account(PDO $db, string $context, int $id): ?array
{
    $table = $context === 'cloud' ? 'cloud_users' : 'users';
    $q = $db->prepare("SELECT * FROM {$table} WHERE id=?");
    $q->execute([$id]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: null;
}
