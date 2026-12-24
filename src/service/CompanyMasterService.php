<?php

require_once __DIR__ . '/../common/DBConnection.php';

class CompanyMasterService
{
    private $pdo;

    public function __construct(PDO $pdo = null)
    {
        $this->pdo = $pdo ?: DBConnection::pdo();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $this->ensureSchema();
    }

    private function hasColumn($table, $column)
    {
        return (bool)$this->pdo->query("SHOW COLUMNS FROM " . $table . " LIKE '" . $column . "'")->fetch();
    }

    private function hasTable($table)
    {
        return (bool)$this->pdo->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn();
    }

    private function ensureSchema()
    {
        foreach (array('office_locations', 'pengaturan_jam', 'departments', 'employee_designations') as $table) {
            if (!$this->hasTable($table)) {
                continue;
            }
            if (!$this->hasColumn($table, 'company_id')) {
                $this->pdo->exec('ALTER TABLE ' . $table . ' ADD COLUMN company_id INT(11) NULL DEFAULT NULL');
            }
            $this->pdo->exec('UPDATE ' . $table . ' SET company_id = 1 WHERE company_id IS NULL');
        }

        if (!$this->hasTable('divisions')) {
            $this->pdo->exec('CREATE TABLE IF NOT EXISTS divisions (
                id INT(11) NOT NULL AUTO_INCREMENT,
                company_id INT(11) NOT NULL,
                name VARCHAR(100) NOT NULL,
                description TEXT NULL,
                status TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                UNIQUE KEY uq_divisions_company_name (company_id, name),
                KEY idx_divisions_company (company_id, status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        }
        foreach (array(
            'company_id' => 'INT(11) NULL',
            'name' => 'VARCHAR(100) NOT NULL',
            'description' => 'TEXT NULL',
            'created_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP',
            'updated_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
        ) as $column => $definition) {
            if (!$this->hasColumn('divisions', $column)) {
                $this->pdo->exec('ALTER TABLE divisions ADD COLUMN ' . $column . ' ' . $definition);
            }
        }
        if ($this->hasTable('departments') && !$this->hasColumn('departments', 'division_id')) {
            $this->pdo->exec('ALTER TABLE departments ADD COLUMN division_id INT(11) NULL DEFAULT NULL');
        }
    }

    private function companyValue($companyId)
    {
        return $companyId === null ? null : (int)$companyId;
    }

    private function whereCompany($companyId, $prefix = '')
    {
        $column = $prefix . 'company_id';
        if ($companyId === null) {
            return array('', array());
        }
        return array(' WHERE ' . $column . ' = ?', array((int)$companyId));
    }

    private function seedJam($companyId)
    {
        if (!$this->hasTable('pengaturan_jam')) {
            return;
        }
        $row = $this->pdo->query('SELECT jam_masuk, jam_keluar FROM pengaturan_jam WHERE company_id = 1 ORDER BY id LIMIT 1')
            ->fetch(PDO::FETCH_ASSOC);
        $jamMasuk = $row && $row['jam_masuk'] ? $row['jam_masuk'] : '08:00:00';
        $jamKeluar = $row && $row['jam_keluar'] ? $row['jam_keluar'] : '17:00:00';
        $stmt = $this->pdo->prepare(
            'INSERT INTO pengaturan_jam (company_id, jam_masuk, jam_keluar) VALUES (?, ?, ?)'
        );
        $stmt->execute(array((int)$companyId, $jamMasuk, $jamKeluar));
    }

    private function seedMasters($companyId, $table, $column)
    {
        if (!$this->hasTable($table)) {
            return;
        }
        $defaults = $table === 'departments'
            ? array('Operasional', 'HR & Umum', 'IT & Sistem', 'Keuangan')
            : array('Staff', 'Supervisor', 'Manager', 'Admin');

        $creatorColumn = $table === 'departments' ? 'create_by' : 'created_by';
        $columns = $column . ', company_id, status';
        $placeholders = '?, ?, 1';
        $extra = array();
        if ($this->hasColumn($table, $creatorColumn)) {
            $columns .= ', ' . $creatorColumn;
            $placeholders .= ', ?';
            $extra[] = 'system';
        }
        if ($this->hasColumn($table, 'create_date')) {
            $columns .= ', create_date';
            $placeholders .= ', NOW()';
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO ' . $table . ' (' . $columns . ') VALUES (' . $placeholders . ')'
        );
        foreach ($defaults as $value) {
            $stmt->execute(array_merge(array($value, (int)$companyId), $extra));
        }
    }

    private function hasActiveMasters($table, $companyId)
    {
        $stmt = $this->pdo->prepare(
            'SELECT id FROM ' . $table . ' WHERE company_id = ? AND status = 1 LIMIT 1'
        );
        $stmt->execute(array((int)$companyId));
        return $stmt->fetch() !== false;
    }

    public function designationTable()
    {
        return $this->hasTable('employee_designations') ? 'employee_designations' : 'designations';
    }

    private function addMaster($table, $column, $companyId, $value, $creatorColumn, $creator)
    {
        $value = trim((string)$value);
        $maxLen = ($table === 'departments') ? 100 : 30;
        if ($value === '' || (function_exists('mb_strlen') ? mb_strlen($value) > $maxLen : strlen($value) > $maxLen)) {
            throw new InvalidArgumentException($column . ' wajib diisi (maksimal ' . $maxLen . ' karakter)');
        }
        if ($companyId === null) {
            throw new InvalidArgumentException('company_id tidak tersedia');
        }
        $duplicate = $this->pdo->prepare(
            'SELECT id FROM ' . $table . '
             WHERE company_id = ? AND status = 1 AND LOWER(' . $column . ') = LOWER(?) LIMIT 1'
        );
        $duplicate->execute(array((int)$companyId, $value));
        if ($duplicate->fetch()) {
            throw new RuntimeException('Data sudah terdaftar', 409);
        }

        $columns = $column . ', company_id, status';
        $placeholders = '?, ?, 1';
        $values = array($value, (int)$companyId);
        if ($this->hasColumn($table, $creatorColumn)) {
            $columns .= ', ' . $creatorColumn;
            $placeholders .= ', ?';
            $values[] = $creator !== null ? trim((string)$creator) : 'system';
        }
        if ($this->hasColumn($table, 'create_date')) {
            $columns .= ', create_date';
            $placeholders .= ', NOW()';
        }
        $this->pdo->prepare(
            'INSERT INTO ' . $table . ' (' . $columns . ') VALUES (' . $placeholders . ')'
        )->execute($values);
        return (int)$this->pdo->lastInsertId();
    }

    public function initialize($companyId)
    {
        $companyId = $this->companyValue($companyId);
        if ($companyId === null) {
            return;
        }
        if ($this->hasTable('pengaturan_jam')) {
            $check = $this->pdo->prepare('SELECT id FROM pengaturan_jam WHERE company_id = ? LIMIT 1');
            $check->execute(array((int)$companyId));
            if (!$check->fetch()) {
                $this->seedJam($companyId);
            }
        }
        $this->departments($companyId);
        $this->designations($companyId);
    }

    public function jamFor($companyId)
    {
        if (!$this->hasTable('pengaturan_jam')) {
            return null;
        }
        $companyId = $this->companyValue($companyId);
        if ($companyId !== null) {
            $check = $this->pdo->prepare('SELECT id FROM pengaturan_jam WHERE company_id = ? LIMIT 1');
            $check->execute(array((int)$companyId));
            if (!$check->fetch()) {
                $this->seedJam($companyId);
            }
            $stmt = $this->pdo->prepare(
                'SELECT jam_masuk, jam_keluar FROM pengaturan_jam WHERE company_id = ? ORDER BY id LIMIT 1'
            );
            $stmt->execute(array((int)$companyId));
        } else {
            $stmt = $this->pdo->query('SELECT jam_masuk, jam_keluar FROM pengaturan_jam ORDER BY id LIMIT 1');
        }
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row === false ? null : $row;
    }

    public function saveJam($companyId, $jamMasuk, $jamKeluar)
    {
        $companyId = $this->companyValue($companyId);
        if ($companyId !== null) {
            $check = $this->pdo->prepare('SELECT id FROM pengaturan_jam WHERE company_id = ? LIMIT 1');
            $check->execute(array((int)$companyId));
            $id = $check->fetchColumn();
            if ($id) {
                $stmt = $this->pdo->prepare(
                    'UPDATE pengaturan_jam SET jam_masuk = ?, jam_keluar = ? WHERE id = ?'
                );
                $stmt->execute(array($jamMasuk, $jamKeluar, (int)$id));
                return;
            }
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO pengaturan_jam (company_id, jam_masuk, jam_keluar) VALUES (?, ?, ?)'
        );
        $stmt->execute(array($companyId, $jamMasuk, $jamKeluar));
    }

    public function officeLocations($companyId)
    {
        list($where, $params) = $this->whereCompany($this->companyValue($companyId), '');
        $stmt = $this->pdo->prepare('SELECT id, company_id, nama_lokasi, latitude, longitude, radius_meter, created_at FROM office_locations' . $where . ' ORDER BY id ASC');
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function addOfficeLocation($companyId, $nama, $latitude, $longitude, $radius)
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO office_locations (company_id, nama_lokasi, latitude, longitude, radius_meter)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute(array(
            $this->companyValue($companyId), $nama, $latitude, $longitude, $radius
        ));
        return (int)$this->pdo->lastInsertId();
    }

    public function officeLocation($id, $companyId = null)
    {
        $sql = 'SELECT * FROM office_locations WHERE id = ?';
        $params = array((int)$id);
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    public function updateOfficeLocation($id, $nama, $latitude, $longitude, $radius, $companyId = null)
    {
        $sql = 'UPDATE office_locations SET nama_lokasi = ?, latitude = ?, longitude = ?, radius_meter = ? WHERE id = ?';
        $params = array($nama, $latitude, $longitude, $radius, (int)$id);
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function removeOfficeLocation($id, $companyId = null)
    {
        $sql = 'DELETE FROM office_locations WHERE id = ?';
        $params = array((int)$id);
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function formatLocation($row)
    {
        if (!$row) {
            return null;
        }
        return array(
            'id' => (int)$row['id'],
            'company_id' => $row['company_id'] !== null ? (int)$row['company_id'] : null,
            'name' => (string)$row['nama_lokasi'],
            'nama_lokasi' => (string)$row['nama_lokasi'],
            'latitude' => (string)$row['latitude'],
            'longitude' => (string)$row['longitude'],
            'radius' => (string)$row['radius_meter'],
            'radius_meter' => (string)$row['radius_meter'],
            'created_at' => isset($row['created_at']) ? $row['created_at'] : null,
        );
    }

    public function departments($companyId)
    {
        $companyId = $this->companyValue($companyId);
        $hasDivision = $this->hasTable('divisions') && $this->hasColumn('departments', 'division_id');
        $select = 'd.id, d.name, d.company_id';
        $select .= $hasDivision ? ', d.division_id, dv.name AS division_name' : ', NULL AS division_id, NULL AS division_name';
        $sql = 'SELECT ' . $select . ' FROM departments d';
        if ($hasDivision) {
            $sql .= ' LEFT JOIN divisions dv ON dv.id = d.division_id';
        }
        $sql .= ' WHERE d.status = 1';
        $params = array();
        if ($companyId !== null) {
            $sql .= ' AND d.company_id = ?';
            $params[] = (int)$companyId;
        }
        $sql .= ' ORDER BY d.name, d.id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function designations($companyId)
    {
        $companyId = $this->companyValue($companyId);
        $table = $this->designationTable();
        $column = $table === 'designations' ? 'name' : 'title';
        $bodSelect = $this->hasColumn($table, 'is_bod') ? ', is_bod' : '';
        if ($companyId !== null) {
            if (!$this->hasActiveMasters($table, $companyId)) {
                $this->seedMasters($companyId, $table, $column);
            }
            $stmt = $this->pdo->prepare(
                'SELECT id, ' . $column . ' AS title, ' . $column . ' AS name' . $bodSelect . ' FROM ' . $table . '
                 WHERE status = 1 AND company_id = ? ORDER BY ' . $column . ', id'
            );
            $stmt->execute(array((int)$companyId));
        } else {
            $stmt = $this->pdo->query(
                'SELECT id, ' . $column . ' AS title, ' . $column . ' AS name' . $bodSelect . ' FROM ' . $table . '
                 WHERE status = 1 ORDER BY ' . $column . ', id'
            );
        }
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function addDepartment($companyId, $name, $createBy = null, $divisionId = null, $hasDivision = true)
    {
        $id = $this->addMaster('departments', 'name', $companyId, $name, 'create_by', $createBy);
        if ($this->hasColumn('departments', 'division_id') && $hasDivision) {
            $divisionId = $this->normalizeDivisionId($divisionId, $companyId);
            $this->pdo->prepare('UPDATE departments SET division_id = ? WHERE id = ? AND company_id = ?')
                ->execute(array($divisionId, (int)$id, (int)$companyId));
            $this->syncEmployeesDivisionByDepartment($id, $companyId, $divisionId);
        }
        return $id;
    }

    private function normalizeDivisionId($divisionId, $companyId)
    {
        if ($divisionId === null || $divisionId === '' || $divisionId === 0 || $divisionId === '0') {
            return null;
        }
        $divisionId = (int)$divisionId;
        if ($divisionId <= 0) {
            return null;
        }
        if (!$this->hasTable('divisions')) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT id FROM divisions WHERE id = ? AND company_id = ? AND status = 1 LIMIT 1');
        $stmt->execute(array($divisionId, (int)$companyId));
        if (!$stmt->fetch()) {
            throw new InvalidArgumentException('Divisi tidak ditemukan', 422);
        }
        return $divisionId;
    }

    public function syncEmployeesDivisionByDepartment($departmentId, $companyId, $divisionId)
    {
        if (!$this->hasTable('employees') || !$this->hasColumn('employees', 'division_id')) {
            return;
        }
        $sql = 'UPDATE employees SET division_id = ? WHERE department_id = ?';
        $params = array($divisionId !== null ? (int)$divisionId : null, (int)$departmentId);
        if ($companyId !== null && $this->hasColumn('employees', 'company_id')) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $this->pdo->prepare($sql)->execute($params);
    }

    public function assignDepartmentDivision($departmentIds, $divisionId, $companyId)
    {
        $companyId = $this->companyValue($companyId);
        if ($companyId === null) {
            throw new InvalidArgumentException('company_id tidak tersedia');
        }
        if (!$this->hasColumn('departments', 'division_id')) {
            throw new RuntimeException('Kolom division_id pada departments belum tersedia', 500);
        }
        $divisionId = $this->normalizeDivisionId($divisionId, $companyId);
        if (!is_array($departmentIds)) {
            $departmentIds = array($departmentIds);
        }
        $ids = array();
        foreach ($departmentIds as $departmentId) {
            $departmentId = (int)$departmentId;
            if ($departmentId > 0 && !in_array($departmentId, $ids, true)) {
                $ids[] = $departmentId;
            }
        }
        if (!$ids) {
            throw new InvalidArgumentException('department_id wajib diisi', 422);
        }
        foreach ($ids as $departmentId) {
            $stmt = $this->pdo->prepare('SELECT id FROM departments WHERE id = ? AND company_id = ? AND status = 1 LIMIT 1');
            $stmt->execute(array($departmentId, (int)$companyId));
            if (!$stmt->fetch()) {
                throw new InvalidArgumentException('Departemen tidak ditemukan', 404);
            }
            $this->pdo->prepare('UPDATE departments SET division_id = ? WHERE id = ? AND company_id = ?')
                ->execute(array($divisionId, $departmentId, (int)$companyId));
            $this->syncEmployeesDivisionByDepartment($departmentId, $companyId, $divisionId);
        }
        return array('department_ids' => $ids, 'division_id' => $divisionId);
    }

    public function addDesignation($companyId, $title, $createdBy = null)
    {
        $table = $this->designationTable();
        $column = $table === 'designations' ? 'name' : 'title';
        return $this->addMaster($table, $column, $companyId, $title, 'created_by', $createdBy);
    }

    public function divisions($companyId)
    {
        $companyId = $this->companyValue($companyId);
        $hasDeptDiv = $this->hasTable('departments') && $this->hasColumn('departments', 'division_id');
        $hasEmpDiv = $this->hasTable('employees') && $this->hasColumn('employees', 'division_id');
        $empCountSql = '0';
        if ($hasEmpDiv) {
            $empCountSql = $hasDeptDiv
                ? '(SELECT COUNT(*) FROM employees e WHERE e.company_id = d.company_id AND (e.division_id = d.id OR (e.department_id IN (SELECT id FROM departments dp WHERE dp.division_id = d.id AND dp.company_id = d.company_id))))'
                : '(SELECT COUNT(*) FROM employees e WHERE e.company_id = d.company_id AND e.division_id = d.id)';
        }
        $hasHead = $this->hasTable('employees') && $this->hasColumn('divisions', 'head_employee_id');
        $headSelect = $hasHead
            ? ', d.head_employee_id, TRIM(CONCAT(h.first_name, " ", h.last_name)) AS head_name'
            : ', NULL AS head_employee_id, NULL AS head_name';
        $headJoin = $hasHead ? ' LEFT JOIN employees h ON h.id = d.head_employee_id' : '';
        $sql = 'SELECT d.id, d.company_id, d.name, d.description, d.status, ' . $empCountSql . ' AS employee_count' . $headSelect . '
                FROM divisions d' . $headJoin . ' WHERE d.status = 1';
        $params = array();
        if ($companyId !== null) {
            $sql .= ' AND d.company_id = ?';
            $params[] = (int)$companyId;
        }
        $sql .= ' ORDER BY d.name, d.id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['departments'] = $this->divisionDepartments((int)$row['id'], $companyId);
        }
        unset($row);
        return $rows;
    }

    public function divisionDepartments($divisionId, $companyId = null)
    {
        if (!$this->hasTable('departments') || !$this->hasColumn('departments', 'division_id')) {
            return array();
        }
        $sql = 'SELECT id, name, division_id, company_id FROM departments WHERE status = 1 AND division_id = ?';
        $params = array((int)$divisionId);
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $sql .= ' ORDER BY name, id';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function addDivision($companyId, $name, $description = null, $headEmployeeId = null)
    {
        $companyId = $this->companyValue($companyId);
        $name = trim((string)$name);
        if ($companyId === null) {
            throw new InvalidArgumentException('company_id tidak tersedia');
        }
        if ($name === '' || (function_exists('mb_strlen') ? mb_strlen($name) > 100 : strlen($name) > 100)) {
            throw new InvalidArgumentException('Nama divisi wajib diisi (maksimal 100 karakter)');
        }
        $duplicate = $this->pdo->prepare(
            'SELECT id FROM divisions WHERE company_id = ? AND name = ? LIMIT 1'
        );
        $duplicate->execute(array((int)$companyId, $name));
        if ($duplicate->fetch()) {
            throw new RuntimeException('Divisi sudah terdaftar', 409);
        }
        $columns = 'company_id, name, description, status';
        $placeholders = '?, ?, ?, 1';
        $values = array(
            (int)$companyId,
            $name,
            $description !== null && trim((string)$description) !== ''
                ? trim((string)$description) : null,
        );
        if ($this->hasColumn('divisions', 'head_employee_id')) {
            $columns .= ', head_employee_id';
            $placeholders .= ', ?';
            $values[] = $this->normalizeDivisionHead($headEmployeeId, $companyId);
        }
        $stmt = $this->pdo->prepare(
            'INSERT INTO divisions (' . $columns . ') VALUES (' . $placeholders . ')'
        );
        $stmt->execute($values);
        return (int)$this->pdo->lastInsertId();
    }

    private function normalizeDivisionHead($headEmployeeId, $companyId)
    {
        $head = (int)$headEmployeeId;
        if ($head <= 0) {
            return null;
        }
        if (!$this->hasTable('employees')) {
            throw new InvalidArgumentException('Ketua divisi tidak ditemukan', 422);
        }
        $stmt = $this->pdo->prepare(
            'SELECT id FROM employees WHERE id = ? AND company_id = ? LIMIT 1'
        );
        $stmt->execute(array($head, (int)$companyId));
        if (!$stmt->fetch()) {
            throw new InvalidArgumentException('Ketua divisi tidak ditemukan', 422);
        }
        return $head;
    }

    private function assertMasterNameAvailable($table, $column, $companyId, $value, $exceptId)
    {
        $value = trim((string)$value);
        $maxLen = ($table === 'departments') ? 100 : 30;
        if ($value === '' || (function_exists('mb_strlen') ? mb_strlen($value) > $maxLen : strlen($value) > $maxLen)) {
            throw new InvalidArgumentException($column . ' wajib diisi (maksimal ' . $maxLen . ' karakter)');
        }
        $stmt = $this->pdo->prepare(
            'SELECT id FROM ' . $table . '
             WHERE company_id = ? AND status = 1 AND LOWER(' . $column . ') = LOWER(?) AND id <> ? LIMIT 1'
        );
        $stmt->execute(array((int)$companyId, $value, (int)$exceptId));
        if ($stmt->fetch()) {
            throw new RuntimeException('Data sudah terdaftar', 409);
        }
        return $value;
    }

    private function masterAuditColumns($table, $column, $value, $companyId, $id, $creatorColumn, $creator)
    {
        $sets = array($column . ' = ?');
        $params = array($value);
        if ($creatorColumn !== null && $this->hasColumn($table, $creatorColumn) && $creator !== null) {
            $sets[] = $creatorColumn . ' = ?';
            $params[] = mb_substr(trim((string)$creator), 0, 30);
        }
        if ($this->hasColumn($table, 'modified_date')) {
            $sets[] = 'modified_date = NOW()';
        }
        $params[] = (int)$id;
        $params[] = (int)$companyId;
        $stmt = $this->pdo->prepare(
            'UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE id = ? AND company_id = ?'
        );
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function updateMaster($table, $column, $id, $companyId, $value, $creatorColumn = null, $creator = null, $divisionId = null, $hasDivision = false)
    {
        $companyId = $this->companyValue($companyId);
        if ($companyId === null || !in_array($table, array('departments', 'employee_designations', 'designations'), true)) {
            throw new InvalidArgumentException('Data master tidak valid');
        }
        $stmt = $this->pdo->prepare('SELECT id FROM ' . $table . ' WHERE id = ? AND company_id = ? AND status = 1 LIMIT 1');
        $stmt->execute(array((int)$id, (int)$companyId));
        if (!$stmt->fetch()) {
            throw new InvalidArgumentException('Data master tidak ditemukan', 404);
        }
        $value = $this->assertMasterNameAvailable($table, $column, $companyId, $value, $id);
        $changed = $this->masterAuditColumns($table, $column, $value, $companyId, $id, $creatorColumn, $creator);
        if ($table === 'departments' && $hasDivision && $this->hasColumn('departments', 'division_id')) {
            $normalizedDivision = $this->normalizeDivisionId($divisionId, $companyId);
            $this->pdo->prepare('UPDATE departments SET division_id = ? WHERE id = ? AND company_id = ?')
                ->execute(array($normalizedDivision, (int)$id, (int)$companyId));
            $this->syncEmployeesDivisionByDepartment($id, $companyId, $normalizedDivision);
            $changed = true;
        }
        return $changed;
    }

    public function deleteMaster($table, $id, $companyId, $creatorColumn = null, $creator = null)
    {
        $companyId = $this->companyValue($companyId);
        if ($companyId === null || !in_array($table, array('departments', 'employee_designations', 'designations'), true)) {
            throw new InvalidArgumentException('Data master tidak valid');
        }
        $stmt = $this->pdo->prepare('SELECT id FROM ' . $table . ' WHERE id = ? AND company_id = ? AND status = 1 LIMIT 1');
        $stmt->execute(array((int)$id, (int)$companyId));
        if (!$stmt->fetch()) {
            throw new InvalidArgumentException('Data master tidak ditemukan', 404);
        }
        if ($table === 'departments') {
            $this->pdo->prepare('UPDATE employees SET department_id = NULL WHERE department_id = ? AND company_id = ?')
                ->execute(array((int)$id, (int)$companyId));
        }
        if (in_array($table, array('employee_designations', 'designations'), true)) {
            $id = (int)$id;
            $companyId = (int)$companyId;
            if ($this->hasTable('employees') && $this->hasColumn('employees', 'designation_id')) {
                $sql = 'SELECT id FROM employees WHERE designation_id = ?';
                $params = array($id);
                if ($this->hasColumn('employees', 'company_id')) {
                    $sql .= ' AND company_id = ?';
                    $params[] = $companyId;
                }
                $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
                $stmt->execute($params);
                if ($stmt->fetch()) {
                    throw new RuntimeException('Jabatan masih digunakan oleh data karyawan', 409);
                }
            }
            if ($this->hasTable('leave_leaders') && $this->hasColumn('leave_leaders', 'jabatan_id')) {
                $sql = 'SELECT id FROM leave_leaders WHERE jabatan_id = ?';
                $params = array($id);
                if ($this->hasColumn('leave_leaders', 'company_id')) {
                    $sql .= ' AND company_id = ?';
                    $params[] = $companyId;
                }
                $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
                $stmt->execute($params);
                if ($stmt->fetch()) {
                    throw new RuntimeException('Jabatan masih digunakan oleh Head/Atasan Divisi', 409);
                }
            }
        }
        $sets = array('status = 0');
        $params = array();
        if ($creatorColumn !== null && $this->hasColumn($table, $creatorColumn) && $creator !== null) {
            $sets[] = $creatorColumn . ' = ?';
            $params[] = mb_substr(trim((string)$creator), 0, 30);
        }
        if ($this->hasColumn($table, 'modified_date')) {
            $sets[] = 'modified_date = NOW()';
        }
        $params[] = (int)$id;
        $params[] = (int)$companyId;
        $stmt = $this->pdo->prepare(
            'UPDATE ' . $table . ' SET ' . implode(', ', $sets) . ' WHERE id = ? AND company_id = ?'
        );
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function updateDivision($id, $companyId, $name, $description = null, $hasDescription = false, $headEmployeeId = null, $hasHead = false)
    {
        $companyId = $this->companyValue($companyId);
        if ($companyId === null) {
            throw new InvalidArgumentException('company_id tidak tersedia');
        }
        $stmt = $this->pdo->prepare('SELECT id FROM divisions WHERE id = ? AND company_id = ? AND status = 1 LIMIT 1');
        $stmt->execute(array((int)$id, (int)$companyId));
        if (!$stmt->fetch()) {
            throw new InvalidArgumentException('Divisi tidak ditemukan', 404);
        }
        $sets = array();
        $params = array();
        if ($name !== null) {
            $name = trim((string)$name);
            if ($name === '' || (function_exists('mb_strlen') ? mb_strlen($name) > 100 : strlen($name) > 100)) {
                throw new InvalidArgumentException('Nama divisi wajib diisi (maksimal 100 karakter)');
            }
            $duplicate = $this->pdo->prepare(
                'SELECT id FROM divisions WHERE company_id = ? AND name = ? AND id <> ? LIMIT 1'
            );
            $duplicate->execute(array((int)$companyId, $name, (int)$id));
            if ($duplicate->fetch()) {
                throw new RuntimeException('Divisi sudah terdaftar', 409);
            }
            $sets[] = 'name = ?';
            $params[] = $name;
        }
        if ($hasDescription) {
            $sets[] = 'description = ?';
            $params[] = $description !== null && trim((string)$description) !== '' ? trim((string)$description) : null;
        }
        if ($hasHead && $this->hasColumn('divisions', 'head_employee_id')) {
            $sets[] = 'head_employee_id = ?';
            $params[] = $this->normalizeDivisionHead($headEmployeeId, $companyId);
        }
        if (!$sets) {
            throw new InvalidArgumentException('Tidak ada data yang diubah');
        }
        $sets[] = 'updated_at = NOW()';
        $params[] = (int)$id;
        $params[] = (int)$companyId;
        $stmt = $this->pdo->prepare('UPDATE divisions SET ' . implode(', ', $sets) . ' WHERE id = ? AND company_id = ?');
        $stmt->execute($params);
        return $stmt->rowCount() > 0;
    }

    public function deleteDivision($id, $companyId)
    {
        $companyId = $this->companyValue($companyId);
        if ($companyId === null) {
            throw new InvalidArgumentException('company_id tidak tersedia');
        }
        $stmt = $this->pdo->prepare('SELECT id FROM divisions WHERE id = ? AND company_id = ? AND status = 1 LIMIT 1');
        $stmt->execute(array((int)$id, (int)$companyId));
        if (!$stmt->fetch()) {
            throw new InvalidArgumentException('Divisi tidak ditemukan', 404);
        }
        if ($this->hasTable('departments') && $this->hasColumn('departments', 'division_id')) {
            $this->pdo->prepare('UPDATE departments SET division_id = NULL WHERE division_id = ? AND company_id = ?')
                ->execute(array((int)$id, (int)$companyId));
        }
        if ($this->hasTable('employees') && $this->hasColumn('employees', 'division_id')) {
            $this->pdo->prepare('UPDATE employees SET division_id = NULL WHERE division_id = ? AND company_id = ?')
                ->execute(array((int)$id, (int)$companyId));
        }
        try {
            $hasReg = $this->pdo->query("SHOW TABLES LIKE 'company_regulations'")->fetchColumn();
            if ($hasReg && $this->hasColumn('company_regulations', 'division_id')) {
                $this->pdo->prepare('UPDATE company_regulations SET division_id = NULL WHERE division_id = ? AND company_id = ?')
                    ->execute(array((int)$id, (int)$companyId));
            }
        } catch (PDOException $e) {
        }
        $this->pdo->prepare('DELETE FROM divisions WHERE id = ? AND company_id = ?')
            ->execute(array((int)$id, (int)$companyId));
        return true;
    }

    public function firstDepartment($companyId)
    {
        $rows = $this->departments($companyId);
        return $rows ? (int)$rows[0]['id'] : 0;
    }

    public function firstDesignation($companyId)
    {
        $rows = $this->designations($companyId);
        return $rows ? (int)$rows[0]['id'] : 0;
    }
}
