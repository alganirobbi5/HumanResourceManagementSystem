<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/AttendanceSchema.php';
require_once __DIR__ . '/AttendanceLocationService.php';

class AttendanceService
{
    private $db;

    public function __construct(DBConnection $db = null)
    {
        $this->db = $db ?: new DBConnection();
    }

    public static function tableColumns($table, PDO $pdo = null)
    {
        $pdo = $pdo ?: DBConnection::pdo();
        $columns = array();
        try {
            $stmt = $pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`');
            if (!$stmt) {
                return $columns;
            }
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (isset($row['Field'])) {
                    $columns[(string)$row['Field']] = $row;
                }
            }
        } catch (Throwable $e) {
            error_log('[AttendanceService] show columns ' . $table . ': ' . $e->getMessage());
        }
        return $columns;
    }

    public static function safeColumnDefault(array $column)
    {
        $type = strtolower(trim((string)(isset($column['Type']) ? $column['Type'] : '')));
        if (strpos($type, 'enum') === 0 || strpos($type, 'set') === 0) {
            if (preg_match("/'([^']*)'/", $type, $match)) {
                return $match[1];
            }
            return '';
        }
        if (preg_match('/\b(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real|bit)\b/', $type)) {
            return 0;
        }
        if (strpos($type, 'timestamp') === 0 || strpos($type, 'datetime') === 0) {
            return '1970-01-01 00:00:01';
        }
        if (strpos($type, 'date') === 0) {
            return '1970-01-01';
        }
        if (strpos($type, 'time') === 0) {
            return '00:00:00';
        }
        if (strpos($type, 'year') === 0) {
            return 1970;
        }
        return '';
    }

    public static function ensureAttendanceSchema(PDO $pdo = null)
    {
        $pdo = $pdo ?: DBConnection::pdo();
        foreach (array(AttendanceSchema::EMPLOYEE_TABLE, AttendanceSchema::ADMIN_TABLE) as $table) {
            try {
                $exists = $pdo->query("SHOW TABLES LIKE '" . $table . "'");
                if (!$exists || !$exists->fetchColumn()) {
                    continue;
                }
            } catch (Throwable $e) {
                continue;
            }
            $columns = self::tableColumns($table, $pdo);
            $extraColumns = array(
                'is_late' => 'TINYINT(1) NOT NULL DEFAULT 0',
                'late_minutes' => 'INT NOT NULL DEFAULT 0',
                'punctuality_status' => 'VARCHAR(20) NOT NULL DEFAULT ""',
                'scheduled_start_time' => 'TIME NULL',
            );
            if ($table === AttendanceSchema::EMPLOYEE_TABLE) {
                $extraColumns['shift_id'] = 'INT NOT NULL DEFAULT 0';
                $extraColumns['location_id'] = 'INT NOT NULL DEFAULT 0';
                $extraColumns['notes'] = 'VARCHAR(500) NOT NULL DEFAULT ""';
            }
            foreach ($extraColumns as $column => $definition) {
                if (isset($columns[$column])) {
                    continue;
                }
                try {
                    $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
                    $columns[$column] = array('Type' => $definition, 'Null' => 'NO', 'Default' => '0', 'Extra' => '');
                } catch (Throwable $e) {
                    error_log('[AttendanceService] add ' . $table . '.' . $column . ': ' . $e->getMessage());
                }
            }
            foreach ($columns as $name => $column) {
                if ($name === 'id') {
                    continue;
                }
                $null = strtoupper(trim((string)(isset($column['Null']) ? $column['Null'] : '')));
                $default = isset($column['Default']) ? $column['Default'] : null;
                $extra = strtolower((string)(isset($column['Extra']) ? $column['Extra'] : ''));
                if ($null !== 'NO' || $default !== null || strpos($extra, 'auto_increment') !== false) {
                    continue;
                }
                try {
                    $value = self::safeColumnDefault($column);
                    $literal = is_int($value) ? (string)$value : $pdo->quote((string)$value);
                    $sql = 'ALTER TABLE `' . $table . '` MODIFY COLUMN `' . $name . '` '
                        . (isset($column['Type']) ? (string)$column['Type'] : 'VARCHAR(255)')
                        . ' NOT NULL DEFAULT ' . $literal;
                    if (strpos($extra, 'on update current_timestamp') !== false) {
                        $sql .= ' ON UPDATE CURRENT_TIMESTAMP';
                    }
                    $pdo->exec($sql);
                } catch (Throwable $e) {
                    error_log('[AttendanceService] default ' . $table . '.' . $name . ': ' . $e->getMessage());
                }
            }
        }
        require_once __DIR__ . '/../common/AttendanceSchema.php';
        AttendanceSchema::ensureSecondColumns(AttendanceSchema::EMPLOYEE_TABLE, $pdo);
    }

    public static function getScheduledStartForCompany($companyId = null, PDO $pdo = null)
    {
        $pdo = $pdo ?: DBConnection::pdo();
        $scheduled = '08:00';
        $tolerance = 0;
        try {
            $tables = $pdo->query("SHOW TABLES LIKE 'pengaturan_jam'");
            if ($tables && $tables->fetchColumn()) {
                $cols = self::tableColumns('pengaturan_jam', $pdo);
                $select = array('jam_masuk');
                foreach (array('late_tolerance_minutes', 'toleransi_terlambat', 'late_tolerance') as $k) {
                    if (isset($cols[$k])) { $select[] = '`' . $k . '` AS tol_col'; break; }
                }
                $sql = 'SELECT ' . implode(', ', $select) . ' FROM pengaturan_jam';
                $params = array();
                if ($companyId !== null && isset($cols['company_id'])) { $sql .= ' WHERE company_id = ?'; $params[] = (int)$companyId; }
                $sql .= ' ORDER BY id LIMIT 1';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && !empty($row['jam_masuk'])) {
                    $scheduled = substr((string)$row['jam_masuk'], 0, 5);
                }
                if ($row && isset($row['tol_col']) && $row['tol_col'] !== '') {
                    $tolerance = max(0, (int)$row['tol_col']);
                }
            }
        } catch (Throwable $e) { }
        return array('scheduled_start_time' => $scheduled, 'tolerance_minutes' => $tolerance);
    }

    public static function evaluateAttendancePunctuality($clockInDateTime, $scheduledStartTime, $toleranceMinutes = 0)
    {
        $tz = new DateTimeZone(Config::TIMEZONE);
        $scheduledStartTime = trim((string)$scheduledStartTime);
        if (!preg_match('/^\d{2}:\d{2}/', $scheduledStartTime)) $scheduledStartTime = '08:00';
        $scheduledStartTime = substr($scheduledStartTime, 0, 5);
        $toleranceMinutes = max(0, (int)$toleranceMinutes);
        $clockIn = trim((string)$clockInDateTime);
        if ($clockIn === '' || $clockIn === '00:00:00') {
            return array('is_late' => false, 'late_minutes' => 0, 'punctuality_status' => 'Tepat Waktu', 'status_ketepatan' => 'Tepat Waktu', 'scheduled_start_time' => $scheduledStartTime, 'jam_masuk_kantor' => $scheduledStartTime);
        }
        try {
            $clockDt = preg_match('/^\d{4}-\d{2}-\d{2}[ T]/', $clockIn)
                ? new DateTimeImmutable($clockIn, $tz)
                : new DateTimeImmutable(Config::companyToday() . ' ' . substr($clockIn, 0, 8), $tz);
        } catch (Throwable $e) {
            return array('is_late' => false, 'late_minutes' => 0, 'punctuality_status' => 'Tepat Waktu', 'status_ketepatan' => 'Tepat Waktu', 'scheduled_start_time' => $scheduledStartTime, 'jam_masuk_kantor' => $scheduledStartTime);
        }
        $scheduledDt = new DateTimeImmutable($clockDt->format('Y-m-d') . ' ' . $scheduledStartTime . ':00', $tz);
        if ($toleranceMinutes > 0) $scheduledDt = $scheduledDt->modify('+' . $toleranceMinutes . ' minutes');
        $isLate = $clockDt->getTimestamp() > $scheduledDt->getTimestamp();
        $lateMinutes = $isLate ? max(1, (int)floor(($clockDt->getTimestamp() - $scheduledDt->getTimestamp()) / 60)) : 0;
        $status = $isLate ? 'Terlambat' : 'Tepat Waktu';
        return array('is_late' => $isLate, 'late_minutes' => $lateMinutes, 'punctuality_status' => $status, 'status_ketepatan' => $status, 'scheduled_start_time' => $scheduledStartTime, 'jam_masuk_kantor' => $scheduledStartTime);
    }

    public static function isPrivileged(array $user)
    {
        $role = strtolower(trim((string)(isset($user['role']) ? $user['role'] : '')));
        if (in_array($role, array('hr', 'hrd', 'admin', 'super_admin', 'slt'), true)) {
            return true;
        }
        try {
            if (class_exists('Auth') && (Auth::isHr() || Auth::isSuperAdmin() || Auth::isSlt())) {
                return true;
            }
        } catch (Throwable $e) {
        }
        return false;
    }

    public static function employeeExists(PDO $pdo, $employeeId, $companyId = null)
    {
        $employeeId = (int)$employeeId;
        if ($employeeId <= 0) {
            return false;
        }
        $columns = self::tableColumns('employees', $pdo);
        if (!$columns) {
            return false;
        }
        $sql = 'SELECT id FROM employees WHERE id = ?';
        $params = array($employeeId);
        if ($companyId !== null && isset($columns['company_id'])) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        try {
            $stmt = $pdo->prepare($sql . ' LIMIT 1');
            $stmt->execute($params);
            return (bool)$stmt->fetch();
        } catch (Throwable $e) {
            return false;
        }
    }

    public static function attendanceContext($companyId, PDO $pdo = null)
    {
        $pdo = $pdo ?: DBConnection::pdo();
        $context = array('shift_id' => 0, 'location_id' => 0);
        if ($companyId === null || (int)$companyId <= 0) {
            return $context;
        }
        try {
            $shiftColumns = self::tableColumns('shifts', $pdo);
            if ($shiftColumns) {
                $sql = 'SELECT id FROM shifts WHERE 1 = 1';
                $params = array();
                if (isset($shiftColumns['company_id'])) {
                    $sql .= ' AND company_id = ?';
                    $params[] = (int)$companyId;
                }
                if (isset($shiftColumns['status'])) {
                    $sql .= ' AND status = 1';
                }
                $sql .= ' ORDER BY id LIMIT 1';
                $stmt = $pdo->prepare($sql);
                $stmt->execute($params);
                $value = $stmt->fetchColumn();
                if ($value !== false) {
                    $context['shift_id'] = (int)$value;
                }
            }
        } catch (Throwable $e) {
        }
        try {
            $locationColumns = self::tableColumns('office_locations', $pdo);
            if ($locationColumns && isset($locationColumns['company_id'])) {
                $stmt = $pdo->prepare('SELECT id FROM office_locations WHERE company_id = ? ORDER BY id LIMIT 1');
                $stmt->execute(array((int)$companyId));
                $value = $stmt->fetchColumn();
                if ($value !== false) {
                    $context['location_id'] = (int)$value;
                }
            }
        } catch (Throwable $e) {
        }
        return $context;
    }

    private static function firstMasterId(PDO $pdo, $table, $companyId)
    {
        $columns = self::tableColumns($table, $pdo);
        if (!$columns || !isset($columns['id'])) {
            return 0;
        }
        try {
            $sql = 'SELECT id FROM `' . str_replace('`', '', $table) . '` WHERE 1 = 1';
            $params = array();
            if (isset($columns['company_id']) && $companyId !== null) {
                $sql .= ' AND company_id = ?';
                $params[] = (int)$companyId;
            }
            if (isset($columns['status'])) {
                $sql .= ' AND status = 1';
            }
            $sql .= ' ORDER BY id LIMIT 1';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $value = $stmt->fetchColumn();
            return $value !== false ? (int)$value : 0;
        } catch (Throwable $e) {
            return 0;
        }
    }

    public static function createEmployeeProfile(array $user, $companyId, PDO $pdo = null)
    {
        $pdo = $pdo ?: DBConnection::pdo();
        if ($companyId === null || (int)$companyId <= 0) {
            return 0;
        }
        $columns = self::tableColumns('employees', $pdo);
        if (!$columns) {
            return 0;
        }
        $userId = (int)(isset($user['id']) ? $user['id'] : 0);
        $username = trim((string)(isset($user['username']) ? $user['username'] : ''));
        if ($username === '') {
            $username = 'hr_user_' . ($userId > 0 ? $userId : date('YmdHis'));
        }
        $base = substr($username, 0, 20);
        $candidate = $base;
        $suffix = 1;
        while (self::employeeUsernameTaken($pdo, $candidate, $columns, $userId)) {
            $candidate = substr($base, 0, 17) . '_' . $suffix;
            $suffix++;
        }
        $displayName = trim((string)(isset($user['display_name']) ? $user['display_name'] : ''));
        if ($displayName === '') {
            $displayName = trim(trim((string)(isset($user['first_name']) ? $user['first_name'] : ''))
                . ' ' . trim((string)(isset($user['last_name']) ? $user['last_name'] : '')));
        }
        if ($displayName === '') {
            $displayName = $username;
        }
        $parts = preg_split('/\s+/', $displayName, 2);
        $firstName = substr($parts[0], 0, 30);
        $lastName = isset($parts[1]) ? substr($parts[1], 0, 30) : 'HR';
        if ($lastName === '') {
            $lastName = 'HR';
        }

        $email = trim((string)(isset($user['email']) ? $user['email'] : ''));
        if ($email === '' && $userId > 0) {
            try {
                $userColumns = self::tableColumns('users', $pdo);
                if (isset($userColumns['email'])) {
                    $stmt = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
                    $stmt->execute(array($userId));
                    $email = trim((string)$stmt->fetchColumn());
                }
            } catch (Throwable $e) {
            }
        }
        $email = substr($email, 0, 30);
        $phone = substr((string)(isset($user['phone']) ? $user['phone'] : ''), 0, 15);
        $gender = 'L';
        if (isset($columns['gender'])
            && strpos(strtolower((string)$columns['gender']['Type']), 'enum') === 0) {
            $gender = (string)self::safeColumnDefault($columns['gender']);
        }

        $context = self::attendanceContext($companyId, $pdo);
        $designationTable = self::tableColumns('employee_designations', $pdo)
            ? 'employee_designations' : 'designations';
        $departmentId = self::firstMasterId($pdo, 'departments', $companyId);
        $designationId = self::firstMasterId($pdo, $designationTable, $companyId);
        $candidateValues = array(
            'first_name' => $firstName,
            'last_name' => $lastName,
            'user_name' => $candidate,
            'username' => $candidate,
            'email' => $email,
            'mobile_no' => $phone,
            'phone' => $phone,
            'gender' => $gender,
            'password' => substr(md5((string)$candidate . (string)$userId), 0, 20),
            'status' => 1,
            'company_id' => (int)$companyId,
            'user_id' => $userId > 0 ? $userId : null,
            'shift_id' => $context['shift_id'],
            'location_id' => $context['location_id'],
            'create_by' => $username,
            'created_by' => $userId > 0 ? $userId : null,
            'create_date' => date('Y-m-d H:i:s'),
            'created_date' => date('Y-m-d H:i:s'),
            'created_at' => date('Y-m-d H:i:s'),
            'position_name' => 'HR',
            'designation_id' => $designationId,
            'department_id' => $departmentId,
        );
        $values = array();
        foreach ($candidateValues as $column => $value) {
            if (!isset($columns[$column])) {
                continue;
            }
            if ($value === null && strtoupper(trim((string)(isset($columns[$column]['Null']) ? $columns[$column]['Null'] : ''))) === 'NO') {
                $value = self::safeColumnDefault($columns[$column]);
            }
            $values[$column] = $value;
        }
        foreach ($columns as $column => $meta) {
            if ($column === 'id' || isset($values[$column])) {
                continue;
            }
            $null = strtoupper(trim((string)(isset($meta['Null']) ? $meta['Null'] : '')));
            $default = isset($meta['Default']) ? $meta['Default'] : null;
            $extra = strtolower((string)(isset($meta['Extra']) ? $meta['Extra'] : ''));
            if ($null !== 'NO' || $default !== null || strpos($extra, 'auto_increment') !== false) {
                continue;
            }
            $values[$column] = self::safeColumnDefault($meta);
        }
        $names = array();
        foreach (array_keys($values) as $column) {
            $names[] = '`' . $column . '`';
        }
        $sql = 'INSERT INTO employees (' . implode(', ', $names) . ') VALUES ('
            . implode(', ', array_fill(0, count($values), '?')) . ')';
        try {
            $pdo->prepare($sql)->execute(array_values($values));
        } catch (Throwable $e) {
            error_log('[AttendanceService] auto employee profile: ' . $e->getMessage());
            return 0;
        }
        $employeeId = (int)$pdo->lastInsertId();
        if ($employeeId > 0 && $userId > 0) {
            try {
                $userColumns = self::tableColumns('users', $pdo);
                if (isset($userColumns['employee_id'])) {
                    $pdo->prepare('UPDATE users SET employee_id = ? WHERE id = ?')
                        ->execute(array($employeeId, $userId));
                }
            } catch (Throwable $e) {
                error_log('[AttendanceService] link user: ' . $e->getMessage());
            }
        }
        return $employeeId;
    }

    private static function employeeUsernameTaken(PDO $pdo, $username, array $columns, $userId)
    {
        try {
            if (isset($columns['user_name'])) {
                $stmt = $pdo->prepare('SELECT id FROM employees WHERE user_name = ? LIMIT 1');
                $stmt->execute(array($username));
                if ($stmt->fetch()) {
                    return true;
                }
            }
            if ($userId > 0) {
                $userColumns = self::tableColumns('users', $pdo);
                if (isset($userColumns['username'])) {
                    $stmt = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
                    $stmt->execute(array($username, $userId));
                    if ($stmt->fetch()) {
                        return true;
                    }
                }
            }
        } catch (Throwable $e) {
        }
        return false;
    }

    public static function resolveEmployeeId(array $user, $companyId = null, PDO $pdo = null, $autoCreate = true)
    {
        $pdo = $pdo ?: DBConnection::pdo();
        $employeeId = (int)(isset($user['employee_id']) ? $user['employee_id'] : 0);
        if ($employeeId > 0 && self::employeeExists($pdo, $employeeId, $companyId)) {
            return $employeeId;
        }

        $userId = (int)(isset($user['id']) ? $user['id'] : 0);
        $columns = self::tableColumns('employees', $pdo);
        $companyFilter = ($companyId !== null && isset($columns['company_id'])) ? ' AND company_id = ?' : '';
        if ($userId > 0 && isset($columns['user_id'])) {
            try {
                $params = array($userId);
                if ($companyFilter !== '') {
                    $params[] = (int)$companyId;
                }
                $stmt = $pdo->prepare('SELECT id FROM employees WHERE user_id = ?' . $companyFilter . ' LIMIT 1');
                $stmt->execute($params);
                $found = (int)$stmt->fetchColumn();
                if ($found > 0) {
                    return $found;
                }
            } catch (Throwable $e) {
            }
        }
        if ($userId > 0) {
            try {
                $userColumns = self::tableColumns('users', $pdo);
                if (isset($userColumns['employee_id'])) {
                    $stmt = $pdo->prepare('SELECT employee_id FROM users WHERE id = ? LIMIT 1');
                    $stmt->execute(array($userId));
                    $found = (int)$stmt->fetchColumn();
                    if ($found > 0 && self::employeeExists($pdo, $found, $companyId)) {
                        return $found;
                    }
                }
            } catch (Throwable $e) {
            }
        }
        $email = trim((string)(isset($user['email']) ? $user['email'] : ''));
        if ($email === '' && $userId > 0) {
            try {
                $userColumns = self::tableColumns('users', $pdo);
                if (isset($userColumns['email'])) {
                    $stmt = $pdo->prepare('SELECT email FROM users WHERE id = ? LIMIT 1');
                    $stmt->execute(array($userId));
                    $email = trim((string)$stmt->fetchColumn());
                }
            } catch (Throwable $e) {
            }
        }
        if ($email !== '' && isset($columns['email'])) {
            try {
                $params = array($email);
                if ($companyFilter !== '') {
                    $params[] = (int)$companyId;
                }
                $stmt = $pdo->prepare('SELECT id FROM employees WHERE email = ?' . $companyFilter . ' LIMIT 1');
                $stmt->execute($params);
                $found = (int)$stmt->fetchColumn();
                if ($found > 0) {
                    return $found;
                }
            } catch (Throwable $e) {
            }
        }
        if ($autoCreate && self::isPrivileged($user)) {
            return self::createEmployeeProfile($user, $companyId, $pdo);
        }
        return 0;
    }

    public static function insertAttendance(PDO $pdo, array $values, $companyId = null)
    {
        self::ensureAttendanceSchema($pdo);
        $columns = self::tableColumns(AttendanceSchema::EMPLOYEE_TABLE, $pdo);
        $defaults = array(
            'shift_id' => 0,
            'location_id' => 0,
            'notes' => '',
            'second_selfie_url' => '',
            'checkout_selfie_url' => '',
        );
        $candidate = array_merge($defaults, self::attendanceContext($companyId, $pdo), $values);
        $use = array();
        foreach ($candidate as $column => $value) {
            if (!isset($columns[$column])) {
                continue;
            }
            if ($value === null && strtoupper(trim((string)(isset($columns[$column]['Null']) ? $columns[$column]['Null'] : ''))) === 'NO') {
                $value = self::safeColumnDefault($columns[$column]);
            }
            $use[$column] = $value;
        }
        foreach ($columns as $column => $meta) {
            if ($column === 'id' || isset($use[$column])) {
                continue;
            }
            $null = strtoupper(trim((string)(isset($meta['Null']) ? $meta['Null'] : '')));
            $default = isset($meta['Default']) ? $meta['Default'] : null;
            $extra = strtolower((string)(isset($meta['Extra']) ? $meta['Extra'] : ''));
            if ($null !== 'NO' || $default !== null || strpos($extra, 'auto_increment') !== false) {
                continue;
            }
            $use[$column] = self::safeColumnDefault($meta);
        }
        $names = array();
        foreach (array_keys($use) as $column) {
            $names[] = '`' . $column . '`';
        }
        $sql = 'INSERT INTO ' . AttendanceSchema::EMPLOYEE_TABLE . ' (' . implode(', ', $names) . ') VALUES ('
            . implode(', ', array_fill(0, count($use), '?')) . ')';
        $pdo->prepare($sql)->execute(array_values($use));
        return (int)$pdo->lastInsertId();
    }

    private function deletedFilter($alias = '')
    {
        try {
            $col = $this->db->selectOne("SHOW COLUMNS FROM attendances LIKE 'deleted_at'");
            if ($col) {
                return ($alias !== '' ? $alias . '.' : '') . 'deleted_at IS NULL';
            }
        } catch (Exception $e) {
        }
        return null;
    }

    public static function normalizedTime($time)
    {
        if ($time === null || $time === '' || (string)$time === '00:00:00') {
            return null;
        }
        return substr((string)$time, 0, 8);
    }

    public static function workingSeconds($clockIn, $clockOut = null, $tanggal = null)
    {
        $clockIn = self::normalizedTime($clockIn);
        if ($clockIn === null) {
            return 0;
        }
        $tanggal = $tanggal ?: Config::companyToday();
        try {
            $start = new DateTime($tanggal . ' ' . $clockIn);
            $clockOut = self::normalizedTime($clockOut);
            $end = $clockOut !== null ? new DateTime($tanggal . ' ' . $clockOut) : Config::companyNow();
            $seconds = $end->getTimestamp() - $start->getTimestamp();
            return $seconds > 0 ? $seconds : 0;
        } catch (Exception $e) {
            return 0;
        }
    }

    public static function absoluteSelfieUrl($relative)
    {
        if (empty($relative)) {
            return null;
        }
        if (preg_match('#^https?://#i', (string)$relative)) {
            return (string)$relative;
        }
        $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
        if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
            $https = strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https';
        }
        $scheme = $https ? 'https' : 'http';
        $host = isset($_SERVER['HTTP_HOST']) && (string)$_SERVER['HTTP_HOST'] !== ''
            ? (string)$_SERVER['HTTP_HOST'] : 'localhost';
        $script = isset($_SERVER['SCRIPT_NAME']) ? (string)$_SERVER['SCRIPT_NAME'] : '';
        $dir = str_replace('\\', '/', dirname($script));
        if ($dir === '.' || $dir === '/' || $dir === '') {
            $dir = '';
        } else {
            $dir = '/' . trim($dir, '/');
        }
        return $scheme . '://' . $host . $dir . '/' . ltrim((string)$relative, '/');
    }

    public static function storeSelfie($selfie, $tanggal, $employeeId, $prefix, $scope = '')
    {
        if (!is_string($selfie) ||
            preg_match('#^data:([a-zA-Z0-9.+/-]+);base64,([A-Za-z0-9+/=\r\n]+)$#', $selfie, $m) !== 1) {
            return null;
        }

        $mime = strtolower($m[1]);
        if (!in_array($mime, Config::ALLOWED_SELFIE_MIME, true)) {
            return null;
        }
        $bytes = base64_decode($m[2], true);
        if ($bytes === false || strlen($bytes) > Config::MAX_SELFIE_BYTES) {
            return null;
        }

        $extMap = array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp');
        $ext = isset($extMap[$mime]) ? $extMap[$mime] : 'jpg';
        $filename = $prefix . '_' . date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '.' . $ext;
        $relativeDir = 'storage/absensi' . ($scope !== '' ? '/' . trim($scope, '/') : '') . '/' . $tanggal . '/' . (int)$employeeId;

        require_once __DIR__ . '/../helper/UploadStorage.php';
        try {
            UploadStorage::ensureDir($relativeDir);
            $base = UploadStorage::baseDir();
            $absDir = $base . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativeDir);
            $absolutePath = $absDir . DIRECTORY_SEPARATOR . $filename;
            if (@file_put_contents($absolutePath, $bytes) === false) {
                return null;
            }
            @chmod($absolutePath, 0644);
            return array('path' => $relativeDir . '/' . $filename, 'mime_type' => $mime);
        } catch (Throwable $e) {
            error_log('[AttendanceService] storeSelfie: ' . $e->getMessage());
            // fallback lama
            $legacyDir = ($scope !== '' ? rtrim($scope, '/') . '/' : '') . $tanggal . '/' . (int)$employeeId;
            $absoluteDir = rtrim(Config::SELFIE_STORAGE_DIR, '/\\') . '/' . str_replace('/', DIRECTORY_SEPARATOR, $legacyDir);
            if ((!is_dir($absoluteDir) && !@mkdir($absoluteDir, 0755, true)) || !is_dir($absoluteDir)) {
                return null;
            }
            $absolutePath = $absoluteDir . DIRECTORY_SEPARATOR . $filename;
            if (@file_put_contents($absolutePath, $bytes) === false) {
                return null;
            }
            @chmod($absolutePath, 0644);
            return array('path' => $legacyDir . '/' . $filename, 'mime_type' => $mime);
        }
    }

    /**
     * Simpan absensi karyawan. Identitas diambil dari parameter server-side,
     * bukan dari input frontend.
     */
    public function create($employeeId, $latitude, $longitude, $gpsAccuracy, $requestId = null, $companyId = null)
    {
        if (!$employeeId) {
            throw new InvalidArgumentException('Karyawan tidak valid');
        }

        $locationService = new AttendanceLocationService($this->db->getPdo());
        $checked = $locationService->validate($latitude, $longitude, $gpsAccuracy, $companyId, $employeeId);
        $latitude = $checked['latitude'];
        $longitude = $checked['longitude'];
        $gpsAccuracy = $checked['gps_accuracy'];

        $today = Config::companyToday();
        $now = Config::companyNow();

        // Cegah pengiriman ganda
        if ($requestId) {
            $dup = $this->db->selectOne('SELECT id FROM attendances WHERE request_id = ? LIMIT 1', array($requestId));
            if ($dup) {
                throw new RuntimeException('Absensi ini sudah pernah dikirim sebelumnya');
            }
        }
        if (Config::ONE_ATTENDANCE_PER_DAY) {
            $filter = $this->deletedFilter();
            $dupSql = 'SELECT id FROM attendances WHERE employee_id = ? AND `date` = ?' .
                ($filter ? ' AND ' . $filter : '');
            $dupParams = array((int)$employeeId, $today);
            if ($companyId !== null) {
                $dupSql .= ' AND company_id = ?';
                $dupParams[] = (int)$companyId;
            }
            $dup = $this->db->selectOne($dupSql . ' LIMIT 1', $dupParams);
            if ($dup) {
                throw new RuntimeException('Anda sudah melakukan absensi hari ini');
            }
        }

        $schedule = self::getScheduledStartForCompany($companyId, $this->db->getPdo());
        $punct = self::evaluateAttendancePunctuality($now->format('Y-m-d H:i:s'), $schedule['scheduled_start_time'], $schedule['tolerance_minutes']);
        $attCols = self::tableColumns('attendances', $this->db->getPdo());

        $insertCols = array('employee_id', '`date`', 'clock_in', 'latitude', 'longitude', 'gps_accuracy', 'status', 'request_id', 'created_at', 'modified_at');
        $insertVals = array(
            (int)$employeeId, $today, $now->format('H:i:s'), $latitude, $longitude,
            $gpsAccuracy !== null && $gpsAccuracy !== '' ? (float)$gpsAccuracy : null,
            'recorded', $requestId, $now->format('Y-m-d H:i:s'), $now->format('Y-m-d H:i:s')
        );
        if ($companyId !== null && isset($attCols['company_id'])) { $insertCols[] = 'company_id'; $insertVals[] = (int)$companyId; }
        if (isset($attCols['is_late'])) { $insertCols[] = 'is_late'; $insertVals[] = $punct['is_late'] ? 1 : 0; }
        if (isset($attCols['late_minutes'])) { $insertCols[] = 'late_minutes'; $insertVals[] = (int)$punct['late_minutes']; }
        if (isset($attCols['punctuality_status'])) { $insertCols[] = 'punctuality_status'; $insertVals[] = $punct['punctuality_status']; }
        if (isset($attCols['scheduled_start_time'])) { $insertCols[] = 'scheduled_start_time'; $insertVals[] = $punct['scheduled_start_time'] . ':00'; }

        $id = $this->db->insert(
            'INSERT INTO attendances (' . implode(', ', $insertCols) . ') VALUES (' . implode(', ', array_fill(0, count($insertVals), '?')) . ')',
            $insertVals
        );

        return $this->find($id, $companyId);
    }

    public function find($id, $companyId = null)
    {
        $filter = $this->deletedFilter('a');
        $sql = 'SELECT a.*, e.first_name, e.last_name, e.user_name AS employee_nik,
                        e.mobile_no AS phone,
                        d.name AS department_name, dg.title AS designation_name
                FROM attendances a
                LEFT JOIN employees e ON e.id = a.employee_id
                LEFT JOIN departments d ON d.id = e.department_id
                LEFT JOIN employee_designations dg ON dg.id = e.designation_id
                WHERE a.id = ?' . ($filter ? ' AND ' . $filter : '');
        $params = array((int)$id);
        if ($companyId !== null) {
            $sql .= ' AND a.company_id = ?';
            $params[] = (int)$companyId;
        }
        return $this->db->selectOne($sql, $params);
    }

    public function mine($employeeId, $page = 1, $perPage = 10, $companyId = null)
    {
        $page = max(1, (int)$page);
        $perPage = min(50, max(1, (int)$perPage));
        $offset = ($page - 1) * $perPage;

        $filter = $this->deletedFilter();
        $where = 'employee_id = ?' . ($filter ? ' AND ' . $filter : '');
        $params = array((int)$employeeId);
        if ($companyId !== null) {
            $where .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $totalRow = $this->db->selectOne(
            'SELECT COUNT(id) AS total FROM attendances WHERE ' . $where,
            $params
        );
        $filterAlias = $this->deletedFilter('a');
        $whereAlias = ' WHERE a.employee_id = ?' . ($filterAlias ? ' AND ' . $filterAlias : '');
        if ($companyId !== null) {
            $whereAlias .= ' AND a.company_id = ?';
        }
        $rows = $this->db->selectAll(
            'SELECT a.id, a.employee_id, a.`date`, a.clock_in, a.latitude, a.longitude,
                    a.status, a.created_at' . $this->optionalAttendanceColumns() . ',
                    e.first_name, e.last_name, e.mobile_no AS phone
             FROM attendances a
             LEFT JOIN employees e ON e.id = a.employee_id' . $whereAlias . '
             ORDER BY a.`date` DESC, a.clock_in DESC
             LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset,
            $params
        );

        return array(
            'items' => $rows,
            'total' => $totalRow ? (int)$totalRow['total'] : 0,
            'page' => $page,
            'per_page' => $perPage
        );
    }

    public function all($filters = array(), $page = 1, $perPage = 15, $companyId = null)
    {
        $page = max(1, (int)$page);
        $perPage = min(100, max(1, (int)$perPage));
        $offset = ($page - 1) * $perPage;

        $where = array();
        $params = array();
        if ($companyId !== null) {
            $where[] = 'a.company_id = ?';
            $params[] = (int)$companyId;
        }

        if (!empty($filters['date'])) {
            $where[] = 'a.`date` = ?';
            $params[] = $filters['date'];
        }
        if (!empty($filters['start_date']) && !empty($filters['end_date'])) {
            $where[] = 'a.`date` BETWEEN ? AND ?';
            $params[] = $filters['start_date'];
            $params[] = $filters['end_date'];
        }
        if (!empty($filters['keyword'])) {
            $where[] = '(e.first_name LIKE ? OR e.last_name LIKE ? OR e.user_name LIKE ?)';
            $kw = '%' . $filters['keyword'] . '%';
            $params[] = $kw;
            $params[] = $kw;
            $params[] = $kw;
        }

        $whereSql = $where ? ' WHERE ' . implode(' AND ', $where) : '';

        $totalRow = $this->db->selectOne(
            'SELECT COUNT(a.id) AS total FROM attendances a
             LEFT JOIN employees e ON e.id = a.employee_id' . $whereSql,
            $params
        );

        $rows = $this->db->selectAll(
            'SELECT a.id, a.employee_id, a.`date`, a.clock_in, a.latitude, a.longitude,
                    a.gps_accuracy, a.status, a.created_at' . $this->optionalAttendanceColumns() . ',
                    e.first_name, e.last_name, e.user_name AS employee_nik,
                    e.mobile_no AS phone,
                    d.name AS department_name, dg.title AS designation_name
             FROM attendances a
             LEFT JOIN employees e ON e.id = a.employee_id
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN employee_designations dg ON dg.id = e.designation_id'
            . $whereSql .
            ' ORDER BY a.`date` DESC, a.clock_in DESC
             LIMIT ' . (int)$perPage . ' OFFSET ' . (int)$offset,
            $params
        );

        return array(
            'items' => $rows,
            'total' => $totalRow ? (int)$totalRow['total'] : 0,
            'page' => $page,
            'per_page' => $perPage
        );
    }

    private function optionalAttendanceColumns()
    {
        $columns = '';
        foreach (array('selfie_path', 'selfie_mime_type', 'selfie_size', 'selfie_out_path', 'selfie_out_mime_type') as $column) {
            $exists = $this->db->selectOne("SHOW COLUMNS FROM attendances LIKE '" . $column . "'");
            if ($exists) {
                $columns .= ', a.' . $column;
            }
        }
        return $columns;
    }

    /** Data untuk export: diambil dari database sesuai rentang tanggal. */
    public function forExport($startDate, $endDate, $hrEmployeeId = null, $companyId = null)
    {
        $where = ' WHERE a.`date` BETWEEN ? AND ?';
        $params = array($startDate, $endDate);
        if ($companyId !== null) {
            $where .= ' AND a.company_id = ?';
            $params[] = (int)$companyId;
        }
        return $this->db->selectAll(
            'SELECT a.employee_id, a.`date`, a.clock_in, a.latitude, a.longitude, a.status,
                    e.first_name, e.last_name, e.user_name AS employee_nik,
                    e.mobile_no AS phone,
                    d.name AS department_name, dg.title AS designation_name
             FROM attendances a
             LEFT JOIN employees e ON e.id = a.employee_id
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN employee_designations dg ON dg.id = e.designation_id'
            . $where . '
             ORDER BY e.first_name, e.last_name, a.clock_in',
            $params
        );
    }
}
