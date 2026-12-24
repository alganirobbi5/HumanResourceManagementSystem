<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, PATCH, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/CompanyMasterService.php';
require_once __DIR__ . '/../service/CompanyProfileService.php';

$user = Auth::requireApi();
$isSuperAdmin = Auth::isSuperAdmin();
$isHr = Auth::isHr();
if (!$isSuperAdmin && !$isHr) {
    Json::error('Anda tidak memiliki izin mengelola lokasi kantor', 403);
}

$method = $_SERVER['REQUEST_METHOD'];
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$master = new CompanyMasterService($pdo);

try {
    $cek = $pdo->query("SHOW COLUMNS FROM employees LIKE 'location_locked'");
    if ($cek && $cek->fetch() === false) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN location_locked TINYINT(1) NULL DEFAULT NULL');
    }
    $cek = $pdo->query("SHOW COLUMNS FROM employees LIKE 'locked_location_id'");
    if ($cek && $cek->fetch() === false) {
        $pdo->exec('ALTER TABLE employees ADD COLUMN locked_location_id INT(11) NULL DEFAULT NULL');
    }
} catch (PDOException $e) {
}

$data = in_array($method, array('POST', 'PUT', 'PATCH', 'DELETE'), true)
    ? Json::readRequest()
    : array();

$override = isset($data['_method']) ? strtoupper(trim((string)$data['_method'])) : '';
if ($method === 'POST' && in_array($override, array('PUT', 'PATCH', 'DELETE'), true)) {
    $method = $override;
}
$action = isset($data['action']) ? strtolower(trim((string)$data['action'])) : '';
if ($method === 'POST' && in_array($action, array('update', 'edit', 'put', 'patch'), true)) {
    $method = 'PUT';
}
if ($method === 'POST' && in_array($action, array('delete', 'hapus', 'remove'), true)) {
    $method = 'DELETE';
}
if ($method === 'POST' && in_array($action, array('create', 'tambah', 'add'), true)) {
    $action = 'create';
}

// HR dapat mengunci lokasi absen karyawan ke salah satu titik kantor,
// melepasnya (bebas absen), atau mengikuti pengaturan perusahaan.
if ($method === 'POST' && $action === 'set_user_lock') {
    $companyId = targetCompanyId($isSuperAdmin, $data, $pdo);
    $employeeId = isset($data['employee_id']) ? (int)$data['employee_id'] : 0;
    if ($employeeId <= 0) {
        Json::error('employee_id wajib diisi', 422);
    }
    $mode = strtolower(trim((string)(isset($data['mode']) ? $data['mode'] : '')));
    $locationId = isset($data['location_id']) ? (int)$data['location_id'] : 0;
    if ($mode === '' && array_key_exists('locked', $data)) {
        $mode = ((int)$data['locked']) ? 'location' : 'free';
    }
    if ($mode === 'free') {
        $pdo->prepare(
            'UPDATE employees SET location_locked = 0, locked_location_id = NULL
             WHERE id = ? AND company_id = ?'
        )->execute(array($employeeId, $companyId));
        Json::ok('Kunci lokasi dilepas', array(
            'employee_id' => $employeeId,
            'mode' => 'free',
        ));
    }
    if ($mode === 'default') {
        $pdo->prepare(
            'UPDATE employees SET location_locked = NULL, locked_location_id = NULL
             WHERE id = ? AND company_id = ?'
        )->execute(array($employeeId, $companyId));
        Json::ok('Karyawan mengikuti pengaturan perusahaan', array(
            'employee_id' => $employeeId,
            'mode' => 'default',
        ));
    }
    if ($locationId <= 0) {
        Json::error('location_id wajib diisi', 422);
    }
    $cek = $pdo->prepare(
        'SELECT id FROM office_locations WHERE id = ? AND company_id = ? LIMIT 1'
    );
    $cek->execute(array($locationId, $companyId));
    if (!$cek->fetch()) {
        Json::error('Lokasi kantor tidak ditemukan', 404);
    }
    $pdo->prepare(
        'UPDATE employees SET location_locked = 1, locked_location_id = ?
         WHERE id = ? AND company_id = ?'
    )->execute(array($locationId, $employeeId, $companyId));
    Json::ok('Lokasi absen karyawan dikunci', array(
        'employee_id' => $employeeId,
        'mode' => 'location',
        'location_id' => $locationId,
    ));
}

// Aturan yang sama untuk seluruh karyawan aktif dalam satu divisi sekaligus.
// Divisi mengikuti departemen lebih dulu, sama seperti employees.php.
if ($method === 'POST' && $action === 'set_division_lock') {
    $companyId = targetCompanyId($isSuperAdmin, $data, $pdo);
    $divisionId = isset($data['division_id']) ? (int)$data['division_id'] : 0;
    $mode = isset($data['mode']) ? strtolower(trim((string)$data['mode'])) : '';
    $locationId = null;
    if ($divisionId <= 0) {
        Json::error('division_id wajib diisi', 422);
    }
    if (!in_array($mode, array('location', 'free', 'default'), true)) {
        Json::error('mode harus location, free, atau default', 422);
    }
    try {
        if ($mode === 'location') {
            $locationId = isset($data['location_id']) ? (int)$data['location_id'] : 0;
            if (!$master->officeLocation($locationId, $companyId)) {
                Json::error('Lokasi kantor tidak ditemukan', 404);
            }
        }
        $stmt = $pdo->prepare(
            'SELECT e.id FROM employees e
             LEFT JOIN departments d ON d.id = e.department_id
             WHERE e.company_id = ? AND e.status = 1
               AND COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0)) = ?'
        );
        $stmt->execute(array($companyId, $divisionId));
        $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) {
            Json::error('Belum ada karyawan aktif di divisi ini', 404);
        }
        $locked = array('location' => 1, 'free' => 0, 'default' => null);
        $pdo->prepare(
            'UPDATE employees SET location_locked = ?, locked_location_id = ?
             WHERE id IN (' . implode(',', $ids) . ')'
        )->execute(array($locked[$mode], $locationId));
        Json::ok('Lokasi absen ' . count($ids) . ' karyawan diperbarui', array(
            'division_id' => $divisionId,
            'mode' => $mode,
            'location_id' => $locationId,
            'employee_count' => count($ids),
        ));
    } catch (PDOException $e) {
        error_log('locations.php set_division_lock: ' . $e->getMessage());
        Json::error('Gagal mengatur lokasi absen divisi', 500);
    }
}

function targetCompanyId($isSuperAdmin, array $data, PDO $pdo)
{
    if (!$isSuperAdmin) {
        $companyId = Auth::companyId();
        if ($companyId === null) {
            Json::error('company_id tidak tersedia untuk akun ini', 403);
        }
        return (int)$companyId;
    }
    $companyId = isset($data['company_id'])
        ? (int)$data['company_id']
        : (isset($_GET['company_id']) ? (int)$_GET['company_id'] : 0);
    if ($companyId <= 0) {
        Json::error('company_id wajib diisi untuk Super Admin', 422);
    }
    $stmt = $pdo->prepare('SELECT id FROM companies WHERE id = ? LIMIT 1');
    $stmt->execute(array($companyId));
    if (!$stmt->fetch()) {
        Json::error('Perusahaan tidak ditemukan', 404);
    }
    return $companyId;
}

function locationList(PDO $pdo, CompanyMasterService $master, $companyId)
{
    $rows = array();
    foreach ($master->officeLocations($companyId) as $row) {
        $rows[] = $master->formatLocation($row);
    }
    return $rows;
}

function normalizeCoordinate($value, $min, $max, $label)
{
    $value = str_replace(',', '.', trim((string)$value));
    if (!is_numeric($value)) {
        Json::error($label . ' harus berupa angka', 422);
    }
    $number = (float)$value;
    if ($number < $min || $number > $max) {
        Json::error($label . ' berada di luar rentang yang valid', 422);
    }
    return $value;
}

function validateLocationInput(array $data, array $existing = null)
{
    $name = isset($data['name'])
        ? trim((string)$data['name'])
        : (isset($data['nama_lokasi']) ? trim((string)$data['nama_lokasi']) : '');
    if ($existing !== null && $name === '' && isset($existing['nama_lokasi'])) {
        $name = trim((string)$existing['nama_lokasi']);
    }
    if ($name === '' || strlen($name) > 100) {
        Json::error('nama_lokasi wajib diisi (maksimal 100 karakter)', 422);
    }

    $latitudeInput = array_key_exists('latitude', $data) ? $data['latitude'] : null;
    if ($latitudeInput === null && $existing !== null) {
        $latitudeInput = $existing['latitude'];
    }
    $longitudeInput = array_key_exists('longitude', $data) ? $data['longitude'] : null;
    if ($longitudeInput === null && $existing !== null) {
        $longitudeInput = $existing['longitude'];
    }
    $radiusInput = null;
    if (array_key_exists('radius', $data)) {
        $radiusInput = $data['radius'];
    } elseif (array_key_exists('radius_meter', $data)) {
        $radiusInput = $data['radius_meter'];
    } elseif ($existing !== null) {
        $radiusInput = $existing['radius_meter'];
    }
    if ($radiusInput === null || $radiusInput === '') {
        $radiusInput = 100;
    }

    $latitude = normalizeCoordinate($latitudeInput, -90, 90, 'Latitude');
    $longitude = normalizeCoordinate($longitudeInput, -180, 180, 'Longitude');

    $radiusString = trim((string)$radiusInput);
    $radiusString = str_replace(',', '.', $radiusString);
    if (!ctype_digit(ltrim($radiusString, '+')) || strpos($radiusString, '.') !== false) {
        Json::error('radius_meter harus berupa integer', 422);
    }
    $radius = (int)$radiusString;
    if ($radius < 10) {
        Json::error('radius_meter minimal 10', 422);
    }

    return array($name, $latitude, $longitude, $radius);
}

$profileService = new CompanyProfileService($pdo);
try {
    if ($method === 'GET') {
        $companyId = targetCompanyId($isSuperAdmin, $data, $pdo);
        $rows = locationList($pdo, $master, $companyId);
        Json::ok('OK', array(
            'data' => $rows,
            'locations' => $rows,
            'company_id' => $companyId,
            'location_required' => $profileService->isLocationRequired($companyId)
        ));
    }

    if ($method === 'POST' && $action === 'set_location_required') {
        if (!$isHr) {
            Json::error('Hanya HR yang dapat mengubah pengaturan lokasi', 403);
        }
        $companyId = targetCompanyId($isSuperAdmin, $data, $pdo);
        $required = isset($data['location_required'])
            ? filter_var($data['location_required'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE)
            : null;
        if ($required === null) {
            $required = in_array(strtolower((string)(isset($data['location_required']) ? $data['location_required'] : '1')), array('1','true','on','yes','aktif'), true);
        }
        $val = $profileService->setLocationRequired($companyId, $required);
        Json::ok('Pengaturan lokasi berhasil diperbarui', array(
            'company_id' => $companyId,
            'location_required' => $val
        ));
    }

    if ($method === 'POST' && $action !== 'create' && $action !== '') {
        // handled by method override above
    }

    if ($method === 'POST' || $action === 'create') {
        $companyId = targetCompanyId($isSuperAdmin, $data, $pdo);
        list($name, $latitude, $longitude, $radius) = validateLocationInput($data);
        $id = $master->addOfficeLocation($companyId, $name, $latitude, $longitude, $radius);
        $location = $master->formatLocation($master->officeLocation($id, $companyId));
        Json::out(array(
            'success' => true,
            'message' => 'Lokasi kantor berhasil ditambahkan',
            'data' => $location,
            'location' => $location,
            'locations' => locationList($pdo, $master, $companyId),
            'company_id' => $companyId
        ), 201);
    }

    if ($method === 'PUT') {
        $companyId = targetCompanyId($isSuperAdmin, $data, $pdo);
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if ($id <= 0) {
            Json::error('id lokasi wajib diisi', 422);
        }
        $existing = $master->officeLocation($id, $companyId);
        if (!$existing) {
            Json::error('Lokasi kantor tidak ditemukan', 404);
        }
        list($name, $latitude, $longitude, $radius) = validateLocationInput($data, $existing);
        $master->updateOfficeLocation($id, $name, $latitude, $longitude, $radius, $companyId);
        $location = $master->formatLocation($master->officeLocation($id, $companyId));
        Json::ok('Lokasi kantor berhasil diperbarui', array(
            'data' => $location,
            'location' => $location,
            'locations' => locationList($pdo, $master, $companyId),
            'company_id' => $companyId
        ));
    }

    if ($method === 'DELETE') {
        $companyId = targetCompanyId($isSuperAdmin, $data, $pdo);
        $id = isset($data['id']) ? (int)$data['id'] : 0;
        if ($id <= 0 && isset($_GET['id'])) {
            $id = (int)$_GET['id'];
        }
        if ($id <= 0) {
            Json::error('id lokasi wajib diisi', 422);
        }
        $existing = $master->officeLocation($id, $companyId);
        if (!$existing) {
            Json::error('Lokasi kantor tidak ditemukan', 404);
        }
        $master->removeOfficeLocation($id, $companyId);
        Json::ok('Lokasi kantor berhasil dihapus', array(
            'locations' => locationList($pdo, $master, $companyId),
            'company_id' => $companyId
        ));
    }

    Json::error('Method tidak diizinkan', 405);
} catch (PDOException $e) {
    Json::error('Gagal mengelola lokasi kantor', 500);
}
