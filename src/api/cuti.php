<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST");

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../service/LeaveLeaderService.php';
require_once __DIR__ . '/../service/LeaveService.php';
require_once __DIR__ . '/../service/AdminLeaveIdentityService.php';
require_once __DIR__ . '/../service/LeaveCategoryService.php';

$user = Auth::requireApi();
$leaders = new LeaveLeaderService();
$service = new LeaveService();
$companyId = Auth::companyId();

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $scopeRaw = isset($_GET['scope']) ? $_GET['scope'] : (isset($_GET['mode']) ? $_GET['mode'] : (isset($_GET['view']) ? $_GET['view'] : 'personal'));
    $scope = strtolower(trim((string)$scopeRaw));
    if (in_array($scope, array('', 'me', 'mine', 'self', 'personal', 'pribadi'), true)) {
        $scope = 'personal';
    }
    $filters = $_GET;
    $isHr = Auth::isHr();
    $isPrivileged = $isHr || Auth::isSlt() || Auth::isSuperAdmin();
    $page = isset($_GET['page']) ? (int)$_GET['page'] : 1;
    $limit = isset($_GET['limit']) ? (int)$_GET['limit'] : 10;
    $userId = (int)$user['id'];
    $isLeader = $leaders->isLeader($userId, $companyId);
    $mineFlag = isset($_GET['mine']) ? strtolower(trim((string)$_GET['mine'])) : '';
    $forceSelf = in_array($mineFlag, array('1', 'true', 'yes'), true);
    $employeeId = !empty($user['employee_id']) ? (int)$user['employee_id'] : null;
    $emptyResult = array('data' => array(), 'pagination' => array(
        'page' => 1,
        'limit' => max(1, $limit),
        'total_items' => 0,
        'total_pages' => 0
    ));

    if ($forceSelf) {
        $scope = 'personal';
    }

    if ($scope === 'all' || $scope === 'hr') {
        if (!$isPrivileged) {
            $scope = $isLeader ? 'leader' : 'personal';
        } else {
            Json::ok('OK', $service->listLeavesPaged('all', null, $companyId, $filters, $page, $limit, $isHr));
        }
    }

    if ($scope === 'leader') {
        if (!$isLeader) {
            Json::error(LeaveLeaderService::NOT_LEADER_MESSAGE, 403);
        }
        Json::ok('OK', $service->listLeavesPaged('leader', $userId, $companyId, $filters, $page, $limit, $isHr));
    }

    // Default/personal: wajib hanya data akun sendiri, termasuk HR/HRD/Admin.
    if ($employeeId === null || $employeeId <= 0) {
        Json::ok('OK', $emptyResult);
    }
    $selfFilters = $filters;
    $selfFilters['scope'] = 'personal';
    Json::ok('OK', $service->listLeavesPaged('self', $employeeId, $companyId, $selfFilters, $page, $limit, $isHr));
}

$pemohonEmployeeId = AdminLeaveIdentityService::ensureEmployeeId(
    DBConnection::pdo(),
    $user,
    $companyId
);
if (!$pemohonEmployeeId) {
    Json::error('Akun ini tidak terhubung ke data karyawan', 400);
}

$data = Json::readRequest();
$leaderInput = 0;
foreach (array('leader_user_id', 'leader_id', 'slt_id', 'approver_id') as $leaderKey) {
    if (isset($data[$leaderKey]) && (int)$data[$leaderKey] > 0) {
        $leaderInput = (int)$data[$leaderKey];
        break;
    }
}
$leaderService = new LeaveLeaderService();
$leaderUserId = $leaderService->resolveLeaderUserId($leaderInput, $companyId);
if ($leaderUserId > 0 && $leaderUserId === (int)$user['id']) {
    Json::error('Tidak dapat memilih diri sendiri sebagai pemberi persetujuan', 422);
}
if ($leaderUserId <= 0 || !$leaderService->isApproverFor($leaderUserId, $pemohonEmployeeId, $companyId)) {
    Json::error('Pemberi persetujuan yang dipilih bukan Head/Atasan Divisi Anda. Muat ulang lalu pilih kembali', 422);
}

$startDate = isset($data['start_date']) ? trim((string)$data['start_date']) : '';
$endDate = isset($data['end_date']) ? trim((string)$data['end_date']) : '';
$reason = isset($data['reason']) ? trim((string)$data['reason']) : '';
$categoryInput = isset($data['leave_category']) ? $data['leave_category']
    : (isset($data['category']) ? $data['category'] : 'Cuti Tahunan');
$startTimeInput = isset($data['start_time']) ? $data['start_time'] : null;
$endTimeInput = isset($data['end_time']) ? $data['end_time'] : null;
if ($startDate === '' || $endDate === '' || $reason === '') {
    Json::error('Data cuti tidak lengkap', 400);
}
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $endDate)) {
    Json::error('Format tanggal tidak valid', 422);
}

try {
    $pdo = DBConnection::get();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $judul = isset($data['title']) && $data['title'] !== '' ? (string)$data['title'] : $reason;
    $leaveService = new LeaveService();
    $normalized = LeaveCategoryService::normalize($categoryInput, $startDate, $endDate, $startTimeInput, $endTimeInput);
    $startDate = $normalized['start_date'];
    $endDate = $normalized['end_date'];
    $totalLeave = (float)LeaveService::assertWorkingDateRange($startDate, $endDate);

    $remainingQuota = null;
    try {
        $year = (int)date('Y');
        $balance = $leaveService->getBalance((int)$pemohonEmployeeId, $year, $companyId);
        $remainingQuota = (float)$balance['entitled_days'] - (float)$balance['used_days'];
    } catch (Throwable $qe) {
        try {
            $qStmt = $pdo->prepare('SELECT COALESCE(remaining_leave, remaining_leav, 0) AS sisa FROM employee_leaves WHERE employee_id = ? LIMIT 1');
            $qStmt->execute(array((int)$pemohonEmployeeId));
            $qRow = $qStmt->fetch(PDO::FETCH_ASSOC);
            if ($qRow) $remainingQuota = (float)$qRow['sisa'];
        } catch (Throwable $qe2) { $remainingQuota = null; }
    }
    if ($remainingQuota === null) {
        try {
            $q2 = $pdo->prepare('SELECT entitled_days, used_days FROM leave_balances WHERE employee_id = ? ORDER BY entitlement_year DESC, id DESC LIMIT 1');
            $q2->execute(array((int)$pemohonEmployeeId));
            $qr = $q2->fetch(PDO::FETCH_ASSOC);
            if ($qr) $remainingQuota = (float)$qr['entitled_days'] - (float)$qr['used_days'];
        } catch (Throwable $qe3) { $remainingQuota = null; }
    }
    if ($remainingQuota !== null && $totalLeave > $remainingQuota) {
        $wd = (int)$totalLeave;
        $rq = (float)$remainingQuota;
        Json::error('Pengajuan gagal: jumlah hari cuti (' . $wd . ' hari kerja) melebihi sisa kuota cuti Anda (' . $rq . ' hari)', 400);
    }

    $deductsQuota = LeaveCategoryService::deductsQuota($normalized['leave_category'], $companyId, $pdo);
    if ($deductsQuota) {
        $year = (int)date('Y', strtotime($startDate));
        $balance = $leaveService->getBalance((int)$pemohonEmployeeId, $year, $companyId);
        $remaining = isset($balance['remaining_days']) ? (float)$balance['remaining_days'] : 0.0;
        if ($remaining < (float)$totalLeave) {
            $sisaTxt = rtrim(rtrim(number_format($remaining, 1, ',', '.'), '0'), ',');
            $ajuanTxt = rtrim(rtrim(number_format((float)$totalLeave, 1, ',', '.'), '0'), ',');
            Json::error('Sisa kuota cuti tidak mencukupi (sisa ' . $sisaTxt . ' hari, diajukan ' . $ajuanTxt . ' hari)', 422);
        }
    }

    $columns = array('employee_id', 'type', 'leave_from', 'leave_to', 'total_leave', 'status', 'leader_user_id', 'created_at');
    $values = array((int)$pemohonEmployeeId, $judul, $startDate, $endDate, $totalLeave, 1, $leaderUserId, time());
    if ($companyId !== null) {
        $columns[] = 'company_id';
        $values[] = (int)$companyId;
    }
    foreach (array('leave_category', 'start_time', 'end_time') as $column) {
        $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE '" . $column . "'");
        if ($col && $col->fetch()) {
            $columns[] = $column;
            $values[] = $normalized[$column];
        }
    }
    $optional = array('reason' => $reason);
    if (!empty($data['replacement_employee_id'])) {
        $optional['replacement_employee_id'] = (int)$data['replacement_employee_id'];
    }
    foreach ($optional as $column => $value) {
        $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE '" . $column . "'");
        if ($col && $col->fetch()) {
            $columns[] = $column;
            $values[] = $value;
        }
    }
    $stmt = $pdo->prepare('INSERT INTO leaves (' . implode(', ', $columns) . ') VALUES (' .
        implode(', ', array_fill(0, count($values), '?')) . ')');
    $stmt->execute($values);
    $leaveId = (int)$pdo->lastInsertId();

    require_once __DIR__ . '/../service/NotificationService.php';
    $notifikasi = new NotificationService();
    $notifikasi->leaveSubmitted($leaveId, (int)$pemohonEmployeeId, $leaderUserId, $startDate, $endDate);

    echo json_encode(array(
        'success' => true,
        'status' => 'success',
        'message' => 'Pengajuan cuti berhasil dikirim',
        'data' => array(
            'id' => $leaveId,
            'leader_user_id' => $leaderUserId,
            'leave_category' => $normalized['leave_category'],
            'start_time' => $normalized['start_time'],
            'end_time' => $normalized['end_time'],
            'total_leave' => $totalLeave,
        ),
    ));
    exit;
} catch (InvalidArgumentException $e) {
    Json::error($e->getMessage(), 422);
} catch (PDOException $e) {
    Json::error('Gagal menyimpan pengajuan cuti', 500);
}

