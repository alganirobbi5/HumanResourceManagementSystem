<?php

require_once __DIR__ . '/../common/DBConnection.php';
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET");

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../service/LeaveService.php';
require_once __DIR__ . '/../service/LeaveLeaderService.php';

$user = Auth::requireApi();
$employeeId = $user['employee_id'];
$isHr = (isset($user['role']) && $user['role'] === 'hr');
$scope = isset($_GET['scope']) ? strtolower(trim((string)$_GET['scope'])) : 'me';
$filters = $_GET;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
$leaders = new LeaveLeaderService();
$service = new LeaveService();
$companyId = Auth::companyId();

if ($scope === 'leader') {
    if (!$leaders->isLeader((int)$user['id'], $companyId)) {
        Json::error(LeaveLeaderService::NOT_LEADER_MESSAGE, 403);
    }
    Json::ok('Pengajuan cuti yang ditujukan kepada Anda', $service->listLeavesPaged('leader', (int)$user['id'], $companyId, $filters, $page, $limit, $isHr));
}

if ($scope === 'all') {
    if (!$isHr) {
        Json::error('Anda tidak memiliki izin melihat seluruh pengajuan cuti', 403);
    }
    Json::ok('Riwayat cuti seluruh karyawan', $service->listLeavesPaged('all', null, $companyId, $filters, $page, $limit, $isHr));
}

if ($employeeId !== null) {
    Json::ok('Riwayat cuti berhasil diambil', $service->listLeavesPaged('mine', (int)$employeeId, $companyId, $filters, $page, $limit, $isHr));
}

if ($leaders->isLeader((int)$user['id'], $companyId)) {
    Json::ok('Pengajuan cuti yang ditujukan kepada Anda', $service->listLeavesPaged('leader', (int)$user['id'], $companyId, $filters, $page, $limit, $isHr));
}

if ($isHr) {
    Json::ok('Riwayat cuti seluruh karyawan', $service->listLeavesPaged('all', null, $companyId, $filters, $page, $limit, $isHr));
}

Json::error('Akun ini tidak terhubung ke data karyawan', 400);

