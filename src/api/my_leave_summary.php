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
require_once __DIR__ . '/../service/LeaveService.php';

$user = Auth::requireApi();

try {
    $employeeId = Auth::employeeId();
    if (empty($employeeId)) {
        require_once __DIR__ . '/../service/AdminLeaveIdentityService.php';
        $employeeId = AdminLeaveIdentityService::ensureEmployeeId(DBConnection::pdo(), $user, Auth::companyId());
    }
    $employeeId = (int)$employeeId;

    $service = new LeaveService();
    $summary = $service->employeeHistorySummary($employeeId, Auth::companyId());

    $payload = array('data' => $summary, 'employee_id' => $employeeId);
    foreach ($summary as $key => $value) {
        $payload[$key] = $value;
    }
    Json::ok('OK', $payload);
} catch (Exception $e) {
    Json::error('Gagal memuat ringkasan histori cuti', 500);
}
