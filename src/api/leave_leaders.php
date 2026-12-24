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
require_once __DIR__ . '/../service/LeaveLeaderService.php';

$user = Auth::requireApi();
$service = new LeaveLeaderService();
$method = $_SERVER['REQUEST_METHOD'];
$companyId = Auth::companyId();

if ($method === 'GET') {
    // mine=1: hanya head divisi pemohon sendiri, untuk formulir pengajuan.
    $leaders = !empty($_GET['mine']) && (string)$_GET['mine'] === '1'
        ? $service->approversForEmployee(isset($user['employee_id']) ? (int)$user['employee_id'] : 0, $companyId)
        : $service->listLeaders($companyId);
    $data = array('leaders' => $leaders, 'data' => $leaders);
    if (!empty($_GET['eligible']) && (string)$_GET['eligible'] === '1' && Auth::isHr()) {
        $data['eligible_users'] = $service->listEligibleUsers($companyId);
    }
    Json::ok('OK', $data);
}

if ($method === 'POST' || $method === 'DELETE' || $method === 'PUT') {
    $hr = Auth::requireApiHr();
    $body = Json::readRequest();
    $action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';
    if ($method === 'DELETE') {
        $action = 'delete';
    }
    if ($method === 'PUT' && $action === '') {
        $action = 'update_slt';
    }

    try {
        if ($action === 'delete') {
            $leaderId = isset($body['id']) ? $body['id'] : (isset($_GET['id']) ? $_GET['id'] : null);
            $userId = isset($body['user_id']) ? $body['user_id'] : (isset($_GET['user_id']) ? $_GET['user_id'] : null);
            $byUserId = ($leaderId === null || $leaderId === '');
            $target = $byUserId ? $userId : $leaderId;
            if (!$target) {
                Json::error('id atau user_id wajib diisi', 400);
            }
            $service->removeLeader($target, $companyId, $byUserId);
            Json::ok('Head/Atasan Divisi berhasil dihapus');
        }

        if ($action === 'update_slt' || $action === 'edit_slt') {
            $leaderId = isset($body['id']) ? (int)$body['id'] : (isset($body['leader_id']) ? (int)$body['leader_id'] : 0);
            if ($leaderId <= 0) {
                Json::error('id Head/Atasan Divisi wajib diisi', 422);
            }
            $updated = $service->updateLeader($leaderId, $body, $companyId);
            Json::ok('Data Head/Atasan Divisi berhasil diperbarui', array('data' => $updated));
        }

        $targetUserId = isset($body['user_id']) ? (int)$body['user_id'] : 0;
        if ($targetUserId <= 0) {
            Json::error('user_id wajib diisi', 400);
        }
        $keterangan = isset($body['keterangan']) ? trim((string)$body['keterangan']) : null;
        $jabatan = isset($body['jabatan']) ? trim((string)$body['jabatan']) : '';
        if ($jabatan === '') {
            // default dari employees.jabatan akan di-resolve di service
            $jabatan = isset($body['position']) ? trim((string)$body['position']) : '';
        }
        Json::ok('Head/Atasan Divisi berhasil ditambahkan', array(
            'data' => $service->addLeader($targetUserId, (int)$hr['id'], $keterangan, $jabatan, $companyId)
        ));
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 404 ? 404 : 422);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 409 ? 409 : 500);
    } catch (Exception $e) {
        Json::error('Gagal mengelola data Head/Atasan Divisi', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
