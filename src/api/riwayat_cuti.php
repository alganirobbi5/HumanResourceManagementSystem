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
$employeeId = !empty($user['employee_id']) ? (int)$user['employee_id'] : null;
$isHr = Auth::isHr();
$isPrivileged = $isHr || Auth::isSlt() || Auth::isSuperAdmin();
$scopeRaw = isset($_GET['scope']) ? $_GET['scope'] : (isset($_GET['mode']) ? $_GET['mode'] : (isset($_GET['view']) ? $_GET['view'] : 'personal'));
$scope = strtolower(trim((string)$scopeRaw));
if (in_array($scope, array('', 'me', 'mine', 'self', 'personal', 'pribadi'), true)) {
    $scope = 'personal';
}
$filters = $_GET;
$page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
$limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
$leaders = new LeaveLeaderService();
$service = new LeaveService();
$companyId = Auth::companyId();
$userId = (int)$user['id'];
$isLeader = $leaders->isLeader($userId, $companyId);
$mineFlag = isset($_GET['mine']) ? strtolower(trim((string)$_GET['mine'])) : '';
$forceSelf = in_array($mineFlag, array('1', 'true', 'yes'), true);
$emptyResult = array('data' => array(), 'pagination' => array(
    'page' => 1,
    'limit' => max(1, $limit),
    'total_items' => 0,
    'total_pages' => 0
));

if ($forceSelf) {
    $scope = 'personal';
}

if ($scope === 'all' || $scope === 'hr') {
    if (!$isPrivileged) {
        $scope = $isLeader ? 'leader' : 'personal';
    } else {
        Json::ok('Riwayat cuti seluruh karyawan', $service->listLeavesPaged('all', null, $companyId, $filters, $page, $limit, $isHr));
    }
}

if ($scope === 'leader') {
    if (!$isLeader) {
        Json::error(LeaveLeaderService::NOT_LEADER_MESSAGE, 403);
    }
    Json::ok('Pengajuan cuti yang ditujukan kepada Anda', $service->listLeavesPaged('leader', $userId, $companyId, $filters, $page, $limit, $isHr));
}

// Default/personal: wajib hanya data akun sendiri, termasuk HR/HRD/Admin.
if ($employeeId === null || $employeeId <= 0) {
    Json::ok('Riwayat cuti berhasil diambil', $emptyResult);
}
$selfFilters = $filters;
$selfFilters['scope'] = 'personal';
Json::ok('Riwayat cuti berhasil diambil', $service->listLeavesPaged('self', $employeeId, $companyId, $selfFilters, $page, $limit, $isHr));

