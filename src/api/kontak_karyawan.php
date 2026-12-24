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
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/EffectivePositionService.php';

$user = Auth::requireApi();
$companyId = Auth::companyId();
$isHr = Auth::isHr() || Auth::isSuperAdmin();

try {
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $sql = 'SELECT u.id AS user_id, u.role AS user_role, e.id AS employee_id,
                   TRIM(CONCAT_WS(" ", e.first_name, e.last_name)) AS full_name,
                   e.first_name, e.last_name, e.user_name, e.nik,
                   e.position_name, dg.title AS designation_title,
                   COALESCE(NULLIF(ll.jabatan, ""), NULLIF(e.jabatan, ""), NULLIF(e.position, ""), "") AS jabatan,
                   e.mobile_no AS phone, e.email,
                   dv.name AS division_name, d.name AS department_name,
                   CASE WHEN ' . LeaveLeaderService::headExistsSql($pdo) . ' THEN 1 ELSE 0 END AS is_leader
            FROM employees e
            LEFT JOIN users u ON u.employee_id = e.id
            LEFT JOIN divisions dv ON dv.id = e.division_id
            LEFT JOIN departments d ON d.id = e.department_id
            LEFT JOIN employee_designations dg ON dg.id = e.designation_id
            LEFT JOIN leave_leaders ll ON ll.user_id = u.id
            WHERE 1 = 1';
    $params = array();
    if ($companyId !== null) {
        $sql .= ' AND e.company_id = ?';
        $params[] = (int)$companyId;
    }
    if (!$isHr) {
        $sql .= ' AND e.status = 1';
        if ((int)Auth::employeeId() > 0) {
            $sql .= ' AND e.id <> ?';
            $params[] = (int)Auth::employeeId();
        }
    }

    $search = '';
    foreach (array('search', 'keyword', 'nama') as $key) {
        if (isset($_GET[$key]) && trim((string)$_GET[$key]) !== '') {
            $search = trim((string)$_GET[$key]);
            break;
        }
    }
    if ($search !== '') {
        $kw = '%' . $search . '%';
        $sql .= ' AND (e.first_name LIKE ? OR e.last_name LIKE ? OR e.nik LIKE ? OR e.user_name LIKE ?)';
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
    }
    if (!empty($_GET['division_id'])) {
        $sql .= ' AND e.division_id = ?';
        $params[] = (int)$_GET['division_id'];
    }

    $sql .= ' ORDER BY full_name, e.id';
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 0;
    if ($limit > 0) {
        $sql .= ' LIMIT ' . min(500, $limit);
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);

    $data = array();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $isLeader = (int)$row['is_leader'] === 1;
        $role = strtolower(trim((string)$row['user_role']));
        if ($isLeader) {
            $role = 'leader';
        } elseif (in_array($role, array('hr', 'admin', 'super_admin'), true)) {
            $role = 'hr';
        }
        $effective = EffectivePositionService::resolve(
            $row['position_name'],
            $row['designation_title'],
            $isLeader,
            $role
        );
        $name = trim((string)$row['full_name']);
        if ($name === '') {
            $name = (string)$row['user_name'];
        }
        $jabatan = trim((string)(isset($row['jabatan']) ? $row['jabatan'] : ''));
        if ($jabatan === '') $jabatan = $effective['jabatan'];
        $data[] = array(
            'user_id' => $row['user_id'] !== null ? (int)$row['user_id'] : null,
            'employee_id' => (int)$row['employee_id'],
            'id' => (int)$row['employee_id'],
            'full_name' => $name,
            'nama' => $name,
            'nik' => (string)(!empty($row['nik']) ? $row['nik'] : $row['user_name']),
            'position_name' => $jabatan,
            'designation_title' => $effective['designation_title'],
            'jabatan' => $jabatan,
            'position' => $jabatan,
            'effective_position' => $jabatan,
            'division_name' => (string)$row['division_name'],
            'department_name' => (string)$row['department_name'],
            'phone' => (string)$row['phone'],
            'email' => (string)$row['email'],
            'is_leader' => $isLeader ? 1 : 0,
        );
    }

    Json::ok('OK', array('data' => $data));
} catch (PDOException $e) {
    Json::error('Gagal memuat kontak karyawan', 500);
}
