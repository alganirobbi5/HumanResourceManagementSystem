<?php

require_once __DIR__ . '/../common/DBConnection.php';

class LeaveLeaderService
{
    const NOT_LEADER_MESSAGE = 'Hanya Head/Atasan Divisi yang dapat menyetujui atau menolak pengajuan.';
    const NOT_HEAD_MESSAGE = 'Karyawan belum ditetapkan sebagai Head/Atasan Divisi pada Struktur Company';
    const PENDING_REQUESTS_MESSAGE = 'Head/Atasan Divisi masih memiliki pengajuan menunggu persetujuan';

    private $pdo;

    public function __construct(PDO $pdo = null)
    {
        $this->pdo = $pdo ?: DBConnection::get();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->ensureSchema();
    }

    /** Pengaman runtime bila migrasi belum dijalankan manual. */
    private function ensureSchema()
    {
        try {
            $exists = $this->pdo->query("SHOW TABLES LIKE 'leave_leaders'")->fetchColumn();
            if (!$exists) {
                $this->pdo->exec('CREATE TABLE IF NOT EXISTS leave_leaders (
                    id INT(11) NOT NULL AUTO_INCREMENT,
                    user_id INT(11) NOT NULL UNIQUE,
                    employee_id INT(11) NULL DEFAULT NULL,
                    keterangan VARCHAR(100) NULL DEFAULT NULL,
                    jabatan VARCHAR(150) NULL DEFAULT NULL,
                    jabatan_id INT(11) NULL DEFAULT NULL,
                    company_id INT(11) NULL DEFAULT NULL,
                    added_by INT(11) NOT NULL,
                    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_leave_leaders_employee (employee_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
            }
            $schema = (string)$this->pdo->query('SELECT DATABASE()')->fetchColumn();
            if ($schema !== '') {
                $infoColStmt = $this->pdo->prepare(
                    'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
                );
                if ($this->pdo->query("SHOW TABLES LIKE 'leave_leaders'")->fetchColumn()) {
                    $infoColStmt->execute(array($schema, 'leave_leaders', 'jabatan'));
                    if ($infoColStmt->fetchColumn() === false) {
                        $this->pdo->exec('ALTER TABLE leave_leaders ADD COLUMN jabatan VARCHAR(150) NULL DEFAULT NULL AFTER keterangan');
                    }
                    $infoColStmt->execute(array($schema, 'leave_leaders', 'jabatan_id'));
                    if ($infoColStmt->fetchColumn() === false) {
                        $this->pdo->exec('ALTER TABLE leave_leaders ADD COLUMN jabatan_id INT(11) NULL DEFAULT NULL AFTER jabatan');
                    }
                    $infoColStmt->execute(array($schema, 'leave_leaders', 'company_id'));
                    if ($infoColStmt->fetchColumn() === false) {
                        $this->pdo->exec('ALTER TABLE leave_leaders ADD COLUMN company_id INT(11) NULL DEFAULT NULL AFTER jabatan_id');
                    }
                }
                if ($this->pdo->query("SHOW TABLES LIKE 'employees'")->fetchColumn()) {
                    $infoColStmt->execute(array($schema, 'employees', 'jabatan'));
                    if ($infoColStmt->fetchColumn() === false) {
                        $this->pdo->exec('ALTER TABLE employees ADD COLUMN jabatan VARCHAR(150) NULL DEFAULT "" AFTER position_name');
                    }
                }
                $columns = array(
                    'leader_user_id' => 'INT(11) NULL DEFAULT NULL',
                    'approved_by_user_id' => 'INT(11) NULL DEFAULT NULL',
                    'approved_by_name' => 'VARCHAR(150) NULL DEFAULT NULL',
                    'catatan_leader' => 'TEXT NULL',
                    'decided_at' => 'DATETIME NULL DEFAULT NULL',
                );
                foreach (array('leave_requests', 'leaves', 'employee_leavs') as $table) {
                    if (!$this->pdo->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn()) {
                        continue;
                    }
                    foreach ($columns as $name => $definition) {
                        $infoColStmt->execute(array($schema, $table, $name));
                        if ($infoColStmt->fetchColumn() === false) {
                            $this->pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN ' . $name . ' ' . $definition);
                        }
                    }
                }
            } else {
                // Fallback jika DATABASE() kosong
                if ($this->pdo->query("SHOW TABLES LIKE 'leave_leaders'")->fetchColumn()) {
                    if (!$this->pdo->query("SHOW COLUMNS FROM leave_leaders LIKE 'jabatan'")->fetch()) {
                        $this->pdo->exec('ALTER TABLE leave_leaders ADD COLUMN jabatan VARCHAR(150) NULL DEFAULT NULL AFTER keterangan');
                    }
                    if (!$this->pdo->query("SHOW COLUMNS FROM leave_leaders LIKE 'jabatan_id'")->fetch()) {
                        $this->pdo->exec('ALTER TABLE leave_leaders ADD COLUMN jabatan_id INT(11) NULL DEFAULT NULL AFTER jabatan');
                    }
                    if (!$this->pdo->query("SHOW COLUMNS FROM leave_leaders LIKE 'company_id'")->fetch()) {
                        $this->pdo->exec('ALTER TABLE leave_leaders ADD COLUMN company_id INT(11) NULL DEFAULT NULL AFTER jabatan_id');
                    }
                }
                if ($this->pdo->query("SHOW TABLES LIKE 'employees'")->fetchColumn()) {
                    if (!$this->pdo->query("SHOW COLUMNS FROM employees LIKE 'jabatan'")->fetch()) {
                        $this->pdo->exec('ALTER TABLE employees ADD COLUMN jabatan VARCHAR(150) NULL DEFAULT "" AFTER position_name');
                    }
                }
            }
        } catch (PDOException $e) {
            // Biarkan method yang memakai tabel yang melaporkan kegagalan.
        }
    }

    private function hasColumn($table, $column)
    {
        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
            );
            $stmt->execute(array($table, $column));
            return $stmt->fetchColumn() !== false;
        } catch (PDOException $e) {
            try {
                return (bool)$this->pdo->query("SHOW COLUMNS FROM `" . str_replace('`', '', $table) . "` LIKE '" . str_replace("'", '', $column) . "'")->fetch();
            } catch (PDOException $e2) {
                return false;
            }
        }
    }

    private function employeeJabatanExpr($empAlias = 'e', $desigAlias = 'dg', $leaderAlias = 'll', $userAlias = 'u')
    {
        // Ekspresi identik untuk daftar, tabel, dan pilihan Head/Atasan Divisi.
        $leader = $leaderAlias !== null ? $leaderAlias : 'll';
        $parts = array();
        if ($this->hasColumn('leave_leaders', 'jabatan')) {
            $parts[] = 'NULLIF(' . $leader . '.jabatan, "")';
        }
        foreach (array('jabatan', 'position', 'position_name') as $col) {
            if ($this->hasColumn('employees', $col)) {
                $parts[] = 'NULLIF(' . $empAlias . '.' . $col . ', "")';
            }
        }
        if (!$parts) {
            return "''";
        }
        return 'COALESCE(' . implode(', ', $parts) . ', "")';
    }

    public function listLeaders($companyId = null)
    {
        $designationSelect = 'NULL AS designation_title';
        $designationJoin = '';
        $hasDesig = $this->hasColumn('employee_designations', 'title');
        $hasDesigId = $this->hasColumn('employees', 'designation_id');
        if ($hasDesig && $hasDesigId) {
            $designationSelect = 'dg.title AS designation_title';
            $designationJoin = ' LEFT JOIN employee_designations dg ON dg.id = e.designation_id';
        }
        $jabatanExpr = $this->employeeJabatanExpr('e', ($hasDesig && $hasDesigId) ? 'dg' : null, 'll');
        $hasHead = $this->hasColumn('divisions', 'head_employee_id');
        $sql = 'SELECT ll.id, ll.user_id, COALESCE(u.employee_id, ll.employee_id) AS employee_id, u.username, u.is_active,
                       CONCAT_WS(" ", e.first_name, e.last_name) AS nama_lengkap,
                       e.position_name, ' . $designationSelect . ',
                       d.name AS department_name, dv.name AS division_name,
                       ' . ($hasHead ? 'hd.head_divisions' : 'NULL') . ' AS head_divisions,
                       ll.keterangan, ' . $jabatanExpr . ' AS jabatan,
                       ll.created_at
                FROM leave_leaders ll
                LEFT JOIN users u ON u.id = ll.user_id
                LEFT JOIN employees e ON e.id = COALESCE(ll.employee_id, u.employee_id)'
                . $designationJoin . '
                LEFT JOIN departments d ON d.id = e.department_id
                LEFT JOIN divisions dv ON dv.id = e.division_id'
                // Digabung per ketua agar pemimpin beberapa divisi tetap satu baris.
                . ($hasHead ? ' LEFT JOIN (
                    SELECT head_employee_id, GROUP_CONCAT(name ORDER BY name SEPARATOR ", ") AS head_divisions
                    FROM divisions WHERE head_employee_id IS NOT NULL GROUP BY head_employee_id
                ) hd ON hd.head_employee_id = u.employee_id' : '');
        $params = array();
        if ($companyId !== null) {
            $sql .= ' WHERE COALESCE(ll.company_id, u.company_id) = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY ll.id DESC');
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $result = array();
        foreach ($rows as $row) {
            $fullName = trim((string)(isset($row['nama_lengkap']) ? $row['nama_lengkap'] : ''));
            if ($fullName === '') {
                $fullName = (string)(isset($row['username']) ? $row['username'] : '');
            }
            $jabatan = trim((string)(isset($row['jabatan']) ? $row['jabatan'] : ''));
            $isHead = isset($row['head_divisions']) && $row['head_divisions'] !== null;
            $divisionName = $isHead
                ? trim((string)$row['head_divisions'])
                : trim((string)(isset($row['division_name']) ? $row['division_name'] : ''));
            if ($isHead) {
                $jabatan = trim('Head Divisi ' . $divisionName);
            }
            $result[] = array(
                'id' => isset($row['id']) ? (int)$row['id'] : 0,
                'leave_leader_id' => isset($row['id']) ? (int)$row['id'] : 0,
                'employee_id' => isset($row['employee_id']) && $row['employee_id'] !== null ? (int)$row['employee_id'] : null,
                'user_id' => isset($row['user_id']) && $row['user_id'] !== null ? (int)$row['user_id'] : null,
                'full_name' => $fullName,
                'name' => $fullName,
                'nama' => $fullName,
                'user_name' => isset($row['username']) ? (string)$row['username'] : '',
                'is_active' => !isset($row['is_active']) || (int)$row['is_active'] === 1,
                'is_slt' => !$isHead,
                'is_head_divisi' => $isHead,
                'position_name' => isset($row['position_name']) ? (string)$row['position_name'] : '',
                'division_name' => $divisionName,
                'department_name' => isset($row['department_name']) ? (string)$row['department_name'] : '',
                'jabatan' => $jabatan,
                'position' => $jabatan,
                'keterangan' => isset($row['keterangan']) ? (string)$row['keterangan'] : '',
                'created_at' => isset($row['created_at']) ? (string)$row['created_at'] : ''
            );
        }
        // Ketua divisi dari Struktur Company otomatis menjadi pemberi persetujuan.
        foreach ($this->listEligibleUsers($companyId) as $head) {
            $nama = trim((string)$head['nama_lengkap']) !== '' ? trim((string)$head['nama_lengkap']) : (string)$head['username'];
            $result[] = array(
                'id' => 0,
                'leave_leader_id' => 0,
                'employee_id' => (int)$head['employee_id'],
                'user_id' => (int)$head['user_id'],
                'full_name' => $nama,
                'name' => $nama,
                'nama' => $nama,
                'user_name' => (string)$head['username'],
                'is_active' => true,
                'is_slt' => false,
                'is_head_divisi' => true,
                'position_name' => '',
                'division_name' => (string)$head['division_name'],
                'department_name' => '',
                'jabatan' => (string)$head['jabatan'],
                'position' => (string)$head['jabatan'],
                'keterangan' => '',
                'created_at' => ''
            );
        }
        return $result;
    }

    /** Ekspresi SQL "karyawan ini ketua divisi"; aman bila kolom belum ada. */
    public static function headExistsSql(PDO $pdo, $employeeAlias = 'e')
    {
        try {
            $col = $pdo->query("SHOW COLUMNS FROM divisions LIKE 'head_employee_id'");
            if ($col && $col->fetch()) {
                return 'EXISTS (SELECT 1 FROM divisions hdv WHERE hdv.head_employee_id = ' . $employeeAlias . '.id)';
            }
        } catch (PDOException $e) {
        }
        return '0';
    }

    /** Divisi karyawan: mengikuti departemennya, lalu divisi di data karyawan. */
    private function employeeDivisionId($employeeId)
    {
        $deptDivision = $this->hasColumn('departments', 'division_id') ? 'NULLIF(d.division_id, 0), ' : '';
        $stmt = $this->pdo->prepare(
            'SELECT COALESCE(' . $deptDivision . 'NULLIF(e.division_id, 0), 0)
             FROM employees e LEFT JOIN departments d ON d.id = e.department_id
             WHERE e.id = ? LIMIT 1'
        );
        $stmt->execute(array((int)$employeeId));
        return (int)$stmt->fetchColumn();
    }

    private function divisionHeadEmployeeId($divisionId)
    {
        if ((int)$divisionId <= 0 || !$this->hasColumn('divisions', 'head_employee_id')) {
            return 0;
        }
        $stmt = $this->pdo->prepare('SELECT head_employee_id FROM divisions WHERE id = ? LIMIT 1');
        $stmt->execute(array((int)$divisionId));
        return (int)$stmt->fetchColumn();
    }

    /** Head aktif dari divisi karyawan itu sendiri; kosong bila ia sendiri ketuanya. */
    public function ownDivisionHeads($employeeId, $companyId = null)
    {
        $headId = $this->divisionHeadEmployeeId($this->employeeDivisionId($employeeId));
        if ($headId <= 0 || $headId === (int)$employeeId) {
            return array();
        }
        return $this->activeHeads($companyId, function ($row) use ($headId) {
            return (int)$row['employee_id'] === $headId;
        });
    }

    /**
     * Pilihan pemberi persetujuan milik pemohon: hanya head divisinya sendiri.
     * Ketua divisi dan karyawan tanpa divisi tidak punya head sendiri, sehingga
     * memilih dari head divisi lain agar tetap bisa mengajukan.
     */
    public function approversForEmployee($employeeId, $companyId = null)
    {
        $employeeId = (int)$employeeId;
        $divisionId = $employeeId > 0 ? $this->employeeDivisionId($employeeId) : 0;
        if ($divisionId > 0 && $this->divisionHeadEmployeeId($divisionId) !== $employeeId) {
            return $this->ownDivisionHeads($employeeId, $companyId);
        }
        return $this->activeHeads($companyId, function ($row) use ($employeeId) {
            return $employeeId <= 0 || (int)$row['employee_id'] !== $employeeId;
        });
    }

    private function activeHeads($companyId, $filter)
    {
        return array_values(array_filter($this->listLeaders($companyId), function ($row) use ($filter) {
            return $row['is_head_divisi'] && $row['is_active'] && $filter($row);
        }));
    }

    public function isApproverFor($userId, $employeeId, $companyId = null)
    {
        foreach ($this->approversForEmployee($employeeId, $companyId) as $row) {
            if ((int)$row['user_id'] === (int)$userId) {
                return true;
            }
        }
        return false;
    }

    /**
     * Calon pemberi persetujuan: HANYA karyawan yang sudah ditetapkan sebagai
     * Ketua/Head Divisi pada master divisi dan memiliki akun aktif.
     */
    public function listEligibleUsers($companyId = null)
    {
        if (!$this->hasColumn('divisions', 'head_employee_id')) {
            return array();
        }
        $hasDesig = $this->hasColumn('employee_designations', 'title') && $this->hasColumn('employees', 'designation_id');
        $jabatanExpr = $this->employeeJabatanExpr('e', $hasDesig ? 'dg' : null, null);
        $sql = 'SELECT u.id AS user_id, u.username, u.employee_id,
                       CONCAT_WS(" ", e.first_name, e.last_name) AS nama_lengkap,
                       hd.head_divisions AS division_name,
                       ' . $jabatanExpr . ' AS jabatan'
                . ($hasDesig ? ', dg.title AS designation_title' : ', NULL AS designation_title')
                . ' FROM (
                    SELECT head_employee_id, GROUP_CONCAT(name ORDER BY name SEPARATOR ", ") AS head_divisions
                    FROM divisions WHERE head_employee_id IS NOT NULL GROUP BY head_employee_id
                ) hd
                INNER JOIN employees e ON e.id = hd.head_employee_id
                INNER JOIN users u ON u.employee_id = e.id AND u.is_active = 1'
                . ($hasDesig ? ' LEFT JOIN employee_designations dg ON dg.id = e.designation_id' : '')
                . ' LEFT JOIN leave_leaders ll ON ll.user_id = u.id
                WHERE ll.id IS NULL';
        $params = array();
        if ($companyId !== null) {
            $sql .= ' AND u.company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql . ' ORDER BY hd.head_divisions, u.id');
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$r) {
            $jab = trim((string)(isset($r['jabatan']) ? $r['jabatan'] : ''));
            $divisi = trim((string)(isset($r['division_name']) ? $r['division_name'] : ''));
            $r['jabatan'] = $divisi !== '' ? ('Head Divisi ' . $divisi) : ($jab !== '' ? $jab : 'Head Divisi');
            $r['position'] = $r['jabatan'];
            $r['is_head_divisi'] = true;
        }
        unset($r);
        return $rows;
    }

    private function syncEmployeeJabatan($employeeId, $jabatan)
    {
        $employeeId = (int)$employeeId;
        $jabatan = trim((string)$jabatan);
        if ($employeeId <= 0 || $jabatan === '') {
            return;
        }
        $sets = array();
        $params = array();
        if ($this->hasColumn('employees', 'jabatan')) {
            $sets[] = 'jabatan = ?';
            $params[] = $jabatan;
        }
        if ($this->hasColumn('employees', 'position_name')) {
            $sets[] = 'position_name = ?';
            $params[] = $jabatan;
        }
        if ($this->hasColumn('employees', 'position')) {
            $sets[] = 'position = ?';
            $params[] = $jabatan;
        }
        if (!$sets) {
            return;
        }
        $params[] = $employeeId;
        $this->pdo->prepare('UPDATE employees SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
    }

    private function resolveDesignation($jabatanId, $companyId = null)
    {
        $jabatanId = (int)$jabatanId;
        if ($jabatanId <= 0) {
            return null;
        }
        $table = $this->pdo->query("SHOW TABLES LIKE 'employee_designations'")->fetchColumn()
            ? 'employee_designations'
            : ($this->pdo->query("SHOW TABLES LIKE 'designations'")->fetchColumn() ? 'designations' : '');
        if ($table === '') {
            return null;
        }
        $column = $table === 'employee_designations' ? 'title' : 'name';
        $sql = 'SELECT id, ' . $column . ' AS title FROM ' . $table . ' WHERE id = ? AND status = 1';
        $params = array($jabatanId);
        if ($companyId !== null && $this->hasColumn($table, 'company_id')) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return array('id' => (int)$row['id'], 'title' => trim((string)$row['title']));
    }

    public function addLeader($targetUserId, $hrUserId, $keterangan = null, $jabatan = null, $companyId = null, $jabatanId = null)
    {
        $targetUserId = (int)$targetUserId;
        $jabatan = trim((string)$jabatan);
        $jabatanId = ($jabatanId !== null && (int)$jabatanId > 0) ? (int)$jabatanId : null;
        $userSql = 'SELECT id, employee_id FROM users WHERE id = ? AND is_active = 1';
        $userParams = array($targetUserId);
        if ($companyId !== null) {
            $userSql .= ' AND company_id = ?';
            $userParams[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($userSql . ' LIMIT 1');
        $stmt->execute($userParams);
        $user = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new InvalidArgumentException('User tidak ditemukan atau tidak aktif', 422);
        }
        if (!$this->isDivisionHead($targetUserId)) {
            throw new InvalidArgumentException(self::NOT_HEAD_MESSAGE, 422);
        }
        $employeeId = isset($user['employee_id']) ? (int)$user['employee_id'] : 0;
        if ($jabatanId !== null) {
            $resolved = $this->resolveDesignation($jabatanId, $companyId);
            if (!$resolved) {
                throw new InvalidArgumentException('Jabatan tidak ditemukan pada master data', 422);
            }
            $jabatan = (string)$resolved['title'];
        }
        if ($jabatan === '' && $employeeId > 0) {
            $empStmt = $this->pdo->prepare('SELECT ' . $this->employeeJabatanExpr('e', null, null, 'u') . ' AS jabatan
                FROM employees e LEFT JOIN users u ON u.employee_id = e.id WHERE e.id = ? LIMIT 1');
            $empStmt->execute(array($employeeId));
            $jabatan = trim((string)$empStmt->fetchColumn());
        }
        if ($jabatan === '') {
            throw new InvalidArgumentException('jabatan wajib diisi', 422);
        }
        $stmt = $this->pdo->prepare('SELECT id FROM leave_leaders WHERE user_id = ? LIMIT 1');
        $stmt->execute([$targetUserId]);
        if ($stmt->fetch()) {
            throw new RuntimeException('User sudah terdaftar sebagai Head Divisi', 409);
        }
        $columns = array('user_id', 'employee_id', 'keterangan', 'jabatan');
        $values = array($targetUserId, $user['employee_id'], $keterangan, $jabatan);
        if ($jabatanId !== null && $this->hasColumn('leave_leaders', 'jabatan_id')) {
            $columns[] = 'jabatan_id';
            $values[] = $jabatanId;
        }
        $columns[] = 'added_by';
        $values[] = (int)$hrUserId;
        if ($this->hasColumn('leave_leaders', 'company_id')) {
            $columns[] = 'company_id';
            $values[] = $companyId;
        }
        $this->pdo->prepare('INSERT INTO leave_leaders (' . implode(', ', $columns) . ') VALUES (' .
            implode(', ', array_fill(0, count($values), '?')) . ')')->execute($values);

        $this->syncEmployeeJabatan($employeeId, $jabatan);

        return $this->leaderRow($targetUserId, $companyId);
    }

    private function leaderRow($userId, $companyId = null)
    {
        $jabatanExpr = $this->employeeJabatanExpr('e', null, 'll', 'u');
        $jabatanIdSelect = $this->hasColumn('leave_leaders', 'jabatan_id') ? 'll.jabatan_id,' : 'NULL AS jabatan_id,';
        $sql = 'SELECT ll.id, ll.user_id, ll.employee_id, u.username,
                       CONCAT_WS(" ", e.first_name, e.last_name) AS nama_lengkap,
                       ll.keterangan,
                       ' . $jabatanExpr . ' AS jabatan,
                       ' . $jabatanIdSelect . '
                       ll.added_by, ll.created_at
                FROM leave_leaders ll
                LEFT JOIN users u ON u.id = ll.user_id
                LEFT JOIN employees e ON e.id = COALESCE(ll.employee_id, u.employee_id)
                WHERE ll.user_id = ?';
        $params = array((int)$userId);
        if ($companyId !== null) {
            $sql .= ' AND COALESCE(ll.company_id, u.company_id) = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return $row;
        }
        $jab = trim((string)(isset($row['jabatan']) ? $row['jabatan'] : ''));
        $fullName = trim((string)(isset($row['nama_lengkap']) ? $row['nama_lengkap'] : ''));
        if ($fullName === '') {
            $fullName = (string)(isset($row['username']) ? $row['username'] : '');
        }
        $row['jabatan'] = $jab;
        $row['position'] = $jab;
        $row['full_name'] = $fullName;
        $row['name'] = $fullName;
        return $row;
    }

    private function hasPendingRequests($leaderUserId, $companyId = null)
    {
        $statusCondition = "LOWER(TRIM(COALESCE(r.status, ''))) IN ('pending', 'menunggu')";
        $checks = array('leave_requests', 'izin_keluar');
        foreach ($checks as $table) {
            if (!$this->pdo->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn()) {
                continue;
            }
            try {
                $sql = 'SELECT 1 FROM ' . $table . ' r
                        INNER JOIN users applicant ON applicant.employee_id = r.employee_id
                            AND applicant.is_active = 1
                        WHERE r.leader_user_id = ? AND ' . $statusCondition;
                $params = array((int)$leaderUserId);
                if ($companyId !== null) {
                    $sql .= ' AND r.company_id = ? AND applicant.company_id = ?';
                    $params[] = (int)$companyId;
                    $params[] = (int)$companyId;
                }
                $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
                $stmt->execute($params);
                if ($stmt->fetchColumn()) {
                    return true;
                }
            } catch (PDOException $e) {
                continue;
            }
        }
        return false;
    }

    public function removeLeader($leaderIdOrUserId, $companyId = null, $byUserId = false)
    {
        $value = (int)$leaderIdOrUserId;
        if ($value <= 0) {
            return false;
        }
        $column = $byUserId ? 'user_id' : 'id';
        $findSql = 'SELECT id, user_id, employee_id FROM leave_leaders WHERE ' . $column . ' = ?';
        $findParams = array($value);
        if ($companyId !== null) {
            $findSql .= ' AND COALESCE(company_id, (SELECT company_id FROM users WHERE id = user_id)) = ?';
            $findParams[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($findSql . ' LIMIT 1');
        $stmt->execute($findParams);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }

        $userCheck = $this->pdo->prepare('SELECT id FROM users WHERE id = ? LIMIT 1');
        $userCheck->execute(array((int)$row['user_id']));
        if (!$userCheck->fetch()) {
            return false;
        }

        if ($this->hasPendingRequests((int)$row['user_id'], $companyId)) {
            throw new RuntimeException(self::PENDING_REQUESTS_MESSAGE, 409);
        }
        $this->pdo->prepare('DELETE FROM leave_leaders WHERE id = ?')->execute(array((int)$row['id']));

        $employeeId = isset($row['employee_id']) ? (int)$row['employee_id'] : 0;
        if ($employeeId <= 0) {
            $stmtEmp = $this->pdo->prepare('SELECT employee_id FROM users WHERE id = ? LIMIT 1');
            $stmtEmp->execute(array((int)$row['user_id']));
            $employeeId = (int)$stmtEmp->fetchColumn();
        }
        if ($employeeId > 0) {
            $empStmt = $this->pdo->prepare('SELECT position_name, designation_id FROM employees WHERE id = ? LIMIT 1');
            $empStmt->execute(array($employeeId));
            $emp = $empStmt->fetch(PDO::FETCH_ASSOC);
            $currentDesignationTitle = '';
            if ($emp && !empty($emp['designation_id'])) {
                try {
                    $titleStmt = $this->pdo->prepare('SELECT title FROM employee_designations WHERE id = ? LIMIT 1');
                    $titleStmt->execute(array((int)$emp['designation_id']));
                    $currentDesignationTitle = trim((string)$titleStmt->fetchColumn());
                } catch (PDOException $e) {
                    $currentDesignationTitle = '';
                }
            }
            $hasRealDesignation = $currentDesignationTitle !== ''
                && strtolower($currentDesignationTitle) !== 'employee';
            if ($emp && strtolower(trim((string)$emp['position_name'])) === 'leader' && $hasRealDesignation) {
                $this->pdo->prepare('UPDATE employees SET position_name = ? WHERE id = ?')
                    ->execute(array($currentDesignationTitle, (int)$employeeId));
            }
            if ($emp && strtolower(trim((string)$emp['position_name'])) === 'leader' && !$hasRealDesignation) {
                $employeeDesignationId = null;
                try {
                    $designationTable = $this->pdo->query("SHOW TABLES LIKE 'employee_designations'")->fetchColumn()
                        ? 'employee_designations'
                        : ($this->pdo->query("SHOW TABLES LIKE 'designations'")->fetchColumn() ? 'designations' : '');
                    $designationColumn = $designationTable === 'employee_designations' ? 'title' : 'name';
                    if ($designationTable !== '') {
                        $companyIdRow = $this->pdo->prepare('SELECT company_id FROM employees WHERE id = ? LIMIT 1');
                        $companyIdRow->execute(array($employeeId));
                        $empCompanyId = $companyIdRow->fetchColumn();
                        $dg = $this->pdo->prepare(
                            'SELECT id FROM ' . $designationTable . ' WHERE LOWER(' . $designationColumn . ') = LOWER(?)'
                            . ($empCompanyId !== null ? ' AND company_id = ?' : '') . ' LIMIT 1'
                        );
                        $dgParams = array('Employee');
                        if ($empCompanyId !== null) {
                            $dgParams[] = (int)$empCompanyId;
                        }
                        $dg->execute($dgParams);
                        $employeeDesignationId = $dg->fetchColumn();
                    }
                } catch (PDOException $e) {
                    $employeeDesignationId = null;
                }
                $sets = array('position_name = ?');
                $params = array('Employee');
                if ($employeeDesignationId !== false && $employeeDesignationId !== null) {
                    $sets[] = 'designation_id = ?';
                    $params[] = (int)$employeeDesignationId;
                }
                $params[] = $employeeId;
                $this->pdo->prepare('UPDATE employees SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
            }
        }

        return true;
    }

    public function canApprove($userId, $companyId = null)
    {
        if (!$userId) {
            return false;
        }
        if ($this->isLeader($userId, $companyId)) {
            return true;
        }
        try {
            $stmt = $this->pdo->prepare('SELECT role FROM users WHERE id = ? AND is_active = 1 LIMIT 1');
            $stmt->execute(array((int)$userId));
            $role = strtolower(trim((string)$stmt->fetchColumn()));
            return in_array($role, array('hr', 'hrd', 'admin', 'super_admin'), true);
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Akses menu persetujuan: terdaftar, menjabat ketua divisi, atau masih punya
     * pengajuan yang ditujukan kepadanya (mis. ketua lama yang baru diganti).
     */
    public function isLeader($userId, $companyId = null)
    {
        return $this->isRegisteredLeader($userId, $companyId)
            || $this->isDivisionHead($userId, $companyId)
            || $this->hasAssignedPending($userId);
    }

    private function hasAssignedPending($userId)
    {
        if (!$userId) {
            return false;
        }
        foreach (array('leaves', 'leave_requests', 'izin_keluar') as $table) {
            try {
                $stmt = $this->pdo->prepare(
                    'SELECT 1 FROM ' . $table . ' WHERE leader_user_id = ?
                     AND CAST(status AS CHAR) IN ("1", "pending") LIMIT 1'
                );
                $stmt->execute(array((int)$userId));
                if ($stmt->fetchColumn()) {
                    return true;
                }
            } catch (PDOException $e) {
                continue;
            }
        }
        return false;
    }

    /** Hanya yang didaftarkan HR; dipakai untuk akses data se-perusahaan. */
    public function isRegisteredLeader($userId, $companyId = null)
    {
        if (!$userId) {
            return false;
        }
        try {
            if ($companyId !== null) {
                $stmt = $this->pdo->prepare(
                    'SELECT 1 FROM leave_leaders ll LEFT JOIN users u ON u.id = ll.user_id
                     WHERE ll.user_id = ? AND COALESCE(ll.company_id, u.company_id) = ? LIMIT 1'
                );
                $stmt->execute(array((int)$userId, (int)$companyId));
            } else {
                $stmt = $this->pdo->prepare('SELECT 1 FROM leave_leaders WHERE user_id = ? LIMIT 1');
                $stmt->execute([(int)$userId]);
            }
            return (bool)$stmt->fetchColumn();
        } catch (PDOException $e) {
            return false;
        }
    }

    /** Akun terhubung ke karyawan yang tercatat sebagai Ketua/Head Divisi. */
    public function isDivisionHead($userId, $companyId = null)
    {
        if (!$userId) {
            return false;
        }
        try {
            $sql = 'SELECT 1 FROM users u
                 INNER JOIN divisions dv ON dv.head_employee_id = u.employee_id
                 WHERE u.id = ? AND u.is_active = 1';
            $params = array((int)$userId);
            if ($companyId !== null) {
                $sql .= ' AND u.company_id = ?';
                $params[] = (int)$companyId;
            }
            $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
            $stmt->execute($params);
            return (bool)$stmt->fetchColumn();
        } catch (PDOException $e) {
            return false;
        }
    }

    /**
     * Pengajuan yang sudah terlanjur ditujukan kepada seorang leader tetap boleh
     * diputuskan olehnya agar tidak menggantung; selain itu wajib head pemohon.
     */
    public function canDecideRequest($userId, $targetLeaderUserId, $employeeId, $companyId = null)
    {
        if ((int)$targetLeaderUserId > 0) {
            return (int)$targetLeaderUserId === (int)$userId && $this->isLeader($userId, $companyId);
        }
        return $this->isApproverFor($userId, $employeeId, $companyId);
    }

    public function leaderName($userId, $companyId = null)
    {
        $sql = 'SELECT COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), u.username) AS nama
                FROM users u LEFT JOIN employees e ON e.id = u.employee_id
                WHERE u.id = ?';
        $params = array((int)$userId);
        if ($companyId !== null) {
            $sql .= ' AND u.company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        $name = $stmt->fetchColumn();
        return $name ? (string)$name : null;
    }

    public function resolveLeaderUserId($inputId, $companyId = null)
    {
        $id = (int)$inputId;
        if ($id <= 0) {
            return 0;
        }
        if ($this->isDivisionHead($id, $companyId)) {
            return $id;
        }
        $sql = 'SELECT ll.user_id
                FROM leave_leaders ll
                LEFT JOIN users u ON u.id = ll.user_id
                WHERE (ll.id = ? OR ll.employee_id = ? OR ll.user_id = ?)';
        $params = array($id, $id, $id);
        if ($companyId !== null) {
            $sql .= ' AND COALESCE(ll.company_id, u.company_id) = ?';
            $params[] = (int)$companyId;
        }
        // ID dari tabel berbeda bisa bernilai sama; user_id selalu diutamakan.
        $sql .= ' ORDER BY (ll.user_id = ?) DESC, (ll.employee_id = ?) DESC LIMIT 1';
        $params[] = $id;
        $params[] = $id;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $userId = $stmt->fetchColumn();
        if ($userId) {
            return (int)$userId;
        }
        // Klien lama bisa mengirim employee_id ketua divisi.
        foreach ($this->activeHeads($companyId, function ($row) use ($id) {
            return (int)$row['employee_id'] === $id;
        }) as $row) {
            return (int)$row['user_id'];
        }
        return 0;
    }

    public function updateLeader($leaderId, array $data, $companyId = null)
    {
        $leaderId = (int)$leaderId;
        if ($leaderId <= 0) {
            throw new InvalidArgumentException('id Head/Atasan Divisi wajib diisi', 422);
        }
        $findSql = 'SELECT ll.id, ll.user_id, ll.employee_id, COALESCE(ll.company_id, u.company_id) AS company_id
                    FROM leave_leaders ll
                    LEFT JOIN users u ON u.id = ll.user_id
                    WHERE ll.id = ?';
        $findParams = array($leaderId);
        if ($companyId !== null) {
            $findSql .= ' AND COALESCE(ll.company_id, u.company_id) = ?';
            $findParams[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($findSql . ' LIMIT 1');
        $stmt->execute($findParams);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new InvalidArgumentException('Data Head/Atasan Divisi tidak ditemukan', 404);
        }

        $targetUserId = (int)$row['user_id'];
        foreach (array('user_id', 'employee_id') as $candidate) {
            if (isset($data[$candidate]) && (int)$data[$candidate] > 0) {
                $resolved = $this->resolveUserIdFromInput((int)$data[$candidate], $companyId);
                if ($resolved > 0) {
                    $targetUserId = $resolved;
                }
                break;
            }
        }

        $userSql = 'SELECT id, employee_id, company_id FROM users WHERE id = ? AND is_active = 1';
        $userParams = array($targetUserId);
        if ($companyId !== null) {
            $userSql .= ' AND company_id = ?';
            $userParams[] = (int)$companyId;
        }
        $userStmt = $this->pdo->prepare($userSql . ' LIMIT 1');
        $userStmt->execute($userParams);
        $user = $userStmt->fetch(PDO::FETCH_ASSOC);
        if (!$user) {
            throw new InvalidArgumentException('User Head/Atasan Divisi tidak ditemukan atau tidak aktif', 422);
        }
        if ($targetUserId !== (int)$row['user_id'] && !$this->isDivisionHead($targetUserId)) {
            throw new InvalidArgumentException(self::NOT_HEAD_MESSAGE, 422);
        }

        $dup = $this->pdo->prepare('SELECT id FROM leave_leaders WHERE user_id = ? AND id <> ? LIMIT 1');
        $dup->execute(array($targetUserId, $leaderId));
        if ($dup->fetch()) {
            throw new RuntimeException('User sudah terdaftar sebagai Head Divisi', 409);
        }

        $jabatan = '';
        foreach (array('jabatan', 'position', 'keterangan') as $key) {
            if (array_key_exists($key, $data)) {
                $jabatan = trim((string)$data[$key]);
                break;
            }
        }
        $employeeId = isset($user['employee_id']) ? (int)$user['employee_id'] : 0;
        if ($jabatan === '' && $employeeId > 0) {
            $empStmt = $this->pdo->prepare('SELECT ' . $this->employeeJabatanExpr('e', null, null, 'u') . ' AS jabatan
                FROM employees e LEFT JOIN users u ON u.employee_id = e.id WHERE e.id = ? LIMIT 1');
            $empStmt->execute(array($employeeId));
            $jabatan = trim((string)$empStmt->fetchColumn());
        }
        if ($jabatan === '') {
            throw new InvalidArgumentException('jabatan wajib diisi', 422);
        }

        $sets = array('user_id = ?', 'employee_id = ?', 'jabatan = ?');
        $params = array($targetUserId, $employeeId > 0 ? $employeeId : null, $jabatan);
        if (array_key_exists('keterangan', $data)) {
            $sets[] = 'keterangan = ?';
            $params[] = trim((string)$data['keterangan']);
        }
        if ($this->hasColumn('leave_leaders', 'company_id')) {
            $sets[] = 'company_id = ?';
            $params[] = $companyId !== null ? (int)$companyId : (isset($user['company_id']) ? (int)$user['company_id'] : null);
        }
        $params[] = $leaderId;
        $updateSql = 'UPDATE leave_leaders SET ' . implode(', ', $sets) . ' WHERE id = ?';
        if ($companyId !== null) {
            $updateSql .= ' AND COALESCE(company_id, (SELECT company_id FROM users WHERE id = user_id)) = ?';
            $params[] = (int)$companyId;
        }
        $this->pdo->prepare($updateSql)->execute($params);

        $this->syncEmployeeJabatan($employeeId, $jabatan);

        return $this->leaderRow($targetUserId, $companyId);
    }

    private function resolveUserIdFromInput($inputId, $companyId = null)
    {
        $id = (int)$inputId;
        if ($id <= 0) return 0;
        $sql = 'SELECT id FROM users WHERE (id = ? OR employee_id = ?) AND is_active = 1';
        $params = array($id, $id);
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        $uid = $stmt->fetchColumn();
        return $uid ? (int)$uid : 0;
    }
}
