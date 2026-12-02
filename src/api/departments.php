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
function departmentsEnsureSchema(PDO $pdo)
{
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM departments LIKE 'division_id'");
        if ($stmt && $stmt->fetch() === false) {
            $pdo->exec('ALTER TABLE departments ADD COLUMN division_id INT(11) NULL DEFAULT NULL');
        }
    } catch (Exception $e) {
    }
}

$pdoRaw = DBConnection::pdo();
$master = new CompanyMasterService($pdoRaw);
departmentsEnsureSchema($pdoRaw);

function departmentsMapRow(array $row)
{
    return array(
        'id' => (int)$row['id'],
        'company_id' => isset($row['company_id']) && $row['company_id'] !== null ? (int)$row['company_id'] : null,
        'name' => (string)$row['name'],
        'department_name' => (string)$row['name'],
        'division_id' => isset($row['division_id']) && $row['division_id'] !== null ? (int)$row['division_id'] : null,
        'division_name' => isset($row['division_name']) ? (string)$row['division_name'] : null
    );
}

if ($method === 'GET') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id > 0) {
        $sql = 'SELECT d.id, d.company_id, d.name, d.division_id, dv.name AS division_name
                FROM departments d
                LEFT JOIN divisions dv ON dv.id = d.division_id
                WHERE d.id = ? AND d.status = 1';
        $params = array($id);
        if ($companyId !== null) {
            $sql .= ' AND d.company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $pdoRaw->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            Json::error('Departemen tidak ditemukan', 404);
        }
        $mapped = departmentsMapRow($row);
        Json::ok('OK', array('data' => $mapped, 'department' => $mapped));
    }

    $data = array();
    foreach ($master->departments($companyId) as $row) {
        $data[] = departmentsMapRow($row);
    }
    Json::ok('OK', array('data' => $data, 'departments' => $data));
}

if ($method === 'POST') {
    Auth::requireApiHr();
    $input = Json::readRequest();
    $action = strtolower(trim((string)($input['action'] ?? $_POST['action'] ?? '')));
    $name = isset($input['name'])
        ? $input['name']
        : (isset($input['department_name']) ? $input['department_name'] : '');
    $id = isset($input['id']) ? (int)$input['id'] : 0;
    $creator = isset($user['username']) ? $user['username'] : null;
    $hasDivision = array_key_exists('division_id', $input) || array_key_exists('divisionId', $input);
    $divisionIdRaw = $input['division_id'] ?? $_POST['division_id'] ?? $input['divisionId'] ?? $_POST['divisionId'] ?? null;
    if ($hasDivision) {
        $divisionId = $divisionIdRaw;
    } else {
        $divisionId = $divisionIdRaw;
    }

    try {
        if ($action === 'assign_division') {
            $divisionId = isset($divisionIdRaw) ? (int)$divisionIdRaw : 0;
            if ($divisionId <= 0) {
                Json::error('division_id wajib diisi', 422);
            }
            $deptIdsRaw = $input['department_ids'] ?? $_POST['department_ids'] ?? null;
            $deptIds = array();
            if (is_array($deptIdsRaw)) {
                $deptIds = $deptIdsRaw;
            } elseif ($deptIdsRaw !== null && (string)$deptIdsRaw !== '') {
                $deptIds = preg_split('/\s*,\s*/', trim((string)$deptIdsRaw));
            }
            if (empty($deptIds) && isset($input['department_id'])) {
                $deptIds = array($input['department_id']);
            } elseif (empty($deptIds) && isset($_POST['department_id'])) {
                $deptIds = array($_POST['department_id']);
            } elseif (empty($deptIds) && $id > 0) {
                $deptIds = array($id);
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
        if ($action === 'update' || $action === 'edit' || $action === 'put' || $action === 'patch') {
            if ($id <= 0) {
                Json::error('id departemen wajib diisi', 422);
            }
            $master->updateMaster('departments', 'name', $id, $companyId, $name, 'modified_by', $creator, $divisionId, $hasDivision);
            $stmt = $pdoRaw->prepare('SELECT d.id, d.company_id, d.name, d.division_id, dv.name AS division_name FROM departments d LEFT JOIN divisions dv ON dv.id = d.division_id WHERE d.id = ? LIMIT 1');
            $stmt->execute(array($id));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            Json::ok('Departemen berhasil diperbarui', array('data' => $row ? departmentsMapRow($row) : array('id' => $id)));
        }
        if ($action === 'delete' || $action === 'hapus') {
            if ($id <= 0) {
                Json::error('id departemen wajib diisi', 422);
            }
            $master->deleteMaster('departments', $id, $companyId, 'modified_by', $creator);
            Json::ok('Departemen berhasil dihapus', array('data' => array('id' => $id)));
        }

        // normalize division id
        $divForSave = null;
        if ($hasDivision) {
            $tmp = $divisionIdRaw;
            if ($tmp === '' || $tmp === null) {
                $divForSave = null;
            } else {
                $tmpi = (int)$tmp;
                $divForSave = ($tmpi > 0) ? $tmpi : null;
            }
        } else {
            $divForSave = null;
        }
        $newId = $master->addDepartment($companyId, $name, $creator, $divForSave, $hasDivision);
        $stmt = $pdoRaw->prepare('SELECT d.id, d.company_id, d.name, d.division_id, dv.name AS division_name FROM departments d LEFT JOIN divisions dv ON dv.id = d.division_id WHERE d.id = ? LIMIT 1');
        $stmt->execute(array($newId));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        Json::out(array(
            'success' => true,
            'message' => 'Departemen berhasil ditambahkan',
            'data' => $row ? departmentsMapRow($row) : array('id' => $newId, 'company_id' => $companyId, 'name' => trim((string)$name))
        ), 201);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 404 ? 404 : 422);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 409 ? 409 : 500);
    } catch (PDOException $e) {
        Json::error('Gagal memproses departemen', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
