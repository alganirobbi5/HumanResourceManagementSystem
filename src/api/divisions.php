<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/CompanyMasterService.php';

$user = Auth::requireApi();
$method = $_SERVER['REQUEST_METHOD'];
$companyId = Auth::companyId();
$master = new CompanyMasterService(DBConnection::pdo());

function divisionsMapRow(array $row)
{
    $departments = array();
    if (isset($row['departments']) && is_array($row['departments'])) {
        foreach ($row['departments'] as $dept) {
            $departments[] = array(
                'id' => (int)$dept['id'],
                'name' => (string)$dept['name'],
                'department_name' => (string)$dept['name'],
                'division_id' => isset($dept['division_id']) ? (int)$dept['division_id'] : null,
                'company_id' => isset($dept['company_id']) && $dept['company_id'] !== null ? (int)$dept['company_id'] : null
            );
        }
    }
    return array(
        'id' => (int)$row['id'],
        'company_id' => isset($row['company_id']) && $row['company_id'] !== null ? (int)$row['company_id'] : null,
        'name' => (string)$row['name'],
        'division_name' => (string)$row['name'],
        'description' => isset($row['description']) ? (string)$row['description'] : '',
        'head_employee_id' => isset($row['head_employee_id']) && $row['head_employee_id'] !== null ? (int)$row['head_employee_id'] : null,
        'head_name' => isset($row['head_name']) ? (string)$row['head_name'] : '',
        'ketua_employee_id' => isset($row['head_employee_id']) && $row['head_employee_id'] !== null ? (int)$row['head_employee_id'] : null,
        'ketua_name' => isset($row['head_name']) ? (string)$row['head_name'] : '',
        'status' => isset($row['status']) ? (int)$row['status'] : 1,
        'employee_count' => isset($row['employee_count']) ? (int)$row['employee_count'] : 0,
        'departments' => $departments
    );
}

function divisionsDetail($pdo, $id, $companyId)
{
    $master = new CompanyMasterService($pdo->getPdo());
    foreach ($master->divisions($companyId) as $row) {
        if ((int)$row['id'] === (int)$id) {
            return divisionsMapRow($row);
        }
    }
    return null;
}

$pdo = new DBConnection();
$rawPdo = $pdo->getPdo();
try {
    $tableExists = $rawPdo->query("SHOW TABLES LIKE 'divisions'")->fetchColumn();
    if ($tableExists) {
        foreach (array(
            'company_id' => 'INT(11) NULL',
            'name' => 'VARCHAR(100) NOT NULL',
            'description' => 'TEXT NULL',
            'head_employee_id' => 'INT(11) NULL',
            'created_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP',
            'updated_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
        ) as $col => $def) {
            $stmt = $rawPdo->prepare('SHOW COLUMNS FROM divisions LIKE ?');
            $stmt->execute(array($col));
            if ($stmt->fetch() === false) {
                $rawPdo->exec('ALTER TABLE divisions ADD COLUMN ' . $col . ' ' . $def);
            }
        }
    }
} catch (Exception $e) {
}

if ($method === 'GET') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if (empty($_GET['id']) && isset($_GET['division_id'])) {
        $id = (int)$_GET['division_id'];
    }
    if ($id > 0) {
        $row = divisionsDetail($pdo, $id, $companyId);
        if (!$row) {
            Json::error('Divisi tidak ditemukan', 404);
        }
        Json::ok('OK', array('data' => $row, 'division' => $row));
    }

    $rows = array();
    foreach ($master->divisions($companyId) as $row) {
        $rows[] = divisionsMapRow($row);
    }
    Json::ok('OK', array('data' => $rows, 'divisions' => $rows));
}

if ($method === 'POST') {
    Auth::requireApiHr();
    $data = Json::readRequest();
    $action = strtolower(trim((string)($data['action'] ?? $_POST['action'] ?? '')));
    if ($action === '') {
        $action = isset($data['_method']) ? strtolower(trim((string)$data['_method'])) : 'create';
    }
    if ($action === 'delete' && isset($data['_method'])) {
        $action = 'delete';
    }
    $id = 0;
    foreach (array('id', 'division_id') as $key) {
        if (!empty($data[$key])) {
            $id = (int)$data[$key];
            break;
        }
    }
    $name = isset($data['name']) ? $data['name']
        : (isset($data['division_name']) ? $data['division_name'] : '');
    $description = isset($data['description']) ? $data['description'] : null;
    $headProvided = array_key_exists('head_employee_id', $data)
        || array_key_exists('ketua_employee_id', $data);
    $headEmployeeId = isset($data['head_employee_id'])
        ? (int)$data['head_employee_id']
        : (isset($data['ketua_employee_id']) ? (int)$data['ketua_employee_id'] : 0);

    try {
        if ($action === 'assign_division') {
            $divisionId = isset($data['division_id']) ? (int)$data['division_id'] : 0;
            if ($divisionId <= 0 && isset($data['id'])) {
                $divisionId = (int)$data['id'];
            }
            if ($divisionId <= 0) {
                Json::error('division_id wajib diisi', 422);
            }
            $deptIdsRaw = $data['department_ids'] ?? null;
            $deptIds = array();
            if (is_array($deptIdsRaw)) {
                $deptIds = $deptIdsRaw;
            } elseif ($deptIdsRaw !== null && (string)$deptIdsRaw !== '') {
                $deptIds = preg_split('/\s*,\s*/', trim((string)$deptIdsRaw));
            }
            if (empty($deptIds) && isset($data['department_id'])) {
                $deptIds = array($data['department_id']);
            }
            $deptIdsInt = array();
            foreach ($deptIds as $did) {
                $didi = (int)$did;
                if ($didi > 0) {
                    $deptIdsInt[] = $didi;
                }
            }
            $deptIdsInt = array_values(array_unique($deptIdsInt));
            $result = $master->assignDepartmentDivision($deptIdsInt, $divisionId, $companyId);
            Json::ok('Departemen berhasil dipindahkan ke divisi', array('data' => $result));
        }
        if ($action === 'create') {
            $newId = $master->addDivision($companyId, $name, $description, $headEmployeeId);
            Json::out(array(
                'status' => 'ok',
                'success' => true,
                'message' => 'Divisi berhasil ditambahkan',
                'data' => divisionsDetail($pdo, $newId, $companyId)
            ), 200);
        }
        if ($action === 'update' || $action === 'put' || $action === 'patch') {
            if ($id <= 0) {
                Json::error('id divisi wajib diisi', 422);
            }
            $master->updateDivision(
                $id,
                $companyId,
                array_key_exists('name', $data) || array_key_exists('division_name', $data) ? $name : null,
                $description,
                array_key_exists('description', $data),
                $headEmployeeId,
                $headProvided
            );
            Json::ok('Divisi berhasil diperbarui', array('data' => divisionsDetail($pdo, $id, $companyId)));
        }
        if ($action === 'delete') {
            if ($id <= 0) {
                Json::error('id divisi wajib diisi', 422);
            }
            $master->deleteDivision($id, $companyId);
            Json::ok('Divisi berhasil dihapus', array('data' => array('id' => $id)));
        }
        Json::error('Aksi tidak dikenal', 400);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 404 ? 404 : 422);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 409 ? 409 : 500);
    } catch (PDOException $e) {
        Json::error('Gagal memproses divisi', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
