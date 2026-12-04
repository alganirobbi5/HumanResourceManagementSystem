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

$user = Auth::requireApi();
$companyId = Auth::companyId();
$companyKeyValue = $companyId !== null ? (int)$companyId : 0;
$userId = (int)Auth::userId();
$employeeId = Auth::employeeId();
$isHr = Auth::canApprove() || Auth::isSuperAdmin();
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function perfStatuses()
{
    return array('submitted', 'on_reviewed', 'feedback', 'need_revise', 'revised',
                 'need_action', 'approved', 'rejected', 'completed', 'not_completed');
}

function perfEnsureColumn(PDO $pdo, $column, $definition)
{
    try {
        $stmt = $pdo->prepare('SHOW COLUMNS FROM performance_submissions LIKE ?');
        $stmt->execute(array($column));
        if ($stmt->fetch() !== false) {
            return;
        }
        $pdo->exec('ALTER TABLE performance_submissions ADD COLUMN `' . $column . '` ' . $definition);
    } catch (PDOException $e) {
        error_log('performance_management.php column ' . $column . ': ' . $e->getMessage());
    }
}

function perfEnsureSchema(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS performance_submissions (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            company_id INT NOT NULL,
            employee_id INT NOT NULL,
            atasan_tujuan_id INT NOT NULL,
            periode VARCHAR(50) NOT NULL,
            judul VARCHAR(255) NOT NULL,
            deskripsi TEXT NULL,
            status VARCHAR(30) NOT NULL DEFAULT "submitted",
            reviewer_notes TEXT NULL,
            file_path VARCHAR(500) NULL,
            file_name VARCHAR(255) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_performance_submissions_company_employee (company_id, employee_id),
            KEY idx_performance_submissions_status (status),
            KEY idx_performance_submissions_atasan (atasan_tujuan_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS performance_comments (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            submission_id INT NOT NULL,
            user_id INT NOT NULL,
            komentar TEXT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_performance_comments_submission (submission_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
        error_log('performance_management.php schema: ' . $e->getMessage());
    }
    foreach (array(
        'company_id' => 'INT NOT NULL DEFAULT 0',
        'employee_id' => 'INT NOT NULL DEFAULT 0',
        'atasan_tujuan_id' => 'INT NOT NULL DEFAULT 0',
        'periode' => 'VARCHAR(50) NOT NULL DEFAULT ""',
        'judul' => 'VARCHAR(255) NOT NULL DEFAULT ""',
        'deskripsi' => 'TEXT NULL',
        'status' => 'VARCHAR(30) NOT NULL DEFAULT "submitted"',
        'reviewer_notes' => 'TEXT NULL',
        'file_path' => 'VARCHAR(500) NULL',
        'file_name' => 'VARCHAR(255) NULL',
        'created_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    ) as $column => $definition) {
        perfEnsureColumn($pdo, $column, $definition);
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

function perfFileUrl($path)
{
    $path = (string)$path;
    if ($path === '' || strpos($path, 'data:') === 0) {
        return null;
    }
    return '../../' . ltrim(str_replace('\\', '/', $path), '/');
}

function perfSelect()
{
    return 'SELECT ps.*, CONCAT_WS(" ", e.first_name, e.last_name) AS employee_name
            FROM performance_submissions ps
            LEFT JOIN employees e ON e.id = ps.employee_id';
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
    $sql = 'SELECT c.id, c.submission_id, c.komentar, c.created_at,
                   COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), u.username) AS author_name
            FROM performance_comments c
            LEFT JOIN users u ON u.id = c.user_id
            LEFT JOIN employees e ON e.id = u.employee_id
            WHERE c.submission_id IN (' . implode(', ', array_fill(0, count($ids), '?')) . ')
            ORDER BY c.created_at ASC, c.id ASC';
    $stmt = $pdo->prepare($sql);
    $stmt->execute($ids);
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $submissionId = (int)$row['submission_id'];
        if (!isset($map[$submissionId])) {
            $map[$submissionId] = array();
        }
        $map[$submissionId][] = array(
            'id' => (int)$row['id'],
            'komentar' => (string)$row['komentar'],
            'created_at' => $row['created_at'],
            'author_name' => $row['author_name'] !== null ? (string)$row['author_name'] : ''
        );
    }
    return $map;
}

function perfPrepareRow($row, $userId, array $comments, PDO $pdo = null)
{
    if (!is_array($row)) {
        $row = array();
    }
    return array(
        'id' => (int)$row['id'],
        'employee_id' => (int)$row['employee_id'],
        'employee_name' => isset($row['employee_name']) ? (string)$row['employee_name'] : '',
        'atasan_tujuan_id' => (int)$row['atasan_tujuan_id'],
        'periode' => (string)$row['periode'],
        'judul' => (string)$row['judul'],
        'deskripsi' => isset($row['deskripsi']) && $row['deskripsi'] !== null ? (string)$row['deskripsi'] : '',
        'status' => (string)$row['status'],
        'reviewer_notes' => isset($row['reviewer_notes']) && $row['reviewer_notes'] !== null
            ? (string)$row['reviewer_notes'] : null,
        'can_review' => (int)$row['atasan_tujuan_id'] === (int)$userId,
        'comments' => $comments,
        'file_url' => perfFileUrl(isset($row['file_path']) ? $row['file_path'] : ''),
        'file_name' => isset($row['file_name']) && $row['file_name'] !== null ? (string)$row['file_name'] : null,
        'created_at' => isset($row['created_at']) ? $row['created_at'] : null,
        'updated_at' => isset($row['updated_at']) ? $row['updated_at'] : null,
        'attachments' => $pdo !== null
            ? HrisAttachments::fetch($pdo, 'performance', (int)(isset($row['id']) ? $row['id'] : 0), '../../')
            : array()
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

function perfResolveFiles(array $body)
{
    $files = array();
    try {
        $uploads = HrisAttachments::collect();
    } catch (InvalidArgumentException $e) {
        throw $e;
    }
    foreach ($uploads as $upload) {
        $bytes = @file_get_contents($upload['tmp']);
        if ($bytes === false) {
            continue;
        }
        $files[] = perfStoreFileBytes($upload['name'], $bytes);
    }
    if (!$files) {
        $single = perfResolveFile($body);
        if ($single !== null) {
            $files[] = $single;
        }
    }
    return $files;
}

perfEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $scope = isset($_GET['scope']) ? strtolower(trim((string)$_GET['scope'])) : '';
        $sql = perfSelect() . ' WHERE ps.company_id = ?';
        $params = array($companyKeyValue);

        if ($scope === 'review') {
            $sql .= ' AND ps.atasan_tujuan_id = ?';
            $params[] = $userId;
        } elseif (!$isHr) {
            $sql .= ' AND ps.employee_id = ?';
            $params[] = (int)$employeeId;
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
        $commentsById = perfComments($pdo, $ids);
        $data = array();
        foreach ($rows as $row) {
            $id = (int)$row['id'];
            $data[] = perfPrepareRow($row, $userId, isset($commentsById[$id]) ? $commentsById[$id] : array(), $pdo);
        }
        Json::ok('OK', array('data' => $data));
    } catch (PDOException $e) {
        Json::error('Gagal memuat pengajuan performance', 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = Json::readRequest();
    $action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';

    try {
        if ($action === 'create') {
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
                // Izinkan jika employee memang milik user login (kasus company session tidak sinkron).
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
                throw new InvalidArgumentException('Atasan/SLT tujuan wajib dipilih', 422);
            }
            $atasanOk = perfUserInCompany($pdo, $atasanId, $companyKeyValue);
            if (!$atasanOk && $companyKeyValue > 0) {
                // Fallback: validasi atasan berdasarkan company employee jika mapping user company berbeda.
                $atasanOk = perfUserInCompany($pdo, $atasanId, 0);
            }
            if (!$atasanOk) {
                throw new InvalidArgumentException('atasan_tujuan_id tidak ditemukan pada perusahaan ini', 422);
            }
            $periode = isset($body['periode']) ? trim((string)$body['periode']) : '';
            $judul = isset($body['judul']) ? trim((string)$body['judul']) : '';
            $deskripsi = isset($body['deskripsi']) ? trim((string)$body['deskripsi']) : '';
            if ($periode === '' || $judul === '') {
                throw new InvalidArgumentException('Judul dan periode wajib diisi', 422);
            }
            $files = perfResolveFiles($body);
            $file = !empty($files) ? $files[0] : null;

            $stmt = $pdo->prepare(
                'INSERT INTO performance_submissions
                 (company_id, employee_id, atasan_tujuan_id, periode, judul, deskripsi, status,
                  file_path, file_name, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, "submitted", ?, ?, NOW(), NOW())'
            );
            $stmt->execute(array(
                $companyKeyValue,
                $targetEmployeeId,
                $atasanId,
                mb_substr($periode, 0, 50),
                mb_substr($judul, 0, 255),
                $deskripsi !== '' ? $deskripsi : null,
                $file ? $file['path'] : null,
                $file ? $file['name'] : null
            ));
            $id = (int)$pdo->lastInsertId();
            HrisAttachments::save($pdo, 'performance', $id, $files);
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            Json::out(array(
                'success' => true,
                'message' => 'Pengajuan performance berhasil dibuat',
                'data' => perfPrepareRow($row, $userId, array(), $pdo)
            ), 201);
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
            if (!$isHr && (int)$row['employee_id'] !== (int)$employeeId
                && (int)$row['atasan_tujuan_id'] !== $userId) {
                Json::error('Anda tidak memiliki izin untuk mengirim revisi', 403);
            }
            $files = perfResolveFiles($body);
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
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            Json::ok('Revisi berhasil dikirim', array('data' => perfPrepareRow($row, $userId, array(), $pdo)));
        }

        if ($action === 'review') {
            $id = isset($body['id']) ? (int)$body['id'] : 0;
            $status = isset($body['status']) ? strtolower(trim((string)$body['status'])) : '';
            if ($id <= 0 || !in_array($status, perfStatuses(), true)) {
                throw new InvalidArgumentException('id dan status review tidak valid', 422);
            }
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
            if (!$row) {
                Json::error('Pengajuan performance tidak ditemukan', 404);
            }
            if (!$isHr && (int)$row['atasan_tujuan_id'] !== $userId) {
                Json::error('Hanya atasan tujuan atau HR yang dapat meninjau', 403);
            }
            $notes = isset($body['reviewer_notes']) ? trim((string)$body['reviewer_notes']) : '';
            $stmt = $pdo->prepare(
                'UPDATE performance_submissions
                 SET status = ?, reviewer_notes = ?, updated_at = NOW()
                 WHERE id = ? AND company_id = ?'
            );
            $stmt->execute(array($status, $notes !== '' ? $notes : null, $id, $companyKeyValue));
            $row = perfFetchRow($pdo, $id, $companyKeyValue);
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
            if (!$isHr && (int)$row['employee_id'] !== (int)$employeeId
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
        Json::error('Gagal memproses pengajuan performance: ' . $e->getMessage(), 500);
    } catch (Throwable $e) {
        error_log('performance_management.php throwable: ' . $e->getMessage());
        Json::error('Gagal memproses pengajuan performance: ' . $e->getMessage(), 500);
    }
}

Json::error('Method tidak diizinkan', 405);
