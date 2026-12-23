<?php

/**
 * Pengaturan shift kerja dan hari kerja karyawan.
 *
 * - GET  : daftar shift + daftar karyawan beserta shift/hari kerjanya.
 * - POST : aksi HR untuk menyimpan/menghapus shift, menugaskan shift ke
 *          karyawan, dan mengatur hari kerja karyawan.
 *
 * Jika karyawan tidak punya shift, jam kerjanya mengikuti jam kerja normal
 * perusahaan (lihat get_jam_kerja.php).
 */

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';

$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$pdo->exec("CREATE TABLE IF NOT EXISTS work_shifts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    company_id INT NOT NULL,
    name VARCHAR(100) NOT NULL,
    jam_masuk VARCHAR(5) NOT NULL,
    jam_keluar VARCHAR(5) NOT NULL,
    work_days VARCHAR(30) NULL,
    status TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    KEY idx_work_shifts_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

foreach (array(
    'shift_id' => 'INT(11) NULL',
    'work_days' => 'VARCHAR(30) NULL',
) as $kolom => $definisi) {
    try {
        $cek = $pdo->query("SHOW COLUMNS FROM employees LIKE '" . $kolom . "'");
        if ($cek && $cek->fetch() === false) {
            $pdo->exec('ALTER TABLE employees ADD COLUMN ' . $kolom . ' ' . $definisi);
        }
    } catch (PDOException $e) {
    }
}

function shiftDays($value)
{
    $text = trim((string)$value);
    if ($text === '') return array();
    $out = array();
    foreach (preg_split('/[^0-9]+/', $text) as $part) {
        $day = (int)$part;
        if ($day >= 1 && $day <= 7 && !in_array($day, $out, true)) $out[] = $day;
    }
    sort($out);
    return $out;
}

function shiftDaysString($value)
{
    $days = is_array($value) ? $value : shiftDays($value);
    $clean = array();
    foreach ($days as $day) {
        $d = (int)$day;
        if ($d >= 1 && $d <= 7 && !in_array($d, $clean, true)) $clean[] = $d;
    }
    sort($clean);
    return $clean ? implode(',', $clean) : null;
}

function shiftJam($value, $label)
{
    $jam = trim((string)$value);
    if (!preg_match('/^([01]?[0-9]|2[0-3]):([0-5][0-9])$/', $jam)) {
        Json::error('Format ' . $label . ' harus HH:MM', 422);
    }
    if (strlen($jam) === 4) $jam = '0' . $jam;
    return $jam;
}

function shiftMap(array $row)
{
    return array(
        'id' => (int)$row['id'],
        'company_id' => isset($row['company_id']) ? (int)$row['company_id'] : null,
        'name' => (string)$row['name'],
        'jam_masuk' => (string)$row['jam_masuk'],
        'jam_keluar' => (string)$row['jam_keluar'],
        'work_days' => shiftDays(isset($row['work_days']) ? $row['work_days'] : ''),
        'status' => isset($row['status']) ? (int)$row['status'] : 1,
    );
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $user = Auth::requireApi();
    $companyId = Auth::companyId();
    if ($companyId === null) {
        Json::error('company_id tidak tersedia', 422);
    }
    $stmt = $pdo->prepare('SELECT * FROM work_shifts WHERE company_id = ? AND status = 1 ORDER BY name, id');
    $stmt->execute(array((int)$companyId));
    $shifts = array_map('shiftMap', $stmt->fetchAll(PDO::FETCH_ASSOC));

    $stmt = $pdo->prepare(
        'SELECT e.id, TRIM(CONCAT(e.first_name, " ", e.last_name)) AS nama,
                e.shift_id, e.work_days, s.name AS shift_name
         FROM employees e
         LEFT JOIN work_shifts s ON s.id = e.shift_id
         WHERE e.company_id = ? AND e.status = 1
         ORDER BY nama, e.id'
    );
    $stmt->execute(array((int)$companyId));
    $employees = array();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $employees[] = array(
            'employee_id' => (int)$row['id'],
            'nama' => (string)$row['nama'],
            'shift_id' => $row['shift_id'] !== null ? (int)$row['shift_id'] : null,
            'shift_name' => isset($row['shift_name']) ? (string)$row['shift_name'] : '',
            'work_days' => shiftDays($row['work_days']),
        );
    }
    Json::ok('OK', array('shifts' => $shifts, 'employees' => $employees));
}

if ($method !== 'POST') {
    Json::error('Method tidak diizinkan', 405);
}

$user = Auth::requireApiHr();
$companyId = Auth::companyId();
if ($companyId === null) {
    Json::error('company_id tidak tersedia', 422);
}
$data = Json::readRequest();
$action = strtolower(trim((string)(isset($data['action']) ? $data['action'] : '')));

if ($action === 'save_shift') {
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    $name = trim((string)(isset($data['name']) ? $data['name'] : ''));
    if ($name === '') {
        Json::error('Nama shift wajib diisi', 422);
    }
    $jamMasuk = shiftJam(isset($data['jam_masuk']) ? $data['jam_masuk'] : '', 'jam masuk');
    $jamKeluar = shiftJam(isset($data['jam_keluar']) ? $data['jam_keluar'] : '', 'jam keluar');
    $workDays = shiftDaysString(isset($data['work_days']) ? $data['work_days'] : null);
    if ($id > 0) {
        $stmt = $pdo->prepare(
            'UPDATE work_shifts SET name = ?, jam_masuk = ?, jam_keluar = ?, work_days = ?
             WHERE id = ? AND company_id = ?'
        );
        $stmt->execute(array($name, $jamMasuk, $jamKeluar, $workDays, $id, (int)$companyId));
        Json::ok('Shift berhasil diperbarui', array('data' => array('id' => $id)));
    }
    $stmt = $pdo->prepare(
        'INSERT INTO work_shifts (company_id, name, jam_masuk, jam_keluar, work_days, status)
         VALUES (?, ?, ?, ?, ?, 1)'
    );
    $stmt->execute(array((int)$companyId, $name, $jamMasuk, $jamKeluar, $workDays));
    Json::ok('Shift berhasil ditambahkan', array('data' => array('id' => (int)$pdo->lastInsertId())));
}

if ($action === 'delete_shift') {
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    if ($id <= 0) {
        Json::error('id shift wajib diisi', 422);
    }
    $pdo->prepare('UPDATE employees SET shift_id = NULL WHERE shift_id = ? AND company_id = ?')
        ->execute(array($id, (int)$companyId));
    $pdo->prepare('UPDATE work_shifts SET status = 0 WHERE id = ? AND company_id = ?')
        ->execute(array($id, (int)$companyId));
    Json::ok('Shift berhasil dihapus');
}

if ($action === 'assign_shift') {
    $shiftId = isset($data['shift_id']) ? (int)$data['shift_id'] : 0;
    $employeeIds = isset($data['employee_ids']) ? $data['employee_ids'] : array();
    if (!is_array($employeeIds)) $employeeIds = array($employeeIds);
    if ($shiftId > 0) {
        $cek = $pdo->prepare('SELECT id FROM work_shifts WHERE id = ? AND company_id = ? AND status = 1 LIMIT 1');
        $cek->execute(array($shiftId, (int)$companyId));
        if (!$cek->fetch()) {
            Json::error('Shift tidak ditemukan', 404);
        }
    }
    $stmt = $pdo->prepare('UPDATE employees SET shift_id = ? WHERE id = ? AND company_id = ?');
    foreach ($employeeIds as $employeeId) {
        $eid = (int)$employeeId;
        if ($eid > 0) {
            $stmt->execute(array($shiftId > 0 ? $shiftId : null, $eid, (int)$companyId));
        }
    }
    Json::ok('Shift karyawan berhasil diperbarui');
}

if ($action === 'set_work_days') {
    $workDays = shiftDaysString(isset($data['work_days']) ? $data['work_days'] : null);
    $employeeIds = isset($data['employee_ids']) ? $data['employee_ids'] : array();
    if (!is_array($employeeIds)) $employeeIds = array($employeeIds);
    $stmt = $pdo->prepare('UPDATE employees SET work_days = ? WHERE id = ? AND company_id = ?');
    foreach ($employeeIds as $employeeId) {
        $eid = (int)$employeeId;
        if ($eid > 0) {
            $stmt->execute(array($workDays, $eid, (int)$companyId));
        }
    }
    Json::ok('Hari kerja karyawan berhasil diperbarui');
}

Json::error('Aksi tidak dikenal', 400);
