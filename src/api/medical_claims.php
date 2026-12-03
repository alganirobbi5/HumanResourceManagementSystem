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
require_once __DIR__ . '/../common/Config.php';

$user = Auth::requireApi();
$companyId = Auth::companyId();
$companyKeyValue = (int)$companyId;
$userId = (int)Auth::userId();
$employeeId = Auth::employeeId();
$isHr = Auth::canApprove() || Auth::isSuperAdmin();
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function claimEnsureColumn(PDO $pdo, $table, $column, $definition)
{
    try {
        $stmt = $pdo->prepare('SHOW COLUMNS FROM `' . $table . '` LIKE ?');
        $stmt->execute(array($column));
        if ($stmt->fetch() !== false) {
            return;
        }
        $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
    } catch (PDOException $e) {
    }
}

function claimEnsureSchema(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS medical_claims (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            claim_number VARCHAR(40) NOT NULL UNIQUE,
            company_id INT NULL,
            employee_id INT NULL,
            user_id INT NULL,
            claim_date DATE NULL,
            patient_name VARCHAR(120) NOT NULL,
            patient_relation VARCHAR(50) NOT NULL DEFAULT "Karyawan Sendiri",
            hospital_name VARCHAR(150) NOT NULL,
            diagnosis TEXT NULL,
            amount DECIMAL(14,2) NOT NULL DEFAULT 0,
            approved_amount DECIMAL(14,2) NULL,
            receipt_name VARCHAR(255) NULL,
            receipt_path VARCHAR(255) NULL,
            receipt_mime VARCHAR(100) NULL,
            status ENUM("pending", "approved", "rejected") NOT NULL DEFAULT "pending",
            hr_notes TEXT NULL,
            reviewed_by_name VARCHAR(120) NULL,
            reviewed_at DATETIME NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY idx_medical_claims_company (company_id),
            KEY idx_medical_claims_employee (employee_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }
    claimEnsureColumn($pdo, 'medical_claims', 'claim_number', 'VARCHAR(40) NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'company_id', 'INT NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'employee_id', 'INT NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'user_id', 'INT NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'claim_date', 'DATE NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'patient_name', 'VARCHAR(120) NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'patient_relation', 'VARCHAR(50) NULL DEFAULT "Karyawan Sendiri"');
    claimEnsureColumn($pdo, 'medical_claims', 'hospital_name', 'VARCHAR(150) NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'diagnosis', 'TEXT NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'amount', 'DECIMAL(14,2) NULL DEFAULT 0');
    claimEnsureColumn($pdo, 'medical_claims', 'approved_amount', 'DECIMAL(14,2) NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'receipt_name', 'VARCHAR(255) NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'receipt_path', 'VARCHAR(255) NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'receipt_mime', 'VARCHAR(100) NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'receipt_data', 'LONGTEXT NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'status', 'VARCHAR(20) NULL DEFAULT "pending"');
    claimEnsureColumn($pdo, 'medical_claims', 'hr_notes', 'TEXT NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'reviewed_by_name', 'VARCHAR(120) NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'reviewed_at', 'DATETIME NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'created_at', 'DATETIME NULL');
    claimEnsureColumn($pdo, 'medical_claims', 'updated_at', 'DATETIME NULL');
}

function claimActorName(array $user)
{
    $name = trim((string)(isset($user['display_name']) ? $user['display_name'] : ''));
    if ($name === '') {
        $name = (string)(isset($user['username']) ? $user['username'] : '');
    }
    return mb_substr($name, 0, 120);
}

function claimFileUrl($path)
{
    $path = (string)$path;
    if ($path === '') return null;
    if (strpos($path, 'data:') === 0) return $path;
    return '../../' . ltrim(str_replace(chr(92), '/', $path), '/');
}

function claimSafePath($path)
{
    $path = str_replace('\\', '/', (string)$path);
    if (strpos($path, 'uploads/medical_claims/') !== 0 || strpos($path, '..') !== false) {
        return null;
    }
    $file = realpath(__DIR__ . '/../../' . $path);
    $dir = realpath(__DIR__ . '/../../uploads/medical_claims');
    if ($file === false || $dir === false || strpos($file, $dir . DIRECTORY_SEPARATOR) !== 0) {
        return null;
    }
    return $file;
}

function claimMimeMap()
{
    return array(
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp'
    );
}

function claimMimeForExtension($ext)
{
    $map = claimMimeMap();
    return isset($map[$ext]) ? $map[$ext] : 'application/octet-stream';
}

function claimExtensionForMime($mime)
{
    $ext = array_search((string)$mime, claimMimeMap(), true);
    return $ext === false ? '' : (string)$ext;
}

function claimStoreFileBytes($original, $bytes, $mimeHint = '')
{
    $original = basename((string)$original);
    $bytes = (string)$bytes;
    if ($original === '' || $bytes === '') {
        throw new InvalidArgumentException('Bukti tidak valid', 422);
    }
    if (strlen($bytes) > 10 * 1024 * 1024) {
        throw new InvalidArgumentException('Bukti terlalu besar (maksimal 10 MB)', 422);
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!in_array($ext, array_keys(claimMimeMap()), true)) {
        throw new InvalidArgumentException('Jenis bukti tidak didukung', 422);
    }
    $baseDir = realpath(__DIR__ . '/../../');
    if ($baseDir === false) $baseDir = dirname(dirname(__DIR__));
    $dir = $baseDir . DIRECTORY_SEPARATOR . 'uploads' . DIRECTORY_SEPARATOR . 'medical_claims';
    if (!is_dir($dir)) { @mkdir($dir, 0775, true); }
    if (!is_dir($dir)) { @mkdir($dir, 0777, true); }
    if (!is_dir($dir)) {
        throw new RuntimeException('Folder bukti tidak tersedia: ' . $dir, 500);
    }
    @chmod($dir, 0775);
    clearstatcache(true, $dir);
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $original);
    if ($safeName === '' || $safeName === '.' || $safeName === '..') {
        $safeName = 'receipt.' . $ext;
    }
    $storedName = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '_' . $safeName;
    $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
    $ok = @file_put_contents($destination, $bytes);
    $relPath = 'uploads/medical_claims/' . $storedName;
    if ($ok === false) {
        // Fallback: simpan sebagai data URL di DB agar ajuan tetap tercatat walau filesystem VPS permission-denied.
        $err = error_get_last();
        $detail = $err && isset($err['message']) ? $err['message'] : 'unknown';
        error_log('medical_claims upload fallback to DB: ' . $detail . ' dir=' . $dir);
        $relPath = 'data:' . $mime . ';base64,' . base64_encode($bytes);
    } else {
        @chmod($destination, 0644);
    }
    $mime = trim((string)$mimeHint);
    if ($mime === '' || strpos($mime, '/') === false) {
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($destination) : '';
    }
    if ($mime === '' || $mime === 'application/octet-stream') {
        $mime = claimMimeForExtension($ext);
    }
    return array(
        'name' => $original,
        'path' => $relPath,
        'mime' => $mime
    );
}

function claimSaveUploadedFile(array $file)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($original === '' || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Bukti tidak valid', 422);
    }
    if ((int)(isset($file['error']) ? $file['error'] : 0) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Gagal mengunggah bukti', 422);
    }
    $bytes = @file_get_contents($tmp);
    if ($bytes === false) {
        throw new RuntimeException('Gagal membaca bukti', 500);
    }
    return claimStoreFileBytes($original, $bytes, isset($file['type']) ? (string)$file['type'] : '');
}

function claimDecodeDataUrl($value, &$mime)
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

function claimNormalizeUpload(array $file)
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

function claimResolveReceipt(array $body)
{
    $fieldNames = array('file', 'attachment', 'lampiran', 'dokumen', 'photo', 'image', 'receipt');
    foreach ($fieldNames as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = claimNormalizeUpload($_FILES[$key]);
        $err = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
            }
            throw new InvalidArgumentException('Gagal mengunggah bukti', 422);
        }
        return claimSaveUploadedFile($file);
    }

    foreach (array('receipt', 'file') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $nameKey = $key === 'receipt' ? 'receipt_name' : 'file_name';
        $name = isset($body[$nameKey]) ? trim((string)$body[$nameKey]) : '';
        $mime = '';
        $bytes = claimDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        if ($name === '') {
            $ext = claimExtensionForMime($mime);
            $name = $ext !== '' ? 'receipt.' . $ext : 'receipt.bin';
        }
        return claimStoreFileBytes($name, $bytes, $mime);
    }

    if (isset($body['receipt_data']) && is_string($body['receipt_data']) && trim($body['receipt_data']) !== '') {
        $name = isset($body['receipt_name']) ? trim((string)$body['receipt_name']) : '';
        $mime = isset($body['receipt_mime']) ? trim((string)$body['receipt_mime']) : '';
        $bytes = claimDecodeDataUrl($body['receipt_data'], $mime);
        if ($bytes !== null) {
            if ($name === '') {
                $ext = claimExtensionForMime($mime);
                $name = $ext !== '' ? 'receipt.' . $ext : 'receipt.bin';
            }
            return claimStoreFileBytes($name, $bytes, $mime);
        }
    }

    return null;
}

function claimSelect()
{
    return 'SELECT mc.*, e.first_name, e.last_name, e.user_name AS employee_username,
                   CONCAT_WS(" ", e.first_name, e.last_name) AS employee_name,
                   NULL AS division_name, NULL AS department_name
            FROM medical_claims mc
            LEFT JOIN employees e ON e.id = mc.employee_id';
}

function claimPrepareRow(array $row, $total)
{
    $row['company_id'] = isset($row['company_id']) && $row['company_id'] !== null ? (int)$row['company_id'] : null;
    $row['employee_id'] = isset($row['employee_id']) && $row['employee_id'] !== null ? (int)$row['employee_id'] : null;
    $row['user_id'] = isset($row['user_id']) && $row['user_id'] !== null ? (int)$row['user_id'] : null;
    $row['amount'] = isset($row['amount']) ? (float)$row['amount'] : 0.0;
    $row['approved_amount'] = isset($row['approved_amount']) && $row['approved_amount'] !== null
        ? (float)$row['approved_amount'] : null;
    $row['receipt_url'] = claimFileUrl(isset($row['receipt_path']) ? $row['receipt_path'] : '');
    $row['approved_total_year'] = (float)$total;
    return $row;
}

function claimFetchRow(PDO $pdo, $id, $companyKeyValue)
{
    $stmt = $pdo->prepare(claimSelect() . ' WHERE mc.id = ? AND mc.company_id = ? LIMIT 1');
    $stmt->execute(array((int)$id, (int)$companyKeyValue));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function claimApprovedTotal(PDO $pdo, $companyKeyValue, $employeeId = null)
{
    $year = Config::companyNow()->format('Y');
    $sql = 'SELECT COALESCE(SUM(approved_amount), 0)
            FROM medical_claims
            WHERE company_id = ? AND status = "approved"
              AND YEAR(COALESCE(reviewed_at, claim_date)) = ?';
    $params = array((int)$companyKeyValue, $year);
    if ($employeeId !== null && (int)$employeeId > 0) {
        $sql .= ' AND employee_id = ?';
        $params[] = (int)$employeeId;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return (float)$stmt->fetchColumn();
}

function claimGenerateNumber(PDO $pdo)
{
    $now = Config::companyNow();
    $prefix = 'MC-' . $now->format('Y') . $now->format('m') . '-';
    $stmt = $pdo->prepare(
        'SELECT MAX(CAST(SUBSTRING_INDEX(claim_number, "-", -1) AS UNSIGNED)) AS last_no
         FROM medical_claims WHERE claim_number LIKE ?'
    );
    $stmt->execute(array($prefix . '%'));
    return $prefix . sprintf('%03d', (int)$stmt->fetchColumn() + 1);
}

function claimNotifyUsers(PDO $pdo, $companyKeyValue, array $userIds, $title, $message, $claimId)
{
    $seen = array();
    foreach ($userIds as $uid) {
        $uid = (int)$uid;
        if ($uid <= 0 || isset($seen[$uid])) {
            continue;
        }
        $seen[$uid] = true;
        try {
            $stmt = $pdo->prepare(
                'INSERT INTO notifications
                 (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
                 VALUES (?, ?, ?, ?, "medical_claim", "medical_claim", ?)'
            );
            $stmt->execute(array((int)$companyKeyValue, $uid, $title, $message, (int)$claimId));
        } catch (Exception $e) {
        }
    }
}

function claimNotifyHr(PDO $pdo, $companyKeyValue, $title, $message, $claimId)
{
    $sql = 'SELECT id FROM users WHERE role = "hr" AND is_active = 1';
    $params = array();
    if ($companyKeyValue > 0) {
        $sql .= ' AND company_id = ?';
        $params[] = (int)$companyKeyValue;
    }
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $ids = array();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $ids[] = (int)$row['id'];
    }
    claimNotifyUsers($pdo, $companyKeyValue, $ids, $title, $message, $claimId);
}

function claimNotifyOwner(PDO $pdo, $companyKeyValue, $claim, $title, $message)
{
    $ids = array();
    $employeeId = isset($claim['employee_id']) ? (int)$claim['employee_id'] : 0;
    if ($employeeId > 0) {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE employee_id = ? AND is_active = 1');
        $stmt->execute(array($employeeId));
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $ids[] = (int)$row['id'];
        }
    }
    if (!$ids && !empty($claim['user_id'])) {
        $stmt = $pdo->prepare('SELECT id FROM users WHERE id = ? AND is_active = 1');
        $stmt->execute(array((int)$claim['user_id']));
        $found = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($found) {
            $ids[] = (int)$found['id'];
        }
    }
    claimNotifyUsers($pdo, $companyKeyValue, $ids, $title, $message, (int)$claim['id']);
}

claimEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $rows = array();
        $ownerEmployeeId = $isHr ? null : (int)$employeeId;
        if ($isHr || (int)$employeeId > 0) {
            $sql = claimSelect() . ' WHERE mc.company_id = ?';
            $params = array($companyKeyValue);
            if (!$isHr) {
                $sql .= ' AND mc.employee_id = ?';
                $params[] = (int)$employeeId;
            }

            $status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';
            if (in_array($status, array('pending', 'approved', 'rejected'), true)) {
                $sql .= ' AND mc.status = ?';
                $params[] = $status;
            }

            $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
            if ($search !== '') {
                $kw = '%' . $search . '%';
                $sql .= ' AND (mc.claim_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?
                          OR e.user_name LIKE ? OR mc.patient_name LIKE ? OR mc.hospital_name LIKE ?)';
                for ($i = 0; $i < 6; $i++) {
                    $params[] = $kw;
                }
            }

            $sql .= ' ORDER BY mc.id DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $total = claimApprovedTotal($pdo, $companyKeyValue, $ownerEmployeeId);
        foreach ($rows as &$row) {
            $row = claimPrepareRow($row, $total);
        }
        unset($row);
        Json::ok('OK', array(
            'data' => $rows,
            'claims' => $rows,
            'approved_total_year' => (float)$total
        ));
    } catch (PDOException $e) {
        Json::error('Gagal memuat klaim medis', 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = Json::readRequest();
    $action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';
    $actorName = claimActorName($user);

    try {
        if ($action === 'create') {
            if (!(int)$employeeId) {
                try {
                    require_once __DIR__ . '/../service/AdminLeaveIdentityService.php';
                    $resolved = AdminLeaveIdentityService::ensureEmployeeId($pdo, $user, $companyId);
                    if ($resolved) {
                        $employeeId = (int)$resolved;
                    }
                } catch (Exception $e) {
                    $employeeId = null;
                }
            }
            if (!(int)$employeeId) {
                Json::error('Identitas karyawan tidak tersedia', 400);
            }

            $claimDate = isset($body['claim_date']) ? trim((string)$body['claim_date']) : '';
            $date = $claimDate !== '' ? DateTime::createFromFormat('!Y-m-d', $claimDate) : false;
            if (!$date || $date->format('Y-m-d') !== $claimDate) {
                throw new InvalidArgumentException('Tanggal klaim tidak valid', 422);
            }
            $patientName = isset($body['patient_name']) ? trim((string)$body['patient_name']) : '';
            $hospitalName = isset($body['hospital_name']) ? trim((string)$body['hospital_name']) : '';
            $diagnosis = isset($body['diagnosis']) ? trim((string)$body['diagnosis']) : '';
            $amountRaw = isset($body['amount']) ? $body['amount'] : '';
            if ($patientName === '' || $hospitalName === '' || $diagnosis === ''
                || !is_numeric($amountRaw) || (float)$amountRaw <= 0) {
                throw new InvalidArgumentException('Data klaim tidak lengkap atau tidak valid', 422);
            }
            $relation = isset($body['patient_relation']) && trim((string)$body['patient_relation']) !== ''
                ? trim((string)$body['patient_relation']) : 'Karyawan Sendiri';
            $receipt = claimResolveReceipt($body);

            $pdo->beginTransaction();
            $number = claimGenerateNumber($pdo);
            $stmt = $pdo->prepare(
                'INSERT INTO medical_claims
                 (claim_number, company_id, employee_id, user_id, claim_date, patient_name, patient_relation,
                  hospital_name, diagnosis, amount, receipt_name, receipt_path, receipt_mime,
                  status, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", NOW(), NOW())'
            );
            $stmt->execute(array(
                $number,
                $companyKeyValue,
                (int)$employeeId,
                $userId > 0 ? $userId : null,
                $claimDate,
                mb_substr($patientName, 0, 120),
                mb_substr($relation, 0, 50),
                mb_substr($hospitalName, 0, 150),
                $diagnosis,
                (float)$amountRaw,
                $receipt ? $receipt['name'] : null,
                $receipt ? $receipt['path'] : null,
                $receipt ? $receipt['mime'] : null
            ));
            $id = (int)$pdo->lastInsertId();
            claimNotifyHr(
                $pdo,
                $companyKeyValue,
                'Klaim Medis Baru',
                $actorName . ' mengajukan klaim medis ' . $number . ' atas nama ' . $patientName,
                $id
            );
            $pdo->commit();

            $row = claimFetchRow($pdo, $id, $companyKeyValue);
            $total = claimApprovedTotal($pdo, $companyKeyValue, (int)$employeeId);
            $row = claimPrepareRow($row, $total);
            Json::out(array(
                'success' => true,
                'message' => 'Klaim medis berhasil diajukan',
                'data' => $row,
                'claim' => $row,
                'claim_number' => $number
            ), 201);
        }

        if ($action === 'review') {
            if (!$isHr) {
                Json::error('Hanya HR yang dapat meninjau klaim', 403);
            }
            $id = isset($body['claim_id']) ? (int)$body['claim_id']
                : (isset($body['id']) ? (int)$body['id'] : 0);
            if ($id <= 0) {
                throw new InvalidArgumentException('claim_id wajib diisi', 422);
            }
            $status = isset($body['status']) ? strtolower(trim((string)$body['status'])) : '';
            if (!in_array($status, array('approved', 'rejected', 'hold', 'jeda', 'pending'), true)) {
                Json::error('Status review tidak valid', 422);
            }
            if ($status === 'jeda') $status = 'hold';

            $pdo->beginTransaction();
            $claim = claimFetchRow($pdo, $id, $companyKeyValue);
            if (!$claim) {
                $pdo->rollBack();
                Json::error('Klaim tidak ditemukan', 404);
            }

            $hasApproved = isset($body['approved_amount']) && trim((string)$body['approved_amount']) !== '';
            if ($hasApproved && (!is_numeric($body['approved_amount']) || (float)$body['approved_amount'] < 0)) {
                throw new InvalidArgumentException('Jumlah yang disetujui tidak valid', 422);
            }
            if ($hasApproved) {
                $approvedAmount = (float)$body['approved_amount'];
            } elseif ($status === 'approved') {
                $approvedAmount = (float)$claim['amount'];
            } elseif ($status === 'rejected') {
                $approvedAmount = 0.0;
            } else {
                $approvedAmount = isset($claim['approved_amount']) && $claim['approved_amount'] !== null
                    ? (float)$claim['approved_amount'] : 0.0;
            }
            $hrNotes = isset($body['hr_notes']) ? trim((string)$body['hr_notes']) : '';

            $stmt = $pdo->prepare(
                'UPDATE medical_claims
                 SET status = ?, approved_amount = ?, hr_notes = ?, reviewed_by_name = ?, reviewed_at = NOW(),
                     updated_at = NOW()
                 WHERE id = ? AND company_id = ?'
            );
            $stmt->execute(array(
                $status,
                $approvedAmount,
                $hrNotes !== '' ? $hrNotes : null,
                $actorName,
                $id,
                $companyKeyValue
            ));

            $claim['status'] = $status;
            $claim['approved_amount'] = $approvedAmount;
            $label = $status === 'approved' ? 'disetujui' : ($status === 'rejected' ? 'ditolak' : ($status === 'hold' ? 'dijeda' : 'diperbarui'));
            claimNotifyOwner(
                $pdo,
                $companyKeyValue,
                $claim,
                'Klaim Medis ' . ucfirst($label),
                'Klaim ' . $claim['claim_number'] . ' ' . $label . ' oleh ' . $actorName
            );
            $pdo->commit();

            $row = claimFetchRow($pdo, $id, $companyKeyValue);
            $total = claimApprovedTotal($pdo, $companyKeyValue, isset($claim['employee_id']) ? (int)$claim['employee_id'] : null);
            $row = claimPrepareRow($row, $total);
            Json::ok('Klaim medis berhasil ditinjau', array('data' => $row, 'claim' => $row));
        }

        Json::error('Aksi tidak dikenal', 400);
    } catch (InvalidArgumentException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
    } catch (RuntimeException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Json::error($e->getMessage(), 500);
    } catch (PDOException $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Json::error('Gagal memproses klaim medis', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
