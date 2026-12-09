<?php
/**
 * Mombasa Mall Basement Parking - Cloud Synchronization Service
 *
 * Option 3 Architecture (Local MySQL + Remote Managed MySQL + Cloudflare R2):
 *  - Keeps local XAMPP MySQL fast and offline-first at the basement gate
 *  - Uploads ANPR & gate snapshots to Cloudflare R2 (deduplicated via cloud_sync_media)
 *  - Mirrors parking sessions (with R2 photo URLs/keys), registered vehicles,
 *    media assets, device telemetry, and recent entrance plates to Remote Managed MySQL
 *    either directly over TLS (`transport = direct_mysql`) or via signed HTTPS ingest
 *    (`transport = http`, or `auto` with automatic fallback)
 *  - Pulls back pending mobile QR driver check-ins from the cloud database
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/cloud_db.php';
require_once __DIR__ . '/r2_storage_service.php';
require_once __DIR__ . '/supabase_sync_service.php';

class CloudSyncService
{
    private const STATE_TABLE = 'cloud_sync_state';
    private const MEDIA_TABLE = 'cloud_sync_media';
    private const URGENT_FLAG_FILE = __DIR__ . '/../storage/logs/sync-urgent.flag';
    /** @var array<string, mixed>|null */
    private static ?array $lastSupabaseRun = null;

    /**
     * Zero-blocking signal for the background Cloud Sync daemon to relay new
     * entrance plates or sessions immediately (<0.2ms, no outbound HTTP inside Apache).
     */
    public static function notifyUrgentSync(string $reason = 'event'): void
    {
        try {
            $dir = dirname(self::URGENT_FLAG_FILE);
            if (!is_dir($dir)) {
                @mkdir($dir, 0777, true);
            }
            @file_put_contents(self::URGENT_FLAG_FILE, time() . ':' . substr($reason, 0, 40), LOCK_EX);
        } catch (Throwable) {
            // Never interrupt local gate operations
        }
    }

    /**
     * Consume and clear any pending urgent sync signal (used by background daemon).
     */
    public static function consumeUrgentSync(): ?string
    {
        if (!is_file(self::URGENT_FLAG_FILE)) {
            return null;
        }
        $content = @file_get_contents(self::URGENT_FLAG_FILE);
        @unlink(self::URGENT_FLAG_FILE);
        return is_string($content) && $content !== '' ? trim($content) : 'urgent';
    }

    /**
     * Fast delta push for urgent gate events (unsynced sessions + recent entrance reads + health).
     * Runs strictly inside background CLI workers, never blocking Apache.
     *
     * @return array<string, mixed>
     */
    public static function syncUrgentDelta(int $sessionLimit = 25): array
    {
        try {
            $config = get_config();
            if (empty($config['cloud_sync']['enabled'])) {
                return ['ok' => false, 'error' => 'Cloud synchronization is disabled.'];
            }

            $db = get_db();
            self::ensureStateTable($db);
            self::ensureMediaTable($db);

            $sessions = self::fetchPendingSessions($db, max(1, min(100, $sessionLimit)));
            $deviceHealth = self::fetchDeviceHealth($db);
            $alprDetections = self::fetchRecentEntrancePlates($db);
            $mediaAssets = self::syncMediaForRecords($db, $sessions, $alprDetections);
            self::attachEntranceThumbnails($alprDetections);

            $pulledRequests = 0;
            $ok = self::transmitRecords(
                $sessions,
                [],
                $deviceHealth,
                $alprDetections,
                $mediaAssets,
                true,
                $pulledRequests,
                12
            );
            if (!$ok) {
                return ['ok' => false, 'error' => 'Urgent delta sync failed; will retry on next cycle.'];
            }

            return [
                'ok'              => true,
                'session_count'   => count($sessions),
                'alpr_count'      => count($alprDetections),
                'media_count'     => count($mediaAssets),
                'pulled_requests' => $pulledRequests,
                'supabase'        => self::$lastSupabaseRun,
            ];
        } catch (Throwable $e) {
            error_log('CloudSyncService::syncUrgentDelta Error: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    /**
     * Prune stale short-polling rows from `events` (>24h old) while always preserving
     * at least the newest 200 rows so MAX(id) and active polling cursors never reset.
     */
    public static function pruneLocalEvents(PDO $db, int $retainHours = 24, int $minKeepRows = 200): int
    {
        try {
            $cutoffIdStmt = $db->prepare('SELECT id FROM events ORDER BY id DESC LIMIT 1 OFFSET :off');
            $cutoffIdStmt->bindValue(':off', max(10, $minKeepRows), PDO::PARAM_INT);
            $cutoffIdStmt->execute();
            $keepBelowId = $cutoffIdStmt->fetchColumn();
            if ($keepBelowId === false) {
                return 0;
            }
            $del = $db->prepare('DELETE FROM events WHERE id < :max_id AND created_at < DATE_SUB(NOW(), INTERVAL :hrs HOUR) LIMIT 5000');
            $del->bindValue(':max_id', (int)$keepBelowId, PDO::PARAM_INT);
            $del->bindValue(':hrs', max(1, $retainHours), PDO::PARAM_INT);
            $del->execute();
            return $del->rowCount();
        } catch (Throwable) {
            return 0;
        }
    }

    public static function syncSession(int $sessionId): bool
    {
        try {
            $db = get_db();
            $stmt = $db->prepare('
                SELECT id, ticket_id, plate_number, driver_name, driver_phone, destination,
                       entry_time, exit_time, status, duration_minutes,
                       entry_snapshot, exit_snapshot, entry_method, exit_method, notes
                FROM parking_sessions WHERE id = ?
            ');
            $stmt->execute([$sessionId]);
            $session = $stmt->fetch();
            if (!$session) {
                return false;
            }

            $sessions = [$session];
            $alprDetections = [];
            $mediaAssets = self::syncMediaForRecords($db, $sessions, $alprDetections);

            return self::transmitRecords($sessions, [], [], $alprDetections, $mediaAssets, false);
        } catch (Throwable $e) {
            error_log('CloudSyncService::syncSession Error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Fast, non-blocking relay of a fresh incoming entrance camera read to the live domain
     * so drivers opening the online QR portal see their vehicle within seconds (while the
     * 2-minute scheduled worker guarantees full reconciliation & catch-up).
     *
     * @param array<string, mixed> $detection
     */
    public static function pushEntranceDetection(array $detection): bool
    {
        try {
            $config = get_config();
            if (empty($config['cloud_sync']['enabled'])) {
                return false;
            }

            $plateClean = strtoupper((string)preg_replace('/[^A-Z0-9]/', '', (string)($detection['plate_clean'] ?? '')));
            if ($plateClean === '') {
                return false;
            }

            $db = get_db();
            $detRecord = [
                'camera'        => 'entrance',
                'plate_raw'     => (string)($detection['plate_raw'] ?? $plateClean),
                'plate_clean'   => $plateClean,
                'confidence'    => (float)($detection['confidence'] ?? 0.95),
                'snapshot_path' => $detection['snapshot_path'] ?? null,
                'created_at'    => (string)($detection['created_at'] ?? date('Y-m-d H:i:s')),
            ];

            $sessions = [];
            $alprDetections = [$detRecord];
            $mediaAssets = self::syncMediaForRecords($db, $sessions, $alprDetections);
            $deviceHealth = self::fetchDeviceHealth($db);
            $pulledRequests = 0;

            return self::transmitRecords(
                [],
                [],
                $deviceHealth,
                $alprDetections,
                $mediaAssets,
                true,
                $pulledRequests,
                4
            );
        } catch (Throwable $e) {
            error_log('CloudSyncService::pushEntranceDetection Error: ' . $e->getMessage());
            return false;
        }
    }

    /**
     * Return local synchronization backlog counts for monitoring & bulk backfill.
     *
     * @return array<string, mixed>
     */
    public static function getBacklogStats(): array
    {
        $db = get_db();
        self::ensureStateTable($db);
        self::ensureMediaTable($db);

        $totalSessions = (int)$db->query('SELECT COUNT(*) FROM parking_sessions')->fetchColumn();
        $unsyncedSessions = (int)$db->query('SELECT COUNT(*) FROM parking_sessions WHERE synced_to_cloud = 0')->fetchColumn();
        $totalVehicles = (int)$db->query('SELECT COUNT(*) FROM registered_vehicles')->fetchColumn();
        $vehicleCursor = (int)self::getState($db, 'registered_vehicle_cursor', '0');
        $maxVehicleId = (int)($db->query('SELECT COALESCE(MAX(id), 0) FROM registered_vehicles')->fetchColumn() ?: 0);

        return [
            'total_sessions'    => $totalSessions,
            'unsynced_sessions' => $unsyncedSessions,
            'synced_sessions'   => max(0, $totalSessions - $unsyncedSessions),
            'total_vehicles'    => $totalVehicles,
            'vehicle_cursor'    => $vehicleCursor,
            'max_vehicle_id'    => $maxVehicleId,
            'uploaded_media'    => self::uploadedMediaCount(),
            'last_success_at'   => self::lastSuccessfulSyncAt(),
        ];
    }

    public static function syncPendingBatch(int $limit = 100, bool $sessionsOnly = false): array
    {
        if ($limit < 1 || $limit > 500) {
            return ['ok' => false, 'error' => 'Segment size must be between 1 and 500 records.'];
        }

        try {
            $config = get_config();
            if (empty($config['cloud_sync']['enabled'])) {
                return ['ok' => false, 'error' => 'Cloud synchronization is disabled in the local configuration.'];
            }

            $db = get_db();
            self::ensureStateTable($db);
            self::ensureMediaTable($db);

            $sessionLimit = $sessionsOnly ? $limit : (int)ceil($limit / 2);
            // Always prioritize live ACTIVE and newest unsynced sessions first
            $sessions = self::fetchPendingSessions($db, $sessionLimit);
            $sessionBackfill = false;
            if (!$sessions && self::getState($db, 'parking_session_backfill_complete', '0') !== '1') {
                $sessionBackfill = true;
                $sessionCursor = (int)self::getState($db, 'parking_session_cursor', '0');
                $sessions = self::fetchSessionBatch($db, $sessionCursor, $sessionLimit);
                if (!$sessions) {
                    self::setState($db, 'parking_session_backfill_complete', '1');
                    $sessionBackfill = false;
                }
            }

            $vehicleLimit = $sessionsOnly ? 0 : max(0, $limit - count($sessions));
            $vehicles = $vehicleLimit > 0 ? self::nextVehicleBatch($db, $vehicleLimit) : [];
            $deviceHealth = self::fetchDeviceHealth($db);
            $alprDetections = self::fetchRecentEntrancePlates($db);
            $staffUsers = $sessionsOnly ? [] : self::fetchStaffUsers($db);
            $cloudUsers = $sessionsOnly ? [] : self::fetchCloudUsers($db);
            $destinations = $sessionsOnly ? [] : self::fetchDestinations($db);

            // Upload any new entry/exit/ALPR snapshots to Cloudflare R2 before syncing records
            $mediaAssets = self::syncMediaForRecords($db, $sessions, $alprDetections);
            self::attachEntranceThumbnails($alprDetections);

            $pulledRequests = 0;
            $ok = self::transmitRecords(
                $sessions,
                $vehicles,
                $deviceHealth,
                $alprDetections,
                $mediaAssets,
                true,
                $pulledRequests,
                null,
                $staffUsers,
                $destinations,
                $cloudUsers
            );
            if (!$ok) {
                return ['ok' => false, 'error' => 'Failed to synchronize the segment to Cloud Mirror. Local records remain unchanged.'];
            }

            if ($vehicles) {
                self::setState($db, 'registered_vehicle_cursor', (string)end($vehicles)['id']);
            }
            if ($sessionBackfill && $sessions) {
                self::setState($db, 'parking_session_cursor', (string)end($sessions)['id']);
            }

            // Optional local retention pruning for snapshots already verified in R2
            $retentionDays = (int)($config['r2']['local_retention_days'] ?? 0);
            if ($retentionDays > 0 && R2StorageService::isEnabled()) {
                R2StorageService::pruneUploadedLocalSnapshots($db, $retentionDays);
            }

            $sessionCount = count($sessions);
            $vehicleCount = count($vehicles);
            $mediaCount = count($mediaAssets);
            if ($sessionCount === 0 && $vehicleCount === 0 && $mediaCount === 0) {
                $msg = $pulledRequests > 0
                    ? "Heartbeat synced; pulled {$pulledRequests} new mobile QR driver check-in(s) from cloud."
                    : 'No unsynced sessions, vehicle profiles, or pictures; heartbeat and telemetry updated.';
                return [
                    'ok'              => true,
                    'synced'          => 0,
                    'session_count'   => 0,
                    'vehicle_count'   => 0,
                    'media_count'     => 0,
                    'pulled_requests' => $pulledRequests,
                    'supabase'        => self::$lastSupabaseRun,
                    'message'         => $msg,
                ];
            }

            return [
                'ok'              => true,
                'synced'          => $sessionCount + $vehicleCount,
                'session_count'   => $sessionCount,
                'vehicle_count'   => $vehicleCount,
                'media_count'     => $mediaCount,
                'pulled_requests' => $pulledRequests,
                'supabase'        => self::$lastSupabaseRun,
                'message'         => "Synchronized {$sessionCount} session(s), {$vehicleCount} vehicle profile(s), and {$mediaCount} picture asset(s) to Cloud Mirror.",
            ];
        } catch (Throwable $e) {
            error_log('CloudSyncService::syncPendingBatch Error: ' . $e->getMessage());
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public static function claimScheduledRun(int $intervalMinutes): array
    {
        $intervalMinutes = max(1, $intervalMinutes);
        $db = get_db();
        self::ensureStateTable($db);
        $db->prepare('INSERT IGNORE INTO ' . self::STATE_TABLE . ' (state_key, state_value) VALUES (?, "0")')
            ->execute(['scheduled_last_attempt']);

        $db->beginTransaction();
        try {
            $stmt = $db->prepare('SELECT state_value FROM ' . self::STATE_TABLE . ' WHERE state_key = ? FOR UPDATE');
            $stmt->execute(['scheduled_last_attempt']);
            $lastAttempt = (int)$stmt->fetchColumn();
            // Allow a small 10-second tolerance so Windows Task Scheduler 2-minute triggers never skip due to clock jitter.
            $graceSeconds = min(10, max(0, (int)floor($intervalMinutes * 60 * 0.1)));
            $remaining = ($lastAttempt + ($intervalMinutes * 60) - $graceSeconds) - time();
            if ($remaining > 0) {
                $db->commit();
                return ['due' => false, 'seconds_remaining' => $remaining];
            }

            self::setState($db, 'scheduled_last_attempt', (string)time());
            $db->commit();
            return ['due' => true, 'seconds_remaining' => 0];
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    public static function lastSuccessfulSyncAt(): ?string
    {
        $db = get_db();
        $tableCheck = $db->prepare('
            SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema = DATABASE() AND table_name = ?
        ');
        $tableCheck->execute([self::STATE_TABLE]);
        if ((int)$tableCheck->fetchColumn() === 0) {
            return null;
        }
        $timestamp = (int)self::getState($db, 'last_success_at', '0');
        return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : null;
    }

    public static function lastSupabaseSyncAt(): ?string
    {
        try {
            $db = get_db();
            $tableCheck = $db->prepare('
                SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = ?
            ');
            $tableCheck->execute([self::STATE_TABLE]);
            if ((int)$tableCheck->fetchColumn() === 0) {
                return null;
            }
            $timestamp = (int)self::getState($db, 'supabase_last_success_at', '0');
            return $timestamp > 0 ? date('Y-m-d H:i:s', $timestamp) : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function lastSupabaseError(): ?string
    {
        try {
            $db = get_db();
            $tableCheck = $db->prepare('
                SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = ?
            ');
            $tableCheck->execute([self::STATE_TABLE]);
            if ((int)$tableCheck->fetchColumn() === 0) {
                return null;
            }
            $err = trim(self::getState($db, 'supabase_last_error', ''));
            return $err !== '' ? $err : null;
        } catch (Throwable) {
            return null;
        }
    }

    public static function uploadedMediaCount(): int
    {
        try {
            $db = get_db();
            $tableCheck = $db->prepare('
                SELECT COUNT(*) FROM information_schema.tables
                WHERE table_schema = DATABASE() AND table_name = ?
            ');
            $tableCheck->execute([self::MEDIA_TABLE]);
            if ((int)$tableCheck->fetchColumn() === 0) {
                return 0;
            }
            return (int)$db->query('SELECT COUNT(*) FROM ' . self::MEDIA_TABLE . ' WHERE status = "UPLOADED"')->fetchColumn();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * Resolve or upload local snapshots to Cloudflare R2 and attach R2 keys/URLs
     * to each session & ALPR detection record.
     *
     * @param array<int, array<string, mixed>> $sessions
     * @param array<int, array<string, mixed>> $alprDetections
     * @return array<int, array<string, mixed>>
     */
    private static function syncMediaForRecords(PDO $db, array &$sessions, array &$alprDetections): array
    {
        if (!R2StorageService::isEnabled()) {
            return [];
        }

        self::ensureMediaTable($db);
        $mediaAssets = [];
        $seenObjectKeys = [];

        foreach ($sessions as &$session) {
            $ticketRef = (string)($session['ticket_id'] ?? $session['id'] ?? '');
            foreach ([
                'entry_snapshot' => ['role' => 'entry_snapshot', 'key_field' => 'entry_snapshot_key', 'url_field' => 'entry_snapshot_url', 'time' => $session['entry_time'] ?? null],
                'exit_snapshot'  => ['role' => 'exit_snapshot',  'key_field' => 'exit_snapshot_key',  'url_field' => 'exit_snapshot_url',  'time' => $session['exit_time'] ?? ($session['entry_time'] ?? null)],
            ] as $sourceCol => $meta) {
                $localPath = trim((string)($session[$sourceCol] ?? ''));
                if ($localPath === '') {
                    continue;
                }
                $uploaded = self::ensureSnapshotUploaded($db, $localPath);
                if (!$uploaded) {
                    continue;
                }
                $session[$meta['key_field']] = $uploaded['object_key'];
                $session[$meta['url_field']] = $uploaded['public_url'];

                if (!empty($uploaded['object_key']) && !isset($seenObjectKeys[$uploaded['object_key']])) {
                    $seenObjectKeys[$uploaded['object_key']] = true;
                    $mediaAssets[] = [
                        'entity_type'      => 'parking_session',
                        'entity_ref'       => $ticketRef,
                        'media_role'       => $meta['role'],
                        'storage_provider' => 'r2',
                        'object_key'       => $uploaded['object_key'],
                        'public_url'       => $uploaded['public_url'],
                        'content_type'     => $uploaded['content_type'],
                        'size_bytes'       => $uploaded['size_bytes'],
                        'sha256'           => $uploaded['sha256'],
                        'captured_at'      => $meta['time'],
                    ];
                }
            }
        }
        unset($session);

        foreach ($alprDetections as &$det) {
            $localPath = trim((string)($det['snapshot_path'] ?? ''));
            if ($localPath === '') {
                continue;
            }
            $uploaded = self::ensureSnapshotUploaded($db, $localPath);
            if (!$uploaded) {
                continue;
            }
            $det['snapshot_key'] = $uploaded['object_key'];
            $det['snapshot_url'] = $uploaded['public_url'];
            if (!empty($uploaded['public_url'])) {
                $det['snapshot_path'] = $uploaded['public_url'];
            }

            if (!empty($uploaded['object_key']) && !isset($seenObjectKeys[$uploaded['object_key']])) {
                $seenObjectKeys[$uploaded['object_key']] = true;
                $mediaAssets[] = [
                    'entity_type'      => 'alpr_detection',
                    'entity_ref'       => (string)($det['plate_clean'] ?? '') . '@' . (string)($det['created_at'] ?? ''),
                    'media_role'       => 'alpr_entrance',
                    'storage_provider' => 'r2',
                    'object_key'       => $uploaded['object_key'],
                    'public_url'       => $uploaded['public_url'],
                    'content_type'     => $uploaded['content_type'],
                    'size_bytes'       => $uploaded['size_bytes'],
                    'sha256'           => $uploaded['sha256'],
                    'captured_at'      => $det['created_at'] ?? null,
                ];
            }
        }
        unset($det);

        return $mediaAssets;
    }

    /**
     * Upload a local snapshot to R2 once and cache its metadata in cloud_sync_media.
     *
     * @return array<string, mixed>|null
     */
    private static function ensureSnapshotUploaded(PDO $db, string $localPath): ?array
    {
        if (preg_match('#^https?://#i', $localPath)) {
            return [
                'object_key'   => null,
                'public_url'   => $localPath,
                'content_type' => 'image/jpeg',
                'size_bytes'   => 0,
                'sha256'       => null,
            ];
        }

        $lookup = $db->prepare('
            SELECT object_key, public_url, content_type, size_bytes, sha256, status
            FROM ' . self::MEDIA_TABLE . '
            WHERE local_path = ?
            LIMIT 1
        ');
        $lookup->execute([$localPath]);
        $existing = $lookup->fetch();
        if ($existing && $existing['status'] === 'UPLOADED') {
            return [
                'object_key'   => $existing['object_key'],
                'public_url'   => $existing['public_url'] ?: R2StorageService::buildPublicUrl((string)$existing['object_key']),
                'content_type' => $existing['content_type'],
                'size_bytes'   => (int)$existing['size_bytes'],
                'sha256'       => $existing['sha256'],
            ];
        }

        $res = R2StorageService::uploadSnapshot($localPath);
        if (!$res['ok']) {
            $db->prepare('
                INSERT INTO ' . self::MEDIA_TABLE . ' (local_path, object_key, status, last_error, uploaded_at)
                VALUES (?, "", "FAILED", ?, NOW())
                ON DUPLICATE KEY UPDATE status = "FAILED", last_error = VALUES(last_error), uploaded_at = NOW()
            ')->execute([$localPath, substr((string)($res['error'] ?? 'Upload failed'), 0, 255)]);
            return null;
        }

        $objectKey = (string)($res['key'] ?? '');
        $publicUrl = isset($res['url']) && is_string($res['url']) ? $res['url'] : null;
        $contentType = (string)($res['content_type'] ?? 'image/jpeg');
        $sizeBytes = (int)($res['size_bytes'] ?? 0);
        $sha256 = isset($res['sha256']) && is_string($res['sha256']) ? $res['sha256'] : null;
        $etag = isset($res['etag']) && is_string($res['etag']) ? $res['etag'] : null;

        $db->prepare('
            INSERT INTO ' . self::MEDIA_TABLE . ' (
                local_path, object_key, public_url, content_type, size_bytes, sha256, etag, status, last_error, uploaded_at
            ) VALUES (
                :local_path, :object_key, :public_url, :content_type, :size_bytes, :sha256, :etag, "UPLOADED", NULL, NOW()
            )
            ON DUPLICATE KEY UPDATE
                object_key = VALUES(object_key),
                public_url = VALUES(public_url),
                content_type = VALUES(content_type),
                size_bytes = VALUES(size_bytes),
                sha256 = VALUES(sha256),
                etag = VALUES(etag),
                status = "UPLOADED",
                last_error = NULL,
                uploaded_at = NOW()
        ')->execute([
            ':local_path'   => $localPath,
            ':object_key'   => $objectKey,
            ':public_url'   => $publicUrl,
            ':content_type' => $contentType,
            ':size_bytes'   => $sizeBytes,
            ':sha256'       => $sha256,
            ':etag'         => $etag,
        ]);

        return [
            'object_key'   => $objectKey,
            'public_url'   => $publicUrl,
            'content_type' => $contentType,
            'size_bytes'   => $sizeBytes,
            'sha256'       => $sha256,
        ];
    }

    private static function nextVehicleBatch(PDO $db, int $limit): array
    {
        $cursor = (int)self::getState($db, 'registered_vehicle_cursor', '0');
        $vehicles = self::fetchVehicleBatch($db, $cursor, $limit);

        if (!$vehicles && $cursor > 0) {
            self::setState($db, 'registered_vehicle_cursor', '0');
            $vehicles = self::fetchVehicleBatch($db, 0, $limit);
        }

        return $vehicles;
    }

    private static function fetchVehicleBatch(PDO $db, int $cursor, int $limit): array
    {
        $stmt = $db->prepare('
            SELECT id, plate_number, owner_name, phone, vehicle_type, category, notes, is_active,
                   visit_count, is_frequent, default_destination, last_visit_at, driver_name,
                   driver_phone, profile_archived, profile_reset_at, created_at
            FROM registered_vehicles
            WHERE id > :cursor
            ORDER BY id ASC
            LIMIT :limit
        ');
        $stmt->bindValue(':cursor', $cursor, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    private static function fetchSessionBatch(PDO $db, int $cursor, int $limit): array
    {
        $stmt = $db->prepare('
            SELECT id, ticket_id, plate_number, driver_name, driver_phone, destination,
                   entry_time, exit_time, status, duration_minutes,
                   entry_snapshot, exit_snapshot, entry_method, exit_method, notes
            FROM parking_sessions
            WHERE id > :cursor
            ORDER BY id ASC
            LIMIT :limit
        ');
        $stmt->bindValue(':cursor', $cursor, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    private static function fetchPendingSessions(PDO $db, int $limit): array
    {
        $stmt = $db->prepare('
            SELECT id, ticket_id, plate_number, driver_name, driver_phone, destination,
                   entry_time, exit_time, status, duration_minutes,
                   entry_snapshot, exit_snapshot, entry_method, exit_method, notes
            FROM parking_sessions
            WHERE synced_to_cloud = 0
            ORDER BY CASE WHEN status = "ACTIVE" THEN 0 ELSE 1 END, id DESC
            LIMIT :limit
        ');
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->execute();
        return $stmt->fetchAll();
    }

    private static function fetchDeviceHealth(PDO $db): array
    {
        try {
            return $db->query('SELECT device, status, last_checked_at, message FROM device_health')->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    private static function fetchStaffUsers(PDO $db): array
    {
        try {
            $hasGoogle = (bool)$db->query("SHOW COLUMNS FROM users LIKE 'google_email'")->fetch();
            $gCol = $hasGoogle ? ', google_email' : '';
            return $db->query("
                SELECT username, full_name, role, phone, is_active, last_login_at, created_at{$gCol}
                FROM users
                ORDER BY id ASC
                LIMIT 100
            ")->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    private static function fetchCloudUsers(PDO $db): array
    {
        try {
            if (!(bool)$db->query("SHOW TABLES LIKE 'cloud_users'")->fetch()) {
                return [];
            }
            $hasGoogle = (bool)$db->query("SHOW COLUMNS FROM cloud_users LIKE 'google_email'")->fetch();
            $gCol = $hasGoogle ? ', google_email' : '';
            return $db->query("
                SELECT username, full_name, role, is_active, must_change_password, created_at{$gCol}
                FROM cloud_users
                ORDER BY id ASC
                LIMIT 100
            ")->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    private static function fetchDestinations(PDO $db): array
    {
        try {
            return $db->query('
                SELECT name, unit_code, floor_level, category, is_active
                FROM destinations
                ORDER BY id ASC
                LIMIT 150
            ')->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    private static function fetchRecentEntrancePlates(PDO $db): array
    {
        try {
            return $db->query('
                SELECT camera, plate_raw, plate_clean, confidence, snapshot_path, created_at
                FROM alpr_detections
                WHERE camera = "entrance"
                  AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)
                ORDER BY id DESC
                LIMIT 25
            ')->fetchAll();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Attach compact ~12-18 KB resized JPEG thumbnails for recent entrance camera reads
     * when R2 CDN URLs are not yet active, so drivers on the live domain see their car photo.
     *
     * @param array<int, array<string, mixed>> $alprDetections
     */
    private static function attachEntranceThumbnails(array &$alprDetections): void
    {
        if (!$alprDetections || !function_exists('imagecreatefromstring') || !function_exists('imagejpeg')) {
            return;
        }
        $seenPlates = [];
        $attached = 0;
        foreach ($alprDetections as &$det) {
            if ($attached >= 12) {
                break;
            }
            $plate = strtoupper(trim((string)($det['plate_clean'] ?? '')));
            if ($plate === '' || isset($seenPlates[$plate])) {
                continue;
            }
            if (!empty($det['snapshot_url']) && preg_match('#^https?://#i', (string)$det['snapshot_url'])) {
                $seenPlates[$plate] = true;
                continue;
            }
            $localPath = trim((string)($det['snapshot_path'] ?? ''));
            if ($localPath === '' || preg_match('#^https?://#i', $localPath)) {
                continue;
            }
            $localFile = R2StorageService::resolveLocalSnapshotFile($localPath);
            if ($localFile === null || !is_file($localFile)) {
                continue;
            }
            try {
                $prepared = R2StorageService::prepareImagePayload($localFile, true, 360, 68);
                if (strlen($prepared['bytes']) > 0 && strlen($prepared['bytes']) <= 65000) {
                    $det['thumb_b64'] = base64_encode($prepared['bytes']);
                    $seenPlates[$plate] = true;
                    $attached++;
                }
            } catch (Throwable) {
                // Skip unreadable image gracefully
            }
        }
        unset($det);
    }

    private static function ingestPulledDriverRequests(PDO $db, array $requests): int
    {
        if (!$requests) return 0;
        $imported = 0;
        $checkActive = $db->prepare('SELECT 1 FROM parking_sessions WHERE plate_number = ? AND status = "ACTIVE" LIMIT 1');
        $checkRecent = $db->prepare('
            SELECT 1 FROM visitors
            WHERE plate_number = ? AND driver_phone = ?
              AND source = "self_signin"
              AND created_at > DATE_SUB(NOW(), INTERVAL 60 MINUTE)
            LIMIT 1
        ');
        $findCameraPending = $db->prepare('
            SELECT id FROM visitors
            WHERE plate_number = ? AND status = "PENDING"
              AND created_at > DATE_SUB(NOW(), INTERVAL 45 MINUTE)
            ORDER BY id DESC
            LIMIT 1
        ');
        $updatePending = $db->prepare('
            UPDATE visitors
            SET driver_name = ?, driver_phone = ?, destination = ?, source = "self_signin", alpr_verified = 1
            WHERE id = ?
        ');
        $insert = $db->prepare('
            INSERT INTO visitors (plate_number, driver_name, driver_phone, destination, source, status, alpr_verified, created_at)
            VALUES (?, ?, ?, ?, "self_signin", "PENDING", ?, ?)
        ');
        $checkAlpr = $db->prepare('
            SELECT 1 FROM alpr_detections
            WHERE camera = "entrance" AND plate_clean = ?
              AND created_at > DATE_SUB(NOW(), INTERVAL 15 MINUTE)
            LIMIT 1
        ');

        if (is_file(__DIR__ . '/events.php')) {
            require_once __DIR__ . '/events.php';
        }
        if (is_file(__DIR__ . '/plate_helper.php')) {
            require_once __DIR__ . '/plate_helper.php';
        }

        foreach ($requests as $req) {
            if (!is_array($req) || empty($req['plate_number']) || empty($req['driver_name'])) continue;
            $plate = strtoupper((string)preg_replace('/[^A-Z0-9]/', '', (string)$req['plate_number']));
            $phone = (string)($req['driver_phone'] ?? '');
            if ($plate === '') continue;

            $checkActive->execute([$plate]);
            if ($checkActive->fetchColumn()) continue;

            $checkRecent->execute([$plate, $phone]);
            if ($checkRecent->fetchColumn()) continue;

            $driverName = mb_substr((string)$req['driver_name'], 0, 100);
            $driverPhone = mb_substr($phone, 0, 20);
            $destination = mb_substr((string)($req['destination'] ?? 'Mombasa Mall'), 0, 100);
            $createdAt = !empty($req['created_at']) ? (string)$req['created_at'] : date('Y-m-d H:i:s');

            // Seamlessly enrich an existing camera-detected pending entry rather than creating a duplicate row.
            $findCameraPending->execute([$plate]);
            $existingPendingId = (int)($findCameraPending->fetchColumn() ?: 0);
            $isUpdate = false;

            if ($existingPendingId > 0) {
                $updatePending->execute([$driverName, $driverPhone, $destination, $existingPendingId]);
                $newId = $existingPendingId;
                $isUpdate = true;
            } else {
                $checkAlpr->execute([$plate]);
                $alprVerified = $checkAlpr->fetchColumn() ? 1 : 0;
                $insert->execute([
                    $plate,
                    $driverName,
                    $driverPhone,
                    $destination,
                    $alprVerified,
                    $createdAt,
                ]);
                $newId = (int)$db->lastInsertId();
            }
            $imported++;

            if (function_exists('fire_event')) {
                $evtPayload = [
                    'request_id'      => $newId,
                    'plate_number'    => $plate,
                    'formatted_plate' => class_exists('PlateHelper') ? PlateHelper::format($plate) : $plate,
                    'driver_name'     => $driverName,
                    'driver_phone'    => $driverPhone,
                    'destination'     => $destination,
                    'source'          => 'self_signin',
                    'alpr_verified'   => true,
                    'is_update'       => $isUpdate,
                    'created_at'      => date('H:i:s', strtotime($createdAt)),
                ];
                fire_event('new_request', $evtPayload);
                if ($isUpdate) {
                    fire_event('request_updated', $evtPayload);
                }
            }
        }
        return $imported;
    }

    private static function transmitRecords(
        array $sessions,
        array $vehicles,
        array $deviceHealth = [],
        array $alprDetections = [],
        array $mediaAssets = [],
        bool $heartbeat = false,
        int &$pulledRequests = 0,
        ?int $timeoutOverride = null,
        array $staffUsers = [],
        array $destinations = [],
        array $cloudUsers = []
    ): bool {
        if (!$sessions && !$vehicles && !$mediaAssets && !$heartbeat) {
            return true;
        }

        $db = get_db();
        $config = get_config();
        $cloudCfg = $config['cloud_sync'] ?? [];
        if (empty($cloudCfg['enabled'])) {
            return false;
        }

        $transport = strtolower(trim((string)($cloudCfg['transport'] ?? 'auto')));
        $endpoint = trim((string)($cloudCfg['endpoint'] ?? ''));
        $apiKey = trim((string)($cloudCfg['api_key'] ?? ''));
        $hmacSecret = trim((string)($cloudCfg['hmac_secret'] ?? ''));
        $hasHttpConfig = $endpoint !== '' && $apiKey !== '' && $hmacSecret !== '';

        $httpSuccess = false;
        $pendingDriverRequests = [];

        if ($transport === 'direct_mysql') {
            $httpSuccess = self::transmitToConfiguredCloudDatabase(
                $sessions,
                $vehicles,
                $deviceHealth,
                $alprDetections,
                $mediaAssets,
                $pendingDriverRequests
            );
        } else {
            if ($hasHttpConfig && function_exists('curl_init')) {
                $payload = [
                    'timestamp'       => time(),
                    'edge_pc'         => 'Mombasa-Mall-Edge-01',
                    'heartbeat'       => $heartbeat,
                    'sessions'        => $sessions,
                    'vehicles'        => $vehicles,
                    'device_health'   => $deviceHealth,
                    'alpr_detections' => $alprDetections,
                    'media_assets'    => $mediaAssets,
                ];
                if ($staffUsers) {
                    $payload['staff_users'] = $staffUsers;
                }
                if ($cloudUsers) {
                    $payload['cloud_users'] = $cloudUsers;
                }
                if ($destinations) {
                    $payload['destinations'] = $destinations;
                }
                $jsonPayload = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
                $signature = hash_hmac('sha256', $jsonPayload, $hmacSecret);

                $timeoutSec = $timeoutOverride !== null
                    ? max(2, min(45, $timeoutOverride))
                    : max(15, (int)($cloudCfg['timeout_seconds'] ?? 25));
                $connectTimeoutSec = $timeoutOverride !== null
                    ? min(3, $timeoutSec)
                    : min(12, $timeoutSec);

                $ch = curl_init($endpoint);
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $jsonPayload,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_TIMEOUT        => $timeoutSec,
                    CURLOPT_CONNECTTIMEOUT => $connectTimeoutSec,
                    CURLOPT_SSL_VERIFYPEER => true,
                    CURLOPT_HTTPHEADER     => [
                        'Content-Type: application/json; charset=utf-8',
                        'X-API-Key: ' . $apiKey,
                        'X-Signature: ' . $signature,
                    ],
                ]);
                $response = curl_exec($ch);
                $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $curlError = curl_error($ch);
                unset($ch);

                $responseData = is_string($response) ? json_decode($response, true) : null;
                $httpSuccess = $httpCode >= 200 && $httpCode < 300 && !empty($responseData['ok']);
                if ($httpSuccess && is_array($responseData['pending_driver_requests'] ?? null)) {
                    $pendingDriverRequests = $responseData['pending_driver_requests'];
                } elseif (!$httpSuccess) {
                    error_log('CloudSyncService HTTP transport error (HTTP ' . $httpCode . '): ' . ($curlError !== '' ? $curlError : (string)($responseData['error'] ?? 'Unknown response')));
                }
            }

            if (!$httpSuccess && $transport !== 'http') {
                $httpSuccess = self::transmitToConfiguredCloudDatabase(
                    $sessions,
                    $vehicles,
                    $deviceHealth,
                    $alprDetections,
                    $mediaAssets,
                    $pendingDriverRequests
                );
            }
        }

        // Simultaneous Supabase PostgreSQL mirror (strictly fault-isolated from cPanel MySQL)
        self::$lastSupabaseRun = null;
        if (SupabaseSyncService::isEnabled()) {
            try {
                self::ensureStateTable($db);
                $sbRes = SupabaseSyncService::syncBatch(
                    $sessions,
                    $vehicles,
                    $deviceHealth,
                    $alprDetections,
                    $mediaAssets,
                    $staffUsers,
                    $cloudUsers,
                    $destinations,
                    $heartbeat,
                    $timeoutOverride,
                    'dual_sync'
                );
                self::$lastSupabaseRun = $sbRes;
                if (!empty($sbRes['ok'])) {
                    self::setState($db, 'supabase_last_success_at', (string)time());
                    self::setState($db, 'supabase_last_error', '');
                } else {
                    $sbErr = implode('; ', $sbRes['errors'] ?? ['Unknown Supabase error']);
                    self::setState($db, 'supabase_last_error', substr($sbErr, 0, 250));
                    error_log('CloudSyncService Supabase mirror warning: ' . $sbErr);
                }
            } catch (Throwable $sbEx) {
                self::$lastSupabaseRun = ['ok' => false, 'counts' => [], 'errors' => [$sbEx->getMessage()]];
                try {
                    self::setState($db, 'supabase_last_error', substr($sbEx->getMessage(), 0, 250));
                } catch (Throwable) {
                }
                error_log('CloudSyncService Supabase mirror exception: ' . $sbEx->getMessage());
            }
        }

        if (!$httpSuccess) {
            return false;
        }

        if ($sessions) {
            $ids = array_map('intval', array_column($sessions, 'id'));
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $db->prepare("UPDATE parking_sessions SET synced_to_cloud = 1, synced_at = NOW() WHERE id IN ({$placeholders})")
                ->execute($ids);
        }

        if ($pendingDriverRequests) {
            $pulledRequests = self::ingestPulledDriverRequests($db, $pendingDriverRequests);
        }

        $sbTag = '';
        if (self::$lastSupabaseRun !== null) {
            $sbTag = !empty(self::$lastSupabaseRun['ok']) ? ' + Supabase OK' : ' (Supabase retry pending)';
        }
        self::recordHealth(
            $db,
            'Synchronized ' . count($sessions) . ' session(s), ' . count($vehicles) . ' vehicle(s), ' . count($mediaAssets) . ' media asset(s), pulled ' . $pulledRequests . ' QR check-in(s)' . $sbTag
        );
        return true;
    }

    private static function transmitToConfiguredCloudDatabase(
        array $sessions,
        array $vehicles,
        array $deviceHealth = [],
        array $alprDetections = [],
        array $mediaAssets = [],
        array &$pendingDriverRequests = []
    ): bool {
        try {
            $cloudConfig = require __DIR__ . '/../cloud/config.cloud.php';
            $dbConfig = $cloudConfig['db'];
            $localCfg = get_config()['db'];
            // Do not silently loop back to the local Edge database
            if (
                ($dbConfig['host'] ?? '') === ($localCfg['host'] ?? '')
                && (int)($dbConfig['port'] ?? 3306) === (int)($localCfg['port'] ?? 3306)
                && ($dbConfig['dbname'] ?? '') === ($localCfg['dbname'] ?? '')
            ) {
                return false;
            }

            $cloudDb = create_cloud_pdo($dbConfig);

            require_once __DIR__ . '/../cloud/schema_init.php';
            ensure_cloud_schema($cloudDb);

            $sessionUpsert = $cloudDb->prepare('
                INSERT INTO cloud_parking_sessions (
                    edge_session_id, ticket_id, plate_number, driver_name, driver_phone,
                    destination, entry_time, exit_time, status, duration_minutes,
                    entry_snapshot_url, exit_snapshot_url, entry_snapshot_key, exit_snapshot_key,
                    entry_method, exit_method, notes, synced_at
                ) VALUES (
                    :edge_id, :ticket_id, :plate, :driver, :phone,
                    :dest, :entry, :exit, :status, :dur,
                    :entry_snap_url, :exit_snap_url, :entry_snap_key, :exit_snap_key,
                    :entry_method, :exit_method, :notes, NOW()
                )
                ON DUPLICATE KEY UPDATE
                    driver_name        = VALUES(driver_name),
                    driver_phone       = VALUES(driver_phone),
                    destination        = VALUES(destination),
                    exit_time          = VALUES(exit_time),
                    status             = VALUES(status),
                    duration_minutes   = VALUES(duration_minutes),
                    entry_snapshot_url = COALESCE(VALUES(entry_snapshot_url), entry_snapshot_url),
                    exit_snapshot_url  = COALESCE(VALUES(exit_snapshot_url), exit_snapshot_url),
                    entry_snapshot_key = COALESCE(VALUES(entry_snapshot_key), entry_snapshot_key),
                    exit_snapshot_key  = COALESCE(VALUES(exit_snapshot_key), exit_snapshot_key),
                    exit_method        = VALUES(exit_method),
                    notes              = VALUES(notes),
                    synced_at          = NOW()
            ');
            $vehicleUpsert = self::vehicleUpsertStatement($cloudDb);
            $mediaUpsert = $cloudDb->prepare('
                INSERT INTO cloud_media_assets (
                    entity_type, entity_ref, media_role, storage_provider, object_key,
                    public_url, content_type, size_bytes, sha256, captured_at, uploaded_at
                ) VALUES (
                    :entity_type, :entity_ref, :media_role, :provider, :object_key,
                    :public_url, :content_type, :size_bytes, :sha256, :captured_at, NOW()
                )
                ON DUPLICATE KEY UPDATE
                    public_url   = COALESCE(VALUES(public_url), public_url),
                    content_type = VALUES(content_type),
                    size_bytes   = VALUES(size_bytes),
                    sha256       = COALESCE(VALUES(sha256), sha256),
                    captured_at  = COALESCE(VALUES(captured_at), captured_at)
            ');

            $hasDeviceHealth = (bool)$cloudDb->query("SHOW TABLES LIKE 'device_health'")->fetch();
            $hasAlprTable = (bool)$cloudDb->query("SHOW TABLES LIKE 'alpr_detections'")->fetch();
            $hasVisitors = (bool)$cloudDb->query("SHOW TABLES LIKE 'visitors'")->fetch();

            $cloudDb->beginTransaction();
            foreach ($sessions as $session) {
                $duration = isset($session['duration_minutes']) && (int)$session['duration_minutes'] > 0
                    ? (int)$session['duration_minutes']
                    : (!empty($session['exit_time'])
                        ? (int)round((strtotime($session['exit_time']) - strtotime($session['entry_time'])) / 60)
                        : null);
                $sessionUpsert->execute([
                    ':edge_id'        => $session['id'],
                    ':ticket_id'      => $session['ticket_id'],
                    ':plate'          => $session['plate_number'],
                    ':driver'         => $session['driver_name'],
                    ':phone'          => $session['driver_phone'] ?? '',
                    ':dest'           => $session['destination'] ?? '',
                    ':entry'          => $session['entry_time'],
                    ':exit'           => $session['exit_time'] ?? null,
                    ':status'         => $session['status'],
                    ':dur'            => $duration,
                    ':entry_snap_url' => $session['entry_snapshot_url'] ?? null,
                    ':exit_snap_url'  => $session['exit_snapshot_url'] ?? null,
                    ':entry_snap_key' => $session['entry_snapshot_key'] ?? null,
                    ':exit_snap_key'  => $session['exit_snapshot_key'] ?? null,
                    ':entry_method'   => $session['entry_method'] ?? 'self_signin',
                    ':exit_method'    => $session['exit_method'] ?? null,
                    ':notes'          => $session['notes'] ?? null,
                ]);
            }
            foreach ($vehicles as $vehicle) {
                self::executeVehicleUpsert($vehicleUpsert, $vehicle);
            }
            foreach ($mediaAssets as $asset) {
                if (empty($asset['object_key'])) {
                    continue;
                }
                $mediaUpsert->execute([
                    ':entity_type'  => substr((string)($asset['entity_type'] ?? 'parking_session'), 0, 40),
                    ':entity_ref'   => substr((string)($asset['entity_ref'] ?? ''), 0, 64),
                    ':media_role'   => substr((string)($asset['media_role'] ?? 'snapshot'), 0, 40),
                    ':provider'     => substr((string)($asset['storage_provider'] ?? 'r2'), 0, 20),
                    ':object_key'   => substr((string)$asset['object_key'], 0, 255),
                    ':public_url'   => isset($asset['public_url']) ? substr((string)$asset['public_url'], 0, 512) : null,
                    ':content_type' => substr((string)($asset['content_type'] ?? 'image/jpeg'), 0, 80),
                    ':size_bytes'   => max(0, (int)($asset['size_bytes'] ?? 0)),
                    ':sha256'       => isset($asset['sha256']) ? substr((string)$asset['sha256'], 0, 64) : null,
                    ':captured_at'  => $asset['captured_at'] ?? null,
                ]);
            }

            if ($hasDeviceHealth && $deviceHealth) {
                $allowedDevices = ['entrance_cam', 'exit_cam', 'printer', 'alpr_worker', 'internet', 'cloud_sync'];
                $allowedHealth = ['OK', 'WARNING', 'ERROR', 'OFFLINE'];
                $dhStmt = $cloudDb->prepare('
                    INSERT INTO device_health (device, status, last_checked_at, message)
                    VALUES (:device, :status, :checked_at, :message)
                    ON DUPLICATE KEY UPDATE
                        status = VALUES(status),
                        last_checked_at = VALUES(last_checked_at),
                        message = VALUES(message)
                ');
                foreach ($deviceHealth as $dh) {
                    if (!is_array($dh) || !in_array($dh['device'] ?? '', $allowedDevices, true)) {
                        continue;
                    }
                    $st = in_array($dh['status'] ?? '', $allowedHealth, true) ? $dh['status'] : 'OK';
                    $dhStmt->execute([
                        ':device'     => $dh['device'],
                        ':status'     => $st,
                        ':checked_at' => $dh['last_checked_at'] ?? date('Y-m-d H:i:s'),
                        ':message'    => mb_substr((string)($dh['message'] ?? ''), 0, 255),
                    ]);
                }
            }

            if ($hasAlprTable && $alprDetections) {
                $chkAlpr = $cloudDb->prepare('SELECT 1 FROM alpr_detections WHERE camera = "entrance" AND plate_clean = ? AND created_at = ? LIMIT 1');
                $insAlpr = $cloudDb->prepare('INSERT INTO alpr_detections (camera, plate_raw, plate_clean, confidence, snapshot_path, created_at) VALUES ("entrance", ?, ?, ?, ?, ?)');
                foreach ($alprDetections as $det) {
                    if (!is_array($det) || empty($det['plate_clean']) || empty($det['created_at'])) {
                        continue;
                    }
                    $plateClean = substr((string)preg_replace('/[^A-Z0-9]/', '', strtoupper((string)$det['plate_clean'])), 0, 20);
                    if ($plateClean === '') {
                        continue;
                    }
                    $chkAlpr->execute([$plateClean, $det['created_at']]);
                    if (!$chkAlpr->fetchColumn()) {
                        $snapVal = $det['snapshot_url'] ?? $det['snapshot_key'] ?? $det['snapshot_path'] ?? null;
                        $insAlpr->execute([
                            substr((string)($det['plate_raw'] ?? $plateClean), 0, 30),
                            $plateClean,
                            min(1.00, max(0.00, (float)($det['confidence'] ?? 0.90))),
                            $snapVal !== null ? substr((string)$snapVal, 0, 255) : null,
                            $det['created_at'],
                        ]);
                    }
                }
            }

            $cloudDb->prepare('
                INSERT INTO cloud_edge_heartbeats (edge_pc, records_count, ip_address, last_synced_at)
                VALUES (?, ?, ?, NOW())
            ')->execute([
                'Mombasa-Mall-Edge-01',
                count($sessions) + count($vehicles),
                $_SERVER['SERVER_ADDR'] ?? '127.0.0.1',
            ]);
            $cloudDb->commit();

            if ($hasVisitors) {
                $pendingDriverRequests = $cloudDb->query('
                    SELECT id, plate_number, driver_name, driver_phone, destination, source, status, created_at
                    FROM visitors
                    WHERE status = "PENDING"
                      AND source = "self_signin"
                      AND created_at > DATE_SUB(NOW(), INTERVAL 60 MINUTE)
                    ORDER BY id ASC
                    LIMIT 50
                ')->fetchAll();
            }

            return true;
        } catch (Throwable $e) {
            if (isset($cloudDb) && $cloudDb->inTransaction()) {
                $cloudDb->rollBack();
            }
            error_log('CloudSyncService Managed MySQL transport error: ' . $e->getMessage());
            return false;
        }
    }

    private static function vehicleUpsertStatement(PDO $pdo): PDOStatement
    {
        return $pdo->prepare('
            INSERT INTO registered_vehicles (
                plate_number, owner_name, phone, vehicle_type, category, notes, is_active,
                visit_count, is_frequent, default_destination, last_visit_at, driver_name,
                driver_phone, profile_archived, profile_reset_at, created_at
            ) VALUES (
                :plate, :owner, :phone, :type, :category, :notes, :active, :visits,
                :frequent, :destination, :last_visit, :driver, :driver_phone, :archived,
                :reset_at, :created_at
            )
            ON DUPLICATE KEY UPDATE
                owner_name = VALUES(owner_name),
                phone = VALUES(phone), vehicle_type = VALUES(vehicle_type),
                category = VALUES(category), notes = VALUES(notes), is_active = VALUES(is_active),
                visit_count = VALUES(visit_count), is_frequent = VALUES(is_frequent),
                default_destination = VALUES(default_destination), last_visit_at = VALUES(last_visit_at),
                driver_name = VALUES(driver_name), driver_phone = VALUES(driver_phone),
                profile_archived = VALUES(profile_archived), profile_reset_at = VALUES(profile_reset_at)
        ');
    }

    private static function executeVehicleUpsert(PDOStatement $stmt, array $vehicle): void
    {
        $stmt->execute([
            ':plate'        => $vehicle['plate_number'],
            ':owner'        => $vehicle['owner_name'] ?? null,
            ':phone'        => $vehicle['phone'] ?? null,
            ':type'         => $vehicle['vehicle_type'] ?? 'car',
            ':category'     => $vehicle['category'] ?? 'regular',
            ':notes'        => $vehicle['notes'] ?? null,
            ':active'       => $vehicle['is_active'] ?? 1,
            ':visits'       => $vehicle['visit_count'] ?? 0,
            ':frequent'     => $vehicle['is_frequent'] ?? 0,
            ':destination'  => $vehicle['default_destination'] ?? null,
            ':last_visit'   => $vehicle['last_visit_at'] ?? null,
            ':driver'       => $vehicle['driver_name'] ?? null,
            ':driver_phone' => $vehicle['driver_phone'] ?? null,
            ':archived'     => $vehicle['profile_archived'] ?? 0,
            ':reset_at'     => $vehicle['profile_reset_at'] ?? null,
            ':created_at'   => $vehicle['created_at'],
        ]);
    }

    private static function ensureStateTable(PDO $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS ' . self::STATE_TABLE . ' (
                state_key VARCHAR(64) NOT NULL PRIMARY KEY,
                state_value VARCHAR(255) NOT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
    }

    private static function ensureMediaTable(PDO $db): void
    {
        $db->exec('
            CREATE TABLE IF NOT EXISTS ' . self::MEDIA_TABLE . ' (
                id BIGINT AUTO_INCREMENT PRIMARY KEY,
                local_path VARCHAR(255) NOT NULL,
                object_key VARCHAR(255) NOT NULL,
                public_url VARCHAR(512) NULL,
                content_type VARCHAR(80) NOT NULL DEFAULT "image/jpeg",
                size_bytes INT UNSIGNED NOT NULL DEFAULT 0,
                sha256 CHAR(64) NULL,
                etag VARCHAR(128) NULL,
                status ENUM("UPLOADED","FAILED") NOT NULL DEFAULT "UPLOADED",
                last_error VARCHAR(255) NULL,
                uploaded_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_sync_media_local_path (local_path),
                INDEX idx_sync_media_status_uploaded (status, uploaded_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4
        ');
    }

    private static function getState(PDO $db, string $key, string $default): string
    {
        $stmt = $db->prepare('SELECT state_value FROM ' . self::STATE_TABLE . ' WHERE state_key = ?');
        $stmt->execute([$key]);
        $value = $stmt->fetchColumn();
        return $value === false ? $default : (string)$value;
    }

    private static function setState(PDO $db, string $key, string $value): void
    {
        $db->prepare('
            INSERT INTO ' . self::STATE_TABLE . ' (state_key, state_value) VALUES (?, ?)
            ON DUPLICATE KEY UPDATE state_value = VALUES(state_value)
        ')->execute([$key, $value]);
    }

    private static function recordHealth(PDO $db, string $message): void
    {
        self::ensureStateTable($db);
        self::setState($db, 'last_success_at', (string)time());
        $db->prepare('
            INSERT INTO device_health (device, status, last_checked_at, message)
            VALUES ("cloud_sync", "OK", NOW(), :message)
            ON DUPLICATE KEY UPDATE status = "OK", last_checked_at = NOW(), message = VALUES(message)
        ')->execute([':message' => substr($message, 0, 255)]);
        $db->prepare('
            INSERT INTO device_health (device, status, last_checked_at, message)
            VALUES ("internet", "OK", NOW(), "Cloud Mirror reachable from Mother PC")
            ON DUPLICATE KEY UPDATE status = "OK", last_checked_at = NOW(), message = VALUES(message)
        ')->execute();
    }
}
