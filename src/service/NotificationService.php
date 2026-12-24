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
        $ph = '?, ?, ?, ?, ?, ?';
        $params = array((int)$userId, $title, $message, $type, $entityType, $entityId !== null ? (int)$entityId : null);
        $colList = $cols;
        if ($companyId !== null && $this->hasCompanyColumn()) {
            $colList = 'company_id, ' . $cols;
            array_unshift($params, (int)$companyId);
            $ph = '?, ?, ?, ?, ?, ?, ?';
        }
        $sql = 'INSERT INTO notifications (' . $colList . ') VALUES (' . $ph . ')';
        $this->db->run($sql, $params);

        return true;
    }

    /**
     * Perusahaan pelaku yang sedang login. Dipakai agar notifikasi HR dan
     * leader tidak menyeberang ke perusahaan lain. Null = tanpa batas.
     */
    private function actorCompanyId()
    {
        return class_exists('Auth', false) ? Auth::companyId() : null;
    }

    public function notifyHr($title, $message, $type = 'general', $entityType = null, $entityId = null)
    {
        $sql = "SELECT id FROM users WHERE role = 'hr' AND is_active = 1";
        $params = array();
        $companyId = $this->actorCompanyId();
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $rows = $this->db->selectAll($sql, $params);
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
        $companyId = $this->actorCompanyId();
        if ($companyId !== null) {
            $sql .= ' AND u.company_id = ?';
            $params[] = (int)$companyId;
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

    private function employeeFullName($employeeId)
    {
        $row = $this->db->selectOne(
            'SELECT first_name, last_name FROM employees WHERE id = ? LIMIT 1',
            array((int)$employeeId)
        );
        $name = $row ? trim((string)$row['first_name'] . ' ' . (string)$row['last_name']) : '';
        return $name !== '' ? $name : 'Karyawan';
    }

    /** Kabari Head/Atasan Divisi tujuan dan HR. Gagal kirim tidak membatalkan cuti. */
    public function leaveSubmitted($leaveId, $employeeId, $leaderUserId, $startDate, $endDate)
    {
        try {
            $title = 'Pengajuan Cuti Baru';
            $message = $this->employeeFullName($employeeId) . ' mengajukan cuti ('
                . $startDate . ' s/d ' . $endDate . ') menunggu persetujuan.';
            $this->notifyUser((int)$leaderUserId, $title, $message, 'leave_request', 'leave_request', $leaveId);
            $this->notifyHr($title, $message, 'leave_request', 'leave_request', $leaveId);
        } catch (Throwable $e) {
            error_log('[notif] pengajuan cuti: ' . $e->getMessage());
        }
    }

    /** Kabari pemohon, HR, dan pegawai pengganti setelah cuti diputuskan. */
    public function leaveDecided(array $leave, $approved, $leaderName, $note = '')
    {
        try {
            $id = (int)$leave['id'];
            $name = $this->employeeFullName($leave['employee_id']);
            $period = $leave['leave_from'] . ' s/d ' . $leave['leave_to'];
            $reason = trim((string)$note) !== '' ? ' Catatan: ' . trim((string)$note) : '';
            $this->notifyEmployee(
                (int)$leave['employee_id'],
                $approved ? 'Pengajuan Cuti Disetujui' : 'Pengajuan Cuti Ditolak',
                'Pengajuan cuti Anda (' . $period . ') ' . ($approved ? 'telah disetujui.' : 'ditolak.') . $reason,
                'leave_request',
                'leave_request',
                $id
            );
            $this->notifyHr(
                $approved ? 'Cuti Disetujui Head/Atasan Divisi' : 'Cuti Ditolak Head/Atasan Divisi',
                $leaderName . ($approved ? ' menyetujui' : ' menolak') . ' cuti karyawan ' . $name . ' (' . $period . ').',
                'leave_request',
                'leave_request',
                $id
            );
            if ($approved && !empty($leave['replacement_employee_id'])) {
                $this->notifyEmployee(
                    (int)$leave['replacement_employee_id'],
                    'Anda Ditunjuk Sebagai Pegawai Pengganti',
                    'Anda ditunjuk sebagai pengganti cuti ' . $name . ' pada periode ' . $period . '.',
                    'leave_request',
                    'leave_request',
                    $id
                );
            }
        } catch (Throwable $e) {
            error_log('[notif] keputusan cuti: ' . $e->getMessage());
        }
    }

    /** Kabar pengajuan performance. Gagal kirim tidak membatalkan prosesnya. */
    public function performanceSubmitted(array $row)
    {
        $this->performance((int)$row['atasan_tujuan_id'], $row, 'Pengajuan Performance Baru',
            $this->safeName($row['employee_id']) . ' mengajukan performance "' . $row['judul'] . '" menunggu tinjauan Anda.');
    }

    public function performanceAssigned(array $row)
    {
        $this->performance($this->userIdOfEmployee($row['target_employee_id']), $row, 'Anda Dipilih pada Performance',
            'Anda dipilih untuk menindaklanjuti performance "' . $row['judul'] . '".');
    }

    /** Revisi atau komentar: kabari pihak selain pengirimnya. */
    public function performanceReplied(array $row, $actorUserId, $title, $action)
    {
        $recipients = array(
            (int)$row['atasan_tujuan_id'],
            $this->userIdOfEmployee($row['employee_id']),
            $this->userIdOfEmployee(isset($row['target_employee_id']) ? $row['target_employee_id'] : 0),
        );
        $actor = $this->safeUserName($actorUserId);
        foreach (array_unique($recipients) as $userId) {
            if ($userId > 0 && $userId !== (int)$actorUserId) {
                $this->performance($userId, $row, $title, $actor . ' ' . $action . ' performance "' . $row['judul'] . '".');
            }
        }
    }

    public function performanceReviewed(array $row)
    {
        $titles = array(
            'approved' => 'Performance Disetujui',
            'need_revise' => 'Performance Perlu Revisi',
            'feedback' => 'Masukan untuk Performance Anda',
            'need_action' => 'Performance Perlu Tindakan',
        );
        $status = (string)$row['status'];
        $note = trim((string)(isset($row['reviewer_notes']) ? $row['reviewer_notes'] : ''));
        $this->performance(
            $this->userIdOfEmployee($row['employee_id']),
            $row,
            isset($titles[$status]) ? $titles[$status] : 'Status Performance Diperbarui',
            'Performance "' . $row['judul'] . '" sudah ditinjau Head/Atasan Divisi.' . ($note !== '' ? ' Catatan: ' . $note : '')
        );
    }

    private function performance($userId, array $row, $title, $message)
    {
        try {
            $this->notifyUser((int)$userId, $title, $message, 'performance', 'performance', (int)$row['id']);
        } catch (Throwable $e) {
            error_log('[notif] performance: ' . $e->getMessage());
        }
    }

    /** Pengajuan resign yang menunggu: ke head divisi, atau ke HR bila tanpa head. */
    public function resignWaiting($id, $employeeId, $status, array $heads, $cancelled = false)
    {
        try {
            $name = $this->employeeFullName($employeeId);
            $title = $cancelled ? 'Pengajuan Resign Dibatalkan' : 'Pengajuan Resign Baru';
            $message = $cancelled
                ? $name . ' membatalkan pengajuan resign.'
                : $name . ' mengajukan resign, menunggu persetujuan Anda.';
            if ($status !== 'pending_leader') {
                $this->notifyHr($title, $message, 'resign', 'resign_request', $id);
                return;
            }
            foreach ($heads as $head) {
                $this->notifyUser((int)$head['user_id'], $title, $message, 'resign', 'resign_request', $id);
            }
        } catch (Throwable $e) {
            error_log('[notif] pengajuan resign: ' . $e->getMessage());
        }
    }

    /**
     * Keputusan resign, dari head divisi atau HR ($byHr).
     */
    public function resignDecided(array $row, $status, $byHr, $note = '')
    {
        try {
            $id = (int)$row['id'];
            $catatan = trim((string)$note) !== '' ? ' Catatan: ' . trim((string)$note) : '';
            if ($status === 'rejected') {
                $title = 'Pengajuan Resign Ditolak';
                $message = 'Pengajuan resign Anda ditolak ' . ($byHr ? 'HR.' : 'Head/Atasan Divisi.') . $catatan;
            } elseif ($byHr) {
                $title = 'Pengajuan Resign Disetujui';
                $message = 'Pengajuan resign Anda telah disetujui HR.' . $catatan;
            } else {
                $title = 'Resign Disetujui Head/Atasan Divisi';
                $message = 'Pengajuan resign Anda diteruskan ke HR.' . $catatan;
            }
            $this->notifyUser($this->userIdOfEmployee($row['employee_id']), $title, $message, 'resign', 'resign_request', $id);
            $name = $this->employeeFullName($row['employee_id']);
            if (!$byHr && $status === 'pending') {
                $this->notifyHr('Pengajuan Resign Menunggu HR',
                    'Resign ' . $name . ' sudah disetujui Head/Atasan Divisi, menunggu keputusan HR.',
                    'resign', 'resign_request', $id);
            } elseif ($byHr && !empty($row['leader_id'])) {
                $this->notifyUser((int)$row['leader_id'],
                    $status === 'approved' ? 'Resign Disetujui HR' : 'Resign Ditolak HR',
                    'Pengajuan resign ' . $name . ($status === 'approved' ? ' disetujui HR.' : ' ditolak HR.'),
                    'resign', 'resign_request', $id);
            }
        } catch (Throwable $e) {
            error_log('[notif] keputusan resign: ' . $e->getMessage());
        }
    }

    private function safeName($employeeId)
    {
        try {
            return $this->employeeFullName($employeeId);
        } catch (Throwable $e) {
            return 'Karyawan';
        }
    }

    private function safeUserName($userId)
    {
        try {
            $row = $this->db->selectOne('SELECT employee_id, username FROM users WHERE id = ? LIMIT 1', array((int)$userId));
            if ($row && (int)$row['employee_id'] > 0) {
                return $this->employeeFullName($row['employee_id']);
            }
            return $row ? (string)$row['username'] : 'Karyawan';
        } catch (Throwable $e) {
            return 'Karyawan';
        }
    }

    private function userIdOfEmployee($employeeId)
    {
        if ((int)$employeeId <= 0) {
            return 0;
        }
        try {
            $row = $this->db->selectOne(
                'SELECT id FROM users WHERE employee_id = ? ORDER BY is_active DESC, id LIMIT 1',
                array((int)$employeeId)
            );
            return $row ? (int)$row['id'] : 0;
        } catch (Throwable $e) {
            return 0;
        }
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
