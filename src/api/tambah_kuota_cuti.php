<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/Config.php';
require_once __DIR__ . '/../service/LeaveService.php';
require_once __DIR__ . '/../service/LeaveQuotaService.php';
require_once __DIR__ . '/../service/LeaveQuotaLogService.php';

$user = Auth::requireApiHr();

$data = Json::readRequest();
$employeeId = isset($data['employee_id']) ? (int)$data['employee_id'] : 0;
$days = isset($data['days']) ? (float)$data['days'] : 0;
$year = isset($data['entitlement_year']) && (int)$data['entitlement_year'] > 0
    ? (int)$data['entitlement_year']
    : (int)Config::companyNow()->format('Y');
$reason = isset($data['reason']) ? trim((string)$data['reason']) : '';
$modeInput = isset($data['mode']) ? strtolower(trim((string)$data['mode'])) : '';
if ($modeInput === '' && isset($data['action_type'])) {
    $modeInput = strtolower(trim((string)$data['action_type']));
}
$isDeduct = in_array($modeInput, array('kurang', 'deduct', 'reduce', 'subtract', 'minus'), true);
$actionType = $isDeduct ? 'deduct' : 'add';

if ($employeeId <= 0 || $days <= 0) {
    Json::error('Karyawan dan jumlah hari wajib diisi', 400);
}

try {
    $pdo = DBConnection::pdo();
    $logService = new LeaveQuotaLogService($pdo);
    $companyId = Auth::companyId();
    if ($companyId !== null) {
        $check = $pdo->prepare('SELECT id FROM employees WHERE id = ? AND company_id = ? LIMIT 1');
        $check->execute(array($employeeId, (int)$companyId));
        if (!$check->fetch()) {
            Json::error('Karyawan tidak ditemukan', 404);
        }
    }

    $before = $logService->snapshot($employeeId, 'balances', $year);
    if ($isDeduct) {
        $quotaService = new LeaveQuotaService($pdo);
        $quotaService->deductDays($employeeId, $days);
        $balance = array(
            'employee_id' => $employeeId,
            'entitlement_year' => $year
        );
    } else {
        $service = new LeaveService();
        $balance = $service->addEntitlement($employeeId, $days, $year, $companyId);
    }
    $after = $logService->snapshot($employeeId, $before['source'], $before['year']);
    $actorName = isset($user['display_name']) && trim((string)$user['display_name']) !== ''
        ? $user['display_name']
        : $user['username'];
    $logCompanyId = $logService->resolveCompanyId($companyId, $employeeId);
    $logService->record(
        $logCompanyId,
        $employeeId,
        $actionType,
        $days,
        $before,
        $after,
        $reason,
        $actorName
    );

    Json::ok($isDeduct ? 'Kuota cuti berhasil dikurangi' : 'Kuota cuti berhasil ditambahkan', array(
        'data' => array(
            'employee_id' => (int)$balance['employee_id'],
            'entitlement_year' => (int)$balance['entitlement_year'],
            'entitled_days' => isset($balance['entitled_days']) ? (float)$balance['entitled_days'] : null,
            'used_days' => isset($balance['used_days']) ? (float)$balance['used_days'] : null,
            'days_changed' => (float)$days,
            'action_type' => $actionType,
            'reason' => $reason !== '' ? $reason : null,
            'created_by_name' => (string)$actorName,
            'quota_before' => (float)$before['value'],
            'quota_after' => (float)$after['value'],
            'remaining_days' => (float)$after['value'],
        ),
    ));
} catch (InvalidArgumentException $e) {
    Json::error('Karyawan dan jumlah hari tidak valid', 422);
} catch (Exception $e) {
    Json::error('Gagal menyimpan kuota cuti', 500);
}
