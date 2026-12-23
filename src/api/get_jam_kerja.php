<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../service/CompanyMasterService.php';
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

$user = Auth::requireApi();

function jamKerjaHari($value)
{
    $out = array();
    foreach (preg_split('/[^0-9]+/', (string)$value) as $part) {
        $day = (int)$part;
        if ($day >= 1 && $day <= 7 && !in_array($day, $out, true)) $out[] = $day;
    }
    sort($out);
    return $out;
}

try {
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $master = new CompanyMasterService($pdo);
    $data = $master->jamFor(Auth::companyId());
    if (!is_array($data)) {
        $data = array('jam_masuk' => '08:00', 'jam_keluar' => '17:00');
    }
    $data['shift_name'] = null;
    $data['work_days'] = array();

    // Jika karyawan punya shift, jam kerja mengikuti shift tersebut.
    // Tanpa shift, jam kerja normal perusahaan yang dipakai.
    $employeeId = isset($user['employee_id']) ? (int)$user['employee_id'] : 0;
    if ($employeeId > 0) {
        try {
            $stmt = $pdo->prepare('SELECT shift_id, work_days FROM employees WHERE id = ? LIMIT 1');
            $stmt->execute(array($employeeId));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $shiftDays = array();
                if (!empty($row['shift_id'])) {
                    $stmtShift = $pdo->prepare(
                        'SELECT name, jam_masuk, jam_keluar, work_days
                         FROM work_shifts WHERE id = ? AND status = 1 LIMIT 1'
                    );
                    $stmtShift->execute(array((int)$row['shift_id']));
                    $shift = $stmtShift->fetch(PDO::FETCH_ASSOC);
                    if ($shift) {
                        $data['jam_masuk'] = (string)$shift['jam_masuk'];
                        $data['jam_keluar'] = (string)$shift['jam_keluar'];
                        $data['shift_name'] = (string)$shift['name'];
                        $shiftDays = jamKerjaHari($shift['work_days']);
                    }
                }
                $employeeDays = jamKerjaHari($row['work_days']);
                $data['work_days'] = $employeeDays ?: $shiftDays;
            }
        } catch (PDOException $e) {
        }
    }

    echo json_encode(array("status" => "success", "data" => $data));
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(array("status" => "error", "message" => "Gagal memuat jam kerja"));
}
