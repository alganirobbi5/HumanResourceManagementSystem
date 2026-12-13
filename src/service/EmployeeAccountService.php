<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/LeaveQuotaService.php';

class EmployeeAccountService
{
    private $pdo;

    public function __construct(PDO $pdo = null)
    {
        $this->pdo = $pdo ?: DBConnection::pdo();
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    }

    private function hasColumn($table, $column)
    {
        $stmt = $this->pdo->query("SHOW COLUMNS FROM " . $table . " LIKE '" . $column . "'");
        return $stmt && $stmt->fetch() !== false;
    }

    private function hasTable($table)
    {
        return (bool)$this->pdo->query("SHOW TABLES LIKE '" . $table . "'")->fetchColumn();
    }

    /** Kolom penanda akun yang dihapus Admin (dibuat otomatis bila migrasi belum jalan). */
    public function ensureDeletionColumns()
    {
        $columns = array(
            'deleted_at' => 'DATETIME NULL DEFAULT NULL',
            'deleted_reason' => 'TEXT NULL',
            'deleted_by' => 'INT(11) NULL DEFAULT NULL',
        );
        foreach ($columns as $column => $definition) {
            if ($this->hasColumn('users', $column)) {
                continue;
            }
            try {
                $this->pdo->exec('ALTER TABLE `users` ADD COLUMN `' . $column . '` ' . $definition);
            } catch (PDOException $e) {
            }
        }
    }

    private function phoneColumn()
    {
        foreach (array('mobile_no', 'phone', 'contact', 'no_hp') as $column) {
            if ($this->hasColumn('employees', $column)) {
                return $column;
            }
        }
        return 'mobile_no';
    }

    private function emptyMasterValue($column)
    {
        $stmt = $this->pdo->query("SHOW COLUMNS FROM employees LIKE '" . $column . "'");
        $row = $stmt ? $stmt->fetch(PDO::FETCH_ASSOC) : false;
        return $row && isset($row['Null']) && strtoupper((string)$row['Null']) === 'YES' ? null : 0;
    }

    private function normalizeMasterId($value)
    {
        if ($value === null || $value === '' || (is_string($value) && trim($value) === '')) {
            return null;
        }
        if (!is_numeric($value)) {
            return null;
        }
        $id = (int)$value;
        return $id > 0 ? $id : null;
    }

    private function storageMasterValue($column, $id)
    {
        if ($id === null || (int)$id <= 0) {
            return $this->emptyMasterValue($column);
        }
        return (int)$id;
    }

    private function employeeExtraFields()
    {
        return array(
            'division_id' => array('column' => 'division_id', 'max' => 0, 'type' => 'id'),
            'position_name' => array('column' => 'position_name', 'max' => 100, 'type' => 'text'),
            'nik' => array('column' => 'nik', 'max' => 50, 'type' => 'text'),
            'birth_place' => array('column' => 'birth_place', 'max' => 100, 'type' => 'text'),
            'birth_date' => array('column' => 'birth_date', 'max' => 0, 'type' => 'date'),
            'address' => array('column' => 'address', 'max' => 0, 'type' => 'text'),
            'employment_status' => array('column' => 'employment_status', 'max' => 50, 'type' => 'text'),
            'join_date' => array('column' => 'join_date', 'max' => 0, 'type' => 'date'),
            'ktp_number' => array('column' => 'ktp_number', 'max' => 30, 'type' => 'text'),
            'npwp_number' => array('column' => 'npwp_number', 'max' => 30, 'type' => 'text'),
            'bpjs_kesehatan' => array('column' => 'bpjs_kesehatan', 'max' => 30, 'type' => 'text'),
            'bpjs_ketenagakerjaan' => array('column' => 'bpjs_ketenagakerjaan', 'max' => 30, 'type' => 'text'),
            'bank_name' => array('column' => 'bank_name', 'max' => 60, 'type' => 'text'),
            'bank_account' => array('column' => 'bank_account', 'max' => 50, 'type' => 'text'),
            'emergency_contact_name' => array('column' => 'emergency_contact_name', 'max' => 100, 'type' => 'text'),
            'emergency_contact_phone' => array('column' => 'emergency_contact_phone', 'max' => 25, 'type' => 'text')
        );
    }

    private function normalizeEmployeeExtra($key, $definition, $value, $companyId)
    {
        if ($definition['type'] === 'id') {
            $id = $this->normalizeMasterId($value);
            if ($id !== null && !$this->masterRow('divisions', $id, $companyId)) {
                throw new InvalidArgumentException($key . ' tidak ditemukan pada perusahaan ini', 422);
            }
            return $id;
        }
        if ($value === null) {
            return null;
        }
        $value = trim((string)$value);
        if ($value === '') {
            return null;
        }
        if ($definition['type'] === 'date') {
            $date = DateTime::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException($key . ' harus berformat Y-m-d', 422);
            }
            return $value;
        }
        if ($definition['max'] > 0 && (function_exists('mb_strlen') ? mb_strlen($value) > $definition['max'] : strlen($value) > $definition['max'])) {
            throw new InvalidArgumentException($key . ' maksimal ' . $definition['max'] . ' karakter', 422);
        }
        return $value;
    }

    private function extraEmployeeValues(array $data, $companyId)
    {
        $values = array();
        foreach ($this->employeeExtraFields() as $key => $definition) {
            if (!array_key_exists($key, $data) || !$this->hasColumn('employees', $definition['column'])) {
                continue;
            }
            $values[$definition['column']] = $this->normalizeEmployeeExtra(
                $key,
                $definition,
                $data[$key],
                $companyId
            );
        }
        return $values;
    }

    private function employeeByUsername($username)
    {
        $stmt = $this->pdo->prepare('SELECT id FROM employees WHERE user_name = ? LIMIT 1');
        $stmt->execute([(string)$username]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function masterRow($table, $id, $companyId = null)
    {
        $sql = 'SELECT id FROM ' . $table . ' WHERE id = ? AND status = 1';
        $params = array((int)$id);
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $this->pdo->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function normalizeGender($gender)
    {
        $key = strtolower(preg_replace('/\s+/', '', (string)$gender));
        $aliases = array(
            'l' => 'Male', 'm' => 'Male', 'male' => 'Male',
            'p' => 'Female', 'f' => 'Female', 'female' => 'Female',
        );
        return isset($aliases[$key]) ? $aliases[$key] : (string)$gender;
    }

    private function userByEmployeeId($employeeId)
    {
        $stmt = $this->pdo->prepare('SELECT id, username, is_active FROM users WHERE employee_id = ? LIMIT 1');
        $stmt->execute([(int)$employeeId]);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function userByUsername($username, $exceptId = null)
    {
        $sql = 'SELECT id, employee_id FROM users WHERE username = ?';
        $params = array($username);
        if ($exceptId !== null) {
            $sql .= ' AND id <> ?';
            $params[] = (int)$exceptId;
        }
        $sql .= ' LIMIT 1';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetch(PDO::FETCH_ASSOC);
    }

    private function insertUser($employeeId, $username, $password, $isActive = 1, $companyId = null)
    {
        $columns = 'employee_id, username, password_hash, role, is_active';
        $values = array(
            (int)$employeeId,
            $username,
            password_hash((string)$password, PASSWORD_BCRYPT),
            'employee',
            (int)$isActive ? 1 : 0
        );
        if ($this->hasColumn('users', 'company_id')) {
            $columns .= ', company_id';
            $values[] = $companyId !== null ? (int)$companyId : null;
        }
        if ($this->hasColumn('users', 'Password')) {
            $columns .= ', `Password`';
            $values[] = (string)$password;
        }
        $stmt = $this->pdo->prepare('INSERT INTO users (' . $columns . ') VALUES (' .
            implode(', ', array_fill(0, count($values), '?')) . ')');
        $stmt->execute($values);
        return (int)$this->pdo->lastInsertId();
    }

    public function create(array $data)
    {
        $firstName = trim((string)(isset($data['first_name']) ? $data['first_name'] : ''));
        $lastName = trim((string)(isset($data['last_name']) ? $data['last_name'] : ''));
        $username = trim((string)(isset($data['user_name']) ? $data['user_name']
            : (isset($data['username']) ? $data['username'] : '')));
        $password = (string)(isset($data['password']) ? $data['password'] : '');
        $email = trim((string)(isset($data['email']) ? $data['email'] : ''));
        $mobileNo = '';
        foreach (array('mobile_no', 'phone', 'contact', 'no_hp', 'whatsapp', 'number') as $phoneKey) {
            if (array_key_exists($phoneKey, $data)) {
                $mobileNo = trim((string)$data[$phoneKey]);
                break;
            }
        }
        $phoneColumn = $this->phoneColumn();
        $gender = $this->normalizeGender(trim((string)(isset($data['gender']) ? $data['gender'] : '')));
        $departmentId = $this->normalizeMasterId(isset($data['department_id'])
            ? $data['department_id']
            : (isset($data['department']) ? $data['department'] : null));
        $designationId = $this->normalizeMasterId(isset($data['designation_id'])
            ? $data['designation_id']
            : (isset($data['designation']) ? $data['designation'] : null));
        $status = isset($data['status']) ? (string)$data['status'] : '1';
        $createBy = isset($data['create_by']) ? trim((string)$data['create_by']) : null;
        $companyId = isset($data['company_id']) && $data['company_id'] !== null && $data['company_id'] !== ''
            ? (int)$data['company_id'] : null;

        if ($firstName === '' || strlen($firstName) > 30) {
            throw new InvalidArgumentException('first_name wajib diisi (maksimal 30 karakter)');
        }
        if ($lastName === '' || strlen($lastName) > 30) {
            throw new InvalidArgumentException('last_name wajib diisi (maksimal 30 karakter)');
        }
        if ($username === '' || strlen($username) > 30) {
            throw new InvalidArgumentException('user_name wajib diisi (maksimal 30 karakter)');
        }
        if ($password === '' || strlen($password) > 20) {
            throw new InvalidArgumentException('password wajib diisi (maksimal 20 karakter)');
        }
        if ($gender === '' || strlen($gender) > 6) {
            throw new InvalidArgumentException('gender wajib diisi (maksimal 6 karakter)');
        }
        if ($email === '' || strlen($email) > 30) {
            throw new InvalidArgumentException('email wajib diisi (maksimal 30 karakter)');
        }
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Format email tidak valid');
        }
        if (strlen($mobileNo) > 15) {
            throw new InvalidArgumentException('phone maksimal 15 karakter');
        }
        if ($departmentId !== null
            && !$this->masterRow('departments', $departmentId, $companyId)) {
            throw new InvalidArgumentException('department_id tidak ditemukan pada perusahaan ini');
        }
        $departmentValue = $this->storageMasterValue('department_id', $departmentId);
        $designationTable = $this->designationTable();
        if ($designationId !== null
            && !$this->masterRow($designationTable, $designationId, $companyId)) {
            throw new InvalidArgumentException('designation_id tidak ditemukan pada perusahaan ini');
        }
        $designationValue = $this->storageMasterValue('designation_id', $designationId);
        $extraValues = $this->extraEmployeeValues($data, $companyId);
        $deptDivisionId = null;
        if ($departmentId !== null && $this->hasColumn('departments', 'division_id')) {
            $stmtDept = $this->pdo->prepare('SELECT division_id FROM departments WHERE id = ? AND status = 1 LIMIT 1');
            $stmtDept->execute(array((int)$departmentId));
            $deptRow = $stmtDept->fetch(PDO::FETCH_ASSOC);
            if ($deptRow && !empty($deptRow['division_id'])) {
                $deptDivisionId = (int)$deptRow['division_id'];
            }
        }
        if ($deptDivisionId !== null && $this->hasColumn('employees', 'division_id')) {
            $extraValues['division_id'] = $deptDivisionId;
        }
        if (!ctype_digit($status) || !in_array((int)$status, array(0, 1), true)) {
            throw new InvalidArgumentException('status harus 0 atau 1');
        }
        if ($this->employeeByUsername($username) || $this->userByUsername($username)) {
            throw new RuntimeException('Username sudah digunakan', 409);
        }

        $columns = array('first_name', 'last_name', 'user_name', 'password', 'gender',
            'email', 'department_id', 'designation_id', $phoneColumn, 'status');
        $values = array($firstName, $lastName, $username, $password, $gender,
            $email, $departmentValue, $designationValue, $mobileNo, (int)$status);
        foreach ($extraValues as $column => $value) {
            $columns[] = $column;
            $values[] = $value;
        }
        if ($this->hasColumn('employees', 'create_by')) {
            $columns[] = 'create_by';
            $values[] = $createBy;
        }
        if ($this->hasColumn('employees', 'created_date')) {
            $columns[] = 'created_date';
            $values[] = date('Y-m-d H:i:s');
        }
        if ($this->hasColumn('employees', 'company_id')) {
            $columns[] = 'company_id';
            $values[] = $companyId;
        }

        $this->pdo->beginTransaction();
        try {
            $sql = 'INSERT INTO employees (' . implode(', ', $columns) . ') VALUES (' .
                implode(', ', array_fill(0, count($values), '?')) . ')';
            $this->pdo->prepare($sql)->execute($values);
            $employeeId = (int)$this->pdo->lastInsertId();

            $this->insertUser($employeeId, $username, $password, (int)$status, $companyId);
            try {
                $quota = new LeaveQuotaService($this->pdo);
                $quota->ensureForEmployee($employeeId, 12);
            } catch (Throwable $e) {
                // Kuota cuti bisa disiapkan nanti; jangan batalkan karyawan baru.
                error_log('EmployeeAccountService kuota: ' . $e->getMessage());
            }
            $this->pdo->commit();
            return $employeeId;
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((string)$e->getCode() === '23000') {
                throw new RuntimeException('Username sudah digunakan', 409);
            }
            throw $e;
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function syncUser($employeeId, $password = null)
    {
        $stmt = $this->pdo->prepare('SELECT id, first_name, last_name, user_name, password FROM employees WHERE id = ? LIMIT 1');
        $stmt->execute([(int)$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$employee) {
            return false;
        }

        $this->pdo->beginTransaction();
        try {
            $existing = $this->userByEmployeeId($employeeId);
            if ($existing) {
                $isActive = 1;
                if ($this->hasColumn('employees', 'status')) {
                    $statusStmt = $this->pdo->prepare('SELECT status FROM employees WHERE id = ? LIMIT 1');
                    $statusStmt->execute([(int)$employeeId]);
                    $isActive = (int)$statusStmt->fetchColumn() === 1 ? 1 : 0;
                }
                $this->pdo->prepare('UPDATE users SET is_active = ? WHERE id = ?')
                    ->execute(array($isActive, (int)$existing['id']));
                $this->pdo->commit();
                return false;
            }

            $username = (string)$employee['user_name'];
            $secret = $password !== null && $password !== '' ? (string)$password : (string)$employee['password'];
            if ($username === '' || $secret === '' || $this->userByUsername($username)) {
                $this->pdo->rollBack();
                return false;
            }

            $isActive = 1;
            if ($this->hasColumn('employees', 'status')) {
                $statusStmt = $this->pdo->prepare('SELECT status FROM employees WHERE id = ? LIMIT 1');
                $statusStmt->execute([(int)$employeeId]);
                $isActive = (int)$statusStmt->fetchColumn() === 1 ? 1 : 0;
            }
            $this->insertUser($employeeId, $username, $secret, $isActive);
            $this->pdo->commit();
            return true;
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function update($employeeId, array $data)
    {
        $stmt = $this->pdo->prepare(
            'SELECT id, company_id, user_name FROM employees WHERE id = ? LIMIT 1'
        );
        $stmt->execute([(int)$employeeId]);
        $employee = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$employee) {
            throw new InvalidArgumentException('Karyawan tidak ditemukan', 404);
        }
        $companyId = $employee['company_id'] !== null ? (int)$employee['company_id'] : null;

        $pick = function (array $keys) use ($data) {
            foreach ($keys as $key) {
                if (array_key_exists($key, $data)) {
                    return trim((string)$data[$key]);
                }
            }
            return null;
        };

        $firstName = $pick(array('first_name'));
        $lastName = $pick(array('last_name'));
        if (array_key_exists('full_name', $data)) {
            $parts = preg_split('/\s+/', trim((string)$data['full_name']), 2);
            $firstName = $parts[0];
            $lastName = isset($parts[1]) ? $parts[1] : '';
        }
        if ($firstName !== null && ($firstName === '' || strlen($firstName) > 30)) {
            throw new InvalidArgumentException('first_name wajib diisi (maksimal 30 karakter)');
        }
        if ($lastName !== null && strlen($lastName) > 30) {
            throw new InvalidArgumentException('last_name maksimal 30 karakter');
        }

        $username = $pick(array('username', 'user_name'));
        if ($username !== null && ($username === '' || strlen($username) > 30)) {
            throw new InvalidArgumentException('username wajib diisi (maksimal 30 karakter)');
        }
        if ($username !== null) {
            $currentUser = $this->userByEmployeeId($employeeId);
            if ($this->userByUsername($username, $currentUser ? (int)$currentUser['id'] : null)) {
                throw new RuntimeException('Username sudah digunakan', 409);
            }
            if ($username !== (string)$employee['user_name']) {
                $employeeTaken = $this->pdo->prepare(
                    'SELECT id FROM employees WHERE user_name = ? AND id <> ? LIMIT 1'
                );
                $employeeTaken->execute(array($username, (int)$employeeId));
                if ($employeeTaken->fetch()) {
                    throw new RuntimeException('Username sudah digunakan', 409);
                }
            }
        }

        $email = $pick(array('email'));
        if ($email !== null && strlen($email) > 30) {
            throw new InvalidArgumentException('email maksimal 30 karakter');
        }
        if ($email !== null && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new InvalidArgumentException('Format email tidak valid');
        }
        $phone = null;
        foreach (array('mobile_no', 'phone', 'contact', 'no_hp', 'whatsapp', 'number') as $phoneKey) {
            if (array_key_exists($phoneKey, $data)) {
                $phone = trim((string)$data[$phoneKey]);
                break;
            }
        }
        if ($phone !== null && strlen($phone) > 15) {
            throw new InvalidArgumentException('phone maksimal 15 karakter');
        }
        $phoneColumn = $this->phoneColumn();

        $statusRaw = null;
        foreach (array('is_active', 'status') as $key) {
            if (array_key_exists($key, $data)) {
                $statusRaw = $data[$key];
                break;
            }
        }
        $status = null;
        if ($statusRaw !== null) {
            if (is_bool($statusRaw)) {
                $status = $statusRaw ? 1 : 0;
            } elseif (ctype_digit((string)$statusRaw) && in_array((int)$statusRaw, array(0, 1), true)) {
                $status = (int)$statusRaw;
            } else {
                throw new InvalidArgumentException('is_active harus 0 atau 1');
            }
        }

        $employeeChanges = array();
        if ($firstName !== null && $this->hasColumn('employees', 'first_name')) {
            $employeeChanges['first_name'] = $firstName;
        }
        if ($lastName !== null && $this->hasColumn('employees', 'last_name')) {
            $employeeChanges['last_name'] = $lastName;
        }
        if ($username !== null && $this->hasColumn('employees', 'user_name')) {
            $employeeChanges['user_name'] = $username;
        }
        if ($email !== null && $this->hasColumn('employees', 'email')) {
            $employeeChanges['email'] = $email;
        }
        if ($phone !== null && $this->hasColumn('employees', $phoneColumn)) {
            $employeeChanges[$phoneColumn] = $phone;
        }
        if ($status !== null && $this->hasColumn('employees', 'status')) {
            $employeeChanges['status'] = $status;
        }

        $designationTable = $this->designationTable();
        foreach (array('department_id' => 'departments', 'designation_id' => $designationTable) as $field => $table) {
            if (!array_key_exists($field, $data) || !$this->hasColumn('employees', $field)) {
                continue;
            }
            $id = $this->normalizeMasterId($data[$field]);
            if ($id === null) {
                $employeeChanges[$field] = $this->storageMasterValue($field, null);
                continue;
            }
            if (!$this->masterRow($table, $id, $companyId)) {
                throw new InvalidArgumentException($field . ' tidak ditemukan pada perusahaan ini', 422);
            }
            $employeeChanges[$field] = $id;
        }

        foreach ($this->extraEmployeeValues($data, $companyId) as $field => $value) {
            $employeeChanges[$field] = $value;
        }
        if (array_key_exists('department_id', $employeeChanges)
            && $this->hasColumn('departments', 'division_id')
            && $this->hasColumn('employees', 'division_id')) {
            $deptId = $employeeChanges['department_id'];
            $deptDivisionId = null;
            if ($deptId !== null && (int)$deptId > 0) {
                $stmtDept = $this->pdo->prepare('SELECT division_id FROM departments WHERE id = ? AND status = 1 LIMIT 1');
                $stmtDept->execute(array((int)$deptId));
                $deptRow = $stmtDept->fetch(PDO::FETCH_ASSOC);
                if ($deptRow && !empty($deptRow['division_id'])) {
                    $deptDivisionId = (int)$deptRow['division_id'];
                }
            }
            if ($deptDivisionId !== null) {
                $employeeChanges['division_id'] = $deptDivisionId;
            }
        }

        $this->pdo->beginTransaction();
        try {
            if ($employeeChanges) {
                $fields = array();
                $params = array();
                foreach ($employeeChanges as $field => $value) {
                    $fields[] = $field . ' = ?';
                    $params[] = $value;
                }
                $params[] = (int)$employeeId;
                $sql = 'UPDATE employees SET ' . implode(', ', $fields) . ' WHERE id = ?';
                if ($companyId !== null) {
                    $sql .= ' AND company_id = ?';
                    $params[] = $companyId;
                }
                $this->pdo->prepare($sql)->execute($params);
            }

            $user = $this->userByEmployeeId($employeeId);
            $userFields = array();
            $userParams = array();
            if ($user) {
                if ($username !== null) {
                    $userFields[] = 'username = ?';
                    $userParams[] = $username;
                }
                if ($email !== null && $this->hasColumn('users', 'email')) {
                    $userFields[] = 'email = ?';
                    $userParams[] = $email;
                }
                if ($status !== null) {
                    $userFields[] = 'is_active = ?';
                    $userParams[] = $status;
                }
                if ($userFields) {
                    $userParams[] = (int)$user['id'];
                    $this->pdo->prepare('UPDATE users SET ' . implode(', ', $userFields) . ' WHERE id = ?')
                        ->execute($userParams);
                }
            } elseif ($username !== null && $username !== '') {
                $secretStmt = $this->pdo->prepare('SELECT password FROM employees WHERE id = ? LIMIT 1');
                $secretStmt->execute([(int)$employeeId]);
                $this->insertUser($employeeId, $username, (string)$secretStmt->fetchColumn(),
                    $status === null ? 1 : $status, $companyId);
            }
            $this->pdo->commit();
            return true;
        } catch (PDOException $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            if ((string)$e->getCode() === '23000') {
                throw new RuntimeException('Username sudah digunakan', 409);
            }
            throw $e;
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    private function designationTable()
    {
        return $this->hasTable('employee_designations') ? 'employee_designations' : 'designations';
    }

    public function setActive($employeeId, $active)
    {
        $active = (int)$active === 1 ? 1 : 0;
        $this->pdo->beginTransaction();
        try {
            if ($this->hasColumn('employees', 'status')) {
                $this->pdo->prepare('UPDATE employees SET status = ? WHERE id = ?')
                    ->execute(array($active, (int)$employeeId));
            }
            $this->pdo->prepare('UPDATE users SET is_active = ? WHERE employee_id = ?')
                ->execute(array($active, (int)$employeeId));
            $this->pdo->commit();
            return true;
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }
}
