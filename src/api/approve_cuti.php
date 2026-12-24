<?php

require_once __DIR__ . '/../common/DBConnection.php';
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST");

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../service/LeaveLeaderService.php';
require_once __DIR__ . '/../service/LeaveCategoryService.php';

$user = Auth::requireApi();
$leaderService = new LeaveLeaderService();
$leaderUserId = Auth::userId();
$companyId = Auth::companyId();
$userRole = strtolower(trim((string)(isset($user['role']) ? $user['role'] : Auth::role())));
if (in_array($userRole, array('hr', 'hrd'), true)) {
    Json::error('Akun HR hanya dapat melihat riwayat cuti dan izin, tidak memiliki akses menyetujui atau membalas pengajuan', 403);
}
if (!$leaderService->isLeader($leaderUserId, $companyId)) {
    Json::error('Hanya Head/Atasan Divisi yang dapat menyetujui atau menolak pengajuan cuti', 403);
}

$data = Json::readRequest();
$leaveId = isset($data['id']) ? (int)$data['id'] : (isset($data['leave_id']) ? (int)$data['leave_id'] : 0);
$statusInput = isset($data['status']) ? strtolower(trim((string)$data['status'])) : '';

if ($leaveId <= 0) {
    Json::error('id pengajuan wajib diisi', 400);
}
$decision = null;
if ($statusInput === 'approved' || $statusInput === '2') {
    $decision = 'approved';
} elseif ($statusInput === 'rejected' || $statusInput === '3') {
    $decision = 'rejected';
}
if ($decision === null) {
    Json::error('Status harus approved atau rejected', 422);
}
$catatan = isset($data['catatan_leader']) ? trim((string)$data['catatan_leader'])
    : (isset($data['comment']) ? trim((string)$data['comment']) : null);

try {
    $pdo = DBConnection::get();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->beginTransaction();

    $hasCategory = (bool)$pdo->query("SHOW COLUMNS FROM leaves LIKE 'leave_category'")->fetch();
    $hasReplacement = (bool)$pdo->query("SHOW COLUMNS FROM leaves LIKE 'replacement_employee_id'")->fetch();
    $selectSql = 'SELECT id, employee_id, status, leader_user_id, leave_from, leave_to, total_leave'
        . ($hasCategory ? ', leave_category' : '')
        . ($hasReplacement ? ', replacement_employee_id' : '') . ' FROM leaves WHERE id = ?';
    $selectParams = array($leaveId);
    if ($companyId !== null) {
        $selectSql .= ' AND company_id = ?';
        $selectParams[] = (int)$companyId;
    }
    $stmt = $pdo->prepare($selectSql . ' LIMIT 1 FOR UPDATE');
    $stmt->execute($selectParams);
    $leave = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$leave) {
        Json::error('Pengajuan cuti tidak ditemukan', 404);
    }
    $statusSekarang = strtolower(trim((string)$leave['status']));
    if ($statusSekarang !== '1' && $statusSekarang !== 'pending') {
        Json::error('Pengajuan sudah diproses sebelumnya', 409);
    }
    if (!empty($leave['leader_user_id']) && (int)$leave['leader_user_id'] !== (int)$leaderUserId) {
        Json::error('Pengajuan cuti ini ditujukan kepada Head/Atasan Divisi lain', 403);
    }
    if (!$leaderService->canDecideRequest($leaderUserId, $leave['leader_user_id'], $leave['employee_id'], $companyId)) {
        Json::error('Hanya Head/Atasan Divisi yang dapat menyetujui atau menolak pengajuan cuti', 403);
    }

    $now = Config::companyNow()->format('Y-m-d H:i:s');
    $leaderName = $leaderService->leaderName($leaderUserId, $companyId);
    $set = array('status = ?');
    $params = array($decision === 'approved' ? 2 : 3);
    $updatedAt = $pdo->query("SHOW COLUMNS FROM leaves LIKE 'updated_at'");
    if ($updatedAt && $updatedAt->fetch()) {
        $set[] = 'updated_at = NOW()';
    } else {
        $modifiedAt = $pdo->query("SHOW COLUMNS FROM leaves LIKE 'modified_at'");
        if ($modifiedAt && $modifiedAt->fetch()) {
            $set[] = 'modified_at = ?';
            $params[] = time();
        }
    }
    foreach (array(
        'approved_by_user_id' => (int)$leaderUserId,
        'approved_by_name' => $leaderName,
        'catatan_leader' => $catatan,
        'decided_at' => $now,
    ) as $column => $value) {
        $col = $pdo->query("SHOW COLUMNS FROM leaves LIKE '" . $column . "'");
        if (!$col || !$col->fetch()) {
            continue;
        }
        $set[] = $column . ' = ?';
        $params[] = $value;
    }
    $params[] = $leaveId;
    $updateSql = 'UPDATE leaves SET ' . implode(', ', $set) . ' WHERE id = ? AND status = 1';
    if ($companyId !== null) {
        $updateSql .= ' AND company_id = ?';
        $params[] = (int)$companyId;
    }
    $updateStmt = $pdo->prepare($updateSql);
    $updateStmt->execute($params);
    if ($updateStmt->rowCount() < 1) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Json::error('Pengajuan sudah diproses sebelumnya', 409);
    }

    $quotaDeducted = false;
    $category = $hasCategory && isset($leave['leave_category']) && $leave['leave_category'] !== ''
        ? $leave['leave_category']
        : 'Cuti Tahunan';
    if ($decision === 'approved') {
        if (LeaveCategoryService::deductsQuota($category, $companyId, $pdo) && (float)$leave['total_leave'] > 0) {
            $days = (float)$leave['total_leave'];
            if ($pdo->query("SHOW TABLES LIKE 'employee_leaves'")->fetchColumn()) {
                $remainingColumn = $pdo->query("SHOW COLUMNS FROM employee_leaves LIKE 'remaining_leave'")->fetch()
                    ? 'remaining_leave'
                    : 'remaining_leav';
                $pdo->prepare('UPDATE employee_leaves SET ' . $remainingColumn . ' = GREATEST(0, '
                    . $remainingColumn . ' - ?) WHERE employee_id = ?')
                    ->execute(array($days, (int)$leave['employee_id']));
            }
            $year = (int)Config::companyNow()->format('Y');
            $balanceSql = 'SELECT id FROM leave_balances
                           WHERE employee_id = ? AND leave_type = ? AND entitlement_year = ?';
            $balanceParams = array((int)$leave['employee_id'], Config::LEAVE_TYPE_DEFAULT, $year);
            $balanceStmt = $pdo->prepare($balanceSql . ' LIMIT 1');
            $balanceStmt->execute($balanceParams);
            $balanceId = (int)$balanceStmt->fetchColumn();
            if ($balanceId <= 0) {
                $insertSql = 'INSERT INTO leave_balances
                              (employee_id, leave_type, entitlement_year, entitled_days, used_days)';
                $insertParams = array(
                    (int)$leave['employee_id'],
                    Config::LEAVE_TYPE_DEFAULT,
                    $year,
                    Config::LEAVE_ENTITLEMENT_DEFAULT,
                    0
                );
                $insertSql .= ') VALUES (' . implode(', ', array_fill(0, count($insertParams), '?')) . ')';
                $pdo->prepare($insertSql)->execute($insertParams);
                $balanceId = (int)$pdo->lastInsertId();
            }
            if ($balanceId > 0) {
                $balanceUpdate = 'UPDATE leave_balances SET used_days = used_days + ?, updated_at = NOW() WHERE id = ?';
                $balanceUpdateParams = array($days, $balanceId);
                $pdo->prepare($balanceUpdate)->execute($balanceUpdateParams);
                $quotaDeducted = true;
            }
        }
    }
    $pdo->commit();

    require_once __DIR__ . '/../service/NotificationService.php';
    $notifikasi = new NotificationService();
    $notifikasi->leaveDecided($leave, $decision === 'approved', $leaderName, $catatan);

    Json::ok('Status cuti berhasil diperbarui', array('data' => array(
        'leave_id' => $leaveId,
        'status_baru' => $decision,
        'approved_by_user_id' => (int)$leaderUserId,
        'approved_by_name' => $leaderName,
        'catatan_leader' => $catatan,
        'leave_category' => $category,
        'quota_deducted' => $quotaDeducted,
    )));
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error('Terjadi kesalahan server', 500);
}
