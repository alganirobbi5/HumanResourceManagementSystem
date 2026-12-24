<?php

// GET daftar pengajuan performance (scope=review untuk atasan tujuan); POST action=create|resubmit|review|comment.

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
require_once __DIR__ . '/../common/Attachments.php';
require_once __DIR__ . '/../service/NotificationService.php';

try {
    $user = Auth::requireApi();
    $companyId = Auth::companyId();
    $companyKeyValue = $companyId !== null ? (int)$companyId : 0;
    $userId = (int)Auth::userId();
    $employeeId = Auth::employeeId();
    $isHr = Auth::isHr() || Auth::isSuperAdmin();
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
    error_log('performance_management.php bootstrap: ' . $e->getMessage());
    Json::error('Gagal memuat pengajuan performance', 500);
}

function perfStatuses()
{
    return array('submitted', 'on_reviewed', 'feedback', 'need_revise', 'revised',
                 'need_action', 'approved', 'rejected', 'completed', 'not_completed');
}

function perfTableHasColumn(PDO $pdo, $table, $column)
{
    try {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $stmt->execute(array($table, $column));
        return $stmt->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function perfEnsureColumn(PDO $pdo, $column, $definition)
{
    try {
        if (perfTableHasColumn($pdo, 'performance_submissions', $column)) {
            return;
        }
        $pdo->exec('ALTER TABLE performance_submissions ADD COLUMN `' . $column . '` ' . $definition);
    } catch (Throwable $e) {
        error_log('performance_management.php column ' . $column . ': ' . $e->getMessage());
    }
}

function perfEnsureColumnDefault(PDO $pdo, $column, $definition)
{
    try {
        if (!perfTableHasColumn($pdo, 'performance_submissions', $column)) {
            return;
        }
        $pdo->exec('ALTER TABLE performance_submissions MODIFY COLUMN `' . $column . '` ' . $definition);
    } catch (Throwable $e) {
        error_log('performance_management.php default ' . $column . ': ' . $e->getMessage());
    }
}

function perfEnsureSchema(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS performance_submissions (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            company_id INT NOT NULL DEFAULT 0,
            employee_id INT NOT NULL DEFAULT 0,
            atasan_tujuan_id INT NOT NULL DEFAULT 0,
            target_employee_id INT NOT NULL DEFAULT 0,
            assigned_by INT NOT NULL DEFAULT 0,
            assigned_at DATETIME NULL DEFAULT NULL,
            periode VARCHAR(50) NOT NULL DEFAULT "",
            period_label VARCHAR(100) NOT NULL DEFAULT "",
            judul VARCHAR(255) NOT NULL DEFAULT "",
            deskripsi TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT "submitted",
            reviewer_notes TEXT NULL,
            file_path VARCHAR(500) NULL,
            file_name VARCHAR(255) NULL,
            attachments_json TEXT NULL,
            created_at DATETIME NULL DEFAULT NULL,
            updated_at DATETIME NULL DEFAULT NULL,
            KEY idx_performance_submissions_company_employee (company_id, employee_id),
            KEY idx_performance_submissions_status (status),
            KEY idx_performance_submissions_atasan (atasan_tujuan_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS performance_comments (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            submission_id INT NOT NULL,
            user_id INT NOT NULL DEFAULT 0,
            komentar TEXT NOT NULL,
            created_at DATETIME NULL DEFAULT NULL,
            KEY idx_performance_comments_submission (submission_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        try { $pdo->exec("ALTER TABLE performance_comments MODIFY COLUMN user_id INT NOT NULL DEFAULT 0"); } catch (Throwable $e) { }
        try { perfEnsureColumn($pdo, 'user_id', 'INT NOT NULL DEFAULT 0'); } catch (Throwable $e) { }
    } catch (Throwable $e) {
        error_log('performance_management.php schema: ' . $e->getMessage());
    }
    foreach (array(
        'company_id' => 'INT NOT NULL DEFAULT 0',
        'employee_id' => 'INT NOT NULL DEFAULT 0',
        'atasan_tujuan_id' => 'INT NOT NULL DEFAULT 0',
        'target_employee_id' => 'INT NOT NULL DEFAULT 0',
        'assigned_by' => 'INT NOT NULL DEFAULT 0',
        'assigned_at' => 'DATETIME NULL DEFAULT NULL',
        'periode' => 'VARCHAR(50) NOT NULL DEFAULT ""',
        'period' => 'VARCHAR(50) NOT NULL DEFAULT ""',
        'period_label' => 'VARCHAR(100) NOT NULL DEFAULT ""',
        'judul' => 'VARCHAR(255) NOT NULL DEFAULT ""',
        'title' => 'VARCHAR(255) NOT NULL DEFAULT ""',
        'deskripsi' => 'TEXT NULL',
        'description' => 'TEXT NULL',
        'status' => 'VARCHAR(30) NOT NULL DEFAULT "submitted"',
        'reviewer_notes' => 'TEXT NULL',
        'file_path' => 'VARCHAR(500) NULL',
        'file_name' => 'VARCHAR(255) NULL',
        'attachments_json' => 'TEXT NULL',
        'created_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ) as $column => $definition) {
        perfEnsureColumn($pdo, $column, $definition);
    }
    foreach (array(
        'periode' => 'VARCHAR(50) NOT NULL DEFAULT ""',
        'period' => 'VARCHAR(50) NOT NULL DEFAULT ""',
        'period_label' => 'VARCHAR(100) NOT NULL DEFAULT ""',
        'judul' => 'VARCHAR(255) NOT NULL DEFAULT ""',
        'title' => 'VARCHAR(255) NOT NULL DEFAULT ""',
        'deskripsi' => "TEXT NULL",
        'description' => "TEXT NULL",
        'status' => 'VARCHAR(30) NOT NULL DEFAULT "submitted"',
        'attachments_json' => 'TEXT NULL',
    ) as $column => $definition) {
        perfEnsureColumnDefault($pdo, $column, $definition);
    }
}

function perfActorName(array $user)
{
    $name = trim((string)(isset($user['display_name']) ? $user['display_name'] : ''));
    if ($name === '') {
        $name = (string)(isset($user['username']) ? $user['username'] : '');
    }
    return mb_substr($name, 0, 120);
}

function perfNormalizeAttachmentUrl($path)
{
    $path = trim(str_replace('\\', '/', (string)$path));
    if ($path === '' || strpos($path, 'data:') === 0) {
        return null;
    }
    if (preg_match('/^https?:\/\//i', $path)) {
        return $path;
    }
    $path = preg_replace('#^/var/www/html/HRM/?#i', '', $path);
    $path = preg_replace('#^[A-Za-z]:/laragon/www/HumanResourceManagementSystem/?#i', '', $path);
    $path = ltrim($path, '/');
    $pos = strpos($path, 'uploads/');
    if ($pos !== false) {
        $path = substr($path, $pos);
    }
    if ($path === '' || strpos($path, 'uploads/') !== 0) {
        $path = ltrim($path, '/');
    }
    if (class_exists('UploadStorage')) {
        $resolved = UploadStorage::publicUrl($path);
        if ($resolved !== null) return $resolved;
    }
    return 'https://hris.deswaintegragroup.id/HRM/' . ltrim($path, '/');
}

function perfFileUrl($path)
{
    return perfNormalizeAttachmentUrl($path);
}

function perfSelect()
{
    return 'SELECT ps.*, CONCAT_WS(" ", e.first_name, e.last_name) AS employee_name,
                   CONCAT_WS(" ", te.first_name, te.last_name) AS target_employee_name
            FROM performance_submissions ps
            LEFT JOIN employees e ON e.id = ps.employee_id
            LEFT JOIN employees te ON te.id = ps.target_employee_id';
}

function perfFetchRow(PDO $pdo, $id, $companyKeyValue)
{
    $sql = perfSelect() . ' WHERE ps.id = ?';
    $params = array((int)$id);
    if ($companyKeyValue > 0) {
        $sql .= ' AND ps.company_id = ?';
        $params[] = $companyKeyValue;
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function perfComments(PDO $pdo, array $ids)
{
    $map = array();
    foreach ($ids as $id) {
        $map[(int)$id] = array();
    }
    $ids = array_keys($map);
    if (!$ids) {
        return $map;
    }
    try {
        $sql = 'SELECT c.id, c.submission_id, c.komentar, c.created_at,
                       COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), u.username) AS author_name
                FROM performance_comments c
                LEFT JOIN users u ON u.id = c.user_id
                LEFT JOIN employees e ON e.id = u.employee_id
                WHERE c.submission_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')
                ORDER BY c.created_at ASC, c.id ASC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($ids);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        try {
            $sql = 'SELECT id, submission_id, komentar, created_at, "" AS author_name
                    FROM performance_comments
                    WHERE submission_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')
                    ORDER BY created_at ASC, id ASC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($ids);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e2) {
            return $map;
        }
    }
    foreach ($rows as $row) {
        $submissionId = (int)$row['submission_id'];
        if (!isset($map[$submissionId])) {
            $map[$submissionId] = array();
        }
        $map[$submissionId][] = array(
            'id' => (int)$row['id'],
            'komentar' => (string)(isset($row['komentar']) ? $row['komentar'] : ''),
            'created_at' => isset($row['created_at']) ? $row['created_at'] : null,
            'author_name' => isset($row['author_name']) && $row['author_name'] !== null ? (string)$row['author_name'] : ''
        );
    }
    return $map;
}

function perfNormalizeAttachments($raw, $fallbackName = '', $fallbackPath = '')
{
    $items = array();
    if (is_string($raw) && trim($raw) !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $raw = $decoded;
        }
    }
    if (is_array($raw)) {
        foreach ($raw as $it) {
            if (is_string($it)) {
                $it = array('path' => $it);
            }
            if (!is_array($it)) {
                continue;
            }
            $path = isset($it['path']) ? $it['path'] : (isset($it['file_path']) ? $it['file_path'] : (isset($it['url']) ? $it['url'] : (isset($it['file_url']) ? $it['file_url'] : '')));
            $url = perfNormalizeAttachmentUrl($path);
            if ($url === null) {
                continue;
            }
            $name = isset($it['name']) ? $it['name'] : (isset($it['file_name']) ? $it['file_name'] : (isset($it['namaFile']) ? $it['namaFile'] : basename((string)$path)));
            $mime = isset($it['mime']) ? $it['mime'] : (isset($it['file_mime']) ? $it['file_mime'] : '');
            $items[] = array(
                'name' => (string)$name,
                'file_name' => (string)$name,
                'namaFile' => (string)$name,
                'path' => strpos($path, 'uploads/') !== false ? substr($path, strpos($path, 'uploads/')) : ltrim((string)$path, '/'),
                'url' => $url,
                'file_url' => $url,
                'mime' => (string)$mime,
                'file_mime' => (string)$mime,
            );
        }
    }
    $fallbackUrl = perfNormalizeAttachmentUrl($fallbackPath);
    if (!$items && $fallbackUrl !== null) {
        $name = $fallbackName !== '' ? $fallbackName : basename((string)$fallbackPath);
        $items[] = array(
            'name' => (string)$name,
            'file_name' => (string)$name,
            'namaFile' => (string)$name,
            'path' => strpos((string)$fallbackPath, 'uploads/') !== false ? substr((string)$fallbackPath, strpos((string)$fallbackPath, 'uploads/')) : ltrim((string)$fallbackPath, '/'),
            'url' => $fallbackUrl,
            'file_url' => $fallbackUrl,
            'mime' => '',
            'file_mime' => '',
        );
    }
    return $items;
}

function perfPrepareRow($row, $userId, array $comments, PDO $pdo = null)
{
    if (!is_array($row)) {
        $row = array();
    }
    $attachments = $pdo !== null
        ? HrisAttachments::fetch($pdo, 'performance', (int)(isset($row['id']) ? $row['id'] : 0), '../../')
        : array();
    $normalized = array();
    foreach ($attachments as $a) {
        $path = isset($a['path']) ? $a['path'] : (isset($a['file_path']) ? $a['file_path'] : '');
        $url = perfNormalizeAttachmentUrl(isset($a['url']) ? $a['url'] : $path);
        $a['url'] = $url;
        $a['file_url'] = $url;
        $normalized[] = $a;
    }
    if (!$normalized) {
        $normalized = perfNormalizeAttachments(
            isset($row['attachments_json']) ? $row['attachments_json'] : null,
            isset($row['file_name']) ? (string)$row['file_name'] : '',
            isset($row['file_path']) ? (string)$row['file_path'] : ''
        );
    }
    $periode = isset($row['period_label']) && trim((string)$row['period_label']) !== '' ? (string)$row['period_label']
        : (isset($row['periode']) ? (string)$row['periode'] : (isset($row['period']) ? (string)$row['period'] : ''));
    $judul = isset($row['judul']) && trim((string)$row['judul']) !== '' ? (string)$row['judul']
        : (isset($row['title']) ? (string)$row['title'] : '');
    $deskripsi = isset($row['deskripsi']) && $row['deskripsi'] !== null ? (string)$row['deskripsi']
        : (isset($row['description']) && $row['description'] !== null ? (string)$row['description'] : '');
    $fileUrl = perfFileUrl(isset($row['file_path']) ? $row['file_path'] : '');
    if ($fileUrl === null && !empty($normalized[0]['file_url'])) {
        $fileUrl = $normalized[0]['file_url'];
    }
    $fileName = isset($row['file_name']) && $row['file_name'] !== null ? (string)$row['file_name'] : null;
    if (($fileName === null || $fileName === '') && !empty($normalized[0]['file_name'])) {
        $fileName = (string)$normalized[0]['file_name'];
    }
    return array(
        'id' => (int)(isset($row['id']) ? $row['id'] : 0),
        'employee_id' => (int)(isset($row['employee_id']) ? $row['employee_id'] : 0),
        'employee_name' => isset($row['employee_name']) ? (string)$row['employee_name'] : '',
        'atasan_tujuan_id' => (int)(isset($row['atasan_tujuan_id']) ? $row['atasan_tujuan_id'] : 0),
        'target_employee_id' => (int)(isset($row['target_employee_id']) ? $row['target_employee_id'] : 0),
        'target_employee_name' => isset($row['target_employee_name']) ? (string)$row['target_employee_name'] : '',
        'assigned_at' => isset($row['assigned_at']) ? $row['assigned_at'] : null,
        'can_assign' => (int)(isset($row['atasan_tujuan_id']) ? $row['atasan_tujuan_id'] : 0) === (int)$userId
            && (int)(isset($row['target_employee_id']) ? $row['target_employee_id'] : 0) <= 0,
        'periode' => $periode,
        'period_label' => $periode,
        'period' => $periode,
        'judul' => $judul,
        'title' => $judul,
        'deskripsi' => $deskripsi,
        'description' => $deskripsi,
        'status' => isset($row['status']) ? (string)$row['status'] : 'submitted',
        'reviewer_notes' => isset($row['reviewer_notes']) && $row['reviewer_notes'] !== null
            ? (string)$row['reviewer_notes'] : null,
        'can_review' => (int)(isset($row['atasan_tujuan_id']) ? $row['atasan_tujuan_id'] : 0) === (int)$userId,
        'comments' => $comments,
        'file_url' => $fileUrl,
        'file_name' => $fileName,
        'created_at' => isset($row['created_at']) ? $row['created_at'] : null,
        'updated_at' => isset($row['updated_at']) ? $row['updated_at'] : null,
        'attachments' => $normalized,
        'attachments_json' => json_encode($normalized),
    );
}

function perfEmployeeInCompany(PDO $pdo, $employeeId, $companyKeyValue)
{
    $sql = 'SELECT id FROM employees WHERE id = ?';
    $params = array((int)$employeeId);
    if ($companyKeyValue > 0) {
        $sql .= ' AND company_id = ?';
        $params[] = $companyKeyValue;
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);
    return $stmt->fetch() !== false;
}

function perfUserInCompany(PDO $pdo, $targetUserId, $companyKeyValue)
{
    $sql = 'SELECT u.id FROM users u
            LEFT JOIN employees e ON e.id = u.employee_id
            WHERE u.id = ?';
    $params = array((int)$targetUserId);
    if ($companyKeyValue > 0) {
        $sql .= ' AND COALESCE(u.company_id, e.company_id) = ?';
        $params[] = $companyKeyValue;
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);
    return $stmt->fetch() !== false;
}

function perfDecodeDataUrl($value, &$mime)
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

function perfExtensionForMime($mime)
{
    $map = array(
        'application/pdf' => 'pdf',
        'application/msword' => 'doc',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'application/vnd.ms-excel' => 'xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'video/mp4' => 'mp4',
        'video/quicktime' => 'mov',
        'video/webm' => 'webm',
        'video/x-matroska' => 'mkv',
        'text/plain' => 'txt',
        'text/csv' => 'csv',
        'application/zip' => 'zip'
    );
    return isset($map[(string)$mime]) ? $map[(string)$mime] : 'bin';
}

function perfNormalizeUpload(array $file)
{
    if (isset($file['name']) && is_array($file['name'])) {
        return array(
            'name' => isset($file['name'][0]) ? $file['name'][0] : '',
            'tmp_name' => isset($file['tmp_name'][0]) ? $file['tmp_name'][0] : '',
            'error' => isset($file['error'][0]) ? $file['error'][0] : UPLOAD_ERR_NO_FILE
        );
    }
    return $file;
}

function perfStoreFileBytes($original, $bytes)
{
    require_once __DIR__ . '/../helper/UploadStorage.php';
    $stored = UploadStorage::storeBytes($original, $bytes, 'performance', '', 100 * 1024 * 1024);
    return array(
        'name' => $stored['name'],
        'path' => $stored['path'],
        'mime' => $stored['mime'] !== '' ? $stored['mime'] : 'application/octet-stream',
    );
}

function perfResolveFile(array $body)
{
    $bodyName = '';
    foreach (array('attachment_name', 'file_name') as $key) {
        if (isset($body[$key]) && trim((string)$body[$key]) !== '') {
            $bodyName = trim((string)$body[$key]);
            break;
        }
    }
    $fieldNames = array('file', 'attachment', 'lampiran', 'dokumen', 'photo', 'image');
    foreach ($fieldNames as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = perfNormalizeUpload($_FILES[$key]);
        $error = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
        if ($error === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($error !== UPLOAD_ERR_OK) {
            if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
            }
            throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
        }
        $original = isset($file['name']) ? basename((string)$file['name']) : '';
        if ($original === '') {
            $original = $bodyName;
        }
        $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
        if ($tmp === '' || !is_uploaded_file($tmp)) {
            throw new InvalidArgumentException('Lampiran tidak valid', 422);
        }
        $bytes = @file_get_contents($tmp);
        if ($bytes === false) {
            throw new RuntimeException('Gagal membaca lampiran', 500);
        }
        return perfStoreFileBytes($original, $bytes);
    }

    foreach (array('file', 'attachment') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $mime = '';
        $bytes = perfDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        $name = $bodyName;
        if ($name !== '') {
            $parts = explode(',', $name);
            $name = trim($parts[0]);
        }
        if ($name === '') {
            $name = 'performance.' . perfExtensionForMime($mime);
        }
        return perfStoreFileBytes($name, $bytes);
    }
    return null;
}

function perfIsVideoUpload($name, $mime = '')
{
    $mime = strtolower(trim((string)$mime));
    if (strpos($mime, 'video/') === 0) {
        return true;
    }
    $ext = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));
    return in_array($ext, array('mp4', 'mov', 'avi', 'mkv', 'webm', '3gp', 'm4v', 'mpeg', 'mpg'), true);
}

function perfAssertNoVideoFiles(array $files)
{
    foreach ($files as $file) {
        $name = isset($file['name']) ? $file['name'] : '';
        $mime = isset($file['mime']) ? $file['mime'] : '';
        if (perfIsVideoUpload($name, $mime)) {
            throw new InvalidArgumentException('Lampiran video tidak diperbolehkan', 422);
        }
    }
}

function perfResolveFiles(array $body)
{
    $files = array();
    try {
        $uploads = HrisAttachments::collect();
    } catch (InvalidArgumentException $e) {
        throw $e;
    }
    foreach ($uploads as $upload) {
        $name = isset($upload['name']) ? $upload['name'] : '';
        $mime = '';
        if (isset($upload['tmp']) && is_string($upload['tmp']) && $upload['tmp'] !== '' && is_file($upload['tmp'])) {
            if (function_exists('finfo_open')) {
                $fi = @finfo_open(FILEINFO_MIME_TYPE);
                if ($fi) {
                    $det = @finfo_file($fi, $upload['tmp']);
                    if (is_string($det) && $det !== '') $mime = $det;
                    @finfo_close($fi);
                }
            }
        }
        if (perfIsVideoUpload($name, $mime)) {
            throw new InvalidArgumentException('Lampiran video tidak diperbolehkan', 422);
        }
        // Dipindahkan langsung agar file besar tidak memenuhi memori PHP.
        $stored = UploadStorage::storeUploadedFile(array(
            'name' => $name !== '' ? $name : 'lampiran',
            'tmp_name' => $upload['tmp'],
            'error' => UPLOAD_ERR_OK,
            'type' => $mime,
        ), 'performance', 100 * 1024 * 1024);
        $files[] = array(
            'name' => $stored['name'],
            'path' => $stored['path'],
            'mime' => $stored['mime'],
        );
    }
    if (!$files) {
        $single = perfResolveFile($body);
        if ($single !== null) {
            if (perfIsVideoUpload(isset($single['name']) ? $single['name'] : '', isset($single['mime']) ? $single['mime'] : '')) {
                throw new InvalidArgumentException('Lampiran video tidak diperbolehkan', 422);
            }
            $files[] = $single;
        }
    }
    perfAssertNoVideoFiles($files);
    return $files;
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        perfEnsureSchema($pdo);
        $scope = isset($_GET['scope']) ? strtolower(trim((string)$_GET['scope'])) : '';
        $sql = perfSelect() . ' WHERE ps.company_id = ?';
        $params = array($companyKeyValue);

        if ($scope === 'review') {
            $sql .= ' AND ps.atasan_tujuan_id = ?';
            $params[] = $userId;
        } elseif (!$isHr) {
            $sql .= ' AND (ps.employee_id = ?';
            $params[] = (int)$employeeId;
            if ((int)$employeeId > 0) {
                $sql .= ' OR ps.target_employee_id = ?';
                $params[] = (int)$employeeId;
            }
            $sql .= ')';
        } elseif (isset($_GET['employee_id']) && (int)$_GET['employee_id'] > 0) {
            $sql .= ' AND ps.employee_id = ?';
            $params[] = (int)$_GET['employee_id'];
        }

        $status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';
        if ($status !== '') {
            $sql .= ' AND ps.status = ?';
            $params[] = $status;
        }
        $periode = isset($_GET['periode']) ? trim((string)$_GET['periode']) : '';
        if ($periode !== '') {
            $sql .= ' AND ps.periode = ?';
            $params[] = $periode;
        }

        $sql .= ' ORDER BY ps.id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $ids = array();
        foreach ($rows as $row) {
            $ids[] = (int)$row['id'];
        }
        $commentsById = array();
        try {
            $commentsById = perfComments($pdo, $ids);
        } catch (Throwable $e) {
            error_log('performance_management.php comments: ' . $e->getMessage());
            $commentsById = array();
        }
        $data = array();
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $rowComments = isset($commentsById[$id]) && is_array($commentsById[$id]) ? $commentsById[$id] : array();
            try {
                $data[] = perfPrepareRow($row, $userId, $rowComments, $pdo);
            } catch (Throwable $e) {
                error_log('performance_management.php row: ' . $e->getMessage());
            }
        }
        Json::ok('OK', array('data' => $data));
    } catch (Throwable $e) {
        error_log('performance_management.php GET: ' . $e->getMessage());
        $sqlState = ($e instanceof PDOException && isset($e->errorInfo[0]))
            ? (string)$e->errorInfo[0]
            : '';
        $msg = strtolower($e->getMessage());
        $missingTable = $sqlState === '42S02'
            || strpos($msg, "doesn't exist") !== false
            || strpos($msg, 'does not exist') !== false;
        if ($missingTable) {
            Json::ok('OK', array('data' => array()));
        }
        Json::error('Gagal memuat pengajuan performance: ' . $e->getMessage(), 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // PHP mengosongkan $_POST dan $_FILES bila isi permintaan melebihi post_max_size.
    $contentType = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string)$_SERVER['CONTENT_TYPE']) : '';
    $contentLength = isset($_SERVER['CONTENT_LENGTH']) ? (int)$_SERVER['CONTENT_LENGTH'] : 0;
    if ($contentLength > 0 && !$_POST && !$_FILES && strpos($contentType, 'multipart/form-data') === 0) {
        Json::error('Total ukuran lampiran melebihi batas server (maksimal ' . ini_get('post_max_size') . ')', 413);
    }
    $body = Json::readRequest();
    $action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';

    try {
        perfEnsureSchema($pdo);
        if ($action === 'create') {
            if (!$userId || $isHr) {
                Json::error('HR tidak dapat mengajukan performance', 403);
            }
            $targetEmployeeId = $isHr && isset($body['employee_id']) && (int)$body['employee_id'] > 0
                ? (int)$body['employee_id']
                : (int)$employeeId;
            if ($targetEmployeeId <= 0) {
                // Fallback: resolve employee from current user
                $uid = (int)$userId;
                if ($uid > 0) {
                    $st = $pdo->prepare('SELECT e.id FROM employees e JOIN users u ON u.employee_id = e.id WHERE u.id = ? LIMIT 1');
                    $st->execute(array($uid));
                    $r = $st->fetch(PDO::FETCH_ASSOC);
                    if ($r) {
                        $targetEmployeeId = (int)$r['id'];
                    } else {
                        try {
                            $st2 = $pdo->prepare('SELECT id FROM employees WHERE user_id = ? LIMIT 1');
                            $st2->execute(array($uid));
                            $r2 = $st2->fetch(PDO::FETCH_ASSOC);
                            if ($r2) {
                                $targetEmployeeId = (int)$r2['id'];
                            }
                        } catch (Throwable $e) {
                        }
                    }
                    if ($targetEmployeeId <= 0) {
                        try {
                            $st3 = $pdo->prepare('SELECT e.id FROM employees e JOIN users u ON u.username = e.user_name WHERE u.id = ? LIMIT 1');
                            $st3->execute(array($uid));
                            $r3 = $st3->fetch(PDO::FETCH_ASSOC);
                            if ($r3) {
                                $targetEmployeeId = (int)$r3['id'];
                            }
                        } catch (Throwable $e) {
                        }
                    }
                }
            }
            if ($targetEmployeeId <= 0) {
                throw new InvalidArgumentException('Identitas karyawan tidak tersedia. Pastikan akun terhubung ke data karyawan.', 422);
            }
            $empRow = null;
            $stChk = $pdo->prepare('SELECT id, company_id FROM employees WHERE id = ? LIMIT 1');
            $stChk->execute(array($targetEmployeeId));
            $empRow = $stChk->fetch(PDO::FETCH_ASSOC);
            if (!$empRow) {
                throw new InvalidArgumentException('employee_id tidak ditemukan', 422);
            }
            $empCompanyId = isset($empRow['company_id']) ? (int)$empRow['company_id'] : 0;
            if ($companyKeyValue <= 0 && $empCompanyId > 0) {
                $companyKeyValue = $empCompanyId;
            }
            if ($companyKeyValue > 0 && $empCompanyId > 0 && $empCompanyId !== $companyKeyValue) {
                $ownsEmployee = $isHr;
                if (!$ownsEmployee) {
                    $own = $pdo->prepare('SELECT 1 FROM users WHERE id = ? AND employee_id = ? LIMIT 1');
                    $own->execute(array((int)$userId, $targetEmployeeId));
                    $ownsEmployee = (bool)$own->fetchColumn();
                }
                if (!$ownsEmployee) {
                    throw new InvalidArgumentException('employee_id tidak ditemukan pada perusahaan ini', 422);
                }
                $companyKeyValue = $empCompanyId;
            }
            $atasanId = isset($body['atasan_tujuan_id']) ? (int)$body['atasan_tujuan_id'] : 0;
            if ($atasanId <= 0) {
                throw new InvalidArgumentException('Head/Atasan Divisi tujuan wajib dipilih', 422);
            }
            $atasanOk = perfUserInCompany($pdo, $atasanId, $companyKeyValue);
            if (!$atasanOk && $companyKeyValue > 0) {
                $atasanOk = perfUserInCompany($pdo, $atasanId, 0);
            }
            if (!$atasanOk) {
                throw new InvalidArgumentException('atasan_tujuan_id tidak ditemukan pada perusahaan ini', 422);
            }
            if (!(new LeaveLeaderService())->isApproverFor($atasanId, $targetEmployeeId, $companyId)) {
                throw new InvalidArgumentException('Tujuan yang dipilih bukan Head/Atasan Divisi Anda. Muat ulang lalu pilih kembali', 422);
            }
            $periodValue = trim((string)(isset($_POST['period_label']) ? $_POST['period_label'] : (isset($body['period_label']) ? $body['period_label'] : (isset($_POST['period']) ? $_POST['period'] : (isset($body['period']) ? $body['period'] : (isset($_POST['periode']) ? $_POST['periode'] : (isset($body['periode']) ? $body['periode'] : '')))))));
            $judul = trim((string)(isset($_POST['judul']) ? $_POST['judul'] : (isset($body['judul']) ? $body['judul'] : (isset($_POST['title']) ? $_POST['title'] : (isset($body['title']) ? $body['title'] : '')))));
            $deskripsi = trim((string)(isset($_POST['deskripsi']) ? $_POST['deskripsi'] : (isset($body['deskripsi']) ? $body['deskripsi'] : (isset($_POST['description']) ? $_POST['description'] : (isset($body['description']) ? $body['description'] : '')))));
            if ($judul === '') {
                throw new InvalidArgumentException('Judul wajib diisi', 422);
            }
            $files = perfResolveFiles($body);
            if (!$files) {
                throw new InvalidArgumentException('Lampiran wajib diunggah', 422);
            }
            $file = !empty($files) ? $files[0] : null;
            $attachmentsJson = json_encode(perfNormalizeAttachments($files, $file ? $file['name'] : '', $file ? $file['path'] : ''));

            $columns = array();
            $values = array();
            $addCol = function ($col, $val) use (&$columns, &$values, $pdo) {
                if (perfTableHasColumn($pdo, 'performance_submissions', $col)) {
                    $columns[] = $col;
                    $values[] = $val;
                }
            };
            $addCol('company_id', $companyKeyValue);
            $addCol('employee_id', $targetEmployeeId);
            $addCol('atasan_tujuan_id', $atasanId);
            $addCol('periode', mb_substr($periodValue, 0, 50));
            $addCol('period', mb_substr($periodValue, 0, 50));
            $addCol('period_label', mb_substr($periodValue, 0, 100));
            $addCol('judul', mb_substr($judul, 0, 255));
            $addCol('title', mb_substr($judul, 0, 255));
            $addCol('deskripsi', $deskripsi !== '' ? $deskripsi : null);
            $addCol('description', $deskripsi !== '' ? $deskripsi : null);
            $addCol('status', 'submitted');
            $addCol('file_path', $file ? $file['path'] : null);
            $addCol('file_name', $file ? $file['name'] : null);
            $addCol('attachments_json', $attachmentsJson);
            $addCol('created_at', date('Y-m-d H:i:s'));
            $addCol('updated_at', date('Y-m-d H:i:s'));

            $placeholders = implode(', ', array_fill(0, count($columns), '?'));
            $stmt = $pdo->prepare('INSERT INTO performance_submissions (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')');
            $stmt->execute($values);
            $id = (int)$pdo->lastInsertId();
            HrisAttachments::save($pdo, 'performance', $id, $files);
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            (new NotificationService())->performanceSubmitted($row);
            Json::out(array(
                'success' => true,
                'message' => 'Pengajuan performance berhasil dibuat',
                'data' => perfPrepareRow($row, $userId, array(), $pdo)
            ), 201);
        }

        if ($action === 'assign_target') {
            $id = isset($body['id']) ? (int)$body['id'] : 0;
            $targetEmployeeId = isset($body['target_employee_id'])
                ? (int)$body['target_employee_id']
                : (isset($body['employee_id']) ? (int)$body['employee_id'] : 0);
            if ($id <= 0 || $targetEmployeeId <= 0) {
                throw new InvalidArgumentException('id dan target_employee_id wajib diisi', 422);
            }
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            if (!$row) {
                Json::error('Pengajuan performance tidak ditemukan', 404);
            }
            if ((int)$row['atasan_tujuan_id'] !== $userId) {
                Json::error('Hanya Head/Atasan Divisi tujuan yang dapat memilih karyawan', 403);
            }
            if (!perfEmployeeInCompany($pdo, $targetEmployeeId, $companyKeyValue)) {
                throw new InvalidArgumentException('Karyawan tujuan tidak ditemukan pada perusahaan ini', 422);
            }
            $stmt = $pdo->prepare(
                'UPDATE performance_submissions
                 SET target_employee_id = ?, assigned_by = ?, assigned_at = NOW(),
                     status = CASE WHEN status = "submitted" THEN "on_reviewed" ELSE status END,
                     updated_at = NOW()
                 WHERE id = ? AND company_id = ?'
            );
            $stmt->execute(array($targetEmployeeId, $userId, $id, $companyKeyValue));
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            (new NotificationService())->performanceAssigned($row);
            Json::ok('Karyawan tujuan berhasil dipilih', array('data' => perfPrepareRow($row, $userId, array(), $pdo)));
        }

        if ($action === 'resubmit') {
            $id = isset($body['id']) ? (int)$body['id'] : 0;
            if ($id <= 0) {
                throw new InvalidArgumentException('id wajib diisi', 422);
            }
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            if (!$row) {
                Json::error('Pengajuan performance tidak ditemukan', 404);
            }
            if ($isHr) {
                Json::error('HR hanya dapat melihat status performance', 403);
            }
            if ((int)$row['employee_id'] !== (int)$employeeId
                && (int)$row['target_employee_id'] !== (int)$employeeId
                && (int)$row['atasan_tujuan_id'] !== $userId) {
                Json::error('Anda tidak memiliki izin untuk mengirim revisi', 403);
            }
            $files = perfResolveFiles($body);
            $komentar = trim((string)(isset($body['komentar']) ? $body['komentar'] : (isset($body['penjelasan']) ? $body['penjelasan'] : (isset($body['explanation']) ? $body['explanation'] : ''))));
            if (!$files && $komentar === '') {
                throw new InvalidArgumentException('Lampiran atau penjelasan wajib diisi', 422);
            }
            $file = !empty($files) ? $files[0] : null;
            $stmt = $pdo->prepare(
                'UPDATE performance_submissions
                  SET status = "revised", file_path = COALESCE(?, file_path),
                     file_name = COALESCE(?, file_name), updated_at = NOW()
                 WHERE id = ? AND company_id = ?'
            );
            $stmt->execute(array(
                $file ? $file['path'] : null,
                $file ? $file['name'] : null,
                $id,
                $companyKeyValue
            ));
            if ($files) {
                HrisAttachments::replace($pdo, 'performance', $id, $files);
            }
            if ($komentar !== '') {
                try {
                    $cstmt = $pdo->prepare('INSERT INTO performance_comments (submission_id, user_id, komentar, created_at) VALUES (?, ?, ?, NOW())');
                    $cstmt->execute(array($id, $userId, $komentar));
                } catch (Throwable $e) {
                    error_log('performance_management.php resubmit comment: ' . $e->getMessage());
                }
            }
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            (new NotificationService())->performanceReplied($row, $userId, 'Revisi Performance', 'mengirim revisi untuk');
            Json::ok('Revisi berhasil dikirim', array('data' => perfPrepareRow($row, $userId, array(), $pdo)));
        }

        if ($action === 'review') {
            $id = isset($body['id']) ? (int)$body['id'] : 0;
            $status = isset($body['status']) ? strtolower(trim((string)$body['status'])) : '';
            $reviewStatuses = array('need_revise', 'approved', 'feedback', 'need_action');
            if ($id <= 0 || !in_array($status, $reviewStatuses, true)) {
                throw new InvalidArgumentException('id dan status review tidak valid', 422);
            }
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            if (!$row) {
                Json::error('Pengajuan performance tidak ditemukan', 404);
            }
            if ($isHr) {
                Json::error('HR hanya dapat melihat status performance', 403);
            }
            if ((int)$row['atasan_tujuan_id'] !== $userId) {
                Json::error('Hanya atasan tujuan yang dapat meninjau', 403);
            }
            $notes = isset($body['reviewer_notes']) ? trim((string)$body['reviewer_notes']) : '';
            $stmt = $pdo->prepare(
                'UPDATE performance_submissions
                 SET status = ?, reviewer_notes = ?, updated_at = NOW()
                 WHERE id = ? AND company_id = ?'
            );
            $stmt->execute(array($status, $notes !== '' ? $notes : null, $id, $companyKeyValue));
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            (new NotificationService())->performanceReviewed($row);
            Json::ok('Status performance berhasil diperbarui', array('data' => perfPrepareRow($row, $userId, array(), $pdo)));
        }

        if ($action === 'comment') {
            $id = isset($body['id']) ? (int)$body['id'] : 0;
            $komentar = isset($body['komentar']) ? trim((string)$body['komentar']) : '';
            if ($id <= 0 || $komentar === '') {
                throw new InvalidArgumentException('id dan komentar wajib diisi', 422);
            }
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            if (!$row) {
                Json::error('Pengajuan performance tidak ditemukan', 404);
            }
            if ($isHr) {
                Json::error('HR hanya dapat melihat status performance', 403);
            }
            if ((int)$row['employee_id'] !== (int)$employeeId
                && (int)$row['atasan_tujuan_id'] !== $userId) {
                Json::error('Anda tidak memiliki izin untuk berkomentar', 403);
            }
            $stmt = $pdo->prepare(
                'INSERT INTO performance_comments (submission_id, user_id, komentar, created_at)
                 VALUES (?, ?, ?, NOW())'
            );
            $stmt->execute(array($id, $userId, $komentar));
            $commentId = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE performance_submissions SET updated_at = NOW() WHERE id = ?')
                ->execute(array($id));
            (new NotificationService())->performanceReplied($row, $userId, 'Komentar Performance', 'mengomentari');
            Json::ok('Komentar berhasil dikirim', array('data' => array(
                'id' => $commentId,
                'komentar' => $komentar,
                'created_at' => null,
                'author_name' => perfActorName($user)
            )));
        }

        Json::error('Aksi tidak dikenal', 400);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
    } catch (RuntimeException $e) {
        error_log('performance_management.php runtime: ' . $e->getMessage());
        Json::error($e->getMessage(), 500);
    } catch (PDOException $e) {
        error_log('performance_management.php PDO: ' . $e->getMessage());
        Json::error('Gagal memproses pengajuan performance', 500);
    } catch (Throwable $e) {
        error_log('performance_management.php throwable: ' . $e->getMessage());
        Json::error('Gagal memproses pengajuan performance', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
