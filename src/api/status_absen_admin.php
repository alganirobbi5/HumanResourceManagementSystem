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
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../service/AdminAttendanceService.php';
require_once __DIR__ . '/../service/AttendanceService.php';

date_default_timezone_set('Asia/Jakarta');

$user = Auth::requireApi();
if (!AttendanceService::isPrivileged($user)) {
    Json::error('Akses ditolak', 403);
}
$adminId = Auth::adminId();
if ($adminId === null) {
    Json::error('Identitas Admin HR tidak tersedia', 403);
}
try {
    AttendanceService::ensureAttendanceSchema(DBConnection::pdo());
} catch (Throwable $e) {
    Json::error('Gagal menyiapkan data absensi: ' . $e->getMessage(), 500);
}

$tanggal = Config::companyToday();

try {
    $service = new AdminAttendanceService();
    Json::ok('OK', array('data' => $service->status($adminId, $tanggal, Auth::companyId())));
} catch (InvalidArgumentException $e) {
    Json::error($e->getMessage(), 422);
} catch (Throwable $e) {
    error_log('[status_absen_admin] status: ' . $e->getMessage());
    Json::error('Gagal memuat status absensi: ' . $e->getMessage(), 500);
}
