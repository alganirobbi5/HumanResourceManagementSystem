<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/LeaveQuotaLogService.php';

$user = Auth::requireApi();
$isHr = Auth::isHr();
$employeeIdFilter = null;

if ($isHr) {
    if (isset($_GET['employee_id']) && $_GET['employee_id'] !== '') {
        $employeeIdFilter = (int)$_GET['employee_id'];
    }
} else {
    if (!$user['employee_id']) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 400);
    }
    $employeeIdFilter = (int)$user['employee_id'];
}

try {
    $service = new LeaveQuotaLogService(DBConnection::pdo());
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 0;
    $logs = $service->logs($isHr, Auth::companyId(), $employeeIdFilter, $limit > 0 ? $limit : null);
    $summary = array('total' => count($logs), 'add' => 0, 'deduct' => 0);
    foreach ($logs as $log) {
        $type = isset($log['action_type']) ? (string)$log['action_type'] : '';
        if (isset($summary[$type])) {
            $summary[$type]++;
        }
    }
    Json::ok('OK', array(
        'data' => $logs,
        'logs' => $logs,
        'summary' => $summary
    ));
} catch (Exception $e) {
    Json::error('Gagal memuat log kuota cuti', 500);
}
