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
require_once __DIR__ . '/../common/Attachments.php';

$user = Auth::requireApi();
$companyId = Auth::companyId();
$companyKeyValue = (int)$companyId;
$isHr = Auth::isHr() || Auth::isSuperAdmin();
$userId = (int)Auth::userId();
if ($companyKeyValue <= 0) {
    try {
        $stmtCompany = DBConnection::pdo()->prepare(
            'SELECT company_id FROM users WHERE id = ? LIMIT 1'
        );
        $stmtCompany->execute(array($userId));
        $companyRow = $stmtCompany->fetch(PDO::FETCH_ASSOC);
        if ($companyRow && !empty($companyRow['company_id'])) {
            $companyKeyValue = (int)$companyRow['company_id'];
        }
    } catch (Exception $e) {
    }
}
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function regEnsureColumn(PDO $pdo, $table, $column, $definition)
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

function regEnsureSchema(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS company_regulations (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            company_id INT NOT NULL,
            division_id INT NULL,
            category ENUM("SOP", "Kebijakan", "Memo Internal", "Form", "IK", "Bisnis Proses") NOT NULL,
            document_number VARCHAR(80) NULL,
            title VARCHAR(200) NOT NULL,
            description TEXT NULL,
            file_name VARCHAR(255) NULL,
            file_path VARCHAR(255) NULL,
            file_mime VARCHAR(100) NULL,
            created_by_name VARCHAR(120) NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY idx_company_regulations_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }
    regEnsureColumn($pdo, 'company_regulations', 'company_id', 'INT NOT NULL');
    regEnsureColumn($pdo, 'company_regulations', 'division_id', 'INT NULL');
    regEnsureColumn($pdo, 'company_regulations', 'category', 'VARCHAR(80) NOT NULL');
    regEnsureColumn($pdo, 'company_regulations', 'document_number', 'VARCHAR(80) NULL');
    regEnsureColumn($pdo, 'company_regulations', 'title', 'VARCHAR(200) NOT NULL');
    regEnsureColumn($pdo, 'company_regulations', 'description', 'TEXT NULL');
    regEnsureColumn($pdo, 'company_regulations', 'file_name', 'VARCHAR(255) NULL');
    regEnsureColumn($pdo, 'company_regulations', 'file_path', 'VARCHAR(255) NULL');
    regEnsureColumn($pdo, 'company_regulations', 'file_mime', 'VARCHAR(100) NULL');
    regEnsureColumn($pdo, 'company_regulations', 'created_by_name', 'VARCHAR(120) NULL');
    regEnsureColumn($pdo, 'company_regulations', 'created_at', 'DATETIME NULL');
    regEnsureColumn($pdo, 'company_regulations', 'updated_at', 'DATETIME NULL');
}

function regCategories()
{
    return array('SOP', 'Kebijakan', 'Memo Internal', 'Form', 'IK', 'Bisnis Proses');
}

function regActorName(array $user)
{
    $name = trim((string)(isset($user['display_name']) ? $user['display_name'] : ''));
    if ($name === '') {
        $name = (string)(isset($user['username']) ? $user['username'] : '');
    }
    return mb_substr($name, 0, 120);
}

function regFileUrl($path)
{
    $path = (string)$path;
    if ($path === '' || strpos($path, 'data:') === 0) {
        return null;
    }
    return '../../' . ltrim(str_replace('\\', '/', $path), '/');
}

function regSafePath($path)
{
    $path = str_replace('\\', '/', (string)$path);
    if (strpos($path, 'uploads/regulations/') !== 0 || strpos($path, '..') !== false) {
        return null;
    }
    $file = realpath(__DIR__ . '/../../' . $path);
    $dir = realpath(__DIR__ . '/../../uploads/regulations');
    if ($file === false || $dir === false || strpos($file, $dir . DIRECTORY_SEPARATOR) !== 0) {
        return null;
    }
    return $file;
}

function regMimeMap()
{
    return array(
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'ppt' => 'application/vnd.ms-powerpoint',
        'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'gif' => 'image/gif',
        'bmp' => 'image/bmp',
        'heic' => 'image/heic',
        'txt' => 'text/plain',
        'csv' => 'text/csv',
        'rtf' => 'application/rtf',
        'json' => 'application/json',
        'xml' => 'application/xml',
        'mp4' => 'video/mp4',
        'm4v' => 'video/x-m4v',
        'mov' => 'video/quicktime',
        'webm' => 'video/webm',
        'mkv' => 'video/x-matroska',
        'avi' => 'video/x-msvideo',
        '3gp' => 'video/3gpp',
        'zip' => 'application/zip',
        'rar' => 'application/vnd.rar',
        '7z' => 'application/x-7z-compressed'
    );
}

function regMimeForExtension($ext)
{
    $map = regMimeMap();
    return isset($map[$ext]) ? $map[$ext] : 'application/octet-stream';
}

function regExtensionForMime($mime)
{
    $ext = array_search((string)$mime, regMimeMap(), true);
    return $ext === false ? '' : (string)$ext;
}

function regStoreFileBytes($original, $bytes, $mimeHint = '')
{
    $original = basename((string)$original);
    $bytes = (string)$bytes;
    if ($original === '' || $bytes === '') {
        throw new InvalidArgumentException('Berkas tidak valid', 422);
    }
    if (strlen($bytes) > 100 * 1024 * 1024) {
        throw new InvalidArgumentException('Berkas terlalu besar (maksimal 100 MB)', 422);
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $ext = preg_replace('/[^a-z0-9]/', '', $ext);
    $dir = __DIR__ . '/../../uploads/regulations';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('Folder berkas tidak tersedia', 500);
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $original);
    if ($safeName === '' || $safeName === '.' || $safeName === '..') {
        $safeName = 'regulation.' . $ext;
    }
    $storedName = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '_' . $safeName;
    $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
    if (@file_put_contents($destination, $bytes) === false) {
        throw new RuntimeException('Gagal menyimpan berkas', 500);
    }
    $mime = trim((string)$mimeHint);
    if ($mime === '' || strpos($mime, '/') === false) {
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($destination) : '';
    }
    if ($mime === '' || $mime === 'application/octet-stream') {
        $mime = regMimeForExtension($ext);
    }
    return array(
        'name' => $original,
        'path' => 'uploads/regulations/' . $storedName,
        'mime' => $mime
    );
}

function regSaveUploadedFile(array $file)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($original === '' || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Berkas tidak valid', 422);
    }
    $err = (int)(isset($file['error']) ? $file['error'] : 0);
    if ($err !== UPLOAD_ERR_OK) {
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
        }
        throw new InvalidArgumentException('Gagal mengunggah berkas', 422);
    }
    $bytes = @file_get_contents($tmp);
    if ($bytes === false) {
        throw new RuntimeException('Gagal membaca berkas', 500);
    }
    return regStoreFileBytes($original, $bytes, isset($file['type']) ? (string)$file['type'] : '');
}

function regDecodeDataUrl($value, &$mime)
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

function regNormalizeUpload(array $file)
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

function regResolveFile(array $body)
{
    $fieldNames = array('file', 'attachment', 'lampiran', 'dokumen', 'photo', 'image');
    foreach ($fieldNames as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = regNormalizeUpload($_FILES[$key]);
        $err = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
            }
            throw new InvalidArgumentException('Gagal mengunggah berkas', 422);
        }
        return regSaveUploadedFile($file);
    }

    foreach (array('file', 'attachment') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $name = isset($body[$key . '_name']) ? trim((string)$body[$key . '_name']) : '';
        $mime = '';
        $bytes = regDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        if ($name === '') {
            $ext = regExtensionForMime($mime);
            $name = $ext !== '' ? 'regulation.' . $ext : 'regulation.bin';
        }
        return regStoreFileBytes($name, $bytes, $mime);
    }

    foreach (array('file_data', 'attachment_data') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $nameKey = $key === 'file_data' ? 'file_name' : 'attachment_name';
        $name = isset($body[$nameKey]) ? trim((string)$body[$nameKey]) : '';
        if ($name === '' && isset($body['file_name'])) {
            $name = trim((string)$body['file_name']);
        }
        $mime = isset($body['file_mime']) ? trim((string)$body['file_mime']) : '';
        $bytes = regDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        if ($name === '') {
            $ext = regExtensionForMime($mime);
            $name = $ext !== '' ? 'regulation.' . $ext : 'regulation.bin';
        }
        return regStoreFileBytes($name, $bytes, $mime);
    }

    return null;
}

function regFetchRow(PDO $pdo, $id, $companyKeyValue)
{
    $stmt = $pdo->prepare(
        'SELECT cr.*, dv.name AS division_name
         FROM company_regulations cr
         LEFT JOIN divisions dv ON dv.id = cr.division_id
         WHERE cr.id = ? AND cr.company_id = ? LIMIT 1'
    );
    $stmt->execute(array((int)$id, (int)$companyKeyValue));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        return null;
    }
    $row['company_id'] = (int)$row['company_id'];
    $row['division_id'] = $row['division_id'] !== null ? (int)$row['division_id'] : null;
    $row['file_url'] = regFileUrl(isset($row['file_path']) ? $row['file_path'] : '');
    $row['attachments'] = HrisAttachments::fetch($pdo, 'regulation', (int)$row['id'], '../../');
    return $row;
}

function regResolveFiles(array $body)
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
        $files[] = regStoreFileBytes($upload['name'], $bytes, $upload['type']);
    }
    if (!$files) {
        $single = regResolveFile($body);
        if ($single !== null) {
            $files[] = $single;
        }
    }
    return $files;
}

function regResolveDivision(PDO $pdo, $companyKeyValue, $value)
{
    if ($value === null) return null;
    if (is_string($value)) $value = trim($value);
    if ($value === '' || $value === 0 || $value === '0') return null;

    if (is_numeric($value)) {
        $id = (int)$value;
        if ($id > 0) {
            $stmt = $pdo->prepare('SELECT id FROM divisions WHERE id = ? AND company_id = ? LIMIT 1');
            $stmt->execute(array($id, (int)$companyKeyValue));
            if ($stmt->fetch()) return $id;
        }
    }

    $name = trim((string)$value);
    if ($name !== '') {
        $stmt = $pdo->prepare('SELECT id FROM divisions WHERE company_id = ? AND LOWER(name) = LOWER(?) LIMIT 1');
        $stmt->execute(array((int)$companyKeyValue, $name));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return (int)$row['id'];
    }

    throw new InvalidArgumentException('Divisi tidak ditemukan', 422);
}

regEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $sql = 'SELECT cr.*, dv.name AS division_name
            FROM company_regulations cr
            LEFT JOIN divisions dv ON dv.id = cr.division_id
            WHERE cr.company_id = ?';
    $params = array($companyKeyValue);

    $divisionId = isset($_GET['division_id']) ? (int)$_GET['division_id'] : 0;
    $divisionName = isset($_GET['divisi']) ? trim((string)$_GET['divisi'])
        : (isset($_GET['division']) ? trim((string)$_GET['division']) : '');
    if ($divisionId > 0) {
        $sql .= ' AND cr.division_id = ?';
        $params[] = $divisionId;
    } elseif ($divisionName !== '' && strtolower($divisionName) !== 'semua divisi') {
        $sql .= ' AND LOWER(dv.name) = LOWER(?)';
        $params[] = $divisionName;
    }

    $category = isset($_GET['category']) ? trim((string)$_GET['category'])
        : (isset($_GET['kategori']) ? trim((string)$_GET['kategori']) : '');
    if ($category !== '' && in_array($category, regCategories(), true)) {
        $sql .= ' AND cr.category = ?';
        $params[] = $category;
    }

    $search = isset($_GET['search']) ? trim((string)$_GET['search']) : '';
    if ($search !== '') {
        $kw = '%' . $search . '%';
        $sql .= ' AND (cr.title LIKE ? OR cr.document_number LIKE ? OR cr.description LIKE ?)';
        $params[] = $kw;
        $params[] = $kw;
        $params[] = $kw;
    }

    $sql .= ' ORDER BY cr.id DESC';
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row['company_id'] = (int)$row['company_id'];
            $row['division_id'] = $row['division_id'] !== null ? (int)$row['division_id'] : null;
            $row['file_url'] = regFileUrl(isset($row['file_path']) ? $row['file_path'] : '');
            $row['attachments'] = HrisAttachments::fetch($pdo, 'regulation', (int)$row['id'], '../../');
        }
        unset($row);
        Json::ok('OK', array('data' => $rows, 'regulations' => $rows));
    } catch (PDOException $e) {
        Json::error('Gagal memuat regulasi', 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$isHr) {
        Json::error('Hanya HR yang dapat mengelola regulasi', 403);
    }
    $body = Json::readRequest();
    $action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';
    $actorName = regActorName($user);

    try {
        if ($action === 'create') {
            $category = isset($body['category']) ? trim((string)$body['category']) : '';
            $title = isset($body['title']) ? trim((string)$body['title']) : '';
            if (!in_array($category, regCategories(), true) || $title === '') {
                throw new InvalidArgumentException('Kategori dan judul wajib diisi', 422);
            }
            $divisionId = regResolveDivision(
                $pdo,
                $companyKeyValue,
                isset($body['division_id']) ? $body['division_id'] : null
            );
            $documentNumber = isset($body['document_number']) ? trim((string)$body['document_number']) : '';
            $description = isset($body['description']) ? trim((string)$body['description']) : '';
            $files = regResolveFiles($body);
            $file = !empty($files) ? $files[0] : null;

            $stmt = $pdo->prepare(
                'INSERT INTO company_regulations
                 (company_id, division_id, category, document_number, title, description,
                  file_name, file_path, file_mime, created_by_name, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
            $stmt->execute(array(
                $companyKeyValue,
                $divisionId,
                $category,
                $documentNumber !== '' ? mb_substr($documentNumber, 0, 80) : null,
                mb_substr($title, 0, 200),
                $description !== '' ? $description : null,
                $file ? $file['name'] : null,
                $file ? $file['path'] : null,
                $file ? $file['mime'] : null,
                $actorName
            ));
            $id = (int)$pdo->lastInsertId();
            HrisAttachments::save($pdo, 'regulation', $id, $files);
            $row = regFetchRow($pdo, $id, $companyKeyValue);
            Json::out(array(
                'success' => true,
                'message' => 'Regulasi berhasil dibuat',
                'data' => $row,
                'regulation' => $row
            ), 201);
        }

        if ($action === 'update') {
            $id = isset($body['id']) ? (int)$body['id']
                : (isset($body['regulation_id']) ? (int)$body['regulation_id'] : 0);
            if ($id <= 0) {
                throw new InvalidArgumentException('id wajib diisi', 422);
            }
            $existing = regFetchRow($pdo, $id, $companyKeyValue);
            if (!$existing) {
                Json::error('Regulasi tidak ditemukan', 404);
            }

            $sets = array();
            $values = array();
            if (array_key_exists('division_id', $body)) {
                $sets[] = 'division_id = ?';
                $values[] = regResolveDivision($pdo, $companyKeyValue, $body['division_id']);
            }
            if (array_key_exists('category', $body)) {
                $category = trim((string)$body['category']);
                if (!in_array($category, regCategories(), true)) {
                    throw new InvalidArgumentException('Kategori tidak valid', 422);
                }
                $sets[] = 'category = ?';
                $values[] = $category;
            }
            if (array_key_exists('title', $body)) {
                $title = trim((string)$body['title']);
                if ($title === '') {
                    throw new InvalidArgumentException('Judul tidak boleh kosong', 422);
                }
                $sets[] = 'title = ?';
                $values[] = mb_substr($title, 0, 200);
            }
            if (array_key_exists('document_number', $body)) {
                $sets[] = 'document_number = ?';
                $doc = trim((string)$body['document_number']);
                $values[] = $doc !== '' ? mb_substr($doc, 0, 80) : null;
            }
            if (array_key_exists('description', $body)) {
                $sets[] = 'description = ?';
                $description = trim((string)$body['description']);
                $values[] = $description !== '' ? $description : null;
            }
            if (array_key_exists('remove_file', $body) && (int)$body['remove_file'] === 1) {
                $sets[] = 'file_name = ?';
                $sets[] = 'file_path = ?';
                $sets[] = 'file_mime = ?';
                $values[] = null;
                $values[] = null;
                $values[] = null;
                $oldPath = regSafePath(isset($existing['file_path']) ? $existing['file_path'] : '');
                if ($oldPath !== null) {
                    @unlink($oldPath);
                }
            }

            $files = regResolveFiles($body);
            $file = !empty($files) ? $files[0] : null;
            if ($file !== null) {
                $sets[] = 'file_name = ?';
                $sets[] = 'file_path = ?';
                $sets[] = 'file_mime = ?';
                $values[] = $file['name'];
                $values[] = $file['path'];
                $values[] = $file['mime'];
                $oldPath = regSafePath(isset($existing['file_path']) ? $existing['file_path'] : '');
                if ($oldPath !== null) {
                    @unlink($oldPath);
                }
            }

            $sets[] = 'updated_at = NOW()';
            $values[] = $id;
            $values[] = $companyKeyValue;
            $sql = 'UPDATE company_regulations SET ' . implode(', ', $sets) . ' WHERE id = ? AND company_id = ?';
            $pdo->prepare($sql)->execute($values);
            if ($files) {
                HrisAttachments::replace($pdo, 'regulation', $id, $files);
            }
            Json::ok('Regulasi berhasil diperbarui', array(
                'data' => regFetchRow($pdo, $id, $companyKeyValue)
            ));
        }

        if ($action === 'delete') {
            $id = isset($body['id']) ? (int)$body['id']
                : (isset($body['regulation_id']) ? (int)$body['regulation_id'] : 0);
            if ($id <= 0) {
                throw new InvalidArgumentException('id wajib diisi', 422);
            }
            $existing = regFetchRow($pdo, $id, $companyKeyValue);
            if (!$existing) {
                Json::error('Regulasi tidak ditemukan', 404);
            }
            $pdo->prepare('DELETE FROM company_regulations WHERE id = ? AND company_id = ?')
                ->execute(array($id, $companyKeyValue));
            HrisAttachments::replace($pdo, 'regulation', $id, array());
            $oldPath = regSafePath(isset($existing['file_path']) ? $existing['file_path'] : '');
            if ($oldPath !== null) {
                @unlink($oldPath);
            }
            Json::ok('Regulasi berhasil dihapus', array('data' => array('id' => $id)));
        }

        Json::error('Aksi tidak dikenal', 400);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), 500);
    } catch (PDOException $e) {
        Json::error('Gagal memproses regulasi', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
