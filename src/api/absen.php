<?php

require_once __DIR__ . '/../common/DBConnection.php';
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../service/AttendanceService.php';
require_once __DIR__ . '/../service/AttendanceLocationService.php';

$user = Auth::requireApi();
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$locationService = new AttendanceLocationService($pdo);
$companyId = $locationService->resolveCompanyId(Auth::companyId(), $user);
try {
    AttendanceService::ensureAttendanceSchema($pdo);
    $employee_id = AttendanceService::resolveEmployeeId($user, $companyId, $pdo);
} catch (Throwable $e) {
    Json::error('Gagal menyiapkan data absensi: ' . $e->getMessage(), 500);
}
if (!$employee_id) {
    Json::error('Akun ini tidak terhubung ke data karyawan', 400);
}

$data = Json::readRequest();

$isHrAdmin = !$employee_id && AttendanceService::isPrivileged($user) && Auth::adminId() !== null;
if ($isHrAdmin) {
    require_once __DIR__ . '/../service/AdminAttendanceService.php';
    require_once __DIR__ . '/../service/RateLimiter.php';
    if (!RateLimiter::allow('attendance_admin', Config::RATE_LIMIT_ATTENDANCE_SECONDS)) {
        Json::error('Terlalu sering mengirim absensi, tunggu beberapa saat', 429);
    }
    $requestId = isset($data['request_id']) ? preg_replace('/[^a-zA-Z0-9\-_]/', '', (string)$data['request_id']) : null;
    try {
        $service = new AdminAttendanceService();
        $status = $service->checkIn(
            Auth::adminId(),
            isset($data['latitude']) ? $data['latitude'] : null,
            isset($data['longitude']) ? $data['longitude'] : null,
            isset($data['gps_accuracy']) ? $data['gps_accuracy'] : null,
            $requestId,
            isset($data['selfie']) ? $data['selfie'] : null,
            $companyId
        );
        Json::out(array(
            'success' => true,
            'message' => 'Absen berhasil disimpan',
            'data' => array(
                'id' => $status['id'],
                'jam_masuk' => $status['jam_masuk'],
                'tanggal' => $status['tanggal'],
                'latitude' => isset($data['latitude']) ? (float)$data['latitude'] : null,
                'longitude' => isset($data['longitude']) ? (float)$data['longitude'] : null,
                'selfie_in_url' => $status['selfie_in_url'],
                'selfie_out_url' => null,
            ),
        ), 201);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), 422);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), 409);
    } catch (Exception $e) {
        Json::error('Gagal menyimpan absensi Admin HR', 500);
    }
}

try {
    $checkedLocation = $locationService->validate(
        isset($data['latitude']) ? $data['latitude'] : null,
        isset($data['longitude']) ? $data['longitude'] : null,
        isset($data['gps_accuracy']) ? $data['gps_accuracy'] : null,
        $companyId,
        $employee_id
    );
} catch (InvalidArgumentException $e) {
    Json::error($e->getMessage(), (int)$e->getCode() === 400 ? 400 : 422);
}
$lat = $checkedLocation['latitude'];
$lng = $checkedLocation['longitude'];
$gpsAccuracy = $checkedLocation['gps_accuracy'];

$tanggal = Config::companyToday();
$waktu_sekarang = Config::companyNow()->format('H:i:s');

$filterDeletedCek = '';
$colDeleted = $pdo->query("SHOW COLUMNS FROM attendances LIKE 'deleted_at'");
if ($colDeleted && $colDeleted->fetch()) {
    $filterDeletedCek = ' AND deleted_at IS NULL';
}
$cekParams = array($employee_id, $tanggal);
if ($companyId !== null) {
    $filterDeletedCek .= ' AND company_id = ?';
    $cekParams[] = (int)$companyId;
}
$stmtCek = $pdo->prepare("SELECT id FROM attendances WHERE employee_id = ? AND date = ?$filterDeletedCek LIMIT 1");
$stmtCek->execute($cekParams);
if ($stmtCek->fetch()) {
    Json::error('Anda sudah melakukan absen hari ini.', 400);
}

$schedule = AttendanceService::getScheduledStartForCompany($companyId, $pdo);
$punct = AttendanceService::evaluateAttendancePunctuality($tanggal . ' ' . $waktu_sekarang, $schedule['scheduled_start_time'], $schedule['tolerance_minutes']);

$columns = array(
    'employee_id', 'date', 'clock_in', 'clock_out', 'total_work',
    'status', 'latitude', 'longitude',
);
$values = array(
    $employee_id, $tanggal, $waktu_sekarang, '00:00:00', 0, 1, $lat, $lng,
);
if ($companyId !== null) {
    $columns[] = 'company_id';
    $values[] = (int)$companyId;
}

try {
    $selfie = AttendanceService::storeSelfie(
        isset($data['selfie']) ? $data['selfie'] : null,
        $tanggal,
        $employee_id,
        'selfie'
    );
} catch (Throwable $e) {
    error_log('[absen] selfie: ' . $e->getMessage());
    Json::error('Gagal mengunggah foto absen: ' . $e->getMessage(), 422);
}

$optional = array(
    'gps_accuracy' => $gpsAccuracy > 0 ? $gpsAccuracy : null,
    'selfie_path' => $selfie ? $selfie['path'] : null,
    'selfie_mime_type' => $selfie ? $selfie['mime_type'] : null,
    'is_late' => $punct['is_late'] ? 1 : 0,
    'late_minutes' => (int)$punct['late_minutes'],
    'punctuality_status' => $punct['punctuality_status'],
    'scheduled_start_time' => $punct['scheduled_start_time'] . ':00',
);
foreach ($optional as $column => $value) {
    if ($value === null) {
        continue;
    }
    $check = $pdo->query("SHOW COLUMNS FROM attendances LIKE '" . $column . "'");
    if ($check && $check->fetch()) {
        $columns[] = $column;
        $values[] = $value;
    }
}

try {
    $attendanceId = AttendanceService::insertAttendance($pdo, array_combine($columns, $values), $companyId);
} catch (Throwable $e) {
    error_log('[absen] insert: ' . $e->getMessage());
    Json::error('Gagal menyimpan absen: ' . $e->getMessage(), 500);
}
if (!$attendanceId) {
    Json::error('Gagal menyimpan absen', 500);
}

try {
    require_once __DIR__ . '/../service/NotificationService.php';
    $namaKaryawan = '';
    $employeeRow = $pdo->prepare(
        'SELECT first_name, last_name FROM employees WHERE id = ? LIMIT 1'
    );
    $employeeRow->execute(array((int)$employee_id));
    if ($found = $employeeRow->fetch(PDO::FETCH_ASSOC)) {
        $namaKaryawan = trim((string)$found['first_name'] . ' ' . (string)$found['last_name']);
    }
    if ($namaKaryawan === '') {
        $namaKaryawan = (string)(isset($user['username']) ? $user['username'] : 'Karyawan');
    }
    $notifikasi = new NotificationService();
    $notifikasi->notifyHr(
        'Absen Masuk Karyawan',
        $namaKaryawan . ' melakukan absen masuk pukul ' . $waktu_sekarang,
        'attendance',
        'attendance',
        $attendanceId
    );
    $notifikasi->notifyUser(
        isset($user['id']) ? (int)$user['id'] : 0,
        'Absen Masuk Berhasil',
        'Absen masuk Anda tercatat pukul ' . $waktu_sekarang,
        'attendance_self',
        'attendance',
        $attendanceId
    );
} catch (Exception $e) {
    error_log('[FCM] notifikasi absen masuk gagal: ' . $e->getMessage());
}

Json::out(array(
    'success' => true,
    'message' => 'Absen berhasil disimpan',
    'data' => array(
        'id' => $attendanceId,
        'jam_masuk' => $waktu_sekarang,
        'tanggal' => $tanggal,
        'latitude' => $lat,
        'longitude' => $lng,
        'selfie_in_url' => $selfie ? 'selfie.php?id=' . $attendanceId . '&type=in' : null,
        'selfie_out_url' => null,
    ),
), 201);
