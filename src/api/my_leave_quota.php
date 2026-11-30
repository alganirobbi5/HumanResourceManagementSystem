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
require_once __DIR__ . '/../service/EmployeeLeaveQuotaService.php';

$user = Auth::requireApi();

try {
    $service = new EmployeeLeaveQuotaService(DBConnection::pdo());
    $quota = $service->summary(
        $user['employee_id'],
        $user['username'],
        isset($user['display_name']) ? $user['display_name'] : null
    );
    Json::ok('OK', array('data' => $quota));
} catch (Exception $e) {
    Json::error('Gagal memuat kuota cuti akun', 500);
}
