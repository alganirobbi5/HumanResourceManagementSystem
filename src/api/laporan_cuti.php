<?php

require_once __DIR__ . '/../common/DBConnection.php';
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET");

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../service/LeaveLeaderService.php';

$user = Auth::requireApi();
$leaderService = new LeaveLeaderService();
$isHr = Auth::isHr();
$companyId = Auth::companyId();
$isLeader = $leaderService->isLeader(Auth::userId(), $companyId);
if (!$isHr && !$isLeader) {
    Json::error('Anda tidak memiliki izin melihat daftar pengajuan cuti', 403);
}
$scopeRaw = isset($_GET['scope']) ? $_GET['scope'] : (isset($_GET['mode']) ? $_GET['mode'] : (isset($_GET['view']) ? $_GET['view'] : 'personal'));
$scope = strtolower(trim((string)$scopeRaw));
if (in_array($scope, array('', 'me', 'mine', 'self', 'personal', 'pribadi'), true)) {
    $scope = 'personal';
}
$mineFlag = isset($_GET['mine']) ? strtolower(trim((string)$_GET['mine'])) : '';
$forceSelf = $scope === 'personal' || in_array($mineFlag, array('1', 'true', 'yes'), true);
$isPrivileged = $isHr || Auth::isSlt() || Auth::isSuperAdmin();
if (($scope === 'all' || $scope === 'hr') && !$isPrivileged && !$isLeader) {
    $scope = 'personal';
    $forceSelf = true;
}
if ($forceSelf && !(int)(isset($user['employee_id']) ? $user['employee_id'] : 0)) {
    Json::error('Akun ini tidak terhubung ke data karyawan', 400);
}

$bulan = isset($_GET['bulan']) && $_GET['bulan'] !== '' ? (int)$_GET['bulan'] : null;
$tahun = isset($_GET['tahun']) && $_GET['tahun'] !== '' ? (int)$_GET['tahun'] : null;
$where = '';
$params = array();
if ($bulan !== null || $tahun !== null) {
    if ($bulan === null || $tahun === null || $bulan < 1 || $bulan > 12 || $tahun < 2000 || $tahun > 2100) {
        Json::error('Parameter bulan (1-12) dan tahun tidak valid', 422);
    }
    $where = " AND MONTH(FROM_UNIXTIME(l.created_at)) = ? AND YEAR(FROM_UNIXTIME(l.created_at)) = ?";
    $params = array($bulan, $tahun);
}

$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

// Sembunyikan data yang sudah dihapus HR (soft-delete).
$hasDeletedAt = false;
try {
    $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE 'deleted_at'");
    $hasDeletedAt = $col && $col->fetch() !== false;
} catch (PDOException $e) {
    $hasDeletedAt = false;
}
$where = ($hasDeletedAt ? " WHERE l.deleted_at IS NULL" : " WHERE 1=1") . $where;

if ($forceSelf) {
    $where .= ' AND l.employee_id = ?';
    $params[] = (int)$user['employee_id'];
}

// Leader hanya melihat pengajuan yang ditujukan kepadanya; HR melihat semua.
if (!$forceSelf && !$isHr && $isLeader) {
    $hasLeaderColumn = false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE 'leader_user_id'");
        $hasLeaderColumn = $col && $col->fetch() !== false;
    } catch (PDOException $e) {
        $hasLeaderColumn = false;
    }
    if ($hasLeaderColumn) {
        $where .= " AND l.leader_user_id = ?";
        $params[] = (int)Auth::userId();
    }
}
if ($companyId !== null) {
    $where .= ' AND l.company_id = ?';
    $params[] = (int)$companyId;
}

$page = isset($_GET['page']) ? max(1, (int)$_GET['page']) : 1;
$limit = isset($_GET['limit']) ? min(100, max(1, (int)$_GET['limit'])) : 10;
$offset = ($page - 1) * $limit;

$search = '';
foreach (array('search', 'nama') as $key) {
    if (isset($_GET[$key]) && trim((string)$_GET[$key]) !== '') {
        $search = trim((string)$_GET[$key]);
        break;
    }
}
if ($search !== '') {
    $keyword = '%' . $search . '%';
    $where .= ' AND (e.first_name LIKE ? OR e.last_name LIKE ? OR e.user_name LIKE ? OR l.type LIKE ?)';
    $params[] = $keyword;
    $params[] = $keyword;
    $params[] = $keyword;
    $params[] = $keyword;
}
$date = isset($_GET['date']) ? trim((string)$_GET['date']) : '';
if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
    $where .= ' AND l.leave_from <= ? AND l.leave_to >= ?';
    $params[] = $date;
    $params[] = $date;
}

// Kolom opsional; tetap kompatibel jika migrasi belum dijalankan.
$hasReason = false;
$hasComment = false;
try {
    $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE 'reason'");
    $hasReason = $col && $col->fetch() !== false;
    $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE 'comment'");
    $hasComment = $col && $col->fetch() !== false;
} catch (PDOException $e) {
    $hasReason = false;
    $hasComment = false;
}

$extra = '';
if ($hasReason) $extra .= ", l.reason AS alasan";
if ($hasComment) $extra .= ", l.comment";

$leaderJoin = '';
$hasCategory = false;
foreach (array(
    'leader_user_id', 'approved_by_user_id', 'approved_by_name', 'catatan_leader', 'decided_at',
    'leave_category', 'start_time', 'end_time', 'total_leave'
) as $column) {
    try {
        $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE '" . $column . "'");
        if ($col && $col->fetch() !== false) {
            $extra .= ', l.' . $column;
            if ($column === 'leave_category') {
                $hasCategory = true;
            }
        }
    } catch (PDOException $e) {
        // Kolom opsional: abaikan bila belum tersedia.
    }
}

$category = '';
foreach (array('category', 'leave_category') as $key) {
    if (isset($_GET[$key]) && trim((string)$_GET[$key]) !== '') {
        $category = trim((string)$_GET[$key]);
        break;
    }
}
if ($category !== '' && strcasecmp($category, 'Semua') !== 0 && $hasCategory) {
    $where .= ' AND l.leave_category = ?';
    $params[] = $category;
}
$departmentId = isset($_GET['department_id']) ? (int)$_GET['department_id'] : 0;
if ($departmentId > 0) {
    $where .= ' AND e.department_id = ?';
    $params[] = $departmentId;
}
$status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';
if ($status !== '' && !in_array($status, array('all', 'semua'), true)) {
    $statusMap = array('pending' => 1, '1' => 1, 'approved' => 2, '2' => 2, 'rejected' => 3, '3' => 3);
    if ($status === 'decided' || $status === 'selesai') {
        $where .= ' AND l.status IN (2, 3)';
    } elseif (isset($statusMap[$status])) {
        $where .= ' AND l.status = ?';
        $params[] = (int)$statusMap[$status];
    }
}

$departmentJoin = ' LEFT JOIN departments d ON d.id = e.department_id';
try {
    $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE 'leader_user_id'");
    if ($col && $col->fetch() !== false) {
        $extra .= ', CONCAT_WS(" ", le.first_name, le.last_name) AS target_leader_name';
        $leaderJoin = ' LEFT JOIN users lu ON lu.id = l.leader_user_id
                        LEFT JOIN employees le ON le.id = lu.employee_id';
    }
} catch (PDOException $e) {
    $leaderJoin = '';
}

// Menampilkan seluruh pengajuan cuti dari semua karyawan (khusus role HR)
$query = "SELECT
            l.id,
            l.employee_id,
            TRIM(CONCAT(COALESCE(e.first_name, ''), ' ', COALESCE(e.last_name, ''))) AS employee_name,
            e.department_id, COALESCE(d.name, '-') AS department_name,
            l.type AS reason,
            l.leave_from,
            l.leave_to,
            l.status
            $extra
          FROM leaves l
          LEFT JOIN employees e ON e.id = l.employee_id
          $departmentJoin
          $leaderJoin
          $where
          ORDER BY l.id DESC
          LIMIT $limit OFFSET $offset";

$countStmt = $pdo->prepare(
    "SELECT COUNT(*) FROM leaves l
     LEFT JOIN employees e ON e.id = l.employee_id
     $departmentJoin
     $leaderJoin
     $where"
);
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();

$stmt = $pdo->prepare($query);
$stmt->execute($params);
$data = $stmt->fetchAll(PDO::FETCH_ASSOC);

http_response_code(200);
echo json_encode([
    "success" => true,
    "message" => $isHr ? "Laporan cuti seluruh karyawan" : "Laporan cuti yang ditujukan kepada Leader",
    "data" => $data,
    "pagination" => array(
        "page" => $page,
        "limit" => $limit,
        "total_items" => $total,
        "total_pages" => (int)ceil($total / $limit)
    )
]);
exit;
?>
