<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, X-Authorization");
header("Access-Control-Max-Age: 86400");
header("Content-Type: application/json; charset=UTF-8");
header('Cache-Control: no-store');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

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

    $method = $_SERVER['REQUEST_METHOD'];
    $action = isset($_GET['action']) ? trim((string)$_GET['action']) : '';
    $namaPengguna = trim((string)(isset($user['display_name']) ? $user['display_name'] : ''));
    if ($namaPengguna === '') {
        $namaPengguna = trim((string)(isset($user['username']) ? $user['username'] : ''));
    }
    if ($namaPengguna === '') {
        $namaPengguna = 'Karyawan';
    }

    // Like & komentar pengumuman (dibuat otomatis bila belum ada).
    $pdo->exec('CREATE TABLE IF NOT EXISTS notice_likes (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        notice_id INT NOT NULL,
        user_id INT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_notice_likes (notice_id, user_id),
        KEY idx_notice_likes_notice (notice_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $pdo->exec('CREATE TABLE IF NOT EXISTS notice_comments (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
        notice_id INT NOT NULL,
        user_id INT NOT NULL,
        comment TEXT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        KEY idx_notice_comments_notice (notice_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    // HR dapat menonaktifkan komentar per pengumuman.
    try {
        $col = $pdo->query("SHOW COLUMNS FROM notices LIKE 'allow_comments'");
        if ($col && $col->fetch() === false) {
            $pdo->exec('ALTER TABLE notices ADD COLUMN allow_comments TINYINT(1) NOT NULL DEFAULT 1');
        }
    } catch (PDOException $e) {
    }

    $bisaAksesNotice = function (int $noticeId) use (
        $pdo,
        $isSuperAdmin,
        $isHrUser,
        $companyId,
        $employeeId,
        $userId,
        $effectiveDivisionId
    ): bool {
        if ($noticeId <= 0) {
            return false;
        }
        $stmt = $pdo->prepare(
            'SELECT id, company_id, target_type, target_division_id
             FROM notices WHERE id = ? LIMIT 1'
        );
        $stmt->execute(array($noticeId));
        $notice = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$notice) {
            return false;
        }
        if ($isSuperAdmin) {
            return true;
        }
        $noticeCompany = $notice['company_id'] !== null
            ? (int)$notice['company_id']
            : null;
        if ($companyId !== null) {
            if ($noticeCompany !== null && $noticeCompany !== (int)$companyId) {
                return false;
            }
        } elseif ($noticeCompany !== null) {
            return false;
        }
        if ($isHrUser) {
            return true;
        }
        $target = strtolower(trim((string)(isset($notice['target_type']) ? $notice['target_type'] : 'all')));
        if ($target === '' || $target === 'all') {
            return true;
        }
        if ($target === 'division') {
            return (int)$notice['target_division_id'] === (int)$effectiveDivisionId;
        }
        if ($target === 'selected') {
            $cek = $pdo->prepare(
                'SELECT 1 FROM notice_targets
                 WHERE notice_id = ? AND (employee_id = ? OR user_id = ?) LIMIT 1'
            );
            $cek->execute(array($noticeId, (int)$employeeId, (int)$userId));
            return (bool)$cek->fetchColumn();
        }
        return true;
    };

    if ($method === 'POST') {
        if (!$user || $userId <= 0) {
            Json::error('Silakan login terlebih dahulu', 401);
        }
        $body = Json::readRequest();
        $aksi = isset($body['action']) ? trim((string)$body['action']) : '';

        if ($aksi === 'edit_comment' || $aksi === 'delete_comment') {
            $commentId = isset($body['comment_id'])
                ? (int)$body['comment_id']
                : (isset($body['id_komentar']) ? (int)$body['id_komentar'] : 0);
            if ($commentId <= 0) {
                Json::error('comment_id wajib diisi', 422);
            }
            $stmt = $pdo->prepare(
                'SELECT id, notice_id, user_id, comment, created_at
                 FROM notice_comments WHERE id = ? LIMIT 1'
            );
            $stmt->execute(array($commentId));
            $komentarRow = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$komentarRow) {
                Json::error('Komentar tidak ditemukan', 404);
            }
            if ((int)$komentarRow['user_id'] !== $userId) {
                Json::error('Hanya pemilik komentar yang dapat mengubah', 403);
            }
            if ($aksi === 'delete_comment') {
                $pdo->prepare('DELETE FROM notice_comments WHERE id = ?')
                    ->execute(array($commentId));
                $countStmt = $pdo->prepare(
                    'SELECT COUNT(*) FROM notice_comments WHERE notice_id = ?'
                );
                $countStmt->execute(array((int)$komentarRow['notice_id']));
                Json::ok('Komentar dihapus', array(
                    'comments_count' => (int)$countStmt->fetchColumn(),
                ));
            }
            $teks = isset($body['comment']) ? trim((string)$body['comment']) : '';
            if ($teks === '' || mb_strlen($teks) > 1000) {
                Json::error('Komentar wajib diisi (maksimal 1000 karakter)', 422);
            }
            $pdo->prepare('UPDATE notice_comments SET comment = ? WHERE id = ?')
                ->execute(array($teks, $commentId));
            Json::ok('Komentar diperbarui', array(
                'data' => array(
                    'id' => $commentId,
                    'user_id' => $userId,
                    'nama' => $namaPengguna,
                    'comment' => $teks,
                    'created_at' => (string)$komentarRow['created_at'],
                ),
            ));
        }

        $noticeId = isset($body['id'])
            ? (int)$body['id']
            : (isset($body['notice_id']) ? (int)$body['notice_id'] : 0);
        if (!$bisaAksesNotice($noticeId)) {
            Json::error('Pengumuman tidak ditemukan', 404);
        }

        if ($aksi === 'toggle_like' || $aksi === 'like' || $aksi === 'unlike') {
            $stmt = $pdo->prepare(
                'SELECT id FROM notice_likes WHERE notice_id = ? AND user_id = ? LIMIT 1'
            );
            $stmt->execute(array($noticeId, $userId));
            $existing = $stmt->fetchColumn();
            $liked = false;
            if ($existing) {
                $pdo->prepare('DELETE FROM notice_likes WHERE id = ?')
                    ->execute(array((int)$existing));
            } else {
                $pdo->prepare(
                    'INSERT INTO notice_likes (notice_id, user_id) VALUES (?, ?)'
                )->execute(array($noticeId, $userId));
                $liked = true;
            }
            $countStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM notice_likes WHERE notice_id = ?'
            );
            $countStmt->execute(array($noticeId));
            Json::ok($liked ? 'Disukai' : 'Batal suka', array(
                'liked' => $liked,
                'likes_count' => (int)$countStmt->fetchColumn(),
            ));
        }

        if ($aksi === 'comment') {
            try {
                $allowStmt = $pdo->prepare(
                    'SELECT allow_comments FROM notices WHERE id = ? LIMIT 1'
                );
                $allowStmt->execute(array($noticeId));
                $allowVal = $allowStmt->fetchColumn();
                if ($allowVal !== false && $allowVal !== null && (int)$allowVal === 0) {
                    Json::error('Komentar dinonaktifkan untuk pengumuman ini', 403);
                }
            } catch (PDOException $e) {
            }
            $komentar = isset($body['comment']) ? trim((string)$body['comment']) : '';
            if ($komentar === '' || mb_strlen($komentar) > 1000) {
                Json::error('Komentar wajib diisi (maksimal 1000 karakter)', 422);
            }
            $pdo->prepare(
                'INSERT INTO notice_comments (notice_id, user_id, comment) VALUES (?, ?, ?)'
            )->execute(array($noticeId, $userId, $komentar));
            $commentId = (int)$pdo->lastInsertId();
            $countStmt = $pdo->prepare(
                'SELECT COUNT(*) FROM notice_comments WHERE notice_id = ?'
            );
            $countStmt->execute(array($noticeId));
            Json::ok('Komentar terkirim', array(
                'data' => array(
                    'id' => $commentId,
                    'user_id' => $userId,
                    'nama' => $namaPengguna,
                    'comment' => $komentar,
                    'created_at' => date('Y-m-d H:i:s'),
                ),
                'comments_count' => (int)$countStmt->fetchColumn(),
            ));
        }

        Json::error('Aksi tidak dikenal', 400);
    }

    if ($method === 'GET' && $action === 'comments') {
        if (!$user || $userId <= 0) {
            Json::error('Silakan login terlebih dahulu', 401);
        }
        $noticeId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
        if (!$bisaAksesNotice($noticeId)) {
            Json::error('Pengumuman tidak ditemukan', 404);
        }
        $stmt = $pdo->prepare(
            'SELECT c.id, c.user_id, c.comment, c.created_at,
                    COALESCE(NULLIF(TRIM(CONCAT(e.first_name, " ", e.last_name)), ""), u.username, "Karyawan") AS nama
             FROM notice_comments c
             LEFT JOIN users u ON u.id = c.user_id
             LEFT JOIN employees e ON e.id = u.employee_id
             WHERE c.notice_id = ?
             ORDER BY c.id ASC
             LIMIT 500'
        );
        $stmt->execute(array($noticeId));
        Json::ok('OK', array('data' => $stmt->fetchAll(PDO::FETCH_ASSOC)));
    }

    $fields = 'n.id, n.subject AS title, n.description AS message, n.notice_date AS created_at,
                n.allow_comments,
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

    $likeCounts = array();
    $commentCounts = array();
    $likedByMe = array();
    if (!empty($noticeIds)) {
        $inPlaceholders = implode(',', array_fill(0, count($noticeIds), '?'));
        $s = $pdo->prepare(
            'SELECT notice_id, COUNT(*) AS total FROM notice_likes
             WHERE notice_id IN (' . $inPlaceholders . ') GROUP BY notice_id'
        );
        $s->execute($noticeIds);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $likeCounts[(int)$r['notice_id']] = (int)$r['total'];
        }
        $s = $pdo->prepare(
            'SELECT notice_id, COUNT(*) AS total FROM notice_comments
             WHERE notice_id IN (' . $inPlaceholders . ') GROUP BY notice_id'
        );
        $s->execute($noticeIds);
        foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $commentCounts[(int)$r['notice_id']] = (int)$r['total'];
        }
        if ($userId > 0) {
            $s = $pdo->prepare(
                'SELECT notice_id FROM notice_likes
                 WHERE user_id = ? AND notice_id IN (' . $inPlaceholders . ')'
            );
            $s->execute(array_merge(array($userId), $noticeIds));
            foreach ($s->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $likedByMe[(int)$r['notice_id']] = true;
            }
        }
    }

    $data = array();
    foreach ($rows as $row) {
        $row['target_type'] = isset($row['target_type']) ? (string)$row['target_type'] : 'all';
        $row['allow_comments'] = isset($row['allow_comments']) ? (int)$row['allow_comments'] : 1;
        $row['target_filter_summary'] = isset($row['target_filter_summary']) && $row['target_filter_summary'] !== null
            ? (string)$row['target_filter_summary']
            : null;
        $row['target_division_id'] = isset($row['target_division_id']) && $row['target_division_id'] !== null ? (int)$row['target_division_id'] : null;
        $row['target_division_name'] = isset($row['target_division_name']) && $row['target_division_name'] !== null ? (string)$row['target_division_name'] : null;
        if (isset($row['attachment']) && is_string($row['attachment']) && $row['attachment'] !== '') {
            $att = $row['attachment'];
            $decoded = json_decode($att, true);
            if (is_array($decoded)) {
                $isList = isset($decoded[0]) && is_array($decoded[0]);
                $items = $isList ? $decoded : array($decoded);
                $normalized = array();
                foreach ($items as $item) {
                    if (!is_array($item)) continue;
                    $url = isset($item['url']) ? trim((string)$item['url']) : '';
                    $path = isset($item['path']) ? trim((string)$item['path']) : '';
                    $hasSource = $url !== '' || $path !== '';
                    if (!$hasSource && isset($item['dataUrl']) && is_string($item['dataUrl'])
                        && strlen($item['dataUrl']) > 8 * 1024 * 1024) {
                        unset($item['dataUrl']);
                        $item['preview_unavailable'] = true;
                    }
                    $item['has_attachment'] = true;
                    $normalized[] = $item;
                }
                $row['attachment'] = json_encode(
                    $isList ? $normalized : (isset($normalized[0]) ? $normalized[0] : null),
                    JSON_UNESCAPED_UNICODE
                );
                $row['has_attachment'] = count($normalized) > 0;
            } else {
                $row['attachment'] = null;
                $row['has_attachment'] = true;
            }
        }
        $nid = (int)$row['id'];
        $row['likes_count'] = isset($likeCounts[$nid]) ? $likeCounts[$nid] : 0;
        $row['comments_count'] = isset($commentCounts[$nid]) ? $commentCounts[$nid] : 0;
        $row['liked_by_me'] = isset($likedByMe[$nid]);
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
        'message' => 'Gagal memuat pengumuman. Silakan coba lagi.'
    ));
    exit;
}
?>
