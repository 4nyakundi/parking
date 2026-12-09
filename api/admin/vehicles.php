<?php
/**
 * Mombasa Mall Basement Parking - Registered Vehicles API
 * Supports VIP, Staff, Tenants, and Blacklisted vehicles management.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/../../includes/auth.php';
require_once __DIR__ . '/../../includes/audit.php';
require_once __DIR__ . '/../../includes/plate_helper.php';
require_once __DIR__ . '/../../includes/phone_helper.php';
require_once __DIR__ . '/../../includes/databank.php';

$user = require_role(['supervisor', 'admin'], true);

$raw = file_get_contents('php://input');
$input = json_decode($raw, true) ?? $_POST;
$action = $_GET['action'] ?? ($input['action'] ?? 'list');
require_once __DIR__ . '/../../includes/admin_actions.php';
admin_require_mutation($action, ['save', 'toggle_active']);
session_write_close();

try {
    $db = get_db();

    // 1. LIST VEHICLES
    if ($action === 'list') {
        $page=max(1,(int)($_GET['page']??1)); $limit=50;
        $total=(int)$db->query('SELECT COUNT(*) FROM registered_vehicles')->fetchColumn();
        $pages=max(1,(int)ceil($total/$limit)); $page=min($page,$pages); $offset=($page-1)*$limit;
        $stmt = $db->query('SELECT r.*, COALESCE(s.visits,0) AS visit_count,
            (COALESCE(s.visits,0) >= 3) AS is_frequent, s.last_seen AS last_visit_at
            FROM registered_vehicles r LEFT JOIN
            (SELECT plate_number, COUNT(*) AS visits, MAX(entry_time) AS last_seen FROM parking_sessions WHERE ' . DataBank::validVisitsSql() . ' GROUP BY plate_number) s
            ON s.plate_number=r.plate_number
            ORDER BY r.category="blacklisted" DESC, r.category="vip" DESC, is_frequent DESC, r.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
        $rows = $stmt->fetchAll();

        $vehicles = [];
        foreach ($rows as $r) {
            $vehicles[] = [
                'id'              => (int)$r['id'],
                'plate_number'    => $r['plate_number'],
                'formatted_plate' => PlateHelper::format($r['plate_number']),
                'owner_name'      => $r['owner_name'],
                'phone'           => $r['phone'] ? PhoneHelper::formatDisplay($r['phone']) : '',
                'raw_phone'       => $r['phone'],
                'vehicle_type'    => $r['vehicle_type'],
                'category'        => $r['category'],
                'notes'           => $r['notes'],
                'is_active'       => (bool)$r['is_active'],
                'visit_count'     => (int)($r['visit_count'] ?? 1),
                'is_frequent'     => (bool)$r['is_frequent'],
                'default_destination' => $r['default_destination'] ?? '',
                'last_visit_at'   => $r['last_visit_at'],
                'driver_name' => $r['driver_name'],
                'driver_phone' => $r['driver_phone'],
                'profile_archived' => (bool)$r['profile_archived'],
                'created_at'      => $r['created_at'],
            ];
        }

        echo json_encode(['ok' => true, 'data' => $vehicles, 'pagination'=>['page'=>$page,'pages'=>$pages,'total'=>$total]]);
        exit;
    }

    // 2. SAVE / UPDATE VEHICLE
    if ($action === 'save') {
        $vehicleId   = (int)($input['id'] ?? 0);
        $rawPlate    = trim((string)($input['plate_number'] ?? ''));
        $ownerName   = trim((string)($input['owner_name'] ?? ''));
        $phone       = trim((string)($input['phone'] ?? ''));
        $vehicleType = trim((string)($input['vehicle_type'] ?? 'car'));
        $category    = trim((string)($input['category'] ?? 'regular'));
        $notes       = trim((string)($input['notes'] ?? ''));
        $isActive    = isset($input['is_active']) ? (int)(bool)$input['is_active'] : 1;

        if (empty($rawPlate)) {
            echo json_encode(['ok' => false, 'error' => 'Vehicle plate number is required.']);
            exit;
        }

        $cleanPlate = PlateHelper::clean($rawPlate);
        $normPhone  = !empty($phone) ? PhoneHelper::normalize($phone) : null;

        if ($vehicleId > 0) {
            // Update
            $stmt = $db->prepare('
                UPDATE registered_vehicles 
                SET plate_number = :plate, owner_name = :owner, phone = :phone, 
                    vehicle_type = :type, category = :cat, notes = :notes, is_active = :act
                WHERE id = :id
            ');
            $stmt->execute([
                ':plate' => $cleanPlate,
                ':owner' => $ownerName,
                ':phone' => $normPhone,
                ':type'  => $vehicleType,
                ':cat'   => $category,
                ':notes' => $notes,
                ':act'   => $isActive,
                ':id'    => $vehicleId,
            ]);

            audit_log($user['id'], 'UPDATE_REGISTERED_VEHICLE', 'registered_vehicles', (string)$vehicleId, null, [
                'plate'    => $cleanPlate,
                'category' => $category,
            ]);

            echo json_encode(['ok' => true, 'message' => 'Vehicle registration updated.']);
            exit;
        } else {
            // Insert
            $ins = $db->prepare('
                INSERT INTO registered_vehicles (plate_number, owner_name, phone, vehicle_type, category, notes, is_active, created_at)
                VALUES (:plate, :owner, :phone, :type, :cat, :notes, :act, NOW())
            ');
            $ins->execute([
                ':plate' => $cleanPlate,
                ':owner' => $ownerName,
                ':phone' => $normPhone,
                ':type'  => $vehicleType,
                ':cat'   => $category,
                ':notes' => $notes,
                ':act'   => $isActive,
            ]);
            $newId = (int)$db->lastInsertId();

            audit_log($user['id'], 'ADD_REGISTERED_VEHICLE', 'registered_vehicles', (string)$newId, null, [
                'plate'    => $cleanPlate,
                'category' => $category,
            ]);

            echo json_encode(['ok' => true, 'message' => 'Vehicle registered successfully.']);
            exit;
        }
    }

    // 3. TOGGLE ACTIVE (Soft-delete only - Permanent Data Rule)
    if ($action === 'toggle_active') {
        $vehicleId = (int)($input['id'] ?? 0);
        $stmt = $db->prepare('SELECT id, is_active, plate_number FROM registered_vehicles WHERE id = ?');
        $stmt->execute([$vehicleId]);
        $veh = $stmt->fetch();

        if ($veh) {
            $newActive = $veh['is_active'] ? 0 : 1;
            $db->prepare('UPDATE registered_vehicles SET is_active = ? WHERE id = ?')->execute([$newActive, $vehicleId]);

            audit_log($user['id'], 'TOGGLE_VEHICLE_ACTIVE', 'registered_vehicles', (string)$vehicleId, [
                'is_active' => $veh['is_active'],
            ], [
                'is_active' => $newActive,
            ]);

            echo json_encode(['ok' => true, 'message' => 'Vehicle status changed.']);
            exit;
        }
    }

    echo json_encode(['ok' => false, 'error' => 'Invalid action.']);
} catch (Throwable $e) {
    error_log('REGISTERED VEHICLES ERROR: ' . $e->getMessage());
    echo json_encode(['ok' => false, 'error' => 'Database error: ' . $e->getMessage()]);
}
