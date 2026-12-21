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

// Penanda jabatan yang termasuk Board of Directors (BOD). Hanya HR yang
// boleh mengubahnya lewat endpoint POST.
try {
    $tabelJabatan = $master->designationTable();
    $cekBod = DBConnection::pdo()->prepare(
        'SHOW COLUMNS FROM ' . $tabelJabatan . ' LIKE ?'
    );
    $cekBod->execute(array('is_bod'));
    if ($cekBod->fetch() === false) {
        DBConnection::pdo()->exec(
            'ALTER TABLE ' . $tabelJabatan . ' ADD COLUMN is_bod TINYINT(1) NOT NULL DEFAULT 0'
        );
    }
} catch (Exception $e) {
}

function designationsMapRow(array $row)
{
    return array(
        'id' => (int)$row['id'],
        'company_id' => isset($row['company_id']) && $row['company_id'] !== null ? (int)$row['company_id'] : null,
        'title' => (string)$row['title'],
        'name' => (string)$row['title'],
        'designation_title' => (string)$row['title'],
        'is_bod' => isset($row['is_bod']) ? (int)$row['is_bod'] : 0,
    );
}

if ($method === 'GET') {
    $id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
    if ($id > 0) {
        $table = $master->designationTable();
        $column = $table === 'employee_designations' ? 'title' : 'name';
        $sql = 'SELECT id, company_id, is_bod, ' . $column . ' AS title FROM ' . $table . ' WHERE id = ? AND status = 1';
        $params = array($id);
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = DBConnection::pdo()->prepare($sql . ' LIMIT 1');
        $stmt->execute($params);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            Json::error('Jabatan tidak ditemukan', 404);
        }
        Json::ok('OK', array('data' => designationsMapRow($row), 'designation' => designationsMapRow($row)));
    }

    $data = array();
    foreach ($master->designations($companyId) as $row) {
        $data[] = designationsMapRow($row);
    }
    Json::ok('OK', array('data' => $data, 'designations' => $data));
}

if ($method === 'POST') {
    Auth::requireApiHr();
    $data = Json::readRequest();
    $action = isset($data['action']) ? strtolower(trim((string)$data['action'])) : '';
    $title = isset($data['title']) ? $data['title'] : (isset($data['name']) ? $data['name'] : '');
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    $creator = isset($user['username']) ? $user['username'] : null;
    $table = $master->designationTable();
    $column = $table === 'employee_designations' ? 'title' : 'name';
    $isBod = array_key_exists('is_bod', $data) ? ((int)$data['is_bod'] ? 1 : 0) : null;

    try {
        if ($action === 'update' || $action === 'edit' || $action === 'put' || $action === 'patch') {
            if ($id <= 0) {
                Json::error('id jabatan wajib diisi', 422);
            }
            $master->updateMaster($table, $column, $id, $companyId, $title, 'modified_by', $creator);
            if ($isBod !== null) {
                DBConnection::pdo()
                    ->prepare('UPDATE ' . $table . ' SET is_bod = ? WHERE id = ?')
                    ->execute(array($isBod, $id));
            }
            Json::ok('Jabatan berhasil diperbarui', array('data' => array(
                'id' => $id, 'company_id' => $companyId, 'title' => trim((string)$title),
                'is_bod' => $isBod
            )));
        }
        if ($action === 'delete' || $action === 'hapus') {
            if ($id <= 0) {
                Json::error('id jabatan wajib diisi', 422);
            }
            $master->deleteMaster($table, $id, $companyId, 'modified_by', $creator);
            Json::ok('Jabatan berhasil dihapus', array('data' => array('id' => $id)));
        }

        $newId = $master->addDesignation($companyId, $title, $creator);
        if ($isBod !== null) {
            DBConnection::pdo()
                ->prepare('UPDATE ' . $table . ' SET is_bod = ? WHERE id = ?')
                ->execute(array($isBod, $newId));
        }
        Json::out(array(
            'success' => true,
            'message' => 'Jabatan berhasil ditambahkan',
            'data' => array('id' => $newId, 'company_id' => $companyId, 'title' => trim((string)$title), 'is_bod' => $isBod)
        ), 201);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 404 ? 404 : 422);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 409 ? 409 : 500);
    } catch (PDOException $e) {
        Json::error('Gagal memproses jabatan', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
