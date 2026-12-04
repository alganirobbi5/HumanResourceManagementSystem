<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization, X-Requested-With, Accept, Origin");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../common/AttendanceSchema.php';
require_once __DIR__ . '/../service/AttendanceService.php';

date_default_timezone_set('Asia/Jakarta');

$user = Auth::requireApi();

$requestHints = array();
foreach (array($_REQUEST, Json::readBody()) as $source) {
    if (!is_array($source)) {
        continue;
    }
    foreach (array('type', 'action', 'mode') as $hintKey) {
        if (isset($source[$hintKey])) {
            $requestHints[] = strtolower(trim((string)$source[$hintKey]));
        }
    }
}
$isSecondRequest = in_array('second_clock_in', $requestHints, true)
    || in_array('second', $requestHints, true)
    || in_array('clock_in_2', $requestHints, true)
    || in_array('absen_kedua', $requestHints, true);
$method = strtoupper((string)(isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET'));

if ($isSecondRequest && $method === 'POST') {
    require_once __DIR__ . '/../common/AttendanceSchema.php';
    require_once __DIR__ . '/../service/AttendanceService.php';
    require_once __DIR__ . '/../service/AttendanceLocationService.php';

    $payload = Json::readRequest();
    $today = date('Y-m-d');
    $tanggal = $today;
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $locationBootstrap = new AttendanceLocationService($pdo);
    $companyIdBootstrap = $locationBootstrap->resolveCompanyId(Auth::companyId(), $user);
    try {
        AttendanceService::ensureAttendanceSchema($pdo);
        $employeeId = AttendanceService::resolveEmployeeId($user, $companyIdBootstrap, $pdo);
    } catch (Throwable $e) {
        Json::error('Gagal menyiapkan data absensi: ' . $e->getMessage(), 500);
    }
    if (!$employeeId) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 400);
    }

    AttendanceSchema::ensureSecondColumns(AttendanceSchema::EMPLOYEE_TABLE, $pdo);
    $available = AttendanceSchema::availableSecondColumns(AttendanceSchema::EMPLOYEE_TABLE, $pdo);
    if (!in_array('second_clock_in', $available, true)) {
        Json::error('Skema absen kedua belum tersedia pada database', 500);
    }

    $locationService = new AttendanceLocationService($pdo);
    $companyId = $locationService->resolveCompanyId(Auth::companyId(), $user);

    $filterDeleted = AttendanceSchema::hasColumn(AttendanceSchema::EMPLOYEE_TABLE, 'deleted_at', $pdo)
        ? ' AND deleted_at IS NULL' : '';
    $rowParams = array($employeeId, $tanggal);
    if ($companyId !== null) {
        $filterDeleted .= ' AND company_id = ?';
        $rowParams[] = (int)$companyId;
    }
    $stmt = $pdo->prepare(
        'SELECT id, clock_in, clock_out, second_clock_in FROM attendances
         WHERE employee_id = ? AND date = ?' . $filterDeleted . ' ORDER BY id DESC LIMIT 1'
    );
    $stmt->execute($rowParams);
    $absen = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$absen || AttendanceService::normalizedTime(isset($absen['clock_in']) ? $absen['clock_in'] : null) === null) {
        Json::error('Anda belum melakukan absen pertama hari ini', 400);
    }
    if (AttendanceService::normalizedTime(isset($absen['clock_out']) ? $absen['clock_out'] : null) !== null) {
        Json::error('Anda sudah menyelesaikan absen keluar hari ini', 400);
    }
    if (!empty($absen['second_clock_in'])) {
        Json::error('Anda sudah melakukan absen kedua hari ini', 400);
    }

    try {
        $latitude = $locationService->coordinate(isset($payload['latitude']) ? $payload['latitude'] : null, 'latitude');
        $longitude = $locationService->coordinate(isset($payload['longitude']) ? $payload['longitude'] : null, 'longitude');
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), 422);
    }
    if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
        Json::error('Koordinat GPS berada di luar rentang yang valid', 422);
    }

    try {
        $selfie = AttendanceService::storeSelfie(
            isset($payload['selfie']) ? $payload['selfie'] : null,
            $tanggal,
            $employeeId,
            'second_selfie'
        );
    } catch (Throwable $e) {
        error_log('[selfie] second selfie: ' . $e->getMessage());
        Json::error('Gagal mengunggah foto absen kedua: ' . $e->getMessage(), 422);
    }
    if (!$selfie) {
        Json::error('Foto selfie absen kedua wajib diunggah', 422);
    }

    $locationName = '';
    foreach (array('second_location_name', 'location_name') as $key) {
        if (isset($payload[$key]) && trim((string)$payload[$key]) !== '') {
            $locationName = trim((string)$payload[$key]);
            break;
        }
    }

    $secondClockIn = Config::companyNow()->format('Y-m-d H:i:s');
    $updates = array('second_clock_in = ?');
    $values = array($secondClockIn);
    $secondValues = array(
        'second_selfie_path' => $selfie['path'],
        'second_selfie_mime_type' => $selfie['mime_type'],
        'second_latitude' => $latitude,
        'second_longitude' => $longitude,
        'second_location_name' => $locationName !== '' ? $locationName : null,
    );
    foreach ($secondValues as $column => $value) {
        if (!in_array($column, $available, true)) {
            continue;
        }
        $updates[] = $column . ' = ?';
        $values[] = $value;
    }
    $values[] = (int)$absen['id'];
    $updateSql = 'UPDATE attendances SET ' . implode(', ', $updates) . ' WHERE id = ?';
    if ($companyId !== null) {
        $updateSql .= ' AND company_id = ?';
        $values[] = (int)$companyId;
    }
    try {
        $update = $pdo->prepare($updateSql);
        if (!$update->execute($values) || $update->rowCount() === 0) {
            Json::error('Gagal menyimpan absen kedua', 500);
        }
    } catch (Throwable $e) {
        error_log('[selfie] second update: ' . $e->getMessage());
        Json::error('Gagal menyimpan absen kedua: ' . $e->getMessage(), 500);
    }

    $relativeUrl = 'selfie.php?id=' . (int)$absen['id'] . '&type=second_clock_in';
    Json::out(array(
        'success' => true,
        'status' => 'ok',
        'message' => 'Absen kedua berhasil disimpan',
        'data' => array(
            'id' => (int)$absen['id'],
            'has_second_clock_in' => true,
            'second_clock_in' => $secondClockIn,
            'second_selfie_url' => AttendanceService::absoluteSelfieUrl($relativeUrl),
            'second_latitude' => $latitude,
            'second_longitude' => $longitude,
            'second_location_name' => $locationName !== '' ? $locationName : null,
        ),
    ), 201);
}

$id = isset($_GET['id']) ? (int)$_GET['id'] : 0;
$companyId = Auth::companyId();
if (!$id) {
    Json::error('Absensi tidak valid', 422);
}

$type = isset($_GET['type']) ? strtolower(trim((string)$_GET['type'])) : 'in';
if ($type !== 'in' && $type !== 'out' && $type !== 'second_clock_in') {
    $type = 'in';
}
$scope = isset($_GET['scope']) ? strtolower(trim((string)$_GET['scope'])) : 'employee';
if ($scope !== 'admin') {
    $scope = 'employee';
}

$db = new DBConnection();

if ($scope === 'admin') {
    if (!AttendanceService::isPrivileged($user)) {
        Json::error('Anda tidak berwenang membuka foto ini', 403);
    }
    if ($type === 'second_clock_in') {
        require_once __DIR__ . '/../common/AttendanceSchema.php';
        AttendanceSchema::ensureSecondColumns(AttendanceSchema::ADMIN_TABLE, $db);
    }
    $adminId = Auth::adminId();
    if ($adminId === null) {
        Json::error('Identitas Admin HR tidak tersedia', 403);
    }

    if ($type === 'second_clock_in') {
        $pathColumn = 'second_selfie_path';
        $mimeColumn = 'second_selfie_mime_type';
    } elseif ($type === 'out') {
        $pathColumn = 'selfie_pulang';
        $mimeColumn = 'selfie_pulang_mime';
    } else {
        $pathColumn = 'selfie_masuk';
        $mimeColumn = 'selfie_masuk_mime';
    }
    if (!$db->selectOne("SHOW COLUMNS FROM admin_attendances LIKE '" . $pathColumn . "'")) {
        Json::error('Foto absensi tidak ditemukan', 404);
    }
    $mimeSelect = '';
    if ($db->selectOne("SHOW COLUMNS FROM admin_attendances LIKE '" . $mimeColumn . "'")) {
        $mimeSelect = ', ' . $mimeColumn . ' AS selfie_mime_type';
    }
    $adminSql = 'SELECT id, admin_id, ' . $pathColumn . ' AS selfie_path' . $mimeSelect . '
                 FROM admin_attendances WHERE id = ?';
    $adminParams = array($id);
    if ($companyId !== null) {
        $adminSql .= ' AND company_id = ?';
        $adminParams[] = (int)$companyId;
    }
    $row = $db->selectOne($adminSql, $adminParams);
    if (!$row || empty($row['selfie_path'])) {
        Json::error('Foto absensi tidak ditemukan', 404);
    }
    if ((int)$row['admin_id'] !== (int)$adminId) {
        Json::error('Anda tidak berwenang membuka foto ini', 403);
    }
} else {
    if ($type === 'second_clock_in') {
        require_once __DIR__ . '/../common/AttendanceSchema.php';
        AttendanceSchema::ensureSecondColumns(AttendanceSchema::EMPLOYEE_TABLE, $db);
        $pathColumn = 'second_selfie_path';
        $mimeColumn = 'second_selfie_mime_type';
    } elseif ($type === 'out') {
        $pathColumn = 'selfie_out_path';
        $mimeColumn = 'selfie_out_mime_type';
    } else {
        $pathColumn = 'selfie_path';
        $mimeColumn = 'selfie_mime_type';
    }
    if (!$db->selectOne("SHOW COLUMNS FROM attendances LIKE '" . $pathColumn . "'")) {
        Json::error('Foto absensi tidak ditemukan', 404);
    }
    $mimeSelect = '';
    if ($db->selectOne("SHOW COLUMNS FROM attendances LIKE '" . $mimeColumn . "'")) {
        $mimeSelect = ', ' . $mimeColumn . ' AS selfie_mime_type';
    }
    $filterDeleted = '';
    $colDeleted = $db->selectOne("SHOW COLUMNS FROM attendances LIKE 'deleted_at'");
    if ($colDeleted) {
        $filterDeleted = ' AND deleted_at IS NULL';
    }
    $employeeSql = 'SELECT id, employee_id, company_id, ' . $pathColumn . ' AS selfie_path' . $mimeSelect . '
                    FROM attendances WHERE id = ?' . $filterDeleted;
    $employeeParams = array($id);
    if ($companyId !== null) {
        $employeeSql .= ' AND company_id = ?';
        $employeeParams[] = (int)$companyId;
    }
    $row = $db->selectOne($employeeSql, $employeeParams);
    if (!$row || empty($row['selfie_path'])) {
        Json::error('Foto absensi tidak ditemukan', 404);
    }
    $viewerEmployeeId = AttendanceService::resolveEmployeeId($user, $companyId, DBConnection::pdo(), false);
    $isOwner = $row['employee_id'] == $viewerEmployeeId || $row['employee_id'] == $user['employee_id'];
    $isSameCompany = $companyId === null || (isset($row['company_id']) && (int)$row['company_id'] === $companyId);
    if (!$isOwner && (!AttendanceService::isPrivileged($user) || !$isSameCompany)) {
        Json::error('Anda tidak berwenang membuka foto ini', 403);
    }
}

require_once __DIR__ . '/../helper/UploadStorage.php';
$path = UploadStorage::resolvePath($row['selfie_path']);
if ($path === null || !is_file($path)) {
    // backward compat: storage/selfies
    $base = realpath(Config::SELFIE_STORAGE_DIR);
    $legacy = realpath(Config::SELFIE_STORAGE_DIR . '/' . str_replace(array('/', '\\'), DIRECTORY_SEPARATOR, $row['selfie_path']));
    if ($base !== false && $legacy !== false && strpos($legacy, $base . DIRECTORY_SEPARATOR) === 0 && is_file($legacy)) {
        $path = $legacy;
    }
}
if ($path === null || !is_file($path)) {
    Json::error('File foto tidak ditemukan', 404);
}

$mimeType = !empty($row['selfie_mime_type']) ? $row['selfie_mime_type'] : 'image/jpeg';
header('Content-Type: ' . $mimeType);
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
readfile($path);
exit;
