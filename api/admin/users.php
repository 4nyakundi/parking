<?php
/**
 * Mombasa Mall Basement Parking - User & Security Guard Management API
 * Administrators manage all accounts; supervisors manage guards only.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/parking_operations.php';
require_once __DIR__ . '/../../includes/phone_helper.php';
require_once __DIR__ . '/../../includes/security.php';
require_once __DIR__ . '/../../includes/account_security.php';
require_once __DIR__ . '/../../includes/cloud_sync_service.php';

$currUser = require_role(['supervisor', 'admin'], true);

$raw = file_get_contents('php://input');
$input = json_decode($raw, true) ?? $_POST;
$action = $_GET['action'] ?? ($input['action'] ?? 'list');
require_once __DIR__ . '/../../includes/admin_actions.php';
admin_require_mutation($action, ['save', 'toggle_active']);
session_write_close();

try {
    $db = get_db();

    // 1. LIST USERS
    if ($action === 'list') {
        $hasGoogleCol = security_ensure_google_column($db, 'local');
        $colSelect = $hasGoogleCol ? ', google_email' : '';
        $stmt = $db->query("
            SELECT id, username, full_name, role, phone, is_active, last_login_at, created_at,
                   (pin_hash IS NOT NULL) AS has_pin,
                   (password_hash IS NOT NULL) AS has_password
                   {$colSelect}
            FROM users
            ORDER BY role = \"admin\" DESC, role = \"supervisor\" DESC, id ASC
        ");
        $rows = $stmt->fetchAll();

        $activeShifts = [];
        try {
            $shiftRows = $db->query("SELECT guard_id FROM parking_shifts WHERE ended_at IS NULL")->fetchAll();
            foreach ($shiftRows as $sr) $activeShifts[(int)$sr['guard_id']] = true;
        } catch (Throwable) {}

        $users = [];
        foreach ($rows as $r) {
            $profile = security_profile('local', (int)$r['id']);
            $gEmail = (string)($r['google_email'] ?? $profile['google_email'] ?? '');
            $users[] = [
                'id'            => (int)$r['id'],
                'username'      => $r['username'],
                'full_name'     => $r['full_name'],
                'role'          => $r['role'],
                'phone'         => $r['phone'] ? PhoneHelper::formatDisplay($r['phone']) : '',
                'raw_phone'     => $r['phone'],
                'google_email'  => $gEmail,
                'is_active'     => (bool)$r['is_active'],
                'has_pin'       => (bool)$r['has_pin'],
                'has_password'  => (bool)$r['has_password'],
                'on_duty'       => !empty($activeShifts[(int)$r['id']]),
                'last_login_at' => $r['last_login_at'],
                'created_at'    => $r['created_at'],
            ];
        }

        echo json_encode(['ok' => true, 'data' => $users]);
        exit;
    }

    // 2. CREATE / UPDATE USER (supervisors are restricted to guard accounts)
    if ($action === 'save') {

        $userId   = (int)($input['id'] ?? 0);
        $username = trim((string)($input['username'] ?? ''));
        $fullName = trim((string)($input['full_name'] ?? ''));
        $role     = trim((string)($input['role'] ?? 'guard'));
        $phone    = trim((string)($input['phone'] ?? ''));
        $pin      = trim((string)($input['pin'] ?? ''));
        $password = (string)($input['password'] ?? '');
        $googleEmail = strtolower(trim((string)($input['google_email'] ?? '')));

        $hasGoogleCol = security_ensure_google_column($db, 'local');
        $db->beginTransaction();
        $pinAccounts = security_lock_pin_accounts($db);
        $target = null;
        if ($userId > 0) {
            $q=$db->prepare('SELECT * FROM users WHERE id=?'); $q->execute([$userId]); $target=$q->fetch();
            if (!$target) throw new InvalidArgumentException('Account not found.');
        }
        if ($currUser['role'] !== 'admin' && ($role !== 'guard' || ($target && $target['role'] !== 'guard'))) {
            http_response_code(403); echo json_encode(['ok'=>false,'error'=>'Supervisors can manage guard accounts only.']); exit;
        }
        if ($currUser['role'] !== 'admin' && $googleEmail !== '') {
            http_response_code(403); echo json_encode(['ok'=>false,'error'=>'Only the System Administrator can authorize and assign Google Sign-In emails.']); exit;
        }
        if ($role === 'guard') {
            // Guard accounts use local station PIN only — never Google Sign-In
            $googleEmail = '';
        }
        if (mb_strlen($fullName)>100 || mb_strlen($username)>50) throw new InvalidArgumentException('Name or username is too long.');
        if ($phone!=='' && !PhoneHelper::validate(PhoneHelper::normalize($phone))) throw new InvalidArgumentException('Enter a valid Kenyan phone number.');
        if ($googleEmail!=='' && !filter_var($googleEmail, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Enter a valid Google email address.');
        if ($googleEmail!=='') {
            $existingGoogle = security_find_account_by_google_email($db, 'local', $googleEmail);
            if ($existingGoogle && (int)$existingGoogle['id'] !== $userId) {
                throw new InvalidArgumentException('This Google account is already authorized for another user (' . ($existingGoogle['username'] ?: $existingGoogle['full_name']) . ').');
            }
        }
        if ($role==='guard' && $pin==='' && (!$target || empty($target['pin_hash']))) throw new InvalidArgumentException('A guard requires a PIN.');
        if ($role!=='guard' && ($username==='' || ($password==='' && (!$target || empty($target['password_hash']))))) throw new InvalidArgumentException('Management accounts require a username and password.');
        if ($pin!=='') {
            security_require_unique_pin($pinAccounts, $pin, $userId);
        }
        if (empty($fullName)) {
            echo json_encode(['ok' => false, 'error' => 'Full Name is required.']);
            exit;
        }

        if (!in_array($role,['guard','supervisor','admin'],true)) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Invalid account role.']); exit; }
        if ($userId===$currUser['id'] && $role!==$currUser['role']) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Ask another administrator to change your role.']); exit; }
        if ($pin!=='' && !preg_match('/^[0-9]{4,6}$/',$pin)) { http_response_code(400); echo json_encode(['ok'=>false,'error'=>'Use a PIN with 4 to 6 digits.']); exit; }
        if ($password!=='') security_validate_password($password);
        if ($password!=='' && $role==='guard') throw new InvalidArgumentException('Guard accounts use PINs. Leave the password field blank.');
        $normPhone = !empty($phone) ? PhoneHelper::normalize($phone) : null;

        if ($userId > 0) {
            // Update Existing User
            $updSql = 'UPDATE users SET full_name = :name, username = :username, role = :role, phone = :phone WHERE id = :id';
            $db->prepare($updSql)->execute([
                ':name' => $fullName, ':username'=>$username ?: null,
                ':role'  => $role,
                ':phone' => $normPhone,
                ':id'    => $userId,
            ]);

            if ($hasGoogleCol) {
                $db->prepare('UPDATE users SET google_email = ? WHERE id = ?')->execute([$googleEmail ?: null, $userId]);
            }

            // Optional PIN reset
            if (!empty($pin)) {
                $pinHash = password_hash($pin, PASSWORD_BCRYPT);
                $db->prepare('UPDATE users SET pin_hash = ? WHERE id = ?')->execute([$pinHash, $userId]);
            }

            // Optional Password reset
            if (!empty($password)) {
                $pwdHash = password_hash($password, PASSWORD_BCRYPT);
                $db->prepare('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?')->execute([$pwdHash, $userId]);
            }
            security_state('profile:local:' . $userId, function (&$profile) use ($googleEmail, $target, $role, $username) {
                $changed = false;
                if ($target['role'] !== $role || (string)$target['username'] !== $username) $changed = true;
                if (($profile['google_email'] ?? '') !== $googleEmail) {
                    $profile['google_email'] = $googleEmail ?: null;
                    $profile['google_subject'] = null; // Rebind on next verified sign-in
                    $changed = true;
                }
                if ($changed) $profile['version'] = (int)($profile['version'] ?? 0) + 1;
            });

            operation_audit($db,$currUser, 'UPDATE_USER', 'users', (string)$userId, [
                'name' => $fullName,
                'role' => $role,
                'phone' => $normPhone,
                'username' => $username,
                'google_email' => $googleEmail,
                'pin_changed' => $pin!=='',
                'password_changed' => $password!=='',
            ]);

            $db->commit();
            CloudSyncService::notifyUrgentSync('admin_user_updated');
            echo json_encode(['ok' => true, 'message' => 'User updated successfully.']);
            exit;
        } else {
            // Create New User
            $pinHash = !empty($pin) ? password_hash($pin, PASSWORD_BCRYPT) : null;
            $pwdHash = !empty($password) ? password_hash($password, PASSWORD_BCRYPT) : null;

            if ($hasGoogleCol) {
                $ins = $db->prepare('
                    INSERT INTO users (username, full_name, role, pin_hash, password_hash, phone, google_email, is_active, must_change_password, created_at)
                    VALUES (:user, :name, :role, :pin, :pwd, :phone, :g_email, 1, :must_change, NOW())
                ');
                $ins->execute([
                    ':user'    => $username ?: null,
                    ':name'    => $fullName,
                    ':role'    => $role,
                    ':pin'     => $pinHash,
                    ':pwd'     => $pwdHash,
                    ':phone'   => $normPhone,
                    ':g_email' => $googleEmail ?: null,
                    ':must_change' => $password !== '' ? 1 : 0,
                ]);
            } else {
                $ins = $db->prepare('
                    INSERT INTO users (username, full_name, role, pin_hash, password_hash, phone, is_active, must_change_password, created_at)
                    VALUES (:user, :name, :role, :pin, :pwd, :phone, 1, :must_change, NOW())
                ');
                $ins->execute([
                    ':user'  => $username ?: null,
                    ':name'  => $fullName,
                    ':role'  => $role,
                    ':pin'   => $pinHash,
                    ':pwd'   => $pwdHash,
                    ':phone' => $normPhone,
                    ':must_change' => $password !== '' ? 1 : 0,
                ]);
            }
            $newId = (int)$db->lastInsertId();

            if ($googleEmail !== '') {
                security_state('profile:local:' . $newId, function (&$profile) use ($googleEmail) {
                    $profile['google_email'] = $googleEmail;
                    $profile['google_subject'] = null;
                    $profile['version'] = 1;
                });
            }

            operation_audit($db,$currUser, 'CREATE_USER', 'users', (string)$newId, [
                'name' => $fullName,
                'role' => $role,
                'phone' => $normPhone,
                'username' => $username,
                'google_email' => $googleEmail,
                'pin_changed' => $pin!=='',
                'password_changed' => $password!=='',
            ]);

            $db->commit();
            CloudSyncService::notifyUrgentSync('admin_user_created');
            echo json_encode(['ok' => true, 'message' => 'User created successfully.']);
            exit;
        }
    }

    // 3. TOGGLE ACTIVE (Deactivate / Reactivate, never delete)
    if ($action === 'toggle_active') {
        $targetId = (int)($input['id'] ?? 0);
        if ($targetId === $currUser['id']) {
            echo json_encode(['ok' => false, 'error' => 'You cannot deactivate your own account.']);
            exit;
        }

        $db->beginTransaction();
        $stmt = $db->prepare('SELECT id, role, is_active, full_name FROM users WHERE id = ? FOR UPDATE');
        $stmt->execute([$targetId]);
        $target = $stmt->fetch();

        if ($target && $currUser['role']!=='admin' && $target['role']!=='guard') { http_response_code(403); echo json_encode(['ok'=>false,'error'=>'Supervisors can manage guard accounts only.']); exit; }
        if ($target) {
            $newActive = $target['is_active'] ? 0 : 1;
            $db->prepare('UPDATE users SET is_active = ? WHERE id = ?')->execute([$newActive, $targetId]);
            security_state('profile:local:' . $targetId, function (&$profile) { $profile['version'] = (int)($profile['version'] ?? 0) + 1; });

            operation_audit($db,$currUser,'TOGGLE_USER_ACTIVE','users',(string)$targetId,['was_active'=>(bool)$target['is_active'],'is_active'=>(bool)$newActive]);
            $db->commit();
            CloudSyncService::notifyUrgentSync('admin_user_toggled');

            echo json_encode(['ok' => true, 'message' => 'User active status updated.']);
            exit;
        }
        throw new InvalidArgumentException('Account not found.');
    }

    echo json_encode(['ok' => false, 'error' => 'Unknown action.']);
} catch (Throwable $e) {
    if ($db->inTransaction()) $db->rollBack();
    http_response_code($e instanceof InvalidArgumentException ? 422 : 500);
    error_log('USERS MANAGEMENT ERROR: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => $e instanceof InvalidArgumentException ? $e->getMessage() : 'Could not save the account. Check whether the username is already assigned.']);
}
