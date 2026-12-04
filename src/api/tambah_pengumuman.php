<?php

require_once __DIR__ . '/../common/DBConnection.php';
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/Config.php';

// Hanya HR yang boleh membuat pengumuman. Identitas berasal dari token/session,
// bukan dari payload request.
$user = Auth::requireApi();
$isSuperAdmin = Auth::isSuperAdmin();
$companyId = $isSuperAdmin ? null : Auth::companyId();
if (!$isSuperAdmin && !Auth::isHr()) {
    Json::error('Anda tidak memiliki izin membuat pengumuman', 403);
}

$data = Json::readRequest();

$title = isset($data['title']) ? trim((string)$data['title']) : '';
$message = isset($data['message']) ? trim((string)$data['message']) : '';

if ($title === '' || $message === '') {
    Json::error('Judul dan pesan tidak boleh kosong', 400);
}

function simpanLampiranUpload($file, $companyId)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    $err = isset($file['error']) ? (int)$file['error'] : UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_NO_FILE) {
        return null;
    }
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
        return array('ok' => false, 'message' => 'Ukuran file melebihi batas server');
    }
    if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
        return array('ok' => false, 'message' => 'Gagal mengunggah lampiran');
    }
    $size = isset($file['size']) ? (int)$file['size'] : @filesize($tmp);
    if ($size <= 0) {
        return array('ok' => false, 'message' => 'Lampiran tidak valid');
    }
    if ($size > 100 * 1024 * 1024) {
        return array('ok' => false, 'message' => 'Ukuran file melebihi batas (maksimal 100 MB)');
    }

    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $mimeMap = array(
        'pdf' => 'application/pdf', 'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
        'webp' => 'image/webp', 'gif' => 'image/gif', 'bmp' => 'image/bmp',
        'heic' => 'image/heic', 'txt' => 'text/plain', 'csv' => 'text/csv',
        'rtf' => 'application/rtf', 'json' => 'application/json', 'xml' => 'application/xml',
        'mp4' => 'video/mp4', 'm4v' => 'video/x-m4v', 'mov' => 'video/quicktime',
        'webm' => 'video/webm', 'mkv' => 'video/x-matroska',
        'avi' => 'video/x-msvideo', '3gp' => 'video/3gpp',
        'zip' => 'application/zip', 'rar' => 'application/vnd.rar',
        '7z' => 'application/x-7z-compressed',
    );
    $mime = isset($mimeMap[$ext]) ? $mimeMap[$ext] : 'application/octet-stream';

    $baseDir = realpath(__DIR__ . '/../../');
    if ($baseDir === false) $baseDir = dirname(dirname(__DIR__));
    $dir = $baseDir . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'pengumuman';
    $permissionDenied = false;
    if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
    if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
    if (!is_dir($dir)) {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hris_pengumuman';
        @mkdir($dir, 0777, true);
    }
    if (!is_dir($dir)) {
        return array('ok' => false, 'message' => 'Folder lampiran tidak tersedia: ' . $dir);
    }
    @chmod($dir, 0775);
    clearstatcache(true, $dir);
    if (!is_writable($dir)) { $permissionDenied = true; }
    $safeBase = preg_replace('/[^A-Za-z0-9_-]/', '_', pathinfo($original, PATHINFO_FILENAME));
    $safeBase = trim($safeBase, '_');
    if ($safeBase === '') $safeBase = 'lampiran';
    $namaFile = date('Ymd_His') . '_' . bin2hex(random_bytes(4)) . '_' . substr($safeBase, 0, 60) . '.' . $ext;
    $dest = $dir . DIRECTORY_SEPARATOR . $namaFile;
    $moved = false;
    if (!$permissionDenied) {
        $moved = @move_uploaded_file($tmp, $dest);
        if (!$moved) {
            $data = @file_get_contents($tmp);
            $moved = ($data !== false && @file_put_contents($dest, $data) !== false);
        }
    }
    if (!$moved) {
        $data = @file_get_contents($tmp);
        if ($data === false) {
            return array('ok' => false, 'message' => 'Gagal membaca lampiran');
        }
        $value = json_encode(array(
            'dataUrl' => 'data:' . $mime . ';base64,' . base64_encode($data),
            'namaFile' => $original,
            'mime' => $mime,
        ));
        return array('ok' => true, 'value' => $value);
    }
    @chmod($dest, 0644);
    $pathRelatif = 'uploads/pengumuman/' . $namaFile;
    $value = json_encode(array(
        'url' => '../../' . $pathRelatif,
        'path' => $pathRelatif,
        'namaFile' => $original,
        'mime' => $mime,
    ));
    return array('ok' => true, 'value' => $value);
}

// Lampiran: dukung multipart/base64 tunggal (lama) dan multi-attachment (baru).
$attachment = '';
try {
    $attachments = array();
    $uploadFieldKeys = array('file', 'attachment', 'lampiran', 'dokumen', 'photo', 'image', 'attachments', 'files');
    foreach ($uploadFieldKeys as $ufk) {
        if (!isset($_FILES[$ufk])) continue;
        $f = $_FILES[$ufk];
        if (is_array($f['name'])) {
            $count = count($f['name']);
            for ($i = 0; $i < $count; $i++) {
                $one = array(
                    'name' => $f['name'][$i],
                    'type' => isset($f['type'][$i]) ? $f['type'][$i] : '',
                    'tmp_name' => $f['tmp_name'][$i],
                    'error' => $f['error'][$i],
                    'size' => $f['size'][$i],
                );
                if ((int)$one['error'] === UPLOAD_ERR_NO_FILE) continue;
                $upload = simpanLampiranUpload($one, $companyId);
                if ($upload === null) continue;
                if (!$upload['ok']) Json::error($upload['message'], 422);
                $attachments[] = $upload['value'];
            }
        } else {
            $upload = simpanLampiranUpload($f, $companyId);
            if ($upload !== null) {
                if (!$upload['ok']) Json::error($upload['message'], 422);
                $attachments[] = $upload['value'];
            }
        }
        if (!empty($attachments)) break;
    }

    if (empty($attachments)) {
        $rawAtt = null;
        if (isset($data['attachments'])) $rawAtt = $data['attachments'];
        elseif (isset($data['attachment'])) $rawAtt = $data['attachment'];
        if ($rawAtt !== null && $rawAtt !== '' && $rawAtt !== '[]') {
            $items = array();
            if (is_array($rawAtt)) {
                $items = $rawAtt;
            } elseif (is_string($rawAtt)) {
                $trimmed = trim($rawAtt);
                $decoded = json_decode($trimmed, true);
                if (is_array($decoded)) {
                    $items = (isset($decoded[0]) && is_array($decoded[0])) ? $decoded : array($decoded);
                } elseif ($trimmed !== '') {
                    $items = array($trimmed);
                }
            }
            foreach ($items as $it) {
                if ($it === null || $it === '') continue;
                $val = is_string($it) ? $it : json_encode($it);
                $check = validateAttachment($val);
                if (!$check['ok']) Json::error($check['message'], 422);
                $attachments[] = $check['value'];
            }
        }
    }

    $attachments = hrisDedupAttachmentValues($attachments);
    if (count($attachments) === 1) {
        $attachment = $attachments[0];
    } elseif (count($attachments) > 1) {
        $attachment = json_encode(array_map(function ($v) {
            $d = json_decode($v, true);
            return is_array($d) ? $d : $v;
        }, $attachments));
    }
} catch (Throwable $e) {
    Json::error('Lampiran tidak valid: ' . $e->getMessage(), 422);
}

function tambahPengumumanParseRecipientIds(array $data)
{
    $rawRecipients = null;
    foreach (array('recipient_employee_ids', 'employee_ids', 'target_employee_ids') as $key) {
        if (array_key_exists($key, $data)) {
            $rawRecipients = $data[$key];
            break;
        }
    }
    if ($rawRecipients === null) {
        return array();
    }
    if (is_string($rawRecipients)) {
        $trimmed = trim($rawRecipients);
        if ($trimmed === '') {
            return array();
        }
        $decoded = json_decode($trimmed, true);
        if (is_array($decoded)) {
            $rawRecipients = $decoded;
        } elseif (strpos($trimmed, ',') !== false) {
            $rawRecipients = explode(',', $trimmed);
        } else {
            $rawRecipients = array($trimmed);
        }
    }
    if (!is_array($rawRecipients)) {
        $rawRecipients = array($rawRecipients);
    }
    $ids = array();
    foreach ($rawRecipients as $rawRecipient) {
        if (is_array($rawRecipient) && isset($rawRecipient['employee_id'])) {
            $rawRecipient = $rawRecipient['employee_id'];
        }
        if ($rawRecipient === null || trim((string)$rawRecipient) === '') {
            continue;
        }
        if (is_int($rawRecipient) || (is_string($rawRecipient) && ctype_digit($rawRecipient))) {
            $id = (int)$rawRecipient;
        } elseif (is_numeric($rawRecipient) && (int)$rawRecipient == $rawRecipient && (int)$rawRecipient > 0) {
            $id = (int)$rawRecipient;
        } else {
            Json::error('recipient_employee_ids hanya boleh berupa id karyawan', 422);
        }
        if ($id > 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    return $ids;
}

// Target penerima wajib: semua, division, atau pilihan karyawan per perusahaan.
$targetType = isset($data['target_type']) ? strtolower(trim((string)$data['target_type'])) : '';
$recipientEmployeeIds = tambahPengumumanParseRecipientIds($data);
$targetDivisionId = 0;
foreach (array('target_division_id', 'division_id') as $divKey) {
    if (isset($data[$divKey]) && trim((string)$data[$divKey]) !== '') {
        $targetDivisionId = (int)$data[$divKey];
        break;
    }
}
if ($targetType === '' && !empty($recipientEmployeeIds)) {
    $targetType = 'selected';
}
if ($targetType === '' && $targetDivisionId > 0) {
    $targetType = 'division';
}
if ($targetType === '') {
    Json::error('target_type wajib diisi (all, division, atau selected)', 422);
}
if (!in_array($targetType, array('all', 'division', 'selected'), true)) {
    Json::error('target_type harus all, division, atau selected', 422);
}
if ($targetType === 'selected') {
    if (empty($recipientEmployeeIds)) {
        Json::error('Pilih minimal 1 karyawan penerima pengumuman', 422);
    }
    $targetDivisionId = 0;
} elseif ($targetType === 'division') {
    if ($targetDivisionId <= 0) {
        Json::error('target_division_id wajib diisi untuk target division', 422);
    }
    $recipientEmployeeIds = array();
} else {
    $recipientEmployeeIds = array();
    $targetDivisionId = 0;
}
$targetFilterSummary = array(
    'target_type' => $targetType,
    'recipient_employee_ids' => $recipientEmployeeIds,
    'target_division_id' => $targetDivisionId > 0 ? $targetDivisionId : null
);
$targetFilterJson = json_encode($targetFilterSummary);

try {
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $now = Config::companyNow();
    $tanggal = $now->format('Y-m-d');
    $waktu = $now->format('H:i:s');
    $insertBy = mb_substr((string)$user['username'], 0, 30);

    $hasNumber = false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM notices LIKE 'announcement_number'");
        $hasNumber = $col && $col->fetch() !== false;
        if (!$hasNumber) {
            $pdo->exec("ALTER TABLE notices ADD COLUMN announcement_number VARCHAR(60) NULL AFTER id");
            $hasNumber = true;
        }
    } catch (PDOException $e) {
        $hasNumber = false;
    }

    $hasAttachment = false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM notices LIKE 'attachment'");
        $hasAttachment = $col && $col->fetch() !== false;
        if (!$hasAttachment) {
            $pdo->exec("ALTER TABLE notices ADD COLUMN attachment LONGTEXT NULL");
            $hasAttachment = true;
        }
    } catch (PDOException $e) {
        $hasAttachment = false;
    }

    $columns = 'subject, description, notice_date, notice_time, status, insert_by, insert_date, update_by, update_date';
    $values = array($title, $message, $tanggal, $waktu, $insertBy, $insertBy);
    $placeholders = '?, ?, ?, ?, 1, ?, NOW(), ?, NOW()';
    if ($hasAttachment) {
        $columns .= ', attachment';
        $placeholders .= ', ?';
        $values[] = $attachment;
    }
    // Super Admin membuat pengumuman global (company_id = NULL).
    $companyId = $isSuperAdmin ? null : Auth::companyId();
    if ($companyId !== null) {
        $columns .= ', company_id';
        $placeholders .= ', ?';
        $values[] = (int)$companyId;
    }
    if ($hasNumber) {
        $manualNumber = isset($data['announcement_number']) ? trim((string)$data['announcement_number']) : '';
        $announcementNumber = $manualNumber !== ''
            ? mb_substr($manualNumber, 0, 60)
            : generateAnnouncementNumber($pdo, $companyId, $now);
        $columns .= ', announcement_number';
        $placeholders .= ', ?';
        $values[] = $announcementNumber;
    }
    $hasTarget = false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM notices LIKE 'target_type'");
        $rowCol = $col ? $col->fetch(PDO::FETCH_ASSOC) : false;
        $hasTarget = $rowCol !== false;
        if (!$hasTarget) {
            $pdo->exec("ALTER TABLE notices ADD COLUMN target_type VARCHAR(30) NOT NULL DEFAULT 'all'");
            $hasTarget = true;
        }
    } catch (PDOException $e) {
        $hasTarget = false;
    }
    $hasTargetDivision = false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM notices LIKE 'target_division_id'");
        $hasTargetDivision = $col && $col->fetch() !== false;
        if (!$hasTargetDivision) {
            $pdo->exec("ALTER TABLE notices ADD COLUMN target_division_id INT(11) NULL DEFAULT NULL");
            $hasTargetDivision = true;
        }
    } catch (PDOException $e) {
        $hasTargetDivision = false;
    }
    $hasSummary = false;
    try {
        $col = $pdo->query("SHOW COLUMNS FROM notices LIKE 'target_filter_summary'");
        $hasSummary = $col && $col->fetch() !== false;
        if (!$hasSummary) {
            $pdo->exec("ALTER TABLE notices ADD COLUMN target_filter_summary TEXT NULL");
            $hasSummary = true;
        }
    } catch (PDOException $e) {
        $hasSummary = false;
    }
    if ($targetType === 'division') {
        $divSql = 'SELECT id FROM divisions WHERE id = ? AND status = 1';
        $divParams = array($targetDivisionId);
        if ($companyId !== null) {
            $divSql .= ' AND company_id = ?';
            $divParams[] = (int)$companyId;
        }
        $divStmt = $pdo->prepare($divSql . ' LIMIT 1');
        $divStmt->execute($divParams);
        if (!$divStmt->fetch()) {
            Json::error('Divisi target tidak ditemukan', 422);
        }
    }
    if ($hasTarget) {
        $columns .= ', target_type';
        $placeholders .= ', ?';
        $values[] = $targetType;
    }
    if ($hasTargetDivision) {
        $columns .= ', target_division_id';
        $placeholders .= ', ?';
        $values[] = $targetType === 'division' ? $targetDivisionId : null;
    }
    if ($hasSummary) {
        $columns .= ', target_filter_summary';
        $placeholders .= ', ?';
        $values[] = $targetFilterJson;
    }
    $stmt = $pdo->prepare('INSERT INTO notices (' . $columns . ') VALUES (' . $placeholders . ')');
    $stmt->execute($values);
    $noticeId = (int)$pdo->lastInsertId();

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS notice_targets (
            id INT(11) NOT NULL AUTO_INCREMENT,
            notice_id INT(11) NOT NULL,
            employee_id INT(11) NOT NULL,
            user_id INT(11) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_notice_target_emp (notice_id, employee_id),
            KEY idx_notice_targets_emp (employee_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->prepare('DELETE FROM notice_targets WHERE notice_id = ?')->execute(array($noticeId));
        if ($targetType === 'selected') {
            $insertedRecipientIds = array();
            foreach ($recipientEmployeeIds as $targetEmployeeId) {
                $targetStmt = $pdo->prepare('SELECT id FROM employees WHERE id = ? AND company_id = ? AND status = 1 LIMIT 1');
                $targetStmt->execute(array($targetEmployeeId, (int)$companyId));
                if (!$targetStmt->fetch()) {
                    continue;
                }
                $targetUserStmt = $pdo->prepare('SELECT id FROM users WHERE employee_id = ? AND is_active = 1 ORDER BY id LIMIT 1');
                $targetUserStmt->execute(array($targetEmployeeId));
                $targetUser = $targetUserStmt->fetch(PDO::FETCH_ASSOC);
                $targetUserId = $targetUser ? (int)$targetUser['id'] : null;
                $pdo->prepare('INSERT INTO notice_targets (notice_id, employee_id, user_id) VALUES (?, ?, ?)')->execute(
                    array($noticeId, $targetEmployeeId, $targetUserId)
                );
                $insertedRecipientIds[] = $targetEmployeeId;
            }
            $recipientEmployeeIds = $insertedRecipientIds;
            if (empty($recipientEmployeeIds)) {
                $pdo->prepare('DELETE FROM notices WHERE id = ?')->execute(array($noticeId));
                Json::error('Pilih minimal 1 karyawan penerima pengumuman', 422);
            }
            $targetFilterSummary = array(
                'target_type' => 'selected',
                'recipient_employee_ids' => $recipientEmployeeIds
            );
            $targetFilterJson = json_encode($targetFilterSummary);
            $pdo->prepare('UPDATE notices SET target_type = ?, target_filter_summary = ? WHERE id = ?')
                ->execute(array('selected', $targetFilterJson, $noticeId));
        } else {
            $recipientEmployeeIds = array();
        }
    } catch (JsonException $e) {
        throw $e;
    } catch (Exception $e) {
        error_log('[notice_targets] simpan penerima gagal: ' . $e->getMessage());
        if ($targetType === 'selected') {
            $pdo->prepare('DELETE FROM notices WHERE id = ?')->execute(array($noticeId));
            Json::error('Pilih minimal 1 karyawan penerima pengumuman', 422);
        }
    }

    try {
        require_once __DIR__ . '/../service/NotificationService.php';
        $service = new NotificationService();
        $notifMessage = mb_substr($title . ' - ' . $message, 0, 500);
        if ($targetType === 'all') {
            $service->notifyEmployeesByCompany(
                $companyId,
                'Pengumuman Baru',
                $notifMessage,
                'announcement',
                'notice',
                $noticeId
            );
        } elseif ($targetType === 'division') {
            $recipientSql =
                'SELECT DISTINCT u.id
                 FROM users u
                 JOIN employees e ON e.id = u.employee_id
                 LEFT JOIN departments d ON d.id = e.department_id
                 WHERE u.is_active = 1 AND (d.division_id = ? OR e.division_id = ?)';
            $recipientParams = array($targetDivisionId, $targetDivisionId);
            if ($companyId !== null) {
                $recipientSql .= ' AND u.company_id = ?';
                $recipientParams[] = (int)$companyId;
            }
            $stmtRecipients = $pdo->prepare($recipientSql);
            $stmtRecipients->execute($recipientParams);
            $recipientUserIds = array();
            foreach ($stmtRecipients->fetchAll(PDO::FETCH_ASSOC) as $recipientRow) {
                $rid = (int)$recipientRow['id'];
                if ($rid > 0 && !in_array($rid, $recipientUserIds, true)) {
                    $recipientUserIds[] = $rid;
                }
            }
            $service->notifyUsers(
                $recipientUserIds,
                'Pengumuman Baru',
                $notifMessage,
                'announcement',
                'notice',
                $noticeId,
                $companyId
            );
        } else {
            $recipientUserIds = array();
            if (!empty($recipientEmployeeIds)) {
                $employeeIdsSql = implode(',', array_fill(0, count($recipientEmployeeIds), '?'));
                $recipientSql = 'SELECT u.id FROM users u
                     WHERE u.employee_id IN (' . $employeeIdsSql . ') AND u.is_active = 1';
                $recipientParams = $recipientEmployeeIds;
                if ($companyId !== null) {
                    $recipientSql .= ' AND u.company_id = ?';
                    $recipientParams[] = (int)$companyId;
                }
                $stmtRecipients = $pdo->prepare($recipientSql);
                $stmtRecipients->execute($recipientParams);
                foreach ($stmtRecipients->fetchAll(PDO::FETCH_ASSOC) as $recipientRow) {
                    $recipientUserIds[] = (int)$recipientRow['id'];
                }
            }
            $uniqueRecipientIds = array();
            foreach ($recipientUserIds as $rid) {
                if ($rid > 0 && !in_array($rid, $uniqueRecipientIds, true)) {
                    $uniqueRecipientIds[] = $rid;
                }
            }
            $service->notifyUsers(
                $uniqueRecipientIds,
                'Pengumuman Baru',
                $notifMessage,
                'announcement',
                'notice',
                $noticeId,
                $companyId
            );
        }
    } catch (Throwable $e) {
        error_log('[notif] notifikasi pengumuman gagal: ' . $e->getMessage());
    }

    http_response_code(201);
    echo json_encode([
        "success" => true,
        "message" => "Pengumuman berhasil dibuat",
        "announcement_number" => isset($announcementNumber) ? $announcementNumber : null,
        "target_type" => isset($targetType) ? $targetType : '',
        "target_division_id" => (isset($targetType) && $targetType === 'division') ? $targetDivisionId : null,
        "recipient_count" => count($recipientEmployeeIds),
        "recipients" => $recipientEmployeeIds
    ]);
    exit;
} catch (Throwable $e) {
    error_log('tambah_pengumuman.php: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "status" => "error",
        "message" => "Gagal membuat pengumuman. Silakan coba lagi."
    ]);
    exit;
}

/**
 * Nomor pengumuman berurutan per company_id dan bulan/tahun:
 * NO. {001}/HRD/{ROMAWI_BULAN}/{TAHUN}
 */
function generateAnnouncementNumber(PDO $pdo, $companyId, DateTime $now)
{
    $bulan = (int)$now->format('n');
    $tahun = $now->format('Y');
    $romawi = romanMonth($bulan);
    $pattern = 'NO. %/HRD/' . $romawi . '/' . $tahun;

    $sql = 'SELECT MAX(CAST(SUBSTRING_INDEX(SUBSTRING(announcement_number, 5), "/", 1) AS UNSIGNED)) AS last_no
            FROM notices WHERE announcement_number LIKE ?';
    $params = array($pattern);
    if ($companyId === null) {
        $sql .= ' AND company_id IS NULL';
    } else {
        $sql .= ' AND company_id = ?';
        $params[] = (int)$companyId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $lastNo = (int)$stmt->fetchColumn();

    return sprintf('NO. %03d/HRD/%s/%s', $lastNo + 1, $romawi, $tahun);
}

function romanMonth($month)
{
    $roman = array(
        1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV', 5 => 'V', 6 => 'VI',
        7 => 'VII', 8 => 'VIII', 9 => 'IX', 10 => 'X', 11 => 'XI', 12 => 'XII'
    );
    return isset($roman[(int)$month]) ? $roman[(int)$month] : 'I';
}

function hrisDedupAttachmentValues(array $values)
{
    $seen = array();
    $out = array();
    foreach ($values as $value) {
        $key = md5((string)$value);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $out[] = $value;
    }
    return $out;
}

/**
 * Lampiran dikirim Flutter sebagai JSON string berisi dataUrl, namaFile, mime.
 * Format penyimpanan tidak diubah; hanya divalidasi sebelum disimpan.
 */
function validateAttachment($value)
{
    $raw = (string)$value;
    $decoded = json_decode($raw, true);
    $dataUrl = $raw;
    if (is_array($decoded)) {
        $dataUrl = isset($decoded['dataUrl']) ? (string)$decoded['dataUrl'] : '';
        $url = isset($decoded['url']) ? (string)$decoded['url'] : (isset($decoded['path']) ? (string)$decoded['path'] : '');
        if ($dataUrl === '' && $url !== '') {
            return array('ok' => true, 'value' => $raw);
        }
    } elseif (preg_match('/^https?:\/\//i', $raw)) {
        return array('ok' => true, 'value' => $raw);
    }

    $pos = strpos($dataUrl, ';base64,');
    if (strpos($dataUrl, 'data:') !== 0 || $pos === false) {
        return array('ok' => false, 'message' => 'Format lampiran tidak didukung');
    }
    $payload = preg_replace('/\s+/', '', substr($dataUrl, $pos + 8));
    if ($payload === '' || !preg_match('/^[A-Za-z0-9+\/=]+$/', $payload)) {
        return array('ok' => false, 'message' => 'Format lampiran tidak didukung');
    }

    return array('ok' => true, 'value' => $raw);
}
?>
