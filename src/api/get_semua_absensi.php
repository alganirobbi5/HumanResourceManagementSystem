<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../common/DBConnection.php';

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../service/AttendanceReportService.php';

$user = Auth::requireApi();
require_once __DIR__ . '/../service/AttendanceService.php';
if (!AttendanceService::isPrivileged($user)) {
    Json::error('Akses ditolak', 403);
}

try {
    $service = new AttendanceReportService(DBConnection::get());
    $data = $service->all(array(
        'company_id' => Auth::companyId(),
        'tanggal' => isset($_GET['date']) ? trim((string)$_GET['date']) : '',
        'start_date' => isset($_GET['start_date']) ? trim((string)$_GET['start_date']) : '',
        'end_date' => isset($_GET['end_date']) ? trim((string)$_GET['end_date']) : '',
        'keyword' => isset($_GET['keyword']) ? trim((string)$_GET['keyword']) : '',
    ));
    Json::ok('Daftar absensi seluruh karyawan dan Admin HR', array(
        'data' => $data,
        'holidays' => $service->holidays()
    ));
} catch (Throwable $e) {
    error_log('[get_semua_absensi] ' . $e->getMessage());
    Json::error('Gagal memuat data absensi: ' . $e->getMessage(), 500);
}
