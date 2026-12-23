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
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../service/AttendanceReportService.php';

date_default_timezone_set('Asia/Jakarta');

$user = Auth::requireApi();
require_once __DIR__ . '/../service/AttendanceService.php';
if (!AttendanceService::isPrivileged($user)) {
    Json::error('Akses ditolak', 403);
}

$tanggal = isset($_GET['date']) ? trim((string)$_GET['date']) : '';
if (isset($_GET['tanggal']) && $tanggal === '') {
    $tanggal = trim((string)$_GET['tanggal']);
}
$startDate = isset($_GET['start_date']) ? trim((string)$_GET['start_date']) : '';
$endDate = isset($_GET['end_date']) ? trim((string)$_GET['end_date']) : '';
$keyword = isset($_GET['keyword']) ? trim((string)$_GET['keyword']) : '';

if ($tanggal !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $tanggal)) {
    Json::error('Format tanggal tidak valid.', 400);
}
if ($startDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate)) {
    Json::error('Format rentang tanggal tidak valid.', 400);
}
if ($endDate !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    Json::error('Format rentang tanggal tidak valid.', 400);
}
if ($startDate !== '' && $endDate !== '' && $startDate > $endDate) {
    Json::error('Tanggal akhir tidak boleh sebelum tanggal mulai.', 400);
}

$format = isset($_GET['format']) ? strtolower(trim((string)$_GET['format'])) : '';
$requestedAction = isset($_GET['action']) ? strtolower(trim((string)$_GET['action'])) : '';
$isHistory = $format === 'json' || $requestedAction === 'history';
if ($isHistory) {
    $employeeIdFilter = isset($_GET['employee_id']) ? (int)$_GET['employee_id'] : 0;
    $statusFilter = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';
    if ($statusFilter !== '' && !in_array($statusFilter, array('hadir', 'terlambat', 'izin', 'cuti', 'alpha'), true)) {
        Json::error('Status absensi tidak valid.', 422);
    }
    try {
        $service = new AttendanceReportService(DBConnection::get());
        $history = $service->history(array(
            'company_id' => Auth::companyId(),
            'start_date' => $startDate,
            'end_date' => $endDate,
            'employee_id' => $employeeIdFilter,
            'status' => $statusFilter,
        ));
        Json::ok('History daftar absensi', array(
            'data' => $history,
            'history' => $history,
            'filters' => array(
                'start_date' => $startDate,
                'end_date' => $endDate,
                'employee_id' => $employeeIdFilter,
                'status' => $statusFilter,
            )
        ));
    } catch (Exception $e) {
        Json::error('Gagal memuat history daftar absensi', 500);
    }
}

try {
    $service = new AttendanceReportService(DBConnection::get());
    $data = $service->all(array(
        'company_id' => Auth::companyId(),
        'tanggal' => $tanggal,
        'start_date' => $startDate,
        'end_date' => $endDate,
        'keyword' => $keyword,
    ));
    http_response_code(200);
    echo json_encode(array(
        'status' => 'success',
        'data' => $data,
        'holidays' => $service->holidays()
    ));
    exit;
} catch (Exception $e) {
    Json::error('Gagal memuat data absensi', 500);
}
