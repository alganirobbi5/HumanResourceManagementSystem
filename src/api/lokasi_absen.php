<?php

// GET aturan lokasi absen untuk pengguna yang sedang login (peta halaman Absen).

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
require_once __DIR__ . '/../service/AttendanceService.php';
require_once __DIR__ . '/../service/AttendanceLocationService.php';
require_once __DIR__ . '/../service/CompanyMasterService.php';

$user = Auth::requireApi();
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Json::error('Method tidak diizinkan', 405);
}

try {
    $pdo = DBConnection::pdo();
    $service = new AttendanceLocationService($pdo);
    $companyId = $service->resolveCompanyId(Auth::companyId(), $user);
    // Absen HR memakai aturan perusahaan, sama seperti absen_admin.php.
    $employeeId = Auth::isHr() ? null : AttendanceService::resolveEmployeeId($user, $companyId, $pdo, false);
    $rule = $service->rule($companyId, $employeeId);

    $locations = array();
    if ($rule['location_required']) {
        $master = new CompanyMasterService($pdo);
        foreach ($rule['locations'] as $row) {
            $locations[] = $master->formatLocation($row);
        }
    }
    Json::ok('OK', array(
        'data' => array(
            'mode' => $rule['mode'],
            'location_required' => $rule['location_required'],
            'locations' => $locations,
        ),
    ));
} catch (Throwable $e) {
    error_log('lokasi_absen.php: ' . $e->getMessage());
    Json::error('Gagal memuat aturan lokasi absen', 500);
}
