<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");

header('Cache-Control: no-store');

$user = Auth::identify();
$companyId = $user ? Auth::companyId() : null;
$isSuperAdmin = $user && Auth::isSuperAdmin();
$isHrUser = $user && (Auth::isHr() || Auth::isSuperAdmin());
$employeeId = $user && isset($user['employee_id']) ? (int)$user['employee_id'] : 0;
$userId = $user && isset($user['id']) ? (int)$user['id'] : 0;

try {
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $effectiveDivisionId = 0;
    if (!$isHrUser && $employeeId > 0) {
        try {
            $stmtEff = $pdo->prepare(
                'SELECT COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0)) AS eff_div
                 FROM employees e LEFT JOIN departments d ON d.id = e.department_id
                 WHERE e.id = ? LIMIT 1'
            );
            $stmtEff->execute(array($employeeId));
            $effRow = $stmtEff->fetch(PDO::FETCH_ASSOC);
            if ($effRow && !empty($effRow['eff_div'])) {
                $effectiveDivisionId = (int)$effRow['eff_div'];
            }
        } catch (Exception $e) {
        }
    }

    $hasTargetDivisionCol = false;
    try {
        $colTd = $pdo->query("SHOW COLUMNS FROM notices LIKE 'target_division_id'");
        $hasTargetDivisionCol = $colTd && $colTd->fetch() !== false;
    } catch (Exception $e) {
    }
    $fields = 'n.id, n.subject AS title, n.description AS message, n.notice_date AS created_at,
                COALESCE(c.company_name, "Semua Perusahaan") AS company_name, n.company_id,
                COALESCE(n.announcement_number, CONCAT("NO. ", LPAD(n.id, 3, "0"), "/HRD")) AS announcement_number';
    $fields .= $hasTargetDivisionCol ? ', n.target_division_id, tdv.name AS target_division_name' : ', NULL AS target_division_id, NULL AS target_division_name';
    $col = $pdo->query("SHOW COLUMNS FROM notices LIKE 'attachment'");
    if ($col && $col->fetch()) {
        $fields .= ', n.attachment';
    }
    $joinPembuat = '';
    $col = $pdo->query("SHOW COLUMNS FROM notices LIKE 'insert_by'");
    if ($col && $col->fetch()) {
        $joinPembuat = ' LEFT JOIN users pembuat_user ON pembuat_user.username = n.insert_by
            LEFT JOIN employees pembuat ON pembuat.id = pembuat_user.employee_id';
        $namaPembuat = 'COALESCE(NULLIF(TRIM(CONCAT(pembuat.first_name, " ", pembuat.last_name)), ""), pembuat_user.username, n.insert_by, "-")';
        $fields .= ', COALESCE(pembuat_user.role, "HR") AS created_by_role'
            . ', ' . $namaPembuat . ' AS created_by_nama'
            . ', COALESCE(' . $namaPembuat . ', "HR") AS created_by';
    } else {
        $fields .= ', "HR" AS created_by_role, "HR" AS created_by_nama, "HR" AS created_by';
    }
    $fields .= ', n.target_type, n.target_filter_summary';

    $joinDiv = $hasTargetDivisionCol ? ' LEFT JOIN divisions tdv ON tdv.id = n.target_division_id' : '';
    $sql = 'SELECT ' . $fields . ' FROM notices n
            LEFT JOIN companies c ON c.id = n.company_id' . $joinPembuat . $joinDiv;
    $params = array();
    $scopeWhere = array();
    if (!$isSuperAdmin) {
        if ($companyId !== null) {
            $scopeWhere[] = 'n.company_id = ?';
            $params[] = (int)$companyId;
        } else {
            $scopeWhere[] = 'n.company_id IS NULL';
        }
        if (!$isHrUser) {
            $divisionClause = $hasTargetDivisionCol
                ? " OR (n.target_type = 'division' AND n.target_division_id = ?)"
                : '';
            $scopeWhere[] = '(
                n.target_type = \'all\''
                . $divisionClause . '
                OR (
                    n.target_type = \'selected\'
                    AND EXISTS (
                        SELECT 1 FROM notice_targets nt
                        WHERE nt.notice_id = n.id
                          AND (nt.employee_id = ? OR nt.user_id = ?)
                    )
                )
            )';
            if ($hasTargetDivisionCol) {
                $params[] = (int)$effectiveDivisionId;
            }
            $params[] = (int)$employeeId;
            $params[] = (int)$userId;
        }
    }
    $sql .= ' WHERE 1 = 1';
    if (!empty($scopeWhere)) {
        $sql .= ' AND ' . implode(' AND ', $scopeWhere);
    }
    $sql .= ' ORDER BY n.id DESC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $hasNoticeTargets = false;
    try {
        $hasNoticeTargets = (bool)$pdo->query("SHOW TABLES LIKE 'notice_targets'")->fetchColumn();
    } catch (PDOException $e) {
        $hasNoticeTargets = false;
    }

    $data = array();
    foreach ($rows as $row) {
        $row['target_type'] = isset($row['target_type']) ? (string)$row['target_type'] : 'all';
        $row['target_filter_summary'] = isset($row['target_filter_summary']) && $row['target_filter_summary'] !== null
            ? (string)$row['target_filter_summary']
            : null;
        $row['target_division_id'] = isset($row['target_division_id']) && $row['target_division_id'] !== null ? (int)$row['target_division_id'] : null;
        $row['target_division_name'] = isset($row['target_division_name']) && $row['target_division_name'] !== null ? (string)$row['target_division_name'] : null;
        $row['recipient_count'] = 0;
        $row['recipients'] = array();
        if ($hasNoticeTargets) {
            $targetStmt = $pdo->prepare(
                'SELECT nt.employee_id, nt.user_id, e.first_name, e.last_name, e.user_name, e.company_id
                 FROM notice_targets nt
                 LEFT JOIN employees e ON e.id = nt.employee_id
                 WHERE nt.notice_id = ?'
            );
            $targetStmt->execute(array((int)$row['id']));
            $targets = $targetStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($targets as $target) {
                if (!isset($target['employee_id']) || (int)$target['employee_id'] <= 0) {
                    continue;
                }
                if ($companyId !== null && $target['company_id'] !== null
                    && (int)$target['company_id'] !== (int)$companyId) {
                    continue;
                }
                $name = '';
                if (isset($target['first_name']) && isset($target['last_name'])) {
                    $name = trim((string)$target['first_name'] . ' ' . (string)$target['last_name']);
                }
                if ($name === '') {
                    $name = (string)($target['user_name'] !== null ? $target['user_name'] : '-');
                }
                $row['recipients'][] = array(
                    'employee_id' => (int)$target['employee_id'],
                    'user_id' => $target['user_id'] !== null ? (int)$target['user_id'] : null,
                    'name' => $name
                );
            }
            $row['recipient_count'] = count($row['recipients']);
        }
        $data[] = $row;
    }

    Json::ok('OK', array('data' => $data));
} catch (PDOException $e) {
    http_response_code(500);
    echo json_encode(array(
        'success' => false,
        'status' => 'error',
        'message' => 'Gagal memuat pengumuman'
    ));
    exit;
}
?>
