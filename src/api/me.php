<?php

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../service/LeaveLeaderService.php';
require_once __DIR__ . '/../service/EffectivePositionService.php';

$user = Auth::requireApi();
$isLeader = (new LeaveLeaderService())->isLeader((int)$user['id'], Auth::companyId());
$designationTitle = isset($user['designation_title']) && trim((string)$user['designation_title']) !== ''
    ? trim((string)$user['designation_title'])
    : (isset($user['designation_name']) ? trim((string)$user['designation_name']) : '');
$effective = EffectivePositionService::resolve(
    isset($user['position_name']) ? $user['position_name'] : '',
    $designationTitle,
    $isLeader,
    isset($user['role']) ? $user['role'] : '',
    $designationTitle
);
$positionName = $effective['position_name'];
$designationTitle = $effective['designation_title'];
$isHr = Auth::isHr();
$isSlt = Auth::isSlt();

Json::ok('OK', array(
    'data' => array(
        'id' => (int)$user['id'],
        'username' => $user['username'],
        'role' => $user['role'],
        'company_id' => Auth::companyId(),
        'company_code' => Auth::companyCode(),
        'company_name' => Auth::companyName(),
        'display_name' => $user['display_name'],
        'phone' => isset($user['phone']) ? (string)$user['phone'] : '',
        'jabatan' => $effective['jabatan'],
        'is_hr' => $isHr,
        'is_slt' => $isSlt,
        'can_approve' => ($isHr || $isSlt),
        'is_leave_leader' => $isLeader,
        'employee' => $user['employee_id'] ? array(
            'id' => (int)$user['employee_id'],
            'nik' => $user['employee_nik'],
            'department_id' => isset($user['department_id']) ? (int)$user['department_id'] : 0,
            'department' => $user['department_name'],
            'division_id' => isset($user['division_id']) ? (int)$user['division_id'] : 0,
            'division' => isset($user['division_name']) ? (string)$user['division_name'] : '',
            'designation_id' => isset($user['designation_id']) ? (int)$user['designation_id'] : 0,
            'position' => $designationTitle,
            'position_name' => $positionName,
            'designation_title' => $designationTitle,
            'jabatan' => $effective['jabatan'],
            'effective_position' => $effective['effective_position'],
            'phone' => isset($user['phone']) ? (string)$user['phone'] : '',
        ) : null,
    )
));
