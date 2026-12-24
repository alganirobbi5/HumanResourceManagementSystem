<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/LeaveLeaderService.php';

class IzinKeluarService
{
    private $pdo;
    private $leaders;

    public function __construct(PDO $pdo = null)
    {
        $this->pdo = $pdo ?: DBConnection::get();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->ensureTable();
        $this->leaders = new LeaveLeaderService($this->pdo);
    }

    /** Pastikan tabel dan kolom tersedia walau migrasi belum dijalankan manual. */
    private function ensureTable()
    {
        $sql = 'CREATE TABLE IF NOT EXISTS izin_keluar (
            id INT(11) NOT NULL AUTO_INCREMENT,
            employee_id INT(11) NOT NULL,
            tanggal DATE NOT NULL,
            jam_keluar TIME NOT NULL,
            jam_kembali TIME NULL DEFAULT NULL,
            kembali_ke_kantor TINYINT(1) NOT NULL DEFAULT 1,
            kategori VARCHAR(100) NOT NULL DEFAULT "Keperluan Pribadi",
            alasan TEXT NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT "pending",
            approved_by INT(11) NULL DEFAULT NULL,
            catatan_hr TEXT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            KEY idx_izin_keluar_employee (employee_id),
            KEY idx_izin_keluar_status (status),
            KEY idx_izin_keluar_tanggal (tanggal)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4';
        try {
            $exists = $this->pdo->query("SHOW TABLES LIKE 'izin_keluar'");
            if (!$exists || !$exists->fetch()) {
                $this->pdo->exec($sql);
             }
            $columns = array(
                'company_id' => 'INT(11) NULL DEFAULT NULL',
                'leader_user_id' => 'INT(11) NULL DEFAULT NULL',
                'approved_by_user_id' => 'INT(11) NULL DEFAULT NULL',
                'approved_by_name' => 'VARCHAR(150) NULL DEFAULT NULL',
                'catatan_leader' => 'TEXT NULL',
                'decided_at' => 'DATETIME NULL DEFAULT NULL',
            );
            foreach ($columns as $name => $definition) {
                if (!$this->pdo->query("SHOW COLUMNS FROM izin_keluar LIKE '" . $name . "'")->fetch()) {
                    $this->pdo->exec('ALTER TABLE izin_keluar ADD COLUMN ' . $name . ' ' . $definition);
                 }
             }
         } catch (PDOException $e) {
            // Biarkan method yang dipakai yang melaporkan kegagalan.
         }
    }

    private function validDate($value)
    {
        if (!is_string($value) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
            return false;
         }
        return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    private function validTime($value)
    {
        if (!is_string($value) || !preg_match('/^(\d{2}):(\d{2})$/', $value, $m)) {
            return false;
         }
        return (int)$m[1] >= 0 && (int)$m[1] <= 23 && (int)$m[2] >= 0 && (int)$m[2] <= 59;
    }

    private function baseSelect()
    {
        return 'SELECT i.*, e.first_name, e.last_name, e.user_name, e.department_id,
                  e.mobile_no AS phone, COALESCE(d.name, "-") AS department_name,
                  CONCAT_WS(" ", e.first_name, e.last_name) AS nama_lengkap,
                 CONCAT_WS(" ", lu.first_name, lu.last_name) AS target_leader_name
                 FROM izin_keluar i
                 LEFT JOIN employees e ON e.id = i.employee_id
                 LEFT JOIN departments d ON d.id = e.department_id
                 LEFT JOIN users luser ON luser.id = i.leader_user_id
                 LEFT JOIN employees lu ON lu.id = luser.employee_id';
    }

    private function find($id, $companyId = null)
    {
        $sql = $this->baseSelect() . ' WHERE i.id = ?';
        $params = array((int)$id);
        if ($companyId !== null) {
            $sql .= ' AND i.company_id = ?';
            $params[] = (int)$companyId;
         }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function createRequest($employeeId, array $input, $companyId = null, $currentUserId = null)
    {
        $employeeId = (int)$employeeId;
        if ($employeeId <= 0) {
            throw new InvalidArgumentException('Karyawan tidak valid', 422);
         }

        $leaderInput = 0;
        foreach (array('leader_user_id', 'leader_id', 'slt_id', 'approver_id') as $leaderKey) {
            if (isset($input[$leaderKey]) && (int)$input[$leaderKey] > 0) {
                $leaderInput = (int)$input[$leaderKey];
                break;
             }
         }
        $leaderUserId = $this->leaders->resolveLeaderUserId($leaderInput, $companyId);
        if ($leaderUserId <= 0) {
            $leaderUserId = isset($input['leader_user_id']) ? (int)$input['leader_user_id'] : 0;
         }
        if ($currentUserId !== null && $leaderUserId === (int)$currentUserId) {
            throw new InvalidArgumentException('Tidak dapat memilih diri sendiri sebagai pemberi persetujuan', 422);
         }
        if ($leaderUserId <= 0 || !$this->leaders->isApproverFor($leaderUserId, $employeeId, $companyId)) {
            throw new InvalidArgumentException('Pemberi persetujuan yang dipilih bukan Head/Atasan Divisi Anda. Muat ulang lalu pilih kembali', 422);
         }

        $tanggal = isset($input['tanggal']) ? trim((string)$input['tanggal']) : '';
        $jamKeluar = isset($input['jam_keluar']) ? trim((string)$input['jam_keluar']) : '';
        $jamKembali = isset($input['jam_kembali']) ? trim((string)$input['jam_kembali']) : '';
        $kembali = array_key_exists('kembali_ke_kantor', $input)
            ? ((int)$input['kembali_ke_kantor'] === 1 ? 1 : 0) : 1;
        $kategori = isset($input['kategori']) ? trim((string)$input['kategori']) : '';
        $alasan = isset($input['alasan']) ? trim((string)$input['alasan']) : '';

        if (!$this->validDate($tanggal)) {
            throw new InvalidArgumentException('Format tanggal tidak valid (YYYY-MM-DD)', 422);
         }
        if (!$this->validTime($jamKeluar)) {
            throw new InvalidArgumentException('Format jam_keluar tidak valid (HH:MM)', 422);
         }
        if ($kembali === 1 && $jamKembali === '') {
            throw new InvalidArgumentException('jam_kembali wajib diisi jika kembali ke kantor', 422);
         }
        if ($jamKembali !== '' && !$this->validTime($jamKembali)) {
            throw new InvalidArgumentException('Format jam_kembali tidak valid (HH:MM)', 422);
         }
        if ($kategori === '' || $alasan === '') {
            throw new InvalidArgumentException('Kategori dan alasan wajib diisi', 422);
         }

        $columns = 'employee_id, tanggal, jam_keluar, jam_kembali, kembali_ke_kantor,
                    kategori, alasan, status, leader_user_id';
        $values = array(
            $employeeId,
            $tanggal,
            $jamKeluar . ':00',
            $jamKembali !== '' ? $jamKembali . ':00' : null,
            $kembali,
            $kategori,
            $alasan,
            'pending',
            $leaderUserId,
        );
        if ($companyId !== null) {
            $columns .= ', company_id';
            $values[] = (int)$companyId;
         }
        $stmt = $this->pdo->prepare(
            'INSERT INTO izin_keluar (' . $columns . ')
             VALUES (' . implode(', ', array_fill(0, count($values), '?')) . ')'
        );
        $stmt->execute($values);
        return $this->find((int)$this->pdo->lastInsertId(), $companyId);
    }

    private function listConditions($status, $tanggal, $companyId, $filters, $employeeId = null, $leaderUserId = null)
    {
        $conditions = array();
        $params = array();

        if ($companyId !== null) {
            $conditions[] = 'i.company_id = ?';
            $params[] = (int)$companyId;
         }
        if ($employeeId !== null) {
            $conditions[] = (int)$employeeId > 0 ? 'i.employee_id = ?' : '1 = 0';
            if ((int)$employeeId > 0) {
                $params[] = (int)$employeeId;
             }
         }
        if ($leaderUserId !== null && (int)$leaderUserId > 0) {
            $conditions[] = 'i.leader_user_id = ?';
            $params[] = (int)$leaderUserId;
         }
        if ($status !== null && $status !== '' && strcasecmp((string)$status, 'all') !== 0) {
            $conditions[] = 'i.status = ?';
            $params[] = (string)$status;
         }

        $date = $tanggal !== null ? trim((string)$tanggal) : '';
        if ($date === '') {
            foreach (array('date', 'tanggal') as $key) {
                if (isset($filters[$key]) && trim((string)$filters[$key]) !== '') {
                    $date = trim((string)$filters[$key]);
                    break;
                 }
             }
         }
        if ($date !== '' && $this->validDate($date)) {
            $conditions[] = 'i.tanggal = ?';
            $params[] = $date;
         }

        $month = 0;
        foreach (array('month', 'bulan') as $key) {
            if (isset($filters[$key]) && (int)$filters[$key] > 0) {
                $month = (int)$filters[$key];
                break;
             }
         }
        if ($month >= 1 && $month <= 12) {
            $conditions[] = 'MONTH(i.tanggal) = ?';
            $params[] = $month;
         }

        $year = 0;
        foreach (array('year', 'tahun') as $key) {
            if (isset($filters[$key]) && (int)$filters[$key] > 0) {
                $year = (int)$filters[$key];
                break;
             }
         }
        if ($year >= 1970 && $year <= 9999) {
            $conditions[] = 'YEAR(i.tanggal) = ?';
            $params[] = $year;
         }

        $category = '';
        foreach (array('category', 'kategori') as $key) {
            if (isset($filters[$key]) && trim((string)$filters[$key]) !== '') {
                $category = trim((string)$filters[$key]);
                break;
             }
         }
        if ($category !== '' && strcasecmp($category, 'semua') !== 0) {
            $conditions[] = 'i.kategori = ?';
            $params[] = $category;
         }

        $search = '';
        foreach (array('search', 'keyword', 'nama', 'q') as $key) {
            if (isset($filters[$key]) && trim((string)$filters[$key]) !== '') {
                $search = trim((string)$filters[$key]);
                break;
             }
         }
        if ($search !== '') {
            $keyword = '%' . $search . '%';
            $conditions[] = '(e.first_name LIKE ? OR e.last_name LIKE ? OR e.user_name LIKE ? OR i.kategori LIKE ? OR i.alasan LIKE ?)';
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
            $params[] = $keyword;
         }

        return array(
            'sql' => $conditions ? ' WHERE ' . implode(' AND ', $conditions) : '',
            'params' => $params
        );
    }

    private function listOrdered($condition)
    {
        $stmt = $this->pdo->prepare(
            $this->baseSelect() . $condition['sql'] . ' ORDER BY i.tanggal DESC, i.jam_keluar DESC, i.id DESC'
        );
        $stmt->execute($condition['params']);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function listByEmployee($employeeId, $status = null, $companyId = null, $filters = array())
    {
        return $this->listOrdered($this->listConditions($status, null, $companyId, $filters, $employeeId));
    }

    public function listForLeader($leaderUserId, $status = null, $tanggal = null, $companyId = null, $filters = array())
    {
        return $this->listOrdered($this->listConditions($status, $tanggal, $companyId, $filters, null, $leaderUserId));
    }

    public function listAll($status = null, $tanggal = null, $companyId = null, $filters = array())
    {
        return $this->listOrdered($this->listConditions($status, $tanggal, $companyId, $filters));
    }

    public function decide($id, $decision, $leaderUserId, $catatanLeader = null, $companyId = null)
    {
        $decision = strtolower(trim((string)$decision));
        if (!in_array($decision, array('approved', 'rejected'), true)) {
            throw new InvalidArgumentException('Keputusan harus approved atau rejected', 422);
         }
        $leaderUserId = (int)$leaderUserId;
        $roleStmt = null;
        try {
            $roleStmt = $this->pdo->prepare('SELECT role FROM users WHERE id = ? LIMIT 1');
            $roleStmt->execute(array($leaderUserId));
         } catch (PDOException $e) {
            $roleStmt = null;
         }
        $roleLower = $roleStmt ? strtolower(trim((string)$roleStmt->fetchColumn())) : '';
        if (in_array($roleLower, array('hr', 'hrd'), true)) {
            throw new RuntimeException('Akun HR hanya dapat melihat riwayat cuti dan izin, tidak memiliki akses menyetujui atau membalas pengajuan', 403);
         }
        if (!$this->leaders->isLeader($leaderUserId, $companyId)) {
            throw new RuntimeException('Hanya Head/Atasan Divisi yang dapat menyetujui atau menolak izin keluar', 403);
         }
        $this->pdo->beginTransaction();
        try {
            $selectSql = 'SELECT id, employee_id, status, leader_user_id FROM izin_keluar WHERE id = ?';
            $selectParams = array((int)$id);
            if ($companyId !== null) {
                $selectSql .= ' AND company_id = ?';
                $selectParams[] = (int)$companyId;
             }
            $stmt = $this->pdo->prepare($selectSql . ' FOR UPDATE');
            $stmt->execute($selectParams);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                $this->pdo->rollBack();
                throw new InvalidArgumentException('Pengajuan izin keluar tidak ditemukan', 404);
             }
            if ($row['status'] !== 'pending') {
                $this->pdo->rollBack();
                throw new RuntimeException('Pengajuan sudah diproses sebelumnya', 409);
             }
            if (!empty($row['leader_user_id']) && (int)$row['leader_user_id'] !== $leaderUserId) {
                $this->pdo->rollBack();
                throw new RuntimeException('Pengajuan izin keluar ini ditujukan kepada Head/Atasan Divisi lain', 403);
             }
            if (!$this->leaders->canDecideRequest($leaderUserId, $row['leader_user_id'], $row['employee_id'], $companyId)) {
                $this->pdo->rollBack();
                throw new RuntimeException('Hanya Head/Atasan Divisi yang dapat menyetujui atau menolak izin keluar', 403);
             }

            $leaderName = $this->leaders->leaderName($leaderUserId, $companyId);
            $updateSql = 'UPDATE izin_keluar
                          SET status = ?, approved_by = ?, catatan_hr = ?,
                              approved_by_user_id = ?, approved_by_name = ?, catatan_leader = ?,
                              decided_at = NOW()
                          WHERE id = ? AND status = "pending"';
            $updateParams = array(
                $decision,
                $leaderUserId,
                $catatanLeader,
                $leaderUserId,
                $leaderName,
                $catatanLeader,
                (int)$id,
            );
            if ($companyId !== null) {
                $updateSql .= ' AND company_id = ?';
                $updateParams[] = (int)$companyId;
             }
            $this->pdo->prepare($updateSql)->execute($updateParams);
            $this->pdo->commit();
         } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
             }
            throw $e;
         }
        return $this->find((int)$id, $companyId);
    }
}
