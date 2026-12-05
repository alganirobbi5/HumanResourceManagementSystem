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
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS department_divisions (
            id INT(11) NOT NULL AUTO_INCREMENT,
            department_id INT(11) NOT NULL,
            division_id INT(11) NOT NULL,
            company_id INT(11) NULL,
            created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uniq_department_division (department_id, division_id),
            KEY idx_department_divisions_department (department_id),
            KEY idx_department_divisions_division (division_id),
            KEY idx_department_divisions_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    } catch (Exception $e) {
    }
}

$pdoRaw = DBConnection::pdo();
$master = new CompanyMasterService($pdoRaw);
departmentsEnsureSchema($pdoRaw);

function departmentsParseDivisionIds($input)
{
    $items = $input;
    if (!is_array($items)) {
        $items = array($items);
    }
    $out = array();
    foreach ($items as $item) {
        if (is_array($item)) {
            foreach (array('id', 'division_id', 'divisi_id') as $k) {
                if (isset($item[$k])) {
                    $item = $item[$k];
                    break;
                }
            }
        }
        if (is_string($item)) {
            $trimmed = trim($item);
            if ($trimmed === '' || strtolower($trimmed) === 'null') {
                continue;
            }
            if (strpos($trimmed, '[') === 0) {
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    foreach (departmentsParseDivisionIds($decoded) as $v) {
                        if (!in_array($v, $out, true)) $out[] = $v;
                    }
                    continue;
                }
            }
            $parts = preg_split('/[,;|\s]+/', $trimmed);
            foreach ($parts ?: array() as $part) {
                $id = (int)trim((string)$part);
                if ($id > 0 && !in_array($id, $out, true)) {
                    $out[] = $id;
                }
            }
            continue;
        }
        $id = (int)$item;
        if ($id > 0 && !in_array($id, $out, true)) {
            $out[] = $id;
        }
    }
    return $out;
}

function departmentsDivisionIds(PDO $pdo, $departmentId, $companyId = null, $fallbackDivisionId = null)
{
    $ids = array();
    try {
        $sql = 'SELECT division_id FROM department_divisions WHERE department_id = ?';
        $params = array((int)$departmentId);
        if ($companyId !== null) {
            $sql .= ' AND (company_id = ? OR company_id IS NULL)';
            $params[] = (int)$companyId;
        }
        $sql .= ' ORDER BY id';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = isset($row['division_id']) ? (int)$row['division_id'] : 0;
            if ($id > 0 && !in_array($id, $ids, true)) $ids[] = $id;
        }
    } catch (Exception $e) {
    }
    $fallback = (int)$fallbackDivisionId;
    if ($fallback > 0 && !in_array($fallback, $ids, true)) {
        array_unshift($ids, $fallback);
    }
    return $ids;
}

function departmentsDivisionNames(PDO $pdo, array $divisionIds, $companyId = null)
{
    if (empty($divisionIds)) return array();
    $placeholders = implode(',', array_fill(0, count($divisionIds), '?'));
    $params = array_values($divisionIds);
    $sql = 'SELECT id, name FROM divisions WHERE id IN (' . $placeholders . ')';
    if ($companyId !== null) {
        $sql .= ' AND company_id = ?';
        $params[] = (int)$companyId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $map = array();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $map[(int)$row['id']] = (string)$row['name'];
    }
    $names = array();
    foreach ($divisionIds as $id) {
        if (isset($map[(int)$id]) && trim($map[(int)$id]) !== '') {
            $names[] = $map[(int)$id];
        }
    }
    return $names;
}

function departmentsSyncDivisionIds(PDO $pdo, $departmentId, $companyId, array $divisionIds)
{
    $pdo->prepare('DELETE FROM department_divisions WHERE department_id = ? AND (company_id = ? OR company_id IS NULL)')
        ->execute(array((int)$departmentId, (int)$companyId));
    $stmt = $pdo->prepare('INSERT INTO department_divisions (department_id, division_id, company_id, created_at) VALUES (?, ?, ?, NOW())');
    foreach ($divisionIds as $divisionId) {
        $id = (int)$divisionId;
        if ($id <= 0) continue;
        $stmt->execute(array((int)$departmentId, $id, (int)$companyId));
    }
}

function departmentsMapRow(PDO $pdo, array $row)
{
    $companyId = isset($row['company_id']) && $row['company_id'] !== null ? (int)$row['company_id'] : null;
    $divisionId = isset($row['division_id']) && $row['division_id'] !== null ? (int)$row['division_id'] : null;
    $divisionIds = departmentsDivisionIds($pdo, (int)$row['id'], $companyId, $divisionId);
    $divisionNames = departmentsDivisionNames($pdo, $divisionIds, $companyId);
    $divisionName = !empty($divisionNames) ? implode(', ', $divisionNames) : (isset($row['division_name']) ? (string)$row['division_name'] : null);
    return array(
        'id' => (int)$row['id'],
        'company_id' => $companyId,
        'name' => (string)$row['name'],
        'department_name' => (string)$row['name'],
        'division_id' => !empty($divisionIds) ? (int)$divisionIds[0] : $divisionId,
        'division_name' => $divisionName,
        'division_ids' => array_values($divisionIds),
        'division_names' => array_values($divisionNames),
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
        $mapped = departmentsMapRow($pdoRaw, $row);
        Json::ok('OK', array('data' => $mapped, 'department' => $mapped));
    }

    $data = array();
    foreach ($master->departments($companyId) as $row) {
        $data[] = departmentsMapRow($pdoRaw, $row);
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
    $divisionIdsRaw = $input['division_ids'] ?? $_POST['division_ids'] ?? $input['divisi_ids'] ?? $_POST['divisi_ids']
        ?? $input['division_ids_csv'] ?? $_POST['division_ids_csv'] ?? $input['divisi_ids_csv'] ?? $_POST['divisi_ids_csv'] ?? null;
    $hasDivision = array_key_exists('division_id', $input) || array_key_exists('divisionId', $input)
        || array_key_exists('division_ids', $input) || array_key_exists('divisi_ids', $input)
        || array_key_exists('division_ids_csv', $input) || array_key_exists('divisi_ids_csv', $input);
    $divisionIdRaw = $input['division_id'] ?? $_POST['division_id'] ?? $input['divisionId'] ?? $_POST['divisionId'] ?? null;
    $divisionIds = departmentsParseDivisionIds($divisionIdsRaw);
    if (empty($divisionIds)) {
        $divisionIds = departmentsParseDivisionIds($divisionIdRaw);
    }
    $divisionId = !empty($divisionIds) ? $divisionIds[0] : $divisionIdRaw;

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
            $primaryDivisionId = !empty($divisionIds) ? $divisionIds[0] : null;
            $master->updateMaster('departments', 'name', $id, $companyId, $name, 'modified_by', $creator, $primaryDivisionId, $hasDivision);
            if ($hasDivision) {
                departmentsSyncDivisionIds($pdoRaw, $id, $companyId, $divisionIds);
                $pdoRaw->prepare('UPDATE departments SET division_id = ? WHERE id = ? AND company_id = ?')
                    ->execute(array($primaryDivisionId, (int)$id, (int)$companyId));
            }
            $stmt = $pdoRaw->prepare('SELECT d.id, d.company_id, d.name, d.division_id, dv.name AS division_name FROM departments d LEFT JOIN divisions dv ON dv.id = d.division_id WHERE d.id = ? LIMIT 1');
            $stmt->execute(array($id));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            Json::ok('Departemen berhasil diperbarui', array('data' => $row ? departmentsMapRow($pdoRaw, $row) : array('id' => $id)));
        }
        if ($action === 'delete' || $action === 'hapus') {
            if ($id <= 0) {
                Json::error('id departemen wajib diisi', 422);
            }
            $master->deleteMaster('departments', $id, $companyId, 'modified_by', $creator);
            Json::ok('Departemen berhasil dihapus', array('data' => array('id' => $id)));
        }

        // normalize division id
        $primaryDivisionId = !empty($divisionIds) ? $divisionIds[0] : null;
        $newId = $master->addDepartment($companyId, $name, $creator, $primaryDivisionId, $hasDivision);
        if ($hasDivision) {
            departmentsSyncDivisionIds($pdoRaw, $newId, $companyId, $divisionIds);
            $pdoRaw->prepare('UPDATE departments SET division_id = ? WHERE id = ? AND company_id = ?')
                ->execute(array($primaryDivisionId, (int)$newId, (int)$companyId));
        }
        $stmt = $pdoRaw->prepare('SELECT d.id, d.company_id, d.name, d.division_id, dv.name AS division_name FROM departments d LEFT JOIN divisions dv ON dv.id = d.division_id WHERE d.id = ? LIMIT 1');
        $stmt->execute(array($newId));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        Json::out(array(
            'success' => true,
            'message' => 'Departemen berhasil ditambahkan',
            'data' => $row ? departmentsMapRow($pdoRaw, $row) : array('id' => $newId, 'company_id' => $companyId, 'name' => trim((string)$name))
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
