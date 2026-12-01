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
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function ensurePaySlipsTable(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS pay_slips (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            employee_id INT NOT NULL,
            company_id INT NULL,
            period VARCHAR(20) NOT NULL,
            basic_salary DECIMAL(12,2) NOT NULL,
            allowances DECIMAL(12,2) DEFAULT 0,
            deductions DECIMAL(12,2) DEFAULT 0,
            total_salary DECIMAL(12,2) NOT NULL,
            file_path VARCHAR(255) NULL,
            status VARCHAR(30) NOT NULL DEFAULT "pending",
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY idx_pay_slips_employee (employee_id),
            KEY idx_pay_slips_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
        error_log('[pay_slips] Gagal membuat tabel: ' . $e->getMessage());
    }
}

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
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY idx_performance_employee (employee_id),
            KEY idx_performance_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
        error_log('[performance] Gagal membuat tabel: ' . $e->getMessage());
    }
}

ensurePaySlipsTable($pdo);
ensurePerformanceSubmissionsTable($pdo);

function psStoreAttachmentBytes($original, $bytes, $mimeHint = '')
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
    $dir = __DIR__ . '/../../uploads/pay_slips';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('Folder lampiran pay slip tidak tersedia', 500);
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $original);
    if ($safeName === '' || $safeName === '.' || $safeName === '..') {
        $safeName = 'gajian.' . $ext;
    }
    $storedName = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '_' . $safeName;
    $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
    if (@file_put_contents($destination, $bytes) === false) {
        throw new RuntimeException('Gagal menyimpan lampiran pay slip', 500);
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
        'path' => 'pay_slips/' . $storedName,
        'mime' => $mime
    );
}

function psSaveAttachment(array $file)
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
    return psStoreAttachmentBytes($original, $bytes, isset($file['type']) ? (string)$file['type'] : '');
}

function psDecodeDataUrl($value, &$mime)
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

function psNormalizeUpload(array $file)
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

function psResolveAttachment(array $body)
{
    foreach (array('attachment', 'file') as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = psNormalizeUpload($_FILES[$key]);
        if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        return psSaveAttachment($file);
    }

    foreach (array('attachment', 'file') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $name = isset($body[$key . '_name']) ? trim((string)$body[$key . '_name']) : '';
        $mime = '';
        $bytes = psDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        if ($name === '') {
            $ext = pathinfo($body[$key . '_name'] ?? '', PATHINFO_EXTENSION);
            $name = $ext !== '' ? 'gajian.' . $ext : 'gajian.bin';
        }
        return psStoreAttachmentBytes($name, $bytes, $mime);
    }

    if (isset($body['attachment_data']) && is_string($body['attachment_data']) && trim($body['attachment_data']) !== '') {
        $name = isset($body['attachment_name']) ? trim((string)$body['attachment_name']) : '';
        $mime = isset($body['attachment_mime']) ? trim((string)$body['attachment_mime']) : '';
        $bytes = psDecodeDataUrl($body['attachment_data'], $mime);
        if ($bytes !== null) {
            if ($name === '') {
                $ext = pathinfo($body['attachment_name'] ?? '', PATHINFO_EXTENSION);
                $name = $ext !== '' ? 'gajian.' . $ext : 'gajian.bin';
            }
            return psStoreAttachmentBytes($name, $bytes, $mime);
        }
    }

    return null;
}

ensurePaySlipsTable($pdo);
ensurePerformanceSubmissionsTable($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $stmt = $pdo->prepare(
            'SELECT ps.*, e.full_name, e.nik, d.name AS division_name
             FROM pay_slips ps
             LEFT JOIN employees e ON e.id = ps.employee_id
             LEFT JOIN divisions d ON d.id = e.division_id
             WHERE ps.company_id = ?'
        );
        $stmt->execute(array($companyKey));
        $paySlips = $stmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($paySlips as &$ps) {
            $ps['file_url'] = '../../' . ltrim(str_replace('\\', '/', $ps['file_path'] ?? ''), '/');
        }
        unset($ps);

        Json::ok('OK', array('data' => $paySlips));
    } catch (PDOException $e) {
        Json::error('Gagal memuat pay slip', 500);
    }
}

$body = Json::readRequest();
$action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';

try {
    if ($action === 'create') {
        if (!$isHr) {
            Json::error('Hanya HR yang dapat membuat pay slip', 403);
        }
        $employeeId = isset($body['employee_id']) ? (int)$body['employee_id'] : 0;
        $periodMonth = isset($body['period_month']) ? (int)$body['period_month'] : 0;
        $periodYear = isset($body['period_year']) ? (int)$body['period_year'] : date('Y');
        $title = isset($body['title']) ? trim((string)$body['title']) : '';
        $notes = isset($body['notes']) ? trim((string)$body['notes']) : '';
        $attachment = psResolveAttachment($body);

        if ($employeeId <= 0) {
            Json::error('employee_id wajib diisi', 422);
        }
        if ($periodMonth < 1 || $periodMonth > 12) {
            Json::error('period_month harus antara 1-12', 422);
        }
        if ($title === '') {
            Json::error('Title wajib diisi', 422);
        }
        if ($attachment === null) {
            Json::error('Lampiran dokumen gaji wajib diisi', 422);
        }

        $period = $periodMonth !== 0 && $periodYear > 0 ? sprintf('%02d-%d', $periodMonth, $periodYear) : '00-00';

        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO pay_slips
             (employee_id, company_id, period, basic_salary, allowances, deductions, total_salary, file_path, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, "pending", NOW(), NOW())'
        );
        $stmt->execute(array(
            $employeeId,
            $companyKey,
            $period,
            isset($body['basic_salary']) ? (float)$body['basic_salary'] : 0,
            isset($body['allowances']) ? (float)$body['allowances'] : 0,
            isset($body['deductions']) ? (float)$body['deductions'] : 0,
            isset($body['total_salary']) ? (float)$body['total_salary'] : 0
        ));
        $slipId = (int)$pdo->lastInsertId();

        $update = $pdo->prepare(
            'UPDATE pay_slips SET file_path = ? WHERE id = ?'
        )->execute(array($attachment['path'], $slipId));

        $pdo->commit();

        // Kirim notifikasi ke karyawan
        $notifMsg = 'Pay slip baru untuk periode ' . $period . ': ' . $title;
        $notifType = 'pay_slip';

        // Cari user karyawan
        $userStmt = $pdo->prepare(
            'SELECT id FROM users WHERE employee_id = ? AND is_active = 1 LIMIT 1'
        );
        $userStmt->execute(array($employeeId));
        $userRow = $userStmt->fetch(PDO::FETCH_ASSOC);

        if ($userRow) {
            $notifStmt = $pdo->prepare(
                'INSERT INTO notifications (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
                 VALUES (?, ?, ?, ?, "pay_slip", "pay_slip", ?)'
            );
            $notifStmt->execute(array($companyKey, (int)$userRow['id'], 'Pay slip Baru', $notifMsg, (int)$slipId));
        }

        Json::ok('Pay slip berhasil dibuat', array('data' => array(
            'slip_id' => $slipId,
            'employee_id' => $employeeId,
            'period' => $period,
            'title' => $title,
            'file_path' => $attachment['path'],
            'file_url' => '../../' . ltrim(str_replace('\\', '/', $attachment['path']), '/'),
            'status' => 'pending'
        )));
    }

    if ($action === 'update') {
        if (!$isHr) {
            Json::error('Hanya HR yang dapat memperbarui pay slip', 403);
        }
        $slipId = isset($body['slip_id']) ? (int)$body['slip_id'] : 0;
        $periodMonth = isset($body['period_month']) ? (int)$body['period_month'] : 0;
        $periodYear = isset($body['period_year']) ? (int)$body['period_year'] : 0;
        $title = isset($body['title']) ? trim((string)$body['title']) : '';
        $notes = isset($body['notes']) ? trim((string)$body['notes']) : '';
        $attachment = psResolveAttachment($body);

        if ($slipId <= 0) {
            Json::error('slip_id wajib diisi', 422);
        }

        // Cek kepemilikan
        $check = $pdo->prepare('SELECT id, file_path FROM pay_slips WHERE id = ? AND company_id = ? LIMIT 1');
        $check->execute(array($slipId, $companyKey));
        $slip = $check->fetch(PDO::FETCH_ASSOC);

        if (!$slip) {
            Json::error('Pay slip tidak ditemukan', 404);
        }

        $pdo->beginTransaction();

        $updateFields = array('updated_at = NOW()');
        $updateParams = array($slipId);

        if ($periodMonth > 0 && $periodYear > 0) {
            $period = sprintf('%02d-%d', $periodMonth, $periodYear);
            $updateFields[] = 'period = ?';
            $updateParams[] = $period;
        }
        if ($title !== '') {
            $updateFields[] = 'title = ?';
            $updateParams[] = $title;
        }
        if ($notes !== '') {
            $updateFields[] = 'notes = ?';
            $updateParams[] = $notes;
        }
        if ($attachment !== null) {
            $updateFields[] = 'file_path = ?';
            $updateParams[] = $attachment['path'];
        }

        $updateSql = 'UPDATE pay_slips SET ' . implode(', ', $updateFields) . ' WHERE id = ?';
        $stmt = $pdo->prepare($updateSql);
        $stmt->execute($updateParams);

        $pdo->commit();

        $ps = $pdo->prepare('SELECT ps.*, e.full_name, e.nik, d.name AS division_name FROM pay_slips ps LEFT JOIN employees e ON e.id = ps.employee_id LEFT JOIN divisions d ON d.id = e.division_id WHERE ps.id = ? LIMIT 1');
        $ps->execute(array($slipId));
        $updatedSlip = $ps->fetch(PDO::FETCH_ASSOC);

        if ($updatedSlip) {
            $updatedSlip['file_url'] = '../../' . ltrim(str_replace('\\', '/', $updatedSlip['file_path'] ?? ''), '/');
        }

        Json::ok('Pay slip berhasil diperbarui', array('data' => $updatedSlip ?? $slip));
    }

    if ($action === 'delete') {
        if (!$isHr) {
            Json::error('Hanya HR yang dapat menghapus pay slip', 403);
        }
        $slipId = isset($body['slip_id']) ? (int)$body['slip_id'] : 0;

        if ($slipId <= 0) {
            Json::error('slip_id wajib diisi', 422);
        }

        // Cek kepemilikan
        $check = $pdo->prepare('SELECT file_path FROM pay_slips WHERE id = ? AND company_id = ? LIMIT 1');
        $check->execute(array($slipId, $companyKey));
        $slip = $check->fetch(PDO::FETCH_ASSOC);

        if (!$slip) {
            Json::error('Pay slip tidak ditemukan', 404);
        }

        // Hapus file fisik
        $filePath = __DIR__ . '/../../' . ltrim($slip['file_path'], '/');
        if (file_exists($filePath)) {
            unlink($filePath);
        }

        // Hapus dari DB
        $pdo->prepare('DELETE FROM pay_slips WHERE id = ? AND company_id = ?')->execute(array($slipId, $companyKey));

        Json::ok('Pay slip berhasil dihapus', array('data' => array('slip_id' => $slipId)));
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
    Json::error('Gagal memproses pay slip', 500);
}