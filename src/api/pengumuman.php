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

    $fields = 'n.id, n.subject AS title, n.description AS message, n.notice_date AS created_at,
                COALESCE(c.company_name, "Semua Perusahaan") AS company_name, n.company_id,
                COALESCE(n.announcement_number, CONCAT("NO. ", LPAD(n.id, 3, "0"), "/HRD")) AS announcement_number,
                n.target_division_id, d.name AS target_division_name,
                n.attachment, n.target_type, n.target_filter_summary,
                COALESCE(pembuat_user.role, "HR") AS created_by_role,
                COALESCE(NULLIF(TRIM(CONCAT(pembuat.first_name, " ", pembuat.last_name)), ""), pembuat_user.username, n.insert_by, "-") AS created_by_nama,
                COALESCE(NULLIF(TRIM(CONCAT(pembuat.first_name, " ", pembuat.last_name)), ""), pembuat_user.username, n.insert_by, "HR") AS created_by';

    $sql = 'SELECT ' . $fields . ' FROM notices n
            LEFT JOIN companies c ON c.id = n.company_id
            LEFT JOIN divisions d ON d.id = n.target_division_id
            LEFT JOIN users pembuat_user ON pembuat_user.username = n.insert_by
            LEFT JOIN employees pembuat ON pembuat.id = pembuat_user.employee_id';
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
            $scopeWhere[] = "(
                n.target_type = 'all'
                OR (n.target_type = 'division' AND n.target_division_id = ?)
                OR (
                    n.target_type = 'selected'
                    AND EXISTS (
                        SELECT 1 FROM notice_targets nt
                        WHERE nt.notice_id = n.id
                          AND (nt.employee_id = ? OR nt.user_id = ?)
                    )
                )
            )";
            $params[] = (int)$effectiveDivisionId;
            $params[] = (int)$employeeId;
            $params[] = (int)$userId;
        }
    }
    $sql .= ' WHERE 1 = 1';
    if (!empty($scopeWhere)) {
        $sql .= ' AND ' . implode(' AND ', $scopeWhere);
    }
    $sql .= ' ORDER BY n.id DESC LIMIT 30';

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $noticeIds = array();
    foreach ($rows as $r) {
        $noticeIds[] = (int)$r['id'];
    }
    $targetsByNotice = array();
    foreach ($noticeIds as $nid) {
        $targetsByNotice[$nid] = array('recipient_count' => 0, 'recipients' => array());
    }
    if (!empty($noticeIds)) {
        $inPlaceholders = implode(',', array_fill(0, count($noticeIds), '?'));
        $tstmt = $pdo->prepare(
            'SELECT nt.notice_id, nt.employee_id, nt.user_id, e.first_name, e.last_name, e.user_name, e.company_id
             FROM notice_targets nt
             LEFT JOIN employees e ON e.id = nt.employee_id
             WHERE nt.notice_id IN (' . $inPlaceholders . ')'
        );
        $tstmt->execute($noticeIds);
        $trows = $tstmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($trows as $t) {
            $nid = (int)$t['notice_id'];
            if (!isset($targetsByNotice[$nid])) {
                continue;
            }
            if (!isset($t['employee_id']) || (int)$t['employee_id'] <= 0) {
                continue;
            }
            if ($companyId !== null && $t['company_id'] !== null && (int)$t['company_id'] !== (int)$companyId) {
                continue;
            }
            $name = '';
            if (isset($t['first_name']) && isset($t['last_name'])) {
                $name = trim((string)$t['first_name'] . ' ' . (string)$t['last_name']);
            }
            if ($name === '') {
                $name = (string)($t['user_name'] !== null ? $t['user_name'] : '-');
            }
            $targetsByNotice[$nid]['recipients'][] = array(
                'employee_id' => (int)$t['employee_id'],
                'user_id' => $t['user_id'] !== null ? (int)$t['user_id'] : null,
                'name' => $name
            );
        }
        foreach ($targetsByNotice as $nid => $info) {
            $targetsByNotice[$nid]['recipient_count'] = count($info['recipients']);
        }
    }

    $noticeIds = array();
    foreach ($rows as $r) { $noticeIds[] = (int)$r['id']; }
    $targetsByNotice = array();
    if ($hasNoticeTargets && !empty($noticeIds)) {
        $ph = implode(',', array_fill(0, count($noticeIds), '?'));
        $targetStmt = $pdo->prepare(
            'SELECT nt.notice_id, nt.employee_id, nt.user_id, e.first_name, e.last_name, e.user_name, e.company_id
             FROM notice_targets nt
             LEFT JOIN employees e ON e.id = nt.employee_id
             WHERE nt.notice_id IN (' . $ph . ')'
        );
        $targetStmt->execute($noticeIds);
        foreach ($targetStmt->fetchAll(PDO::FETCH_ASSOC) as $target) {
            $nid = (int)$target['notice_id'];
            if (!isset($targetsByNotice[$nid])) $targetsByNotice[$nid] = array();
            $targetsByNotice[$nid][] = $target;
        }
    }

    $data = array();
    foreach ($rows as $row) {
        $row['target_type'] = isset($row['target_type']) ? (string)$row['target_type'] : 'all';
        $row['target_filter_summary'] = isset($row['target_filter_summary']) && $row['target_filter_summary'] !== null
            ? (string)$row['target_filter_summary']
            : null;
        $row['target_division_id'] = isset($row['target_division_id']) && $row['target_division_id'] !== null ? (int)$row['target_division_id'] : null;
        $row['target_division_name'] = isset($row['target_division_name']) && $row['target_division_name'] !== null ? (string)$row['target_division_name'] : null;
        // Hindari kirim base64 besar di list; cukup kirim metadata/path.
        if (isset($row['attachment']) && is_string($row['attachment']) && $row['attachment'] !== '') {
            $att = $row['attachment'];
            $decoded = json_decode($att, true);
            if (is_array($decoded)) {
                $isList = isset($decoded[0]) && is_array($decoded[0]);
                $items = $isList ? $decoded : array($decoded);
                $stripped = array();
                foreach ($items as $item) {
                    if (!is_array($item)) continue;
                    if (strlen(json_encode($item)) > 500000) {
                        unset($item['dataUrl']);
                        $item['has_attachment'] = true;
                    }
                    $stripped[] = $item;
                }
                $row['attachment'] = json_encode($isList ? $stripped : (isset($stripped[0]) ? $stripped[0] : null));
                $row['has_attachment'] = count($stripped) > 0;
            } elseif (strlen($att) > 50000) {
                $row['attachment'] = null;
                $row['has_attachment'] = true;
            } else {
                $row['has_attachment'] = true;
            }
        }
        $nid = (int)$row['id'];
        $targets = isset($targetsByNotice[$nid]) ? $targetsByNotice[$nid] : array();
        // support both shapes: precomputed or raw list
        if (isset($targets['recipients'])) {
            $row['recipient_count'] = (int)$targets['recipient_count'];
            $row['recipients'] = $targets['recipients'];
        } else {
            $row['recipient_count'] = 0;
            $row['recipients'] = array();
            foreach ($targets as $target) {
                if (!isset($target['employee_id']) || (int)$target['employee_id'] <= 0) continue;
                if ($companyId !== null && $target['company_id'] !== null && (int)$target['company_id'] !== (int)$companyId) continue;
                $name = '';
                if (isset($target['first_name']) && isset($target['last_name'])) $name = trim((string)$target['first_name'] . ' ' . (string)$target['last_name']);
                if ($name === '') $name = (string)($target['user_name'] !== null ? $target['user_name'] : '-');
                $row['recipients'][] = array('employee_id'=>(int)$target['employee_id'], 'user_id'=>$target['user_id']!==null?(int)$target['user_id']:null, 'name'=>$name);
            }
            $row['recipient_count'] = count($row['recipients']);
        }
        $data[] = $row;
    }

    Json::ok('OK', array('data' => $data));
} catch (Throwable $e) {
    error_log('pengumuman.php error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(array(
        'success' => false,
        'status' => 'error',
        'message' => 'Gagal memuat pengumuman: ' . $e->getMessage()
    ));
    exit;
}
?>
