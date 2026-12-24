<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/CompanyProfileService.php';
require_once __DIR__ . '/../service/CompanyMasterService.php';

Auth::requireApiSuperAdmin();

$method = $_SERVER['REQUEST_METHOD'];
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$profiles = new CompanyProfileService($pdo);
$master = new CompanyMasterService($pdo);

// Kolom nama depan/belakang untuk akun admins (selain kolom name).
try {
    $cek = $pdo->query("SHOW COLUMNS FROM admins LIKE 'first_name'");
    if ($cek && $cek->fetch() === false) {
        $pdo->exec('ALTER TABLE admins ADD COLUMN first_name VARCHAR(30) NULL AFTER name');
    }
    $cek = $pdo->query("SHOW COLUMNS FROM admins LIKE 'last_name'");
    if ($cek && $cek->fetch() === false) {
        $pdo->exec('ALTER TABLE admins ADD COLUMN last_name VARCHAR(30) NULL AFTER first_name');
    }
    $pdo->exec("UPDATE admins
                SET first_name = SUBSTRING_INDEX(name, ' ', 1),
                    last_name = TRIM(SUBSTRING(name, LENGTH(SUBSTRING_INDEX(name, ' ', 1)) + 1))
                WHERE (first_name IS NULL OR first_name = '')
                  AND name IS NOT NULL AND name <> ''");
} catch (PDOException $e) {
}

try {
    if ($method === 'GET') {
        $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        $sql = 'SELECT u.id, u.username, u.role, u.company_id, u.is_active,
                       c.company_code,
                       COALESCE(NULLIF(cp.nama_perusahaan, ""), c.company_name) AS company_name,
                       e.id AS employee_id, e.first_name, e.last_name, e.user_name,
                       e.email, e.mobile_no
                FROM users u
                LEFT JOIN companies c ON c.id = u.company_id
                LEFT JOIN company_profile cp ON cp.company_id = u.company_id
                LEFT JOIN employees e ON e.id = u.employee_id
                WHERE u.role = "hr"';
        $params = array();
        if ($id > 0) {
            $sql .= ' AND u.id = ?';
            $params[] = $id;
        }
        $sql .= ' ORDER BY u.id DESC';
        if ($id > 0) {
            $sql .= ' LIMIT 1';
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if ($id > 0) {
            if (!$rows) {
                Json::error('Akun HR/Admin tidak ditemukan', 404);
            }
            Json::ok('OK', array('data' => $rows[0]));
        }
        Json::ok('OK', array('data' => $rows));
    }

    if ($method === 'POST') {
        $data = Json::readRequest();
        $action = isset($data['action']) ? strtolower(trim((string)$data['action'])) : '';

        if ($action === 'update') {
            $id = isset($data['id']) ? (int)$data['id'] : 0;
            if ($id <= 0) {
                Json::error('id wajib diisi', 422);
            }
            $stmt = $pdo->prepare(
                'SELECT u.id, u.username, u.company_id, u.is_active, u.employee_id, u.admin_id
                 FROM users u WHERE u.id = ? AND u.role = "hr" LIMIT 1'
            );
            $stmt->execute(array($id));
            $target = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$target) {
                Json::error('Akun HR/Admin tidak ditemukan', 404);
            }

            $username = isset($data['username']) ? trim((string)$data['username']) : (string)$target['username'];
            if ($username === '') {
                Json::error('Username tidak boleh kosong', 422);
            }
            $check = $pdo->prepare('SELECT id FROM users WHERE username = ? AND id <> ? LIMIT 1');
            $check->execute(array($username, $id));
            if ($check->fetch()) {
                Json::error('Username sudah digunakan', 409);
            }
            $email = isset($data['email']) ? trim((string)$data['email']) : null;
            if ($email !== null && $email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                Json::error('Format email tidak valid', 422);
            }
            $password = isset($data['password']) ? (string)$data['password'] : '';
            $firstName = isset($data['first_name']) ? trim((string)$data['first_name']) : null;
            $lastName = isset($data['last_name']) ? trim((string)$data['last_name']) : null;
            $isActive = isset($data['is_active']) ? (int)((bool)$data['is_active']) : null;

            $hasPasswordColumn = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'Password'")->fetch();
            $hasEmailColumn = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'email'")->fetch();

            $pdo->beginTransaction();
            try {
                $userSets = array('username = ?');
                $userParams = array($username);
                if ($isActive !== null) {
                    $userSets[] = 'is_active = ?';
                    $userParams[] = $isActive;
                }
                if ($hasEmailColumn && $email !== null) {
                    $userSets[] = 'email = ?';
                    $userParams[] = $email === '' ? null : $email;
                }
                if ($password !== '') {
                    $userSets[] = 'password_hash = ?';
                    $userParams[] = password_hash($password, PASSWORD_BCRYPT);
                    if ($hasPasswordColumn) {
                        $userSets[] = '`Password` = ?';
                        $userParams[] = $password;
                    }
                }
                $userParams[] = $id;
                $pdo->prepare('UPDATE users SET ' . implode(', ', $userSets) . ' WHERE id = ?')
                    ->execute($userParams);

                if (!empty($target['employee_id'])) {
                    $employeeSets = array();
                    $employeeParams = array();
                    if ($firstName !== null) {
                        $employeeSets[] = 'first_name = ?';
                        $employeeParams[] = $firstName;
                    }
                    if ($lastName !== null) {
                        $employeeSets[] = 'last_name = ?';
                        $employeeParams[] = $lastName;
                    }
                    $employeeSets[] = 'user_name = ?';
                    $employeeParams[] = $username;
                    if ($email !== null) {
                        $employeeSets[] = 'email = ?';
                        $employeeParams[] = $email;
                    }
                    if ($password !== '') {
                        $employeeSets[] = 'password = ?';
                        $employeeParams[] = $password;
                    }
                    $employeeParams[] = (int)$target['employee_id'];
                    $pdo->prepare('UPDATE employees SET ' . implode(', ', $employeeSets) . ' WHERE id = ?')
                        ->execute($employeeParams);
                }

                if (!empty($target['admin_id'])) {
                    $adminSets = array('name = ?');
                    $adminParams = array($username);
                    if ($firstName !== null) {
                        $adminSets[] = 'first_name = ?';
                        $adminParams[] = $firstName;
                    }
                    if ($lastName !== null) {
                        $adminSets[] = 'last_name = ?';
                        $adminParams[] = $lastName;
                    }
                    if ($password !== '') {
                        $adminSets[] = 'password = ?';
                        $adminParams[] = $password;
                    }
                    $adminParams[] = (int)$target['admin_id'];
                    $pdo->prepare('UPDATE admins SET ' . implode(', ', $adminSets) . ' WHERE id = ?')
                        ->execute($adminParams);
                }
                $pdo->commit();
            } catch (Exception $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            Json::ok('Akun HR/Admin berhasil diperbarui', array('data' => array('id' => $id)));
        }

        $companyId = isset($data['company_id']) ? (int)$data['company_id'] : 0;
        $firstName = isset($data['first_name']) ? trim((string)$data['first_name']) : '';
        $lastName = isset($data['last_name']) ? trim((string)$data['last_name']) : '';
        $username = isset($data['user_name'])
            ? trim((string)$data['user_name'])
            : (isset($data['username']) ? trim((string)$data['username']) : '');
        $email = isset($data['email']) ? trim((string)$data['email']) : '';
        $password = isset($data['password']) ? (string)$data['password'] : '';

        if ($companyId <= 0 || $firstName === '' || $lastName === '' || $username === ''
            || $email === '' || $password === '') {
            Json::error('company_id, first_name, last_name, user_name, email, dan password wajib diisi', 422);
        }
        if (strlen($firstName) > 30 || strlen($lastName) > 30 || strlen($username) > 30
            || strlen($email) > 30 || strlen($password) > 20) {
            Json::error('Panjang field melebihi batas kolom employees', 422);
        }
        $company = $pdo->prepare('SELECT id FROM companies WHERE id = ? AND status = 1 LIMIT 1');
        $company->execute(array($companyId));
        if (!$company->fetch()) {
            Json::error('Perusahaan tidak ditemukan atau tidak aktif', 422);
        }
        $userCheck = $pdo->prepare('SELECT id FROM users WHERE username = ? LIMIT 1');
        $userCheck->execute(array($username));
        if ($userCheck->fetch()) {
            Json::error('Username sudah digunakan', 409);
        }
        $employeeCheck = $pdo->prepare('SELECT id FROM employees WHERE user_name = ? LIMIT 1');
        $employeeCheck->execute(array($username));
        if ($employeeCheck->fetch()) {
            Json::error('Username sudah digunakan', 409);
        }
        $adminNameCheck = $pdo->prepare('SELECT id FROM admins WHERE name = ? LIMIT 1');
        $adminNameCheck->execute(array($username));
        if ($adminNameCheck->fetch()) {
            Json::error('Username sudah digunakan', 409);
        }

        $department = (int)$master->firstDepartment($companyId);
        $designation = (int)$master->firstDesignation($companyId);

        $hasPasswordColumn = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'Password'")->fetch();
        $hasAdminColumn = (bool)$pdo->query("SHOW COLUMNS FROM users LIKE 'admin_id'")->fetch();

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO employees
                 (first_name, last_name, user_name, password, gender, email, department_id,
                  designation_id, mobile_no, status, create_by, created_date, company_id)
                 VALUES (?, ?, ?, ?, "Male", ?, ?, ?, "", 1, ?, NOW(), ?)'
            )->execute(array(
                $firstName, $lastName, $username, $password, $email,
                $department > 0 ? $department : null,
                $designation > 0 ? $designation : null,
                'superadmin', $companyId
            ));
            $employeeId = (int)$pdo->lastInsertId();

            $pdo->prepare(
                'INSERT INTO admins (name, first_name, last_name, password, created_at) VALUES (?, ?, ?, ?, NOW())'
            )->execute(array($username, $firstName, $lastName, $password));
            $adminId = (int)$pdo->lastInsertId();

            $userColumns = 'employee_id, username, password_hash, role, company_id, is_active';
            $userValues = array(
                $employeeId,
                $username,
                password_hash($password, PASSWORD_BCRYPT),
                $companyId
            );
            $placeholders = '?, ?, ?, "hr", ?, 1';
            if ($hasAdminColumn) {
                $userColumns = 'employee_id, admin_id, username, password_hash, role, company_id, is_active';
                $placeholders = '?, ?, ?, ?, "hr", ?, 1';
                array_splice($userValues, 1, 0, array($adminId));
            }
            if ($hasPasswordColumn) {
                $userColumns .= ', `Password`';
                $placeholders .= ', ?';
                $userValues[] = $password;
            }
            $pdo->prepare(
                'INSERT INTO users (' . $userColumns . ') VALUES (' . $placeholders . ')'
            )->execute($userValues);
            $userId = (int)$pdo->lastInsertId();
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        Json::ok('Akun HR berhasil ditambahkan', array('data' => array(
            'user_id' => $userId,
            'employee_id' => $employeeId,
            'admin_id' => $adminId,
            'company_id' => $companyId
        )));
    }

    if ($method === 'DELETE') {
        $data = Json::readRequest();
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if ($id <= 0) {
            Json::error('id wajib diisi', 422);
        }
        $stmt = $pdo->prepare(
            'SELECT u.id, u.admin_id, u.employee_id
             FROM users u WHERE u.id = ? AND u.role = "hr" LIMIT 1'
        );
        $stmt->execute(array($id));
        $target = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$target) {
            Json::error('Akun HR/Admin tidak ditemukan', 404);
        }

        $pdo->beginTransaction();
        try {
            if (!empty($target['admin_id'])) {
                $pdo->prepare('DELETE FROM admins WHERE id = ?')
                    ->execute(array((int)$target['admin_id']));
            }
            if (!empty($target['employee_id'])) {
                $pdo->prepare('DELETE FROM employees WHERE id = ?')
                    ->execute(array((int)$target['employee_id']));
            }
            $pdo->prepare('DELETE FROM users WHERE id = ?')->execute(array($id));
            $pdo->commit();
        } catch (Exception $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        Json::ok('Akun HR/Admin berhasil dihapus');
    }
} catch (PDOException $e) {
    Json::error('Gagal mengelola akun HR', 500);
}

Json::error('Method tidak diizinkan', 405);
