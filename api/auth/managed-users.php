<?php
/**
 * Mombasa Mall Basement Parking — Account Security Managed Users API
 *
 * Allows administrators (on Facility Account Security) and cloud managers
 * (on Cloud Account Security) to create, edit, assign Gmail/OTP addresses,
 * reset passwords, and activate/deactivate Cloud and Management accounts.
 */
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/management_auth.php';
require_once __DIR__ . '/../../includes/admin_actions.php';
require_once __DIR__ . '/../../includes/cloud_sync_service.php';

$raw = file_get_contents('php://input');
$input = json_decode($raw ?: 'null', true);
if (!is_array($input)) {
    $input = $_POST;
}

$callerContext = (($_GET['context'] ?? ($input['context'] ?? 'local')) === 'cloud') ? 'cloud' : 'local';
$action = (string)($_GET['action'] ?? ($input['action'] ?? 'list'));

if ($callerContext === 'cloud') {
    $currUser = security_require_cloud(true, false);
    $cloudAcc = security_account(security_cloud_db(), 'cloud', (int)$currUser['id']) ?: $currUser;
    if (!security_is_system_admin($cloudAcc, 'cloud')) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Only the System Administrator can authorize emails and grant Admin, Supervisor, or Cloud Panel permissions.']);
        exit;
    }
} else {
    $currUser = require_role(['admin'], true);
}

admin_require_mutation($action, ['save', 'toggle_active']);
session_write_close();

// System Administrator is the sole authority for granting Admin, Supervisor, and Cloud Panel permissions.
$allowedScopes = ['cloud', 'local'];

function managed_users_fetch_scope(string $scope): array
{
    $db = security_context_db($scope);
    security_ensure_google_column($db, $scope);

    if ($scope === 'cloud') {
        $stmt = $db->query('
            SELECT id, username, full_name, role, google_email, is_active, must_change_password, created_at
            FROM cloud_users
            ORDER BY role = "management" DESC, id ASC
        ');
    } else {
        $stmt = $db->query('
            SELECT id, username, full_name, role, google_email, is_active, must_change_password, last_login_at, created_at
            FROM users
            WHERE role IN ("admin", "supervisor")
            ORDER BY role = "admin" DESC, id ASC
        ');
    }

    $items = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $profile = security_profile($scope, (int)$row['id']);
        $email = strtolower(trim((string)($row['google_email'] ?? $profile['google_email'] ?? '')));
        $items[] = [
            'id'                   => (int)$row['id'],
            'account_scope'        => $scope,
            'username'             => (string)($row['username'] ?? ''),
            'full_name'            => (string)$row['full_name'],
            'role'                 => (string)$row['role'],
            'google_email'         => $email,
            'google_linked'        => !empty($profile['google_subject']),
            'is_active'            => (bool)$row['is_active'],
            'must_change_password' => (bool)$row['must_change_password'],
            'last_login_at'        => $row['last_login_at'] ?? null,
            'created_at'           => $row['created_at'] ?? null,
        ];
    }
    return $items;
}

try {
    // -------------------------------------------------------------
    // ACTION: LIST MANAGED CLOUD & MANAGEMENT ACCOUNTS
    // -------------------------------------------------------------
    if ($action === 'list') {
        $cloudUsers = managed_users_fetch_scope('cloud');
        $localUsers = in_array('local', $allowedScopes, true) ? managed_users_fetch_scope('local') : [];
        echo json_encode([
            'ok'             => true,
            'allowed_scopes' => $allowedScopes,
            'cloud_users'    => $cloudUsers,
            'local_users'    => $localUsers,
        ]);
        exit;
    }

    $scope = (($input['account_scope'] ?? 'cloud') === 'local') ? 'local' : 'cloud';
    if (!in_array($scope, $allowedScopes, true)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'You are not authorized to manage accounts in this portal scope.']);
        exit;
    }

    $db = security_context_db($scope);
    security_ensure_google_column($db, $scope);
    $table = $scope === 'cloud' ? 'cloud_users' : 'users';

    // -------------------------------------------------------------
    // ACTION: CREATE OR UPDATE USER
    // -------------------------------------------------------------
    if ($action === 'save') {
        $targetId    = (int)($input['id'] ?? 0);
        $fullName    = trim((string)($input['full_name'] ?? ''));
        $username    = trim((string)($input['username'] ?? ''));
        $role        = trim((string)($input['role'] ?? ($scope === 'cloud' ? 'executive' : 'supervisor')));
        $googleEmail = strtolower(trim((string)($input['google_email'] ?? '')));
        $password    = (string)($input['password'] ?? '');
        $mustChange  = array_key_exists('must_change_password', $input) ? !empty($input['must_change_password']) : true;

        if ($fullName === '' || mb_strlen($fullName) > 100) {
            throw new InvalidArgumentException('Full name is required (max 100 characters).');
        }
        if ($username === '' || mb_strlen($username) < 2 || mb_strlen($username) > 50) {
            throw new InvalidArgumentException('Username must be between 2 and 50 characters.');
        }

        $validRoles = $scope === 'cloud' ? ['management', 'executive'] : ['admin', 'supervisor'];
        if (!in_array($role, $validRoles, true)) {
            throw new InvalidArgumentException('Invalid role selected for this portal.');
        }

        if ($googleEmail !== '' && !filter_var($googleEmail, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Enter a valid Gmail or Google email address.');
        }

        $target = null;
        if ($targetId > 0) {
            $stmt = $db->prepare("SELECT * FROM {$table} WHERE id = ? LIMIT 1");
            $stmt->execute([$targetId]);
            $target = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                throw new InvalidArgumentException('Account not found.');
            }
            if ($scope === 'local' && !in_array($target['role'], ['admin', 'supervisor'], true)) {
                throw new InvalidArgumentException('Use the main Users & Guards panel to manage guard accounts.');
            }
            if ($scope === $callerContext && $targetId === (int)$currUser['id'] && $role !== $target['role']) {
                throw new InvalidArgumentException('Ask another administrator to change your own role.');
            }
        } else {
            if ($password === '') {
                throw new InvalidArgumentException('An initial password (12+ characters) is required for a new user.');
            }
        }

        if ($password !== '') {
            security_validate_password($password);
        }

        // Check username uniqueness
        $uCheck = $db->prepare("SELECT id FROM {$table} WHERE LOWER(username) = LOWER(?) AND id != ? LIMIT 1");
        $uCheck->execute([$username, $targetId]);
        if ($uCheck->fetchColumn()) {
            throw new InvalidArgumentException('That username is already assigned to another account.');
        }

        // Check Google email uniqueness within the same scope
        if ($googleEmail !== '') {
            $gCheck = $db->prepare("SELECT id, username, full_name FROM {$table} WHERE LOWER(google_email) = ? AND id != ? LIMIT 1");
            $gCheck->execute([$googleEmail, $targetId]);
            $existingGoogle = $gCheck->fetch(PDO::FETCH_ASSOC);
            if ($existingGoogle) {
                throw new InvalidArgumentException('That Gmail address is already assigned to ' . ($existingGoogle['username'] ?: $existingGoogle['full_name']) . '.');
            }
        }

        $db->beginTransaction();

        if ($targetId > 0) {
            $upd = $db->prepare("UPDATE {$table} SET username = ?, full_name = ?, role = ?, google_email = ? WHERE id = ?");
            $upd->execute([$username, $fullName, $role, $googleEmail ?: null, $targetId]);

            if ($password !== '') {
                $hash = password_hash($password, PASSWORD_BCRYPT);
                $db->prepare("UPDATE {$table} SET password_hash = ?, must_change_password = ? WHERE id = ?")
                    ->execute([$hash, $mustChange ? 1 : 0, $targetId]);
            }

            security_state("profile:{$scope}:{$targetId}", function (&$profile) use ($googleEmail, $target, $role, $username, $password, $mustChange) {
                $changed = $password !== '' || $target['role'] !== $role || (string)$target['username'] !== $username;
                $oldEmail = strtolower(trim((string)($target['google_email'] ?? $profile['google_email'] ?? '')));
                if ($oldEmail !== $googleEmail) {
                    $profile['google_email'] = $googleEmail ?: null;
                    $profile['google_subject'] = null; // Rebind cleanly on next verified Google sign-in
                    $changed = true;
                }
                if ($password !== '') {
                    $profile['must_change_password'] = $mustChange;
                }
                if ($changed) {
                    $profile['version'] = (int)($profile['version'] ?? 0) + 1;
                }
            });

            $db->commit();
            CloudSyncService::notifyUrgentSync('managed_user_updated');
            security_auth_event($scope, $targetId, 'MANAGED_USER_UPDATED');
            echo json_encode([
                'ok'      => true,
                'id'      => $targetId,
                'message' => 'Account updated. Login credentials and OTP delivery email are active immediately.',
            ]);
            exit;
        }

        // Create new account
        $hash = password_hash($password, PASSWORD_BCRYPT);
        if ($scope === 'cloud') {
            $ins = $db->prepare('
                INSERT INTO cloud_users (username, password_hash, full_name, role, google_email, is_active, must_change_password, created_at)
                VALUES (?, ?, ?, ?, ?, 1, ?, NOW())
            ');
            $ins->execute([$username, $hash, $fullName, $role, $googleEmail ?: null, $mustChange ? 1 : 0]);
        } else {
            $ins = $db->prepare('
                INSERT INTO users (username, full_name, role, password_hash, google_email, is_active, must_change_password, created_at)
                VALUES (?, ?, ?, ?, ?, 1, ?, NOW())
            ');
            $ins->execute([$username, $fullName, $role, $hash, $googleEmail ?: null, $mustChange ? 1 : 0]);
        }
        $newId = (int)$db->lastInsertId();

        security_state("profile:{$scope}:{$newId}", function (&$profile) use ($googleEmail, $mustChange) {
            $profile['google_email'] = $googleEmail ?: null;
            $profile['google_subject'] = null;
            $profile['must_change_password'] = $mustChange;
            $profile['version'] = 1;
        });

        $db->commit();
        CloudSyncService::notifyUrgentSync('managed_user_created');
        security_auth_event($scope, $newId, 'MANAGED_USER_CREATED');

        $otpNote = $googleEmail !== ''
            ? " Google Sign-In and OTP verification codes will route directly to {$googleEmail}."
            : ' OTP codes will route to the default mall security mailboxes until a Gmail is assigned.';

        echo json_encode([
            'ok'      => true,
            'id'      => $newId,
            'message' => "Account '{$username}' created successfully.{$otpNote}",
        ]);
        exit;
    }

    // -------------------------------------------------------------
    // ACTION: ACTIVATE / DEACTIVATE USER
    // -------------------------------------------------------------
    if ($action === 'toggle_active') {
        $targetId = (int)($input['id'] ?? 0);
        if ($targetId <= 0) {
            throw new InvalidArgumentException('Invalid account ID.');
        }
        if ($scope === $callerContext && $targetId === (int)$currUser['id']) {
            throw new InvalidArgumentException('You cannot disable your own currently active account.');
        }

        $db->beginTransaction();
        $stmt = $db->prepare("SELECT id, username, role, is_active FROM {$table} WHERE id = ? FOR UPDATE");
        $stmt->execute([$targetId]);
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            throw new InvalidArgumentException('Account not found.');
        }
        if ($scope === 'local' && !in_array($target['role'], ['admin', 'supervisor'], true)) {
            throw new InvalidArgumentException('Use Users & Guards in Admin Dashboard for guard accounts.');
        }

        $newActive = $target['is_active'] ? 0 : 1;
        $db->prepare("UPDATE {$table} SET is_active = ? WHERE id = ?")->execute([$newActive, $targetId]);
        security_state("profile:{$scope}:{$targetId}", function (&$profile) {
            $profile['version'] = (int)($profile['version'] ?? 0) + 1;
        });
        $db->commit();
        CloudSyncService::notifyUrgentSync('managed_user_toggled');

        security_auth_event($scope, $targetId, $newActive ? 'MANAGED_USER_REACTIVATED' : 'MANAGED_USER_DEACTIVATED');
        echo json_encode([
            'ok'        => true,
            'is_active' => (bool)$newActive,
            'message'   => $newActive
                ? "Account '{$target['username']}' reactivated."
                : "Account '{$target['username']}' disabled and existing sessions revoked.",
        ]);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action requested.']);
} catch (Throwable $e) {
    if (isset($db) && $db instanceof PDO && $db->inTransaction()) {
        $db->rollBack();
    }
    $clientErr = $e instanceof InvalidArgumentException || $e instanceof DomainException;
    http_response_code($clientErr ? 422 : 500);
    error_log('MANAGED USERS API ERROR: ' . $e->getMessage());
    echo json_encode([
        'ok'    => false,
        'error' => $clientErr ? $e->getMessage() : 'Could not complete the account operation. Please retry.',
    ]);
}
