<?php
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/AttendanceSchema.php';
require_once __DIR__ . '/../service/AttendanceService.php';

date_default_timezone_set('Asia/Jakarta');

// Berisi absensi seluruh karyawan, jadi hanya untuk HR.
$user = Auth::requireApiHr();
$companyId = Auth::companyId();

try {
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    AttendanceSchema::ensureSecondColumns(AttendanceSchema::EMPLOYEE_TABLE, $pdo);
    $secondColumns = array();
    foreach (array('second_clock_in', 'second_selfie_path', 'second_latitude', 'second_longitude', 'second_location_name') as $column) {
        try {
            $check = $pdo->query("SHOW COLUMNS FROM attendances LIKE '" . $column . "'");
            if ($check && $check->fetch()) {
                $secondColumns[] = $column;
            }
        } catch (PDOException $e) {
        }
    }

    $deletedFilter = '';
    try {
        if ($pdo->query("SHOW COLUMNS FROM attendances LIKE 'deleted_at'")->fetch()) {
            $deletedFilter = ' WHERE a.deleted_at IS NULL';
        }
    } catch (PDOException $e) {
        $deletedFilter = '';
    }
    $params = array();
    if ($companyId !== null) {
        $deletedFilter = $deletedFilter === ''
            ? ' WHERE a.company_id = ?'
            : $deletedFilter . ' AND a.company_id = ?';
        $params[] = (int)$companyId;
    }
    $select = "SELECT a.id, a.date, a.clock_in, a.clock_out, a.status,
                     e.first_name, e.last_name";
    foreach ($secondColumns as $column) {
        $select .= ', a.' . $column;
    }
    $query = $select . "
              FROM attendances a
              LEFT JOIN employees e ON a.employee_id = e.id
              $deletedFilter
              ORDER BY a.date DESC";

    $stmt = $pdo->prepare($query);
    $stmt->execute($params);
    $data = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $filename = "Laporan_Absensi_" . date('Y-m-d') . ".csv";
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');

    $output = fopen('php://output', 'w');
    fputcsv($output, array('Tanggal', 'Nama Karyawan', 'Jam Masuk', 'Jam Keluar', 'Status', 'Jam Absen Kedua', 'Koordinat / Lokasi Absen Kedua', 'Link / Foto Selfie Absen Kedua'));

    foreach ($data as $row) {
        $nama = trim($row['first_name'] . ' ' . $row['last_name']);
        $secondParts = array();
        if (isset($row['second_latitude']) && $row['second_latitude'] !== null && $row['second_latitude'] !== '') {
            $secondParts[] = $row['second_latitude'];
        }
        if (isset($row['second_longitude']) && $row['second_longitude'] !== null && $row['second_longitude'] !== '') {
            $secondParts[] = $row['second_longitude'];
        }
        $secondCoord = count($secondParts) === 2 ? $secondParts[0] . ', ' . $secondParts[1] : '';
        $secondLocation = isset($row['second_location_name']) ? trim((string)$row['second_location_name']) : '';
        if ($secondLocation !== '') {
            $secondCoord = trim($secondCoord . ' ' . $secondLocation);
        }
        $secondSelfieUrl = !empty($row['second_selfie_path'])
            ? AttendanceService::absoluteSelfieUrl('selfie.php?id=' . (int)$row['id'] . '&type=second_clock_in')
            : '';
        $clockOut = AttendanceService::normalizedTime(isset($row['clock_out']) ? $row['clock_out'] : null);
        fputcsv($output, array(
            $row['date'],
            $nama,
            $row['clock_in'],
            $clockOut !== null ? $clockOut : '-',
            $row['status'],
            isset($row['second_clock_in']) ? AttendanceService::normalizedTime($row['second_clock_in']) : '',
            $secondCoord,
            $secondSelfieUrl
        ));
    }

    fclose($output);
    exit;

} catch (PDOException $e) {
    echo "Gagal membuat laporan: " . $e->getMessage();
}
?>