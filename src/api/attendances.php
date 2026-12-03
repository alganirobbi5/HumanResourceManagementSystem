<?php

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../service/AttendanceService.php';
require_once __DIR__ . '/../service/AttendanceReportService.php';
require_once __DIR__ . '/../service/RateLimiter.php';
require_once __DIR__ . '/../service/AttendanceLocationService.php';

$user = Auth::requireApi();
$method = $_SERVER['REQUEST_METHOD'];
$service = new AttendanceService();
$locationService = new AttendanceLocationService(DBConnection::get());
$companyId = $locationService->resolveCompanyId(Auth::companyId(), $user);
try {
    AttendanceService::ensureAttendanceSchema(DBConnection::pdo());
    $employee_id = AttendanceService::resolveEmployeeId($user, $companyId, DBConnection::pdo());
} catch (Throwable $e) {
    $employee_id = (int)(isset($user['employee_id']) ? $user['employee_id'] : 0);
}

if ($method === 'GET') {
    $scope = isset($_GET['scope']) ? $_GET['scope'] : 'me';
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;

    if ($scope === 'all') {
        if (!AttendanceService::isPrivileged($user)) {
            Json::error('Anda tidak memiliki izin melihat data absensi seluruh karyawan', 403);
        }
        $filters = array('company_id' => $companyId);
        if (!empty($_GET['date'])) {
            $filters['date'] = $_GET['date'];
        }
        if (!empty($_GET['start_date'])) {
            $filters['start_date'] = $_GET['start_date'];
        }
        if (!empty($_GET['end_date'])) {
            $filters['end_date'] = $_GET['end_date'];
        }
        if (!empty($_GET['keyword'])) {
            $filters['keyword'] = trim($_GET['keyword']);
        }
        $report = new AttendanceReportService(DBConnection::get());
        Json::ok('OK', $report->paginate($report->all($filters), $page, 15));
    }

    if (!$employee_id) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 400);
    }
    Json::ok('OK', $service->mine($employee_id, $page, 10, $companyId));
}

if ($method === 'POST') {
    if (!$employee_id) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 400);
    }
    if (!RateLimiter::allow('attendance', Config::RATE_LIMIT_ATTENDANCE_SECONDS)) {
        Json::error('Terlalu sering mengirim absensi, tunggu beberapa saat', 429);
    }

    $data = Json::readRequest();
    $latitude = isset($data['latitude']) ? $data['latitude'] : null;
    $longitude = isset($data['longitude']) ? $data['longitude'] : null;
    $gpsAccuracy = isset($data['gps_accuracy']) ? $data['gps_accuracy'] : null;
    $requestId = isset($data['request_id']) ? preg_replace('/[^a-zA-Z0-9\-_]/', '', (string)$data['request_id']) : null;

    try {
        $attendance = $service->create($employee_id, $latitude, $longitude, $gpsAccuracy, $requestId, $companyId);
        Json::ok('Absensi berhasil disimpan', array('data' => $attendance));
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), 422);
    } catch (Throwable $e) {
        error_log('[attendances] create: ' . $e->getMessage());
        Json::error('Gagal menyimpan absensi: ' . $e->getMessage(), 500);
    }
}

Json::error('Method tidak diizinkan', 405);

