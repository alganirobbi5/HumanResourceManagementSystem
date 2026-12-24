<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';

// Semua error tetap dikembalikan sebagai JSON yang rapi.
set_exception_handler(function ($e) {
    error_log('employees.php: ' . $e->getMessage());
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=UTF-8');
    }
    echo json_encode(array(
        'success' => false,
        'status' => 'error',
        'message' => 'Gagal memproses permintaan karyawan',
    ));
    exit;
});
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/CompanyMasterService.php';
require_once __DIR__ . '/../service/EmployeeAccountService.php';
require_once __DIR__ . '/../service/EffectivePositionService.php';

$user = Auth::requireApi();
$method = $_SERVER['REQUEST_METHOD'];
$companyId = Auth::companyId();
$db = new DBConnection();
$master = new CompanyMasterService($db->getPdo());

/** Pastikan kolom kunci lokasi ada walau endpoint migrasi belum pernah dipanggil. */
function employeesEnsureColumns($pdo)
{
    $columns = array(
        'location_locked' => 'TINYINT(1) NULL DEFAULT NULL',
        'locked_location_id' => 'INT(11) NULL DEFAULT NULL',
    );
    foreach ($columns as $name => $definition) {
        try {
            $exists = $pdo->query("SHOW COLUMNS FROM employees LIKE '$name'")->fetch();
            if (!$exists) {
                $pdo->exec('ALTER TABLE employees ADD COLUMN ' . $name . ' ' . $definition);
            }
        } catch (Throwable $e) {
            error_log('employees.php ensure column ' . $name . ': ' . $e->getMessage());
        }
    }
}

/** Select kolom kunci lokasi yang benar-benar tersedia agar query tidak 500. */
function employeesLocationSelect($pdo)
{
    $hasLocked = false;
    $hasLockedId = false;
    try {
        $stmt = $pdo->query('SHOW COLUMNS FROM employees');
        if ($stmt) {
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
                if (isset($col['Field']) && $col['Field'] === 'location_locked') {
                    $hasLocked = true;
                }
                if (isset($col['Field']) && $col['Field'] === 'locked_location_id') {
                    $hasLockedId = true;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('employees.php inspect columns: ' . $e->getMessage());
    }
    return ($hasLocked ? 'e.location_locked' : 'NULL AS location_locked')
        . ', '
        . ($hasLockedId ? 'e.locked_location_id' : 'NULL AS locked_location_id');
}

employeesEnsureColumns($db->getPdo());

function employeesPathId()
{
    $path = isset($_SERVER['PATH_INFO']) ? trim((string)$_SERVER['PATH_INFO'], '/') : '';
    if ($path === '') {
        return 0;
    }
    $parts = explode('/', $path);
    $last = end($parts);
    return ctype_digit($last) ? (int)$last : 0;
}

function employeesExtraMap($row)
{
    $fields = array(
        'division_id', 'division_name', 'designation_title', 'position_name',
        'birth_place', 'birth_date', 'address', 'employment_status', 'join_date',
        'ktp_number', 'npwp_number', 'bpjs_kesehatan', 'bpjs_ketenagakerjaan',
        'bank_name', 'bank_account', 'emergency_contact_name', 'emergency_contact_phone',
        'nik_number', 'employee_nik'
    );
    $extra = array();
    foreach ($fields as $field) {
        $extra[$field] = array_key_exists($field, $row) && $row[$field] !== null ? $row[$field] : '';
    }
    $extra['division_id'] = (int)$extra['division_id'];
    return $extra;
}

function employeesEffectivePosition(array $row, $isLeader, $role = '')
{
    $designation = '';
    if (isset($row['designation_title']) && trim((string)$row['designation_title']) !== '') {
        $designation = trim((string)$row['designation_title']);
    } elseif (isset($row['designation_name']) && trim((string)$row['designation_name']) !== '') {
        $designation = trim((string)$row['designation_name']);
    }

    $effective = EffectivePositionService::resolve(
        isset($row['position_name']) ? $row['position_name'] : '',
        $designation,
        $isLeader,
        $role
    );

    return array($effective['position_name'], $effective['designation_title'], $effective['effective_position']);
}

function employeesMapRow($row)
{
    $isLeader = (int)$row['is_leader'] === 1;
    $userRole = strtolower(trim((string)$row['user_role']));
    if ($isLeader) {
        $role = 'leader';
    } elseif (in_array($userRole, array('hr', 'admin', 'super_admin'), true)) {
        $role = 'hr';
    } else {
        $role = 'employee';
    }
    list($effectivePosition, $effectiveDesignation, $effectiveJabatan) = employeesEffectivePosition($row, $isLeader, $role);
    $rowJabatan = trim((string)(isset($row['jabatan']) ? $row['jabatan'] : ''));
    $finalJabatan = $rowJabatan !== '' ? $rowJabatan : $effectiveJabatan;
    $mapped = array(
        'user_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null,
        'employee_id' => (int)$row['employee_id'],
        'id' => (int)$row['employee_id'],
        'username' => (string)$row['username'],
        'avatar' => (string)(isset($row['avatar']) ? $row['avatar'] : ''),
        'avatar_url' => (string)(isset($row['avatar']) ? $row['avatar'] : ''),
        'full_name' => (string)$row['full_name'],
        'name' => (string)$row['full_name'],
        'nik' => (string)(!empty($row['nik_number']) ? $row['nik_number'] : $row['username']),
        'email' => (string)$row['email'],
        'phone' => (string)$row['phone'],
        'no_hp' => (string)$row['phone'],
        'whatsapp' => (string)$row['phone'],
        'gender' => (string)(isset($row['gender']) ? $row['gender'] : ''),
        'jenis_kelamin' => (string)(isset($row['gender']) ? $row['gender'] : ''),
        'location_locked' => isset($row['location_locked']) && $row['location_locked'] !== null
            ? (int)$row['location_locked'] : null,
        'locked_location_id' => isset($row['locked_location_id']) && $row['locked_location_id'] !== null
            ? (int)$row['locked_location_id'] : null,
        'company_name' => (string)$row['company_name'],
        'company_code' => (string)$row['company_code'],
        'is_leader' => $isLeader ? 1 : 0,
        'role' => $role,
        'role_label' => $role,
        'department_id' => (int)$row['department_id'],
        'department_name' => (string)$row['department_name'],
        'designation_id' => (int)$row['designation_id'],
        'designation_name' => $effectiveDesignation,
        'designation_title' => $effectiveDesignation,
        'position_name' => $finalJabatan,
        'jabatan' => $finalJabatan,
        'position' => $finalJabatan,
        'effective_position' => $finalJabatan,
        'is_active' => (int)$row['is_active']
    );
    $extra = employeesExtraMap($row);
    $extra['position_name'] = $finalJabatan;
    $extra['designation_title'] = $effectiveDesignation;
    $extra['jabatan'] = $finalJabatan;
    $extra['position'] = $finalJabatan;
    $extra['effective_position'] = $finalJabatan;
    return array_merge($mapped, $extra);
}

/** Data pribadi hanya untuk HR, Super Admin, dan pemilik datanya sendiri. */
function employeesHidePrivate(array $row, array $user)
{
    $own = !empty($user['employee_id']) && (int)$user['employee_id'] === (int)$row['employee_id'];
    if ($own || Auth::isHr() || Auth::isSuperAdmin()) {
        return $row;
    }
    foreach (array(
        'address', 'ktp_number', 'npwp_number', 'bpjs_kesehatan', 'bpjs_ketenagakerjaan',
        'bank_name', 'bank_account', 'emergency_contact_name', 'emergency_contact_phone'
    ) as $field) {
        $row[$field] = '';
    }
    return $row;
}

function employeesFetchRow($db, $employeeId, $companyId)
{
    $sql = 'SELECT u.id AS user_id, e.id AS employee_id, u.role AS user_role,
                   COALESCE(NULLIF(u.username, ""), e.user_name) AS username, u.avatar,
                   TRIM(CONCAT(e.first_name, " ", e.last_name)) AS full_name,
               e.email AS email, e.mobile_no AS phone, e.gender, ' . employeesLocationSelect($db->getPdo()) . ',
               c.company_name, c.company_code,
               CASE WHEN ' . LeaveLeaderService::headExistsSql($db->getPdo()) . ' THEN 1 ELSE 0 END AS is_leader,
                e.department_id, d.name AS department_name,
                e.designation_id, dg.title AS designation_name, dg.title AS designation_title,
                COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0)) AS division_id, dv.name AS division_name,
                e.position_name, COALESCE(NULLIF(ll.jabatan, ""), NULLIF(e.jabatan, ""), NULLIF(e.position, ""), "") AS jabatan, e.nik AS nik_number, e.user_name AS employee_nik,
                e.birth_place, e.birth_date, e.address, e.employment_status, e.join_date,
                e.ktp_number, e.npwp_number, e.bpjs_kesehatan, e.bpjs_ketenagakerjaan,
                e.bank_name, e.bank_account, e.emergency_contact_name, e.emergency_contact_phone,
                COALESCE(u.is_active, e.status) AS is_active,
                e.first_name, e.last_name
             FROM employees e
             LEFT JOIN users u ON u.employee_id = e.id
             LEFT JOIN departments d ON d.id = e.department_id
             LEFT JOIN employee_designations dg ON dg.id = e.designation_id
             LEFT JOIN divisions dv ON dv.id = COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0))
            LEFT JOIN companies c ON c.id = COALESCE(e.company_id, u.company_id)
            LEFT JOIN leave_leaders ll ON ll.user_id = u.id
            WHERE e.id = ?';
    $params = array((int)$employeeId);
    if ($companyId !== null) {
        $sql .= ' AND e.company_id = ?';
        $params[] = (int)$companyId;
    }
    $row = $db->selectOne($sql . ' LIMIT 1', $params);
    return $row ? employeesMapRow($row) : null;
}

$data = in_array($method, array('POST', 'PUT', 'PATCH', 'DELETE'), true)
    ? Json::readRequest()
    : array();
$override = isset($data['_method']) ? strtoupper(trim((string)$data['_method'])) : '';
if ($method === 'POST' && in_array($override, array('PUT', 'PATCH'), true)) {
    $method = $override;
}
$action = isset($data['action']) ? strtolower(trim((string)$data['action'])) : '';
$employeeId = 0;
foreach (array('employee_id', 'id') as $idKey) {
    if (!empty($data[$idKey])) {
        $employeeId = (int)$data[$idKey];
        break;
    }
}
if ($employeeId <= 0 && !empty($data['user_id'])) {
    $userRow = $db->selectOne('SELECT employee_id FROM users WHERE id = ? LIMIT 1', array((int)$data['user_id']));
    if ($userRow && $userRow['employee_id'] !== null) {
        $employeeId = (int)$userRow['employee_id'];
    }
}
if ($employeeId <= 0) {
    $employeeId = employeesPathId();
}
if ($employeeId <= 0 && !empty($_GET['id'])) {
    $employeeId = (int)$_GET['id'];
}
if ($employeeId <= 0 && !empty($_GET['employee_id'])) {
    $employeeId = (int)$_GET['employee_id'];
}
$isUpdate = in_array($method, array('PUT', 'PATCH'), true)
    || ($method === 'POST' && ($action === 'update' || ($employeeId > 0 && $action !== 'create' && !in_array($action, array('delete', 'bulk_delete', 'hapus'), true))));

if ($isUpdate) {
    if (!Auth::isHr() && !Auth::isSuperAdmin()) {
        Json::error('Anda tidak memiliki izin mengedit karyawan', 403);
    }
    if ($employeeId <= 0) {
        Json::error('employee_id wajib diisi', 422);
    }
    try {
        $existing = employeesFetchRow($db, $employeeId, $companyId);
    } catch (Throwable $e) {
        // Skema lama bisa kehilangan sebagian kolom; cukup pastikan ada.
        error_log('employees.php fetch existing: ' . $e->getMessage());
        $existing = $db->selectOne(
            'SELECT id FROM employees WHERE id = ? LIMIT 1',
            array((int)$employeeId)
        );
    }
    if (!$existing) {
        Json::error('Karyawan tidak ditemukan', 404);
    }
    $fieldMap = array(
        'full_name' => 'full_name',
        'nama_lengkap' => 'full_name',
        'first_name' => 'first_name',
        'last_name' => 'last_name',
        'username' => 'username',
        'user_name' => 'username',
        'email' => 'email',
        'phone' => 'mobile_no',
        'contact' => 'mobile_no',
        'mobile_no' => 'mobile_no',
        'no_hp' => 'mobile_no',
        'whatsapp' => 'mobile_no',
        'number' => 'mobile_no',
        'gender' => 'gender',
        'department_id' => 'department_id',
        'designation_id' => 'designation_id',
        'division_id' => 'division_id',
        'position_name' => 'position_name',
        'nik' => 'nik',
        'birth_place' => 'birth_place',
        'birth_date' => 'birth_date',
        'address' => 'address',
        'employment_status' => 'employment_status',
        'join_date' => 'join_date',
        'ktp_number' => 'ktp_number',
        'npwp_number' => 'npwp_number',
        'bpjs_kesehatan' => 'bpjs_kesehatan',
        'bpjs_ketenagakerjaan' => 'bpjs_ketenagakerjaan',
        'bank_name' => 'bank_name',
        'bank_account' => 'bank_account',
        'emergency_contact_name' => 'emergency_contact_name',
        'emergency_contact_phone' => 'emergency_contact_phone',
        'is_active' => 'status',
        'status' => 'status',
        'password' => 'password'
    );
    $payload = array();
    foreach ($fieldMap as $source => $target) {
        if (array_key_exists($source, $data)) {
            $payload[$target] = $data[$source];
        }
    }
    if (!$payload) {
        Json::error('Tidak ada data yang diubah', 400);
    }

    $positionTouched = array_key_exists('position_name', $payload);
    $designationTouched = array_key_exists('designation_id', $payload);
    $positionEmpty = $positionTouched && trim((string)$payload['position_name']) === '';
    $designationEmpty = $designationTouched && (trim((string)$payload['designation_id']) === '' || trim((string)$payload['designation_id']) === '0');
    if ($positionEmpty || $designationEmpty) {
        $isActiveLeader = false;
        $leaderStmt = $db->getPdo()->prepare(
            'SELECT 1 FROM leave_leaders ll
             LEFT JOIN users u ON u.id = ll.user_id
             WHERE COALESCE(ll.employee_id, u.employee_id) = ? LIMIT 1'
        );
        $leaderStmt->execute(array((int)$employeeId));
        $isActiveLeader = (bool)$leaderStmt->fetchColumn();
        $defaultRoleName = $isActiveLeader ? 'Leader' : 'Employee';
        if ($positionEmpty) {
            $payload['position_name'] = $defaultRoleName;
        }
        if ($designationEmpty) {
            $defaultDesignationId = null;
            foreach ($master->designations($companyId) as $designationRow) {
                if (strtolower(trim((string)$designationRow['title'])) === strtolower($defaultRoleName)) {
                    $defaultDesignationId = (int)$designationRow['id'];
                    break;
                }
            }
            $payload['designation_id'] = $defaultDesignationId !== null ? $defaultDesignationId : null;
        }
    }

    try {
        $service = new EmployeeAccountService();
        $service->update($employeeId, $payload);
        $updated = null;
        try {
            $updated = employeesFetchRow($db, $employeeId, $companyId);
        } catch (Throwable $e) {
            error_log('employees.php fetch update: ' . $e->getMessage());
        }
        Json::ok('Data karyawan berhasil diperbarui', array(
            'data' => $updated,
            'id' => $employeeId,
            'employee_id' => $employeeId
        ));
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 404 ? 404 : 422);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 409 ? 409 : 500);
    } catch (Exception $e) {
        Json::error('Gagal memperbarui data karyawan', 500);
    }
}

if (isset($_GET['meta']) && (string)$_GET['meta'] === '1') {
    $departments = array();
    foreach ($master->departments($companyId) as $row) {
        $departments[] = array('id' => (int)$row['id'], 'name' => (string)$row['name']);
    }
    $designations = array();
    foreach ($master->designations($companyId) as $row) {
        $designations[] = array(
            'id' => (int)$row['id'],
            'name' => (string)$row['name'],
            'title' => (string)$row['title']
        );
    }
    $divisions = array();
    foreach ($master->divisions($companyId) as $row) {
        $divisions[] = array(
            'id' => (int)$row['id'],
            'company_id' => $companyId !== null ? (int)$companyId : null,
            'name' => (string)$row['name']
        );
    }
    Json::ok('OK', array(
        'data' => array('divisions' => $divisions, 'departments' => $departments, 'designations' => $designations),
        'divisions' => $divisions,
        'departments' => $departments,
        'designations' => $designations
    ));
}

if ($method === 'POST') {
    Auth::requireApiHr();
    if (in_array($action, array('delete', 'bulk_delete', 'hapus'), true)) {
        $companyId = Auth::companyId();
        if ($companyId === null) {
            Json::error('company_id tidak tersedia', 403);
        }
        $rawIds = array();
        if (isset($data['employee_ids']) && is_array($data['employee_ids'])) {
            $rawIds = $data['employee_ids'];
        } elseif (isset($data['employee_id'])) {
            $rawIds = array($data['employee_id']);
        } elseif (isset($data['id'])) {
            $rawIds = array($data['id']);
        } elseif ($employeeId > 0) {
            $rawIds = array($employeeId);
        }
        $ids = array();
        foreach ($rawIds as $rawId) {
            if ($rawId === null || (string)$rawId === '') {
                continue;
            }
            if (!ctype_digit((string)$rawId)) {
                Json::error('employee_ids hanya boleh berupa angka', 422);
            }
            $intId = (int)$rawId;
            if ($intId > 0 && !in_array($intId, $ids, true)) {
                $ids[] = $intId;
            }
        }
        if (empty($ids)) {
            Json::error('employee_ids tidak boleh kosong', 422);
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $params = array_merge(array((int)$companyId), $ids);
        $stmt = $db->getPdo()->prepare(
            'SELECT e.id FROM employees e
             WHERE e.company_id = ? AND e.id IN (' . $placeholders . ')'
        );
        $stmt->execute($params);
        $validIds = array();
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $validIds[] = (int)$row['id'];
        }
        if (empty($validIds)) {
            Json::error('Tidak ada karyawan valid yang dapat dihapus', 404);
        }

        // Kecualikan akun yang terhubung ke role hr/super_admin.
        $adminStmt = $db->getPdo()->prepare(
            'SELECT employee_id FROM users WHERE employee_id IN (' . implode(',', array_fill(0, count($validIds), '?')) . ')
             AND role IN ("hr", "super_admin")'
        );
        $adminStmt->execute($validIds);
        $protectedIds = array();
        foreach ($adminStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['employee_id'] !== null) {
                $protectedIds[] = (int)$row['employee_id'];
            }
        }
        $targetIds = array_values(array_diff($validIds, $protectedIds));
        if (empty($targetIds)) {
            Json::error('Akun admin tidak dapat dihapus', 403);
        }

        $reason = '';
        foreach (array('reason', 'alasan', 'keterangan') as $reasonKey) {
            if (isset($data[$reasonKey]) && trim((string)$data[$reasonKey]) !== '') {
                $reason = trim((string)$data[$reasonKey]);
                break;
            }
        }
        if ($reason === '') {
            Json::error('Alasan penghapusan wajib diisi', 422);
        }
        if (mb_strlen($reason) > 500) {
            Json::error('Alasan penghapusan maksimal 500 karakter', 422);
        }

        $pdo = $db->getPdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->beginTransaction();
        try {
            $idPlaceholders = implode(',', array_fill(0, count($targetIds), '?'));
            $service = new EmployeeAccountService($pdo);
            $service->ensureDeletionColumns();

            // Akun login tidak dihapus permanen agar pengguna yang masih login
            // mendapat pesan "Akun tersebut telah dihapus oleh Admin".
            $userStmt = $pdo->prepare('SELECT id FROM users WHERE employee_id IN (' . $idPlaceholders . ')');
            $userStmt->execute($targetIds);
            $userIds = array();
            foreach ($userStmt->fetchAll(PDO::FETCH_ASSOC) as $userRow) {
                $userIds[] = (int)$userRow['id'];
            }
            if ($userIds) {
                $userPlaceholders = implode(',', array_fill(0, count($userIds), '?'));
                try {
                    $pdo->prepare(
                        'UPDATE users SET is_active = 0, deleted_at = NOW(), deleted_reason = ?, deleted_by = ?, api_token = NULL
                         WHERE id IN (' . $userPlaceholders . ')'
                    )->execute(array_merge(array($reason, (int)$user['id']), $userIds));
                } catch (PDOException $e) {
                    // Kolom penanda hapus belum ada: minimal nonaktifkan akun.
                    error_log('employees.php tandai hapus user: ' . $e->getMessage());
                    $pdo->prepare(
                        'UPDATE users SET is_active = 0 WHERE id IN (' . $userPlaceholders . ')'
                    )->execute($userIds);
                }
                try {
                    $pdo->prepare(
                        'UPDATE user_tokens SET revoked_at = NOW() WHERE revoked_at IS NULL AND user_id IN (' . $userPlaceholders . ')'
                    )->execute($userIds);
                } catch (PDOException $e) {
                }
            }

            try {
                $pdo->prepare('DELETE FROM leave_leaders WHERE employee_id IN (' . $idPlaceholders . ')')
                    ->execute($targetIds);
            } catch (PDOException $e) {
                // Tabel/kolom leader bisa belum ada pada skema lama.
                error_log('employees.php hapus leave_leaders: ' . $e->getMessage());
            }
            foreach (array('employee_leaves', 'leave_balances') as $table) {
                try {
                    $tableCheck = $pdo->prepare('SHOW TABLES LIKE ?');
                    $tableCheck->execute(array($table));
                    if ($tableCheck->fetch()) {
                        $pdo->prepare('DELETE FROM ' . $table . ' WHERE employee_id IN (' . $idPlaceholders . ')')
                            ->execute($targetIds);
                    }
                } catch (PDOException $e) {
                }
            }
            $deleteStmt = $pdo->prepare(
                'DELETE FROM employees WHERE company_id = ? AND id IN (' . $idPlaceholders . ')'
            );
            $deleteStmt->execute(array_merge(array((int)$companyId), $targetIds));
            $deletedCount = $deleteStmt->rowCount();

            try {
                $audit = $pdo->prepare(
                    'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, before_data, after_data, created_at)
                     VALUES (?, "employee_delete", "employee", ?, NULL, ?, NOW())'
                );
                foreach ($targetIds as $targetId) {
                    $audit->execute(array(
                        (int)$user['id'],
                        (int)$targetId,
                        json_encode(array('reason' => $reason), JSON_UNESCAPED_UNICODE)
                    ));
                }
            } catch (PDOException $e) {
            }

            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            Json::error('Gagal menghapus karyawan', 500);
        }

        Json::ok('Karyawan berhasil dihapus', array(
            'deleted_count' => (int)$deletedCount,
            'deleted_ids' => $targetIds,
            'reason' => $reason
        ));
        exit;
    }

    if ($action === 'create') {
        $firstName = isset($data['first_name']) ? $data['first_name'] : (isset($data['firstName']) ? $data['firstName'] : '');
        $lastName = isset($data['last_name']) ? $data['last_name'] : (isset($data['lastName']) ? $data['lastName'] : '');
        if ($firstName === '' && !array_key_exists('first_name', $data)) {
            $firstName = (isset($data['full_name']) ? $data['full_name'] : '');
        }
        $lastName = $lastName === '' ? (isset($data['full_name']) ? (string)$data['full_name'] : '') : $lastName;
        $positionName = isset($data['position_name']) ? trim((string)$data['position_name']) : '';
        $designationInput = isset($data['designation_id']) ? $data['designation_id'] : (isset($data['designation']) ? $data['designation'] : null);
        $designationEmpty = $designationInput === null || trim((string)$designationInput) === '' || trim((string)$designationInput) === '0';
        if ($positionName === '' && $designationEmpty) {
            $positionName = 'Employee';
            foreach ($master->designations($companyId) as $designationRow) {
                if (strtolower(trim((string)$designationRow['title'])) === 'employee') {
                    $designationInput = (int)$designationRow['id'];
                    $designationEmpty = false;
                    break;
                }
            }
        }
        $service = new EmployeeAccountService();
        $employeeId = $service->create(array(
            'first_name' => $firstName,
            'last_name' => $lastName,
            'user_name' => isset($data['user_name']) ? $data['user_name'] : (isset($data['username']) ? $data['username'] : ''),
            'username' => isset($data['user_name']) ? $data['user_name'] : (isset($data['username']) ? $data['username'] : ''),
            'password' => isset($data['password']) ? $data['password'] : '',
            'email' => isset($data['email']) ? $data['email'] : '',
            'phone' => isset($data['mobile_no']) ? $data['mobile_no'] : (isset($data['phone']) ? $data['phone'] : ''),
            'gender' => isset($data['gender']) ? $data['gender'] : 'Male',
            'department_id' => isset($data['department_id']) ? $data['department_id'] : (isset($data['department']) ? $data['department'] : null),
            'designation_id' => $designationInput,
            'division_id' => isset($data['division_id']) ? $data['division_id'] : null,
            'position_name' => $positionName !== '' ? $positionName : (isset($data['position_name']) ? $data['position_name'] : null),
            'nik' => isset($data['nik']) ? $data['nik'] : null,
            'birth_place' => isset($data['birth_place']) ? $data['birth_place'] : null,
            'birth_date' => isset($data['birth_date']) ? $data['birth_date'] : null,
            'address' => isset($data['address']) ? $data['address'] : null,
            'employment_status' => isset($data['employment_status']) ? $data['employment_status'] : null,
            'join_date' => isset($data['join_date']) ? $data['join_date'] : null,
            'ktp_number' => isset($data['ktp_number']) ? $data['ktp_number'] : null,
            'npwp_number' => isset($data['npwp_number']) ? $data['npwp_number'] : null,
            'bpjs_kesehatan' => isset($data['bpjs_kesehatan']) ? $data['bpjs_kesehatan'] : null,
            'bpjs_ketenagakerjaan' => isset($data['bpjs_ketenagakerjaan']) ? $data['bpjs_ketenagakerjaan'] : null,
            'bank_name' => isset($data['bank_name']) ? $data['bank_name'] : null,
            'bank_account' => isset($data['bank_account']) ? $data['bank_account'] : null,
            'emergency_contact_name' => isset($data['emergency_contact_name']) ? $data['emergency_contact_name'] : null,
            'emergency_contact_phone' => isset($data['emergency_contact_phone']) ? $data['emergency_contact_phone'] : null,
            'status' => isset($data['status']) ? $data['status'] : 1,
            'create_by' => isset($user['username']) ? $user['username'] : null,
            'company_id' => $companyId,
        ));
        Json::out(array(
            'success' => true,
            'message' => 'Karyawan berhasil ditambahkan',
            'data' => array('employee_id' => $employeeId)
        ), 201);
        exit;
    }
    $kind = isset($data['type'])
        ? $data['type']
        : (isset($data['master']) ? $data['master'] : (isset($data['kind']) ? $data['kind'] : ''));
    $kind = strtolower(trim((string)$kind));
    $isDesignation = in_array($kind, array('designation', 'designations', 'jabatan'), true)
        || ($kind === '' && array_key_exists('title', $data) && !array_key_exists('name', $data));
    try {
        if ($isDesignation) {
            $title = isset($data['title']) ? $data['title'] : (isset($data['name']) ? $data['name'] : '');
            $id = $master->addDesignation($companyId, $title, isset($user['username']) ? $user['username'] : null);
            Json::out(array(
                'success' => true,
                'message' => 'Jabatan berhasil ditambahkan',
                'data' => array('id' => $id, 'title' => trim((string)$title))
            ), 201);
        }
        $name = isset($data['name']) ? $data['name'] : (isset($data['department_name']) ? $data['department_name'] : '');
        $id = $master->addDepartment($companyId, $name, isset($user['username']) ? $user['username'] : null);
        Json::out(array(
            'success' => true,
            'message' => 'Departemen berhasil ditambahkan',
            'data' => array('id' => $id, 'name' => trim((string)$name))
        ), 201);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), 422);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 409 ? 409 : 500);
    } catch (Exception $e) {
        Json::error('Gagal menambahkan data master', 500);
    }
}

$isHr = Auth::isHr();
$sql = 'SELECT u.id AS user_id, e.id AS employee_id, u.role AS user_role,
               COALESCE(NULLIF(u.username, ""), e.user_name) AS username, u.avatar,
               TRIM(CONCAT(e.first_name, " ", e.last_name)) AS full_name,
               e.email AS email,
               e.mobile_no AS phone,
               e.gender,
               ' . employeesLocationSelect($db->getPdo()) . ',
               c.company_name, c.company_code,
               CASE WHEN ' . LeaveLeaderService::headExistsSql($db->getPdo()) . ' THEN 1 ELSE 0 END AS is_leader,
                e.department_id, d.name AS department_name,
                e.designation_id, dg.title AS designation_name, dg.title AS designation_title,
                COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0)) AS division_id, dv.name AS division_name,
                e.position_name, e.nik AS nik_number, e.user_name AS employee_nik,
                e.birth_place, e.birth_date, e.address, e.employment_status, e.join_date,
                e.ktp_number, e.npwp_number, e.bpjs_kesehatan, e.bpjs_ketenagakerjaan,
                e.bank_name, e.bank_account, e.emergency_contact_name, e.emergency_contact_phone,
                COALESCE(u.is_active, e.status) AS is_active,
                e.first_name, e.last_name
         FROM employees e
         LEFT JOIN users u ON u.employee_id = e.id
         LEFT JOIN departments d ON d.id = e.department_id
            LEFT JOIN employee_designations dg ON dg.id = e.designation_id
            LEFT JOIN divisions dv ON dv.id = COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0))
        LEFT JOIN companies c ON c.id = COALESCE(e.company_id, u.company_id)
        LEFT JOIN leave_leaders ll ON ll.user_id = u.id';
$params = array();
if ($companyId !== null) {
    $sql .= ' AND COALESCE(ll.company_id, u.company_id) = ?';
    $params[] = $companyId;
}
$sql .= ' WHERE 1 = 1';
try {
    if ($db->getPdo()->query("SHOW COLUMNS FROM users LIKE 'deleted_at'")->fetch()) {
        $sql .= ' AND u.deleted_at IS NULL';
    }
} catch (PDOException $e) {
}
if ($companyId !== null) {
    $sql .= ' AND e.company_id = ?';
    $params[] = $companyId;
}
if (!$isHr) {
    $sql .= ' AND e.status = 1';
    if ((int)$user['employee_id'] > 0) {
        $sql .= ' AND e.id <> ?';
        $params[] = (int)$user['employee_id'];
    }
}
$sql .= ' ORDER BY full_name, e.id';
$rows = $db->selectAll($sql, $params);

$data = array();
foreach ($rows as $row) {
    $data[] = employeesHidePrivate(employeesMapRow($row), $user);
}

Json::ok('OK', array('data' => $data));
