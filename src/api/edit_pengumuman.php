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

// Hanya HR yang boleh mengubah pengumuman.
$user = Auth::requireApiHr();
$companyId = Auth::companyId();

$data = Json::readRequest();

$id = isset($data['id']) ? (int)$data['id'] : 0;
$title = isset($data['title']) ? trim((string)$data['title']) : '';
$message = isset($data['message']) ? trim((string)$data['message']) : '';

if ($id <= 0 || $title === '' || $message === '') {
    Json::error('id, judul, dan pesan wajib diisi', 400);
}


function simpanLampiranUpload($file, $companyId)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    $err = isset($file['error']) ? (int)$file['error'] : UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_NO_FILE) return null;
    if ($err !== UPLOAD_ERR_OK || $tmp === '' || !is_uploaded_file($tmp)) {
        return array('ok' => false, 'message' => 'Gagal mengunggah lampiran');
    }
    $size = isset($file['size']) ? (int)$file['size'] : @filesize($tmp);
    if ($size <= 0 || $size > 10 * 1024 * 1024) {
        return array('ok' => false, 'message' => 'Lampiran terlalu besar (maksimal 10 MB)');
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $mimeMap = array(
        'pdf'=>'application/pdf','doc'=>'application/msword',
        'docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls'=>'application/vnd.ms-excel',
        'xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg',
        'webp'=>'image/webp','gif'=>'image/gif','txt'=>'text/plain',
        'csv'=>'text/csv','mp4'=>'video/mp4','mov'=>'video/quicktime',
        'webm'=>'video/webm','mkv'=>'video/x-matroska','zip'=>'application/zip',
    );
    if ($ext === '' || !isset($mimeMap[$ext])) {
        return array('ok' => false, 'message' => 'Jenis file lampiran tidak didukung');
    }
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
            'dataUrl' => 'data:' . $mimeMap[$ext] . ';base64,' . base64_encode($data),
            'namaFile' => $original,
            'mime' => $mimeMap[$ext],
        ));
        return array('ok' => true, 'value' => $value);
    }
    @chmod($dest, 0644);
    $pathRelatif = 'uploads/pengumuman/' . $namaFile;
    $value = json_encode(array(
        'url' => '../../' . $pathRelatif,
        'path' => $pathRelatif,
        'namaFile' => $original,
        'mime' => $mimeMap[$ext],
    ));
    return array('ok' => true, 'value' => $value);
}
function editPengumumanParseRecipientIds(array $data)
{
    $rawRecipients = null;
    foreach (array('recipient_employee_ids', 'employee_ids', 'target_employee_ids') as $key) {
        if (array_key_exists($key, $data)) {
            $rawRecipients = $data[$key];
            break;
        }
    }
    if ($rawRecipients === null) {
        return array(null, array());
    }
    if (is_string($rawRecipients)) {
        $trimmed = trim($rawRecipients);
        if ($trimmed === '') {
            $rawRecipients = array();
        } else {
            $decoded = json_decode($trimmed, true);
            if (is_array($decoded)) {
                $rawRecipients = $decoded;
            } elseif (strpos($trimmed, ',') !== false) {
                $rawRecipients = explode(',', $trimmed);
            } else {
                $rawRecipients = array($trimmed);
            }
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
            $recipientId = (int)$rawRecipient;
        } elseif (is_numeric($rawRecipient) && (int)$rawRecipient == $rawRecipient && (int)$rawRecipient > 0) {
            $recipientId = (int)$rawRecipient;
        } else {
            Json::error('recipient_employee_ids hanya boleh berupa id karyawan', 422);
        }
        if ($recipientId > 0 && !in_array($recipientId, $ids, true)) {
            $ids[] = $recipientId;
        }
    }
    return array(true, $ids);
}

try {
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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

    foreach (array('target_type', 'target_filter_summary', 'target_division_id') as $colName) {
        try {
            $col = $pdo->query("SHOW COLUMNS FROM notices LIKE '" . $colName . "'");
            $rowCol = $col ? $col->fetch(PDO::FETCH_ASSOC) : false;
            $exists = $rowCol !== false;
            if (!$exists && $colName === 'target_type') {
                $pdo->exec("ALTER TABLE notices ADD COLUMN target_type VARCHAR(30) NOT NULL DEFAULT 'all'");
            } elseif ($exists && $colName === 'target_type') {
                $typeStr = isset($rowCol['Type']) ? strtolower((string)$rowCol['Type']) : '';
                if (strpos($typeStr, 'varchar(20)') !== false || strpos($typeStr, 'enum(') !== false) {
                    $pdo->exec("ALTER TABLE notices MODIFY COLUMN target_type VARCHAR(30) NOT NULL DEFAULT 'all'");
                }
            }
            if (!$exists && $colName === 'target_filter_summary') {
                $pdo->exec("ALTER TABLE notices ADD COLUMN target_filter_summary TEXT NULL");
            }
            if (!$exists && $colName === 'target_division_id') {
                $pdo->exec("ALTER TABLE notices ADD COLUMN target_division_id INT(11) NULL DEFAULT NULL");
            }
        } catch (PDOException $e) {
        }
    }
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

    $noticeSql = 'SELECT id, target_type FROM notices WHERE id = ?';
    $noticeParams = array($id);
    if ($companyId !== null) {
        $noticeSql .= ' AND (company_id = ? OR company_id IS NULL)';
        $noticeParams[] = (int)$companyId;
    }
    $noticeStmt = $pdo->prepare($noticeSql . ' LIMIT 1');
    $noticeStmt->execute($noticeParams);
    $noticeRow = $noticeStmt->fetch(PDO::FETCH_ASSOC);
    if (!$noticeRow) {
        Json::error('Pengumuman tidak ditemukan', 404);
    }

    $targetType = isset($data['target_type']) ? strtolower(trim((string)$data['target_type'])) : '';
    list($recipientsProvided, $recipientEmployeeIds) = editPengumumanParseRecipientIds($data);
    $targetDivisionId = 0;
    foreach (array('target_division_id', 'division_id') as $divKey) {
        if (isset($data[$divKey]) && trim((string)$data[$divKey]) !== '') {
            $targetDivisionId = (int)$data[$divKey];
            break;
        }
    }
    if ($targetType === '' && $recipientsProvided) {
        $targetType = 'selected';
    }
    if ($targetType === '' && $targetDivisionId > 0) {
        $targetType = 'division';
    }
    if ($targetType === '' && !empty($noticeRow['target_type'])) {
        $targetType = strtolower(trim((string)$noticeRow['target_type']));
    }
    if ($targetType === '') {
        $targetType = 'all';
    }
    if (!in_array($targetType, array('all', 'division', 'selected'), true)) {
        Json::error('target_type harus all, division, atau selected', 422);
    }
    if ($targetType === 'selected') {
        if (!$recipientsProvided) {
            $existingTargetStmt = $pdo->prepare('SELECT employee_id FROM notice_targets WHERE notice_id = ?');
            $existingTargetStmt->execute(array($id));
            foreach ($existingTargetStmt->fetchAll(PDO::FETCH_ASSOC) as $existingTarget) {
                $recipientEmployeeIds[] = (int)$existingTarget['employee_id'];
            }
            $recipientEmployeeIds = array_values(array_unique($recipientEmployeeIds));
        }
        if (empty($recipientEmployeeIds)) {
            Json::error('Pilih minimal 1 karyawan penerima pengumuman', 422);
        }
        $targetDivisionId = 0;
    } elseif ($targetType === 'division') {
        if ($targetDivisionId <= 0) {
            $existingDivStmt = $pdo->prepare('SELECT target_division_id FROM notices WHERE id = ? LIMIT 1');
            $existingDivStmt->execute(array($id));
            $existingDiv = $existingDivStmt->fetch(PDO::FETCH_ASSOC);
            $targetDivisionId = $existingDiv && !empty($existingDiv['target_division_id']) ? (int)$existingDiv['target_division_id'] : 0;
        }
        if ($targetDivisionId <= 0) {
            Json::error('target_division_id wajib diisi untuk target division', 422);
        }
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
        $recipientEmployeeIds = array();
    } else {
        $recipientEmployeeIds = array();
        $targetDivisionId = 0;
    }

    $updateBy = mb_substr((string)$user['username'], 0, 30);
    $targetFilterSummary = array(
        'target_type' => $targetType,
        'recipient_employee_ids' => $recipientEmployeeIds,
        'target_division_id' => $targetDivisionId > 0 ? $targetDivisionId : null
    );
    $targetFilterJson = json_encode($targetFilterSummary);

    $sets = array('subject = ?', 'description = ?', 'update_by = ?', 'update_date = NOW()', 'target_type = ?', 'target_filter_summary = ?', 'target_division_id = ?');
    $updateParams = array($title, $message, $updateBy, $targetType, $targetFilterJson, $targetType === 'division' ? $targetDivisionId : null);
    if ($hasAttachment) {
        $attachments = array();
        $uploadFieldKeys = array('file', 'attachment', 'lampiran', 'dokumen', 'photo', 'image', 'attachments', 'files');
        foreach ($uploadFieldKeys as $ufk) {
            if (!isset($_FILES[$ufk])) continue;
            $f = $_FILES[$ufk];
            if (is_array($f['name'])) {
                $count = count($f['name']);
                for ($i = 0; $i < $count; $i++) {
                    $one = array('name'=>$f['name'][$i],'type'=>isset($f['type'][$i])?$f['type'][$i]:'','tmp_name'=>$f['tmp_name'][$i],'error'=>$f['error'][$i],'size'=>$f['size'][$i]);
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

        $attachmentProvided = array_key_exists('attachment', $data) || array_key_exists('attachments', $data);
        if (empty($attachments) && $attachmentProvided) {
            $rawAtt = array_key_exists('attachments', $data) ? $data['attachments'] : $data['attachment'];
            if ($rawAtt === null || $rawAtt === '' || $rawAtt === '[]') {
                $attachments = array();
            } else {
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
            $lampiranBaru = count($attachments) === 1
                ? $attachments[0]
                : (count($attachments) > 1 ? json_encode(array_map(function ($v) {
                    $d = json_decode($v, true);
                    return is_array($d) ? $d : $v;
                }, $attachments)) : '');
            $sets[] = 'attachment = ?';
            $updateParams[] = $lampiranBaru;
        } elseif (!empty($attachments)) {
            $lampiranBaru = count($attachments) === 1
                ? $attachments[0]
                : json_encode(array_map(function ($v) {
                    $d = json_decode($v, true);
                    return is_array($d) ? $d : $v;
                }, $attachments));
            $sets[] = 'attachment = ?';
            $updateParams[] = $lampiranBaru;
        }
    }
    $updateSql = 'UPDATE notices SET ' . implode(', ', $sets) . ' WHERE id = ?';
    $updateParams[] = $id;
    if ($companyId !== null) {
        $updateSql .= ' AND (company_id = ? OR company_id IS NULL)';
        $updateParams[] = (int)$companyId;
    }
    $stmt = $pdo->prepare($updateSql);
    $stmt->execute($updateParams);

    $pdo->prepare('DELETE FROM notice_targets WHERE notice_id = ?')->execute(array($id));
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
                array($id, $targetEmployeeId, $targetUserId)
            );
            $insertedRecipientIds[] = $targetEmployeeId;
        }
        $recipientEmployeeIds = $insertedRecipientIds;
        if (empty($recipientEmployeeIds)) {
            Json::error('Pilih minimal 1 karyawan penerima pengumuman', 422);
        }
        $targetFilterSummary = array(
            'target_type' => 'selected',
            'recipient_employee_ids' => $recipientEmployeeIds
        );
        $pdo->prepare('UPDATE notices SET target_filter_summary = ? WHERE id = ?')->execute(array(json_encode($targetFilterSummary), $id));
    }

    echo json_encode([
        "success" => true,
        "message" => "Pengumuman berhasil diperbarui",
        "target_type" => $targetType,
        "target_division_id" => $targetType === 'division' ? $targetDivisionId : null,
        "recipient_employee_ids" => $recipientEmployeeIds
    ]);
    exit;
} catch (Throwable $e) {
    error_log('edit_pengumuman.php: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    echo json_encode([
        "success" => false,
        "status" => "error",
        "message" => "Gagal memperbarui pengumuman: " . $e->getMessage()
    ]);
    exit;
}

/**
 * Lampiran dikirim Flutter sebagai JSON string berisi dataUrl, namaFile, mime.
 * Format penyimpanan tidak diubah; hanya divalidasi sebelum disimpan.
 */
function validateAttachment($value)
{
    $raw = (string)$value;
    if (strlen($raw) > 14000000) {
        return array('ok' => false, 'message' => 'Lampiran terlalu besar');
    }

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

    $bytes = base64_decode($payload, true);
    if ($bytes === false || strlen($bytes) > 10 * 1024 * 1024) {
        return array('ok' => false, 'message' => 'Isi lampiran tidak valid atau terlalu besar');
    }

    return array('ok' => true, 'value' => $raw);
}
?>
