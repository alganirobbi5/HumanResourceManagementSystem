<?php

require_once __DIR__ . '/../common/DBConnection.php';

class NotificationService
{
    private $db;
    private static $companyColumn = null;

    public function __construct(DBConnection $db = null)
    {
        $this->db = $db ?: new DBConnection();
    }

    /** Kolom company_id tidak ada di semua skema lama; deteksi sekali saja. */
    private function hasCompanyColumn()
    {
        if (self::$companyColumn !== null) {
            return self::$companyColumn;
        }
        try {
            $stmt = $this->db->getPdo()->query("SHOW COLUMNS FROM notifications LIKE 'company_id'");
            self::$companyColumn = $stmt && $stmt->fetch() !== false;
        } catch (Throwable $e) {
            self::$companyColumn = false;
        }
        return self::$companyColumn;
    }

    public function notifyUser($userId, $title, $message, $type = 'general', $entityType = null, $entityId = null, $companyId = null)
    {
        if (!$userId) {
            return false;
        }
        $cols = 'recipient_user_id, title, message, type, related_entity_type, related_entity_id';
        $ph = '(?, ?, ?, ?, ?, ?)';
        $params = array((int)$userId, $title, $message, $type, $entityType, $entityId !== null ? (int)$entityId : null);
        $colList = $cols;
        if ($companyId !== null && $this->hasCompanyColumn()) {
            $colList = 'company_id, ' . $cols;
            array_unshift($params, (int)$companyId);
            $ph = '(?, ?, ?, ?, ?, ?, ?)';
        }
        $sql = 'INSERT INTO notifications (' . $colList . ') VALUES (' . $ph . ')';
        $this->db->run($sql, $params);

        return true;
    }

    public function notifyHr($title, $message, $type = 'general', $entityType = null, $entityId = null)
    {
        $rows = $this->db->selectAll("SELECT id FROM users WHERE role = 'hr' AND is_active = 1");
        foreach ($rows as $row) {
            $this->notifyUser($row['id'], $title, $message, $type, $entityType, $entityId);
        }
    }

    public function notifyLeaders($title, $message, $type = 'general', $entityType = null, $entityId = null, $excludeUserId = null)
    {
        $sql = "SELECT DISTINCT u.id FROM leave_leaders ll
                JOIN users u ON u.id = ll.user_id
                WHERE u.is_active = 1";
        $params = array();
        if ($excludeUserId !== null) {
            $sql .= ' AND u.id <> ?';
            $params[] = (int)$excludeUserId;
        }
        try {
            $rows = $this->db->selectAll($sql, $params);
        } catch (Exception $e) {
            return;
        }
        foreach ($rows as $row) {
            $this->notifyUser($row['id'], $title, $message, $type, $entityType, $entityId);
        }
    }

    public function notifyAllExceptSuperAdmin($title, $message, $type = 'general', $entityType = null, $entityId = null, $companyId = null)
    {
        $sql = "SELECT id FROM users WHERE is_active = 1";
        $params = array();
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $rows = $this->db->selectAll($sql, $params);
        foreach ($rows as $row) {
            $this->notifyUser($row['id'], $title, $message, $type, $entityType, $entityId);
        }
    }

    public function notifyEmployee($employeeId, $title, $message, $type = 'general', $entityType = null, $entityId = null)
    {
        if (!$employeeId) {
            return false;
        }
        $user = $this->db->selectOne(
            'SELECT id FROM users WHERE employee_id = ? AND is_active = 1 ORDER BY id LIMIT 1',
            array((int)$employeeId)
        );
        if (!$user) {
            return false;
        }
        return $this->notifyUser($user['id'], $title, $message, $type, $entityType, $entityId);
    }

    /** Kirim notifikasi ke sekumpulan user_id (mis. penerima pengumuman) secara batch. */
    public function notifyUsers($userIds, $title, $message, $type = 'general', $entityType = null, $entityId = null, $companyId = null)
    {
        $ids = array();
        foreach ($userIds as $userId) {
            $uid = (int)$userId;
            if ($uid > 0 && !in_array($uid, $ids, true)) {
                $ids[] = $uid;
            }
        }
        if (!$ids) {
            return 0;
        }

        $withCompany = $companyId !== null && $this->hasCompanyColumn();
        $cols = 'recipient_user_id, title, message, type, related_entity_type, related_entity_id';
        if ($withCompany) {
            $cols = 'company_id, ' . $cols;
        }
        $rowPlaceholder = $withCompany ? '(?, ?, ?, ?, ?, ?, ?)' : '(?, ?, ?, ?, ?, ?)';
        $inserted = 0;
        foreach (array_chunk($ids, 200) as $chunk) {
            $sql = 'INSERT INTO notifications (' . $cols . ') VALUES '
                . implode(', ', array_fill(0, count($chunk), $rowPlaceholder));
            $params = array();
            foreach ($chunk as $uid) {
                if ($withCompany) {
                    $params[] = (int)$companyId;
                }
                array_push($params, $uid, $title, $message, $type, $entityType, $entityId !== null ? (int)$entityId : null);
            }
            try {
                $this->db->run($sql, $params);
                $inserted += count($chunk);
            } catch (Throwable $e) {
                error_log('[notif] batch insert gagal: ' . $e->getMessage());
                foreach ($chunk as $uid) {
                    try {
                        $this->notifyUser($uid, $title, $message, $type, $entityType, $entityId, $companyId);
                        $inserted++;
                    } catch (Throwable $inner) {
                        error_log('[notif] insert per-user gagal: ' . $inner->getMessage());
                    }
                }
            }
        }
        return $inserted;
    }

    /** Kirim notifikasi ke seluruh karyawan aktif perusahaan (null = semua perusahaan). */
    public function notifyEmployeesByCompany($companyId, $title, $message, $type = 'general', $entityType = null, $entityId = null)
    {
        $sql = 'SELECT u.id FROM users u WHERE u.is_active = 1';
        $params = array();
        if ($companyId !== null) {
            $sql .= ' AND u.company_id = ?';
            $params[] = (int)$companyId;
        }
        $rows = $this->db->selectAll($sql, $params);
        $ids = array();
        foreach ($rows as $row) {
            $ids[] = (int)$row['id'];
        }
        return $this->notifyUsers($ids, $title, $message, $type, $entityType, $entityId, $companyId);
    }

    public function forUser($userId, $limit = 10, $onlyUnread = false)
    {
        $sql = 'SELECT * FROM notifications WHERE recipient_user_id = ?'
            . ($onlyUnread ? ' AND read_at IS NULL' : '')
            . ' ORDER BY id DESC LIMIT ' . (int)$limit;
        return $this->db->selectAll($sql, array((int)$userId));
    }

    public function unreadCount($userId)
    {
        $row = $this->db->selectOne(
            'SELECT COUNT(id) AS total FROM notifications WHERE recipient_user_id = ? AND read_at IS NULL',
            array((int)$userId)
        );
        return $row ? (int)$row['total'] : 0;
    }

    public function markRead($userId, $id = null)
    {
        if ($id !== null) {
            $this->db->run(
                'UPDATE notifications SET read_at = NOW() WHERE id = ? AND recipient_user_id = ? AND read_at IS NULL',
                array((int)$id, (int)$userId)
            );
        } else {
            $this->db->run(
                'UPDATE notifications SET read_at = NOW() WHERE recipient_user_id = ? AND read_at IS NULL',
                array((int)$userId)
            );
        }
    }
}
