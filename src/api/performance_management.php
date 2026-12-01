<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';

$user = Auth::requireApi();
$companyKey = Auth::companyId() !== null ? (int)Auth::companyId() : 0;
$userId = (int)Auth::userId();
$employeeId = (int)($user['employee_id'] ?? 0);
$role = strtolower((string)Auth::role());
$isHr = Auth::isHr();
$isSuperAdmin = Auth::isSuperAdmin();
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function ensurePerformanceSubmissionsTable(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS performance_submissions (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            employee_id INT NOT NULL,
            company_id INT NULL,
            reviewer_id INT NULL,
            period VARCHAR(20) NOT NULL,
            score DECIMAL(3,2) NOT NULL,
            strengths TEXT NULL,
            areas_for_improvement TEXT NULL,
            goals_for_next_period TEXT NULL,
            attachment_name VARCHAR(255) NULL,
            attachment_path VARCHAR(255) NULL,
            attachment_mime VARCHAR(100) NULL,
            status VARCHAR(30) NOT NULL DEFAULT "submitted",
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY idx_performance_employee (employee_id),
            KEY idx_performance_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS performance_comments (
            id INT(11) NOT NULL AUTO_INCREMENT,
            company_id INT(11) NOT NULL,
            submission_id INT(11) NOT NULL,
            user_id INT(11) NOT NULL,
            comment TEXT NOT NULL,
            created_at DATETIME NULL,
            PRIMARY KEY (id),
            KEY idx_performance_comments_submission (submission_id),
            KEY idx_performance_comments_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
        error_log('[performance] Gagal membuat tabel: ' . $e->getMessage());
    }
}

ensurePerformanceSubmissionsTable($pdo);

function pmStoreAttachmentBytes($original, $bytes, $mimeHint = '')
{
    $original = basename((string)$original);
    $bytes = (string)$bytes;
    if ($original === '' || $bytes === '') {
        throw new InvalidArgumentException('Lampiran tidak valid', 422);
    }
    if (strlen($bytes) > 10 * 1024 * 1024) {
        throw new InvalidArgumentException('Lampiran terlalu besar (maksimal 10 MB)', 422);
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $allowed = array('pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx');
    if (!in_array($ext, $allowed, true)) {
        throw new InvalidArgumentException('Jenis lampiran tidak didukung', 422);
    }
    $dir = __DIR__ . '/../../uploads/performance';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('Folder lampiran performance tidak tersedia', 500);
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $original);
    if ($safeName === '' || $safeName === '.' || $safeName === '..') {
        $safeName = 'kinerja.' . $ext;
    }
    $storedName = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '_' . $safeName;
    $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
    if (@file_put_contents($destination, $bytes) === false) {
        throw new RuntimeException('Gagal menyimpan lampiran performance', 500);
    }
    $mime = trim((string)$mimeHint);
    if ($mime === '' || strpos($mime, '/') === false) {
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($destination) : '';
    }
    if ($mime === '' || $mime === 'application/octet-stream') {
        if ($ext === 'pdf') {
            $mime = 'application/pdf';
        } elseif ($ext === 'doc') {
            $mime = 'application/msword';
        } elseif ($ext === 'docx') {
            $mime = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        } elseif ($ext === 'xls') {
            $mime = 'application/vnd.ms-excel';
        } elseif ($ext === 'xlsx') {
            $mime = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        } else {
            $mime = 'image/' . $ext;
        }
    }
    return array(
        'name' => $original,
        'path' => 'performance/' . $storedName,
        'mime' => $mime
    );
}

function pmSaveAttachment(array $file)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($original === '' || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Lampiran tidak valid', 422);
    }
    if ((int)($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
    }
    $bytes = @file_get_contents($tmp);
    if ($bytes === false) {
        throw new RuntimeException('Gagal membaca lampiran', 500);
    }
    return pmStoreAttachmentBytes($original, $bytes, isset($file['type']) ? (string)$file['type'] : '');
}

function pmDecodeDataUrl($value, &$mime)
{
    $raw = trim((string)$value);
    $mime = '';
    $payload = $raw;
    if (strpos($raw, 'data:') === 0) {
        $pos = strpos($raw, ';base64,');
        if ($pos === false) {
            return null;
        }
        $header = substr($raw, 5, $pos - 5);
        if (strpos($header, '/') !== false) {
            $mime = $header;
        }
        $payload = substr($raw, $pos + 8);
    }
    $payload = preg_replace('/\s+/', '', $payload);
    if ($payload === '' || !preg_match('/^[A-Za-z0-9+\/=]+$/', $payload)) {
        return null;
    }
    $bytes = base64_decode($payload, true);
    return $bytes === false ? null : $bytes;
}

function pmNormalizeUpload(array $file)
{
    if (isset($file['name']) && is_array($file['name'])) {
        return array(
            'name' => isset($file['name'][0]) ? $file['name'][0] : '',
            'type' => isset($file['type'][0]) ? $file['type'][0] : '',
            'tmp_name' => isset($file['tmp_name'][0]) ? $file['tmp_name'][0] : '',
            'error' => isset($file['error'][0]) ? $file['error'][0] : UPLOAD_ERR_NO_FILE,
            'size' => isset($file['size'][0]) ? $file['size'][0] : 0
        );
    }
    return $file;
}

function pmResolveAttachment(array $body)
{
    foreach (array('attachment', 'file') as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = pmNormalizeUpload($_FILES[$key]);
        if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        return pmSaveAttachment($file);
    }

    foreach (array('attachment', 'file') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $name = isset($body[$key . '_name']) ? trim((string)$body[$key . '_name']) : '';
        $mime = '';
        $bytes = pmDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        if ($name === '') {
            $ext = pathinfo($body[$key . '_name'] ?? '', PATHINFO_EXTENSION);
            $name = $ext !== '' ? 'kinerja.' . $ext : 'kinerja.bin';
        }
        return pmStoreAttachmentBytes($name, $bytes, $mime);
    }

    if (isset($body['attachment_data']) && is_string($body['attachment_data']) && trim($body['attachment_data']) !== '') {
        $name = isset($body['attachment_name']) ? trim((string)$body['attachment_name']) : '';
        $mime = isset($body['attachment_mime']) ? trim((string)$body['attachment_mime']) : '';
        $bytes = pmDecodeDataUrl($body['attachment_data'], $mime);
        if ($bytes !== null) {
            if ($name === '') {
                $ext = pathinfo($body['attachment_name'] ?? '', PATHINFO_EXTENSION);
                $name = $ext !== '' ? 'kinerja.' . $ext : 'kinerja.bin';
            }
            return pmStoreAttachmentBytes($name, $bytes, $mime);
        }
    }

    return null;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $userRole = strtolower((string)Auth::role());
        $employeeIdFromAuth = (int)($user['employee_id'] ?? 0);

        $stmt = $pdo->prepare(
            'SELECT ps.*, e.full_name AS employee_name, e.nik, dg.title AS designation_title, u.username AS reviewer_username,
                    CONCAT_WS(" ", p.first_name, p.last_name) AS reviewer_full_name,
                    COALESCE(u2.username, p.username) AS approver_username
             FROM performance_submissions ps
             LEFT JOIN employees e ON e.id = ps.employee_id
             LEFT JOIN employee_designations dg ON dg.id = e.designation_id
             LEFT JOIN users u ON u.id = ps.reviewer_id
             LEFT JOIN employees pe ON pe.id = u.employee_id
             LEFT JOIN users p ON p.id = pe.user_id
             LEFT JOIN employees pe2 ON pe2.id = e.id
             LEFT JOIN users u2 ON u2.id = pe2.user_id
             WHERE ps.company_id = ?'
        );

        $scope = '';
        $status = isset($_GET['status']) ? trim((string)$_GET['status']) : '';
        $scopeParam = isset($_GET['scope']) ? trim((string)$_GET['scope']) : '';

        if (!$isSuperAdmin) {
            if ($companyKey !== null) {
                $stmt->execute(array($companyKey));
            } else {
                $stmt->execute(array(null));
            }
        } else {
            if ($companyKey !== null) {
                $stmt->execute(array($companyKey));
            } else {
                $stmt->execute(array(null));
            }
        }

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Apply filters
        $validStatuses = array('submitted', 'on_reviewed', 'feedback', 'need_revise', 'revised', 'need_action', 'approved', 'rejected', 'completed', 'not_completed');
        if ($status !== '' && in_array($status, $validStatuses, true)) {
            $rows = array_filter($rows, function ($row) use ($status) {
                return (string)($row['status'] ?? '') === $status;
            });
        }

        if ($scopeParam === 'mine' && !$isSuperAdmin) {
            $rows = array_filter($rows, function ($row) use ($employeeIdFromAuth) {
                return (int)($row['employee_id'] ?? 0) === $employeeIdFromAuth;
            });
        } elseif ($scopeParam === 'approval' && !$isSuperAdmin && !$isHr) {
            $rows = array_filter($rows, function ($row) use ($employeeIdFromAuth) {
                return (int)($row['reviewer_id'] ?? 0) === $employeeIdFromAuth
                    || (int)($row['employee_id'] ?? 0) === $employeeIdFromAuth;
            });
        }

        // Format data
        $data = array();
        foreach ($rows as $row) {
            $row['file_url'] = '../../' . ltrim(str_replace('\\', '/', $row['attachment_path'] ?? ''), '/');
            $row['reviewer_name'] = $row['reviewer_full_name'] !== ''
                ? $row['reviewer_full_name']
                : ($row['reviewer_username'] !== '' ? $row['reviewer_username'] : 'HR');
            $row['employee_name'] = $row['employee_name'] !== ''
                ? $row['employee_name']
                : 'Karyawan';
            
            // Determine if current user can review (only SLT aktif)
            $isSltActive = false;
            if ($role === 'leader') {
                $isSltActive = true;
            }
            if (!$isSltActive) {
                $stmt = $pdo->prepare(
                    'SELECT 1 FROM leave_leaders ll
                     JOIN users u ON u.id = ll.user_id
                     WHERE COALESCE(ll.employee_id, u.employee_id) = ?
                     AND u.is_active = 1 AND u.company_id = ? LIMIT 1'
                );
                $stmt->execute(array($employeeIdFromAuth, $companyKey));
                if ($stmt->fetchColumn()) {
                    $isSltActive = true;
                }
            }
            $row['can_review'] = $isSltActive;
            
            // Ambil komentar untuk pengajuan ini
            $comments = array();
            $commentStmt = $pdo->prepare(
                'SELECT pc.id, pc.comment, pc.created_at, u.username, e.full_name,
                        COALESCE(u.role, e.role) AS role_label
                 FROM performance_comments pc
                 LEFT JOIN users u ON pc.user_id = u.id
                 LEFT JOIN employees e ON e.id = u.employee_id
                 WHERE pc.submission_id = ?
                 ORDER BY pc.created_at ASC'
            );
            $commentStmt->execute(array($row['id']));
            while ($c = $commentStmt->fetch(PDO::FETCH_ASSOC)) {
                $comments[] = array(
                    'id' => $c['id'],
                    'author_name' => ($c['full_name'] !== '' ? $c['full_name'] : ($c['username'] !== '' ? $c['username'] : 'Anonim')),
                    'role_label' => $c['role_label'] !== '' ? $c['role_label'] : 'SLT',
                    'comment' => $c['comment'],
                    'created_at' => $c['created_at']
                );
            }
            $row['comments'] = $comments;
            
            $data[] = $row;
        }

        Json::ok('OK', array('data' => $data));
    } catch (PDOException $e) {
        Json::error('Gagal memuat performance management', 500);
    }
}

$body = Json::readRequest();
$action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';

try {
    if ($action === 'create') {
        $approverUserId = isset($body['approver_user_id']) ? (int)$body['approver_user_id'] : 0;
        $periodLabel = isset($body['period_label']) ? trim((string)$body['period_label']) : '';
        $title = isset($body['title']) ? trim((string)$body['title']) : '';
        $description = isset($body['description']) ? trim((string)$body['description']) : '';
        $attachment = pmResolveAttachment($body);

        if ($approverUserId <= 0) {
            Json::error('approver_user_id wajib diisi', 422);
        }
        if ($periodLabel === '') {
            Json::error('period_label wajib diisi', 422);
        }
        if ($title === '') {
            Json::error('Title wajib diisi', 422);
        }
        if ($attachment === null) {
            Json::error('Lampiran kinerja wajib diisi', 422);
        }

        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO performance_submissions
             (employee_id, company_id, reviewer_id, period, score, strengths, areas_for_improvement, goals_for_next_period, attachment_name, attachment_path, attachment_mime, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", NOW(), NOW())'
        );
        $stmt->execute(array(
            $employeeId,
            $companyKey,
            $approverUserId,
            $periodLabel,
            isset($body['score']) ? (float)$body['score'] : 0.00,
            isset($body['strengths']) ? trim((string)$body['strengths']) : null,
            isset($body['areas_for_improvement']) ? trim((string)$body['areas_for_improvement']) : null,
            isset($body['goals_for_next_period']) ? trim((string)$body['goals_for_next_period']) : null,
            $attachment['name'],
            $attachment['path'],
            $attachment['mime']
        ));
        $submissionId = (int)$pdo->lastInsertId();

        // Kirim notifikasi ke approver dan HR
        $notifMsg = 'Permohonan performance baru dari ' . $title . ' pada periode ' . $periodLabel;

        // Notifikasi ke approver
        $notifStmt = $pdo->prepare(
            'INSERT INTO notifications (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
             VALUES (?, ?, ?, ?, "performance", "performance_submission", ?)'
        );
        $notifStmt->execute(array($companyKey, $approverUserId, 'Performance Baru', $notifMsg, (int)$submissionId));

        // Notifikasi ke HR perusahaan
        $hrStmt = $pdo->prepare('SELECT id FROM users WHERE role = "hr" AND is_active = 1 AND company_id = ?');
        $hrStmt->execute(array($companyKey));
        foreach ($hrStmt->fetchAll(PDO::FETCH_ASSOC) as $hrRow) {
            $notifStmt->execute(array($companyKey, (int)$hrRow['id'], 'Performance Baru', $notifMsg, (int)$submissionId));
        }

        $pdo->commit();

        Json::ok('Permohonan performance berhasil dibuat', array('data' => array(
            'submission_id' => $submissionId,
            'employee_id' => $employeeId,
            'approver_user_id' => $approverUserId,
            'period' => $periodLabel,
            'title' => $title,
            'file_path' => $attachment['path'],
            'file_url' => '../../' . ltrim(str_replace('\\', '/', $attachment['path']), '/'),
            'status' => 'submitted'
        )));
    }

    if ($action === 'resubmit') {
        $submissionId = isset($body['id']) ? (int)$body['id'] : 0;
        $newAttachment = pmResolveAttachment($body);
        $newDescription = isset($body['description']) ? trim((string)$body['description']) : '';

        if ($submissionId <= 0) {
            Json::error('id wajib diisi', 422);
        }

        // Cek kepemilikan dan status
        $check = $pdo->prepare('SELECT employee_id, status, attachment_path FROM performance_submissions WHERE id = ? AND company_id = ? LIMIT 1');
        $check->execute(array($submissionId, $companyKey));
        $submission = $check->fetch(PDO::FETCH_ASSOC);

        if (!$submission) {
            Json::error('Pengajuan performance tidak ditemukan', 404);
        }
        if ((int)($submission['employee_id'] ?? 0) !== $employeeId) {
            Json::error('Anda hanya boleh meresubmit pengajuan milik sendiri', 403);
        }
        $currentStatus = (string)($submission['status'] ?? '');
        $resubmitAllowedStatuses = array('feedback', 'need_revise', 'need_action', 'rejected');
        if (!in_array($currentStatus, $resubmitAllowedStatuses, true)) {
            Json::error('Hanya pengajuan dengan status "' . implode(', ', $resubmitAllowedStatuses) . '" yang dapat diresubmit', 422);
        }

        $pdo->beginTransaction();

        // Update file jika ada yang baru
        if ($newAttachment !== null) {
            // Hapus file lama jika ada
            if ($submission['attachment_path'] && file_exists(__DIR__ . '/../../' . ltrim($submission['attachment_path'], '/'))) {
                @unlink(__DIR__ . '/../../' . ltrim($submission['attachment_path'], '/'));
            }
            $updateFields = array('attachment_name = ?', 'attachment_path = ?', 'attachment_mime = ?', 'updated_at = NOW()');
            $updateParams = array($newAttachment['name'], $newAttachment['path'], $newAttachment['mime']);
            $updateSql = 'UPDATE performance_submissions SET ' . implode(', ', $updateFields) . ' WHERE id = ?';
            $updateParams[] = $submissionId;
            $pdo->prepare($updateSql)->execute($updateParams);
            
            // Otomatub ubah status menjadi 'revised'
            $pdo->prepare('UPDATE performance_submissions SET status = "revised", updated_at = NOW() WHERE id = ?')->execute(array($submissionId));
        } elseif ($newDescription !== '') {
            $pdo->prepare('UPDATE performance_submissions SET description = ?, updated_at = NOW() WHERE id = ?')->execute(array($newDescription, $submissionId));
            // Jika deskripsi diisi tetapi file tidak diubah, tetap simpan status lama
        }

        // Jika status sebelumnya adalah feedback/need_revise/need_action/rejected, ubah jadi revised
        if ($currentStatus !== 'revised') {
            $pdo->prepare('UPDATE performance_submissions SET status = "revised", updated_at = NOW() WHERE id = ?')->execute(array($submissionId));
        }

        $pdo->commit();

        // Kirim notifikasi ke SLT tujuan bahwa ada revisi baru
        $notifMsg = 'Pengajuan performance telah direvisi oleh karyawan. ID: ' . $submissionId;
        $notifStmt = $pdo->prepare(
            'INSERT INTO notifications (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
             VALUES (?, ?, ?, ?, "performance", "performance_submission", ?)'
        );
        // Cari SLT untuk perusahaan ini
        $sltStmt = $pdo->prepare(
            'SELECT u.id FROM users u
             JOIN leave_leaders ll ON ll.user_id = u.id
             WHERE u.is_active = 1 AND u.company_id = ? AND ll.employee_id = ?
             LIMIT 1'
        );
        $sltStmt->execute(array($companyKey, $submission['employee_id'] ?? 0));
        $sltRow = $sltStmt->fetch(PDO::FETCH_ASSOC);
        if ($sltRow) {
            $notifStmt->execute(array($companyKey, (int)$sltRow['id'], 'Revisi Performance', $notifMsg, (int)$submissionId));
        } else {
            // Fallback: kirim ke HR
            $hrStmt = $pdo->prepare('SELECT id FROM users WHERE role = "hr" AND is_active = 1 AND company_id = ?');
            $hrStmt->execute(array($companyKey));
            foreach ($hrStmt->fetchAll(PDO::FETCH_ASSOC) as $hrRow) {
                $notifStmt->execute(array($companyKey, (int)$hrRow['id'], 'Revisi Performance', $notifMsg, (int)$submissionId));
            }
        }

        Json::ok('Pengajuan performance berhasil diresubmit', array('data' => array(
            'submission_id' => $submissionId,
            'status' => 'revised'
        )));
    }

if ($action === 'review') {
        $submissionId = isset($body['id']) ? (int)$body['id'] : 0;
        $status = trim((string)$body['status']);
        $reviewerNotes = trim((string)$body['reviewer_notes']);

        if ($submissionId <= 0) {
            Json::error('id wajib diisi', 422);
        }

        // Cek apakah user adalah SLT aktif (hanya SLT yang boleh review dan comment)
        $isSltActive = false;
        // Cek berdasarkan role leader
        if ($role === 'leader') {
            $isSltActive = true;
        }
        // Cek berdasarkan leave_leaders table berdasarkan employee_id atau user_id
        if (!$isSltActive) {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM leave_leaders ll
                 JOIN users u ON u.id = ll.user_id
                 WHERE COALESCE(ll.employee_id, u.employee_id) = ?
                 AND u.is_active = 1 AND u.company_id = ? LIMIT 1'
            );
            $stmt->execute(array($employeeId, $companyKey));
            if ($stmt->fetchColumn()) {
                $isSltActive = true;
            }
        }

        if (!$isSltActive) {
            Json::error('Hanya SLT yang dapat meninjau atau menyetujui Performance Management', 403);
        }

// Validasi status review harus termasuk dalam 10 daftar status resmi
        if (!in_array($status, $validStatuses, true)) {
            Json::error('status harus ' . implode(', ', $validStatuses), 422);
        }

        // Wajibkan reviewer_notes jika SLT memilih status 'feedback', 'need_revise', 'need_action', 'rejected', atau 'not_completed'
        $notesRequiredStatuses = array('feedback', 'need_revise', 'need_action', 'rejected', 'not_completed');
        if (in_array($status, $notesRequiredStatuses, true) && $reviewerNotes === '') {
            Json::error('reviewer_notes wajib diisi ketika status "' . $status . '"', 422);
        }

        // Cek kepemilikan pengajuan
        $check = $pdo->prepare('SELECT employee_id, reviewer_id, status FROM performance_submissions WHERE id = ? AND company_id = ? LIMIT 1');
        $check->execute(array($submissionId, $companyKey));
        $submission = $check->fetch(PDO::FETCH_ASSOC);

        if (!$submission) {
            Json::error('Pengajuan performance tidak ditemukan', 404);
        }

        $pdo->beginTransaction();

        $updateFields = array('status = ?', 'reviewer_user_id = ?', 'reviewed_at = NOW()');
        $updateParams = array($status, $userId);

        if ($reviewerNotes !== '') {
            $updateFields[] = 'reviewer_notes = ?';
            $updateParams[] = $reviewerNotes;

            // Sinkronkan ke tabel performance_comments
            $pdo->prepare(
                'INSERT INTO performance_comments (company_id, submission_id, user_id, comment, created_at)
                 VALUES (?, ?, ?, ?, NOW())'
            )->execute(array($companyKey, $submissionId, $userId, $reviewerNotes));
        }

        $updateSql = 'UPDATE performance_submissions SET ' . implode(', ', $updateFields) . ' WHERE id = ?';
        $updateParams[] = $submissionId;
        $pdo->prepare($updateSql)->execute($updateParams);

        $pdo->commit();

        // Kirim notifikasi ke karyawan pengaju
        $notifMsg = 'Hasil review pengajuan performance: ' . $status;
        if ($reviewerNotes !== '') {
            $notifMsg .= ' - ' . $reviewerNotes;
        }
        $notifStmt = $pdo->prepare(
            'INSERT INTO notifications (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
             VALUES (?, ?, ?, ?, "performance", "performance_submission", ?)'
        );
        $notifStmt->execute(array($companyKey, $submission['employee_id'] ?? 0, 'Review Performance', $notifMsg, (int)$submissionId));

        Json::ok('Review berhasil disimpan', array('data' => array(
            'submission_id' => $submissionId,
            'status' => $status
        )));
    }

    if ($action === 'comment') {
        // Cek apakah user adalah SLT aktif
        $isSltActive = false;
        // Cek berdasarkan role leader
        if ($role === 'leader') {
            $isSltActive = true;
        }
        // Cek berdasarkan leave_leaders table berdasarkan employee_id atau user_id
        if (!$isSltActive) {
            $stmt = $pdo->prepare(
                'SELECT 1 FROM leave_leaders ll
                 JOIN users u ON u.id = ll.user_id
                 WHERE COALESCE(ll.employee_id, u.employee_id) = ?
                 AND u.is_active = 1 AND u.company_id = ? LIMIT 1'
            );
            $stmt->execute(array($employeeId, $companyKey));
            if ($stmt->fetchColumn()) {
                $isSltActive = true;
            }
        }

        if (!$isSltActive) {
            Json::error('Hanya SLT yang dapat menambahkan komentar', 403);
        }

        $submissionId = isset($body['submission_id']) ? (int)$body['submission_id'] : 0;
        $comment = isset($body['comment']) ? trim((string)$body['comment']) : '';

        if ($submissionId <= 0) {
            Json::error('submission_id wajib diisi', 422);
        }
        if ($comment === '') {
            Json::error('Comment wajib diisi', 422);
        }

        // Validasi bahwa pengajuan ada pada company_id
        $check = $pdo->prepare('SELECT id, employee_id FROM performance_submissions WHERE id = ? AND company_id = ? LIMIT 1');
        $check->execute(array($submissionId, $companyKey));
        $checkSub = $check->fetch(PDO::FETCH_ASSOC);

        if (!$checkSub) {
            Json::error('Pengajuan performance tidak ditemukan', 404);
        }

        // Simpan komentar ke tabel performance_comments
        $pdo->beginTransaction();
        $commentStmt = $pdo->prepare(
            'INSERT INTO performance_comments (company_id, submission_id, user_id, comment, created_at)
             VALUES (?, ?, ?, ?, NOW())'
        );
        $commentStmt->execute(array($companyKey, $submissionId, $userId, $comment));

        // Kirim notifikasi ke karyawan pengaju
        $notifMsg = 'SLT memberikan komentar baru pada pengajuan performance';
        $notifStmt = $pdo->prepare(
            'INSERT INTO notifications (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
             VALUES (?, ?, ?, ?, "performance", "performance_comment", ?)'
        );
        $notifStmt->execute(array($companyKey, $checkSub['employee_id'], 'Komentar SLT', $notifMsg, (int)$submissionId));

        $pdo->commit();

        Json::ok('Komentar berhasil ditambahkan', array('data' => array(
            'submission_id' => $submissionId,
            'comment' => $comment,
            'created_at' => date('Y-m-d H:i:s')
        )));
    }

    Json::error('Aksi tidak dikenal', 400);
} catch (InvalidArgumentException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), 500);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error('Gagal memproses performance management', 500);
}