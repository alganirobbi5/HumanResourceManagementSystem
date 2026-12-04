<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization, X-Requested-With, Accept, Origin");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../common/DBConnection.php';

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../service/AttendanceService.php';
require_once __DIR__ . '/../common/AttendanceSchema.php';

date_default_timezone_set('Asia/Jakarta');

function statusAbsenFullWib($value, $tanggal = null)
{
    $value = trim((string)$value);
    if ($value === '' || $value === '00:00:00') {
        return null;
    }
    $tz = new DateTimeZone('Asia/Jakarta');
    $tanggal = $tanggal ?: Config::companyToday();
    try {
        if (preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}(:\d{2})?$/', $value)) {
            $dt = new DateTimeImmutable($value, $tz);
        } else {
            $dt = new DateTimeImmutable($tanggal . ' ' . substr($value, 0, 8), $tz);
        }
        return $dt->setTimezone($tz)->format('Y-m-d H:i:s');
    } catch (Exception $e) {
        return $value;
    }
}

function statusAbsenSecondSelfieUrl($path, $id, $scope = '')
{
    $path = trim((string)$path);
    if ($path === '') return null;
    require_once __DIR__ . '/../helper/UploadStorage.php';
    $u = UploadStorage::normalizeAttachmentUrl($path);
    if ($u !== null) return $u;
    $url = 'selfie.php?id=' . (int)$id . '&type=second_clock_in';
    if ($scope !== '') $url .= '&scope=' . rawurlencode($scope);
    return AttendanceService::absoluteSelfieUrl($url);
}

$user = Auth::requireApi();
$companyId = Auth::companyId();
try {
    $pdoBootstrap = DBConnection::pdo();
    $pdoBootstrap->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    AttendanceService::ensureAttendanceSchema($pdoBootstrap);
    $employee_id = AttendanceService::resolveEmployeeId($user, $companyId, $pdoBootstrap);
} catch (Throwable $e) {
    error_log('[status_absen] bootstrap: ' . $e->getMessage());
    $employee_id = (int)(isset($user['employee_id']) ? $user['employee_id'] : 0);
}
$wibTz = new DateTimeZone('Asia/Jakarta');
$nowWib = new DateTimeImmutable('now', $wibTz);
$today = $nowWib->format('Y-m-d');

$workStartTime = '08:00';
$workEndTime = '17:00';
try {
    $pdoSchedule = DBConnection::pdo();
    $pdoSchedule->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $jamSql = 'SELECT jam_masuk, jam_keluar FROM pengaturan_jam';
    $jamParams = array();
    if ($companyId !== null) {
        $jamSql .= ' WHERE company_id = ?';
        $jamParams[] = (int)$companyId;
    }
    $jamSql .= ' ORDER BY id LIMIT 1';
    $jamStmt = $pdoSchedule->prepare($jamSql);
    $jamStmt->execute($jamParams);
    $jamRow = $jamStmt->fetch(PDO::FETCH_ASSOC);
    if ($jamRow) {
        if (!empty($jamRow['jam_masuk'])) {
            $workStartTime = substr((string)$jamRow['jam_masuk'], 0, 5);
        }
        if (!empty($jamRow['jam_keluar'])) {
            $workEndTime = substr((string)$jamRow['jam_keluar'], 0, 5);
        }
    }
} catch (Exception $e) {
}

$clockInReminderDt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $today . ' ' . $workStartTime, $wibTz);
if ($clockInReminderDt === false) {
    $clockInReminderDt = $nowWib->setTime(8, 0);
}
$clockInReminderDt = $clockInReminderDt->modify('+1 minute');
$clockOutReminderDt = DateTimeImmutable::createFromFormat('Y-m-d H:i', $today . ' ' . $workEndTime, $wibTz);
if ($clockOutReminderDt === false) {
    $clockOutReminderDt = $nowWib->setTime(17, 0);
}
$clockOutReminderDt = $clockOutReminderDt->modify('+1 minute');
$clockInReminderTime = $clockInReminderDt->format('H:i');
$clockOutReminderTime = $clockOutReminderDt->format('H:i');
$nowTime = $nowWib->format('H:i');

if (!$employee_id) {
    $isHr = AttendanceService::isPrivileged($user);
    $adminId = Auth::adminId();
    if ($isHr && $adminId !== null) {
        require_once __DIR__ . '/../service/AdminAttendanceService.php';
        $service = new AdminAttendanceService();
        $statusAdmin = $service->status($adminId, Config::companyToday(), $companyId);
        $adminHasClockIn = (bool)$statusAdmin['sudah_masuk'];
        $adminHasClockOut = (bool)$statusAdmin['sudah_pulang'];
        echo json_encode([
            "success" => true,
            "message" => "Status absensi Admin HR",
            "data" => [
                "id" => $statusAdmin['id'],
                "sudah_masuk" => (bool)$statusAdmin['sudah_masuk'],
                "jam_masuk" => $statusAdmin['jam_masuk'],
                "jam_pulang" => $statusAdmin['jam_pulang'],
                "clock_in" => $statusAdmin['clock_in'],
                "clock_out" => $statusAdmin['clock_out'],
                "working_seconds" => (int)$statusAdmin['working_seconds'],
                "sudah_pulang" => (bool)$statusAdmin['sudah_pulang'],
                "has_clock_in" => $adminHasClockIn,
                "has_clock_out" => $adminHasClockOut,
                "selfie_in_url" => $statusAdmin['selfie_in_url'],
                "selfie_out_url" => $statusAdmin['selfie_out_url'],
                "selfie_url" => isset($statusAdmin['selfie_url']) ? $statusAdmin['selfie_url'] : $statusAdmin['selfie_in_url'],
                "checkout_selfie_url" => isset($statusAdmin['checkout_selfie_url']) ? $statusAdmin['checkout_selfie_url'] : $statusAdmin['selfie_out_url'],
                "pulang_selfie_url" => isset($statusAdmin['pulang_selfie_url']) ? $statusAdmin['pulang_selfie_url'] : $statusAdmin['selfie_out_url'],
                "has_second_clock_in" => (!empty($statusAdmin['second_clock_in']) || !empty($statusAdmin['second_selfie_url']) || !empty($statusAdmin['second_selfie_path'])),
                "second_clock_in" => statusAbsenFullWib(isset($statusAdmin['second_clock_in']) ? $statusAdmin['second_clock_in'] : null),
                "jam_absen_kedua" => statusAbsenFullWib(isset($statusAdmin['second_clock_in']) ? $statusAdmin['second_clock_in'] : null),
                "second_selfie_url" => !empty($statusAdmin['second_selfie_url']) ? $statusAdmin['second_selfie_url'] : statusAbsenSecondSelfieUrl(isset($statusAdmin['second_selfie_path']) ? $statusAdmin['second_selfie_path'] : '', (int)(isset($statusAdmin['id']) ? $statusAdmin['id'] : 0), 'admin'),
                "foto_absen_kedua" => !empty($statusAdmin['second_selfie_url']) ? $statusAdmin['second_selfie_url'] : statusAbsenSecondSelfieUrl(isset($statusAdmin['second_selfie_path']) ? $statusAdmin['second_selfie_path'] : '', (int)(isset($statusAdmin['id']) ? $statusAdmin['id'] : 0), 'admin'),
                "second_latitude" => isset($statusAdmin['second_latitude']) ? $statusAdmin['second_latitude'] : null,
                "second_longitude" => isset($statusAdmin['second_longitude']) ? $statusAdmin['second_longitude'] : null,
                "second_location_name" => isset($statusAdmin['second_location_name']) ? $statusAdmin['second_location_name'] : null,
                "clock_in_reminder_time" => $clockInReminderTime,
                "clock_out_reminder_time" => $clockOutReminderTime,
                "is_clock_in_overdue" => !$adminHasClockIn && $nowTime >= $clockInReminderTime,
                "is_clock_out_overdue" => $adminHasClockIn && !$adminHasClockOut && $nowTime >= $clockOutReminderTime
            ]
        ]);
        exit;
    }
    Json::error('Akun ini tidak terhubung ke data karyawan', 400);
}

$tanggal = Config::companyToday();
$today = date('Y-m-d');
if ($tanggal !== $today) {
    $tanggal = $today;
}

$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
AttendanceService::ensureAttendanceSchema($pdo);

$selfieColumn = '';
$secondSelectColumns = array('second_clock_in', 'second_selfie_path', 'second_latitude', 'second_longitude', 'second_location_name');
try {
    foreach (array_merge(array('selfie_path', 'selfie_out_path'), $secondSelectColumns) as $column) {
        $col = $pdo->query("SHOW COLUMNS FROM attendances LIKE '" . $column . "'");
        if ($col && $col->fetch()) {
            $selfieColumn .= ', ' . $column;
        }
    }
} catch (PDOException $e) {
    $selfieColumn = '';
}

$filterDeleted = '';
try {
    $col = $pdo->query("SHOW COLUMNS FROM attendances LIKE 'deleted_at'");
    if ($col && $col->fetch()) {
        $filterDeleted = ' AND deleted_at IS NULL';
    }
} catch (PDOException $e) {
    $filterDeleted = '';
}

// HANYA ABSEN MILIK USER YANG TERLOGIN (dari session).
// Baris yang sudah dihapus HR (soft delete) tidak boleh terbaca lagi.
$statusParams = array($employee_id, $today);
if ($companyId !== null) {
    $filterDeleted .= ' AND company_id = ?';
    $statusParams[] = (int)$companyId;
}
try {
    $stmt = $pdo->prepare("SELECT id, clock_in, clock_out$selfieColumn FROM attendances WHERE employee_id = ? AND date = ?$filterDeleted ORDER BY id DESC LIMIT 1");
    $stmt->execute($statusParams);
    $absen = $stmt->fetch(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('[status_absen] query: ' . $e->getMessage());
    Json::error('Gagal memuat status absensi: ' . $e->getMessage(), 500);
}

$hasClockIn = $absen && AttendanceService::normalizedTime(isset($absen['clock_in']) ? $absen['clock_in'] : null) !== null;
$hasClockOut = $absen && AttendanceService::normalizedTime(isset($absen['clock_out']) ? $absen['clock_out'] : null) !== null;
$isClockInOverdue = !$hasClockIn && ($nowWib >= $clockInReminderDt);
$isClockOutOverdue = $hasClockIn && !$hasClockOut && ($nowWib >= $clockOutReminderDt);

try {
    $dbNotif = new DBConnection();
    $notifUserId = (int)(isset($user['id']) ? $user['id'] : 0);
    if ($notifUserId > 0) {
        if ($isClockInOverdue) {
            $existsIn = $dbNotif->selectOne(
                "SELECT id FROM notifications WHERE recipient_user_id = ? AND title = ? AND DATE(created_at) = ? LIMIT 1",
                array($notifUserId, 'Peringatan Absen Masuk', $today)
            );
            if (!$existsIn) {
                $dbNotif->run(
                    'INSERT INTO notifications (recipient_user_id, title, message, type, related_entity_type, related_entity_id, read_at, created_at) VALUES (?, ?, ?, ?, ?, ?, NULL, NOW())',
                    array(
                        $notifUserId,
                        'Peringatan Absen Masuk',
                        'Sudah lewat pukul ' . $workStartTime . ', Anda belum melakukan absen masuk hari ini.',
                        'attendance_reminder',
                        'attendance',
                        $absen ? (int)$absen['id'] : null
                    )
                );
            }
        }
        if ($isClockOutOverdue) {
            $existsOut = $dbNotif->selectOne(
                "SELECT id FROM notifications WHERE recipient_user_id = ? AND title = ? AND DATE(created_at) = ? LIMIT 1",
                array($notifUserId, 'Peringatan Absen Keluar', $today)
            );
            if (!$existsOut) {
                $dbNotif->run(
                    'INSERT INTO notifications (recipient_user_id, title, message, type, related_entity_type, related_entity_id, read_at, created_at) VALUES (?, ?, ?, ?, ?, ?, NULL, NOW())',
                    array(
                        $notifUserId,
                        'Peringatan Absen Keluar',
                        'Sudah lewat pukul ' . $workEndTime . ', jangan lupa melakukan absen keluar hari ini.',
                        'attendance_reminder',
                        'attendance',
                        $absen ? (int)$absen['id'] : null
                    )
                );
            }
        }
    }
} catch (Exception $e) {
}

if ($absen) {
    $clockIn = AttendanceService::normalizedTime($absen['clock_in']);
    $clockOut = AttendanceService::normalizedTime($absen['clock_out']);
    $hasSecondClockIn = !empty($absen['second_clock_in']);
    echo json_encode([
        "success" => true,
        "data" => [
            "id" => (int)$absen['id'],
            "sudah_masuk" => true,
            "jam_masuk" => $clockIn,
            "jam_pulang" => $clockOut,
            "clock_in" => $clockIn,
            "clock_out" => $clockOut,
            "working_seconds" => AttendanceService::workingSeconds($clockIn, $clockOut, $tanggal),
            "sudah_pulang" => $clockOut !== null,
            "has_clock_in" => true,
            "has_clock_out" => $clockOut !== null,
            "selfie_in_url" => !empty($absen['selfie_path']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$absen['id'] . '&type=in') : null,
            "selfie_out_url" => !empty($absen['selfie_out_path']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$absen['id'] . '&type=out') : null,
            "selfie_url" => !empty($absen['selfie_path']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$absen['id'] . '&type=in') : null,
            "checkout_selfie_url" => !empty($absen['selfie_out_path']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$absen['id'] . '&type=out') : null,
            "pulang_selfie_url" => !empty($absen['selfie_out_path']) ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$absen['id'] . '&type=out') : null,
            "has_second_clock_in" => (!empty($absen['second_clock_in']) || !empty($absen['second_selfie_path'])),
            "second_clock_in" => statusAbsenFullWib(isset($absen['second_clock_in']) ? $absen['second_clock_in'] : null, $tanggal),
            "jam_absen_kedua" => statusAbsenFullWib(isset($absen['second_clock_in']) ? $absen['second_clock_in'] : null, $tanggal),
            "second_selfie_url" => statusAbsenSecondSelfieUrl(isset($absen['second_selfie_path']) ? $absen['second_selfie_path'] : '', (int)$absen['id'], ''),
            "foto_absen_kedua" => statusAbsenSecondSelfieUrl(isset($absen['second_selfie_path']) ? $absen['second_selfie_path'] : '', (int)$absen['id'], ''),
            "second_latitude" => isset($absen['second_latitude']) ? $absen['second_latitude'] : null,
            "second_longitude" => isset($absen['second_longitude']) ? $absen['second_longitude'] : null,
            "second_location_name" => isset($absen['second_location_name']) ? $absen['second_location_name'] : null,
            "clock_in_reminder_time" => $clockInReminderTime,
            "clock_out_reminder_time" => $clockOutReminderTime,
            "is_clock_in_overdue" => $isClockInOverdue,
            "is_clock_out_overdue" => $isClockOutOverdue
        ]
    ]);
} else {
    echo json_encode([
        "success" => true,
        "data" => [
            "id" => null,
            "sudah_masuk" => false,
            "jam_masuk" => null,
            "jam_pulang" => null,
            "clock_in" => null,
            "clock_out" => null,
            "working_seconds" => 0,
            "sudah_pulang" => false,
            "has_clock_in" => false,
            "has_clock_out" => false,
            "selfie_in_url" => null,
            "selfie_out_url" => null,
            "has_second_clock_in" => false,
            "second_clock_in" => null,
            "jam_absen_kedua" => null,
            "second_selfie_url" => null,
            "foto_absen_kedua" => null,
            "second_latitude" => null,
            "second_longitude" => null,
            "second_location_name" => null,
            "clock_in_reminder_time" => $clockInReminderTime,
            "clock_out_reminder_time" => $clockOutReminderTime,
            "is_clock_in_overdue" => $isClockInOverdue,
            "is_clock_out_overdue" => $isClockOutOverdue
        ]
    ]);
}
exit;
?>