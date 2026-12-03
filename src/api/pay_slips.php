<?php

// Endpoint slip gaji: GET daftar (filter employee_id/tahun/bulan/kategori), POST action=create|update|delete.

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Config.php';

$user = Auth::requireApi();
$companyId = Auth::companyId();
$companyKeyValue = $companyId !== null ? (int)$companyId : 0;
$employeeId = Auth::employeeId();
$isHr = Auth::isHr() || Auth::isSuperAdmin();

try {
    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
} catch (Throwable $e) {
    error_log('pay_slips.php db: ' . $e->getMessage());
    Json::error('Koneksi database gagal', 500);
}

function paySlipHasTable(PDO $pdo, $table)
{
    try {
        $stmt = $pdo->prepare('SHOW TABLES LIKE ?');
        $stmt->execute(array($table));
        return (bool)$stmt->fetch(PDO::FETCH_NUM);
    } catch (Throwable $e) {
        return false;
    }
}

function paySlipHasColumn(PDO $pdo, $table, $column)
{
    try {
        $stmt = $pdo->prepare('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '` LIKE ?');
        $stmt->execute(array($column));
        return (bool)$stmt->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return false;
    }
}

function paySlipEnsureSchema(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS pay_slips (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            company_id INT NOT NULL DEFAULT 0,
            employee_id INT NOT NULL DEFAULT 0,
            judul VARCHAR(255) NOT NULL DEFAULT "",
            bulan TINYINT NOT NULL DEFAULT 1,
            tahun SMALLINT NOT NULL DEFAULT 2000,
            catatan TEXT NULL,
            file_path VARCHAR(500) NULL,
            file_name VARCHAR(255) NULL,
            created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            KEY idx_pay_slips_company_employee (company_id, employee_id),
            KEY idx_pay_slips_tahun_bulan (tahun, bulan)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (Throwable $e) {
        error_log('pay_slips.php schema create: ' . $e->getMessage());
    }
    if (!paySlipHasTable($pdo, 'pay_slips')) {
        throw new RuntimeException('Tabel pay_slips tidak tersedia', 500);
    }
    $cols = array(
        'company_id' => 'INT NOT NULL DEFAULT 0',
        'employee_id' => 'INT NOT NULL DEFAULT 0',
        'judul' => 'VARCHAR(255) NOT NULL DEFAULT ""',
        'bulan' => 'TINYINT NOT NULL DEFAULT 1',
        'tahun' => 'SMALLINT NOT NULL DEFAULT 2000',
        'catatan' => 'TEXT NULL',
        'file_path' => 'VARCHAR(500) NULL',
        'file_name' => 'VARCHAR(255) NULL',
        'created_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP',
        'updated_at' => 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP',
    );
    foreach ($cols as $col => $def) {
        try {
            if (!paySlipHasColumn($pdo, 'pay_slips', $col)) {
                $pdo->exec('ALTER TABLE pay_slips ADD COLUMN `' . $col . '` ' . $def);
            }
        } catch (Throwable $e) {
            error_log('pay_slips.php schema col ' . $col . ': ' . $e->getMessage());
        }
    }
}

function paySlipAbsoluteUrl($path)
{
    $path = trim(str_replace('\\', '/', (string)$path));
    if ($path === '' || strpos($path, 'data:') === 0) {
        return null;
    }
    $path = ltrim($path, '/');
    $base = 'https://hris.deswaintegragroup.id/HRM';
    $host = isset($_SERVER['HTTP_HOST']) ? (string)$_SERVER['HTTP_HOST'] : '';
    $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', (string)$_SERVER['SCRIPT_NAME']) : '';
    $pos = strpos($script, '/src/api/');
    $prefix = $pos !== false ? substr($script, 0, $pos) : '/HRM';
    if ($host !== '') {
        $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
        $base = $scheme . '://' . $host . $prefix;
    }
    return rtrim($base, '/') . '/' . $path;
}

function paySlipUrl($path)
{
    return paySlipAbsoluteUrl($path);
}

function paySlipSelect()
{
    return 'SELECT ps.*, CONCAT_WS(" ", e.first_name, e.last_name) AS employee_name
            FROM pay_slips ps
            LEFT JOIN employees e ON e.id = ps.employee_id';
}

function paySlipPrepareRow(array $row)
{
    $filePath = isset($row['file_path']) ? (string)$row['file_path'] : '';
    $fileName = isset($row['file_name']) ? (string)$row['file_name'] : '';
    $ext = $fileName !== '' ? strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) : '';
    return array(
        'id' => isset($row['id']) ? (int)$row['id'] : 0,
        'company_id' => isset($row['company_id']) ? (int)$row['company_id'] : 0,
        'employee_id' => isset($row['employee_id']) ? (int)$row['employee_id'] : 0,
        'judul' => isset($row['judul']) ? (string)$row['judul'] : '',
        'bulan' => isset($row['bulan']) ? (int)$row['bulan'] : 0,
        'tahun' => isset($row['tahun']) ? (int)$row['tahun'] : 0,
        'catatan' => isset($row['catatan']) ? (string)$row['catatan'] : '',
        'file_url' => paySlipUrl($filePath),
        'file_name' => $fileName,
        'nama_file' => $fileName,
        'file_ext' => $ext !== '' ? $ext : null,
        'file_type' => $ext !== '' ? $ext : null,
        'created_at' => isset($row['created_at']) ? (string)$row['created_at'] : null,
        'updated_at' => isset($row['updated_at']) ? (string)$row['updated_at'] : null,
        'employee_name' => isset($row['employee_name']) ? (string)$row['employee_name'] : ''
    );
}

function paySlipFetchRow(PDO $pdo, $id, $companyId)
{
    $sql = paySlipSelect() . ' WHERE ps.id = ?';
    $params = array((int)$id);
    if ($companyId !== null) {
        $sql .= ' AND ps.company_id = ?';
        $params[] = (int)$companyId;
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function paySlipEnsureUploadDir()
{
    $dir = __DIR__ . '/../../uploads/pay_slips';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Folder slip gaji tidak tersedia', 500);
    }
    @chmod($dir, 0775);
    $htaccess = $dir . DIRECTORY_SEPARATOR . '.htaccess';
    if (!is_file($htaccess)) {
        $rules = "Options -Indexes\n"
            . "<FilesMatch \"\\.(php|phtml|php3|php4|php5|phps|cgi|pl|py|sh|exe|bat)$\">\n"
            . "  <IfModule mod_authz_core.c>\n"
            . "    Require all denied\n"
            . "  </IfModule>\n"
            . "  <IfModule !mod_authz_core.c>\n"
            . "    Deny from all\n"
            . "  </IfModule>\n"
            . "  SetHandler default-handler\n"
            . "</FilesMatch>\n";
        @file_put_contents($htaccess, $rules);
    }
    return $dir;
}

function paySlipSanitizeOriginalName($original)
{
    $original = basename((string)$original);
    $original = preg_replace('/[\x00-\x1F\x7F]/u', '_', $original);
    $original = str_replace(array('/', '\\', chr(0)), '_', $original);
    $original = trim((string)$original);
    if ($original === '' || $original === '.' || $original === '..') {
        return 'file';
    }
    return $original;
}

function paySlipStoreFileBytes($original, $bytes, $mimeHint = '')
{
    $original = paySlipSanitizeOriginalName($original);
    $bytes = (string)$bytes;
    if ($original === '' || $bytes === '') {
        throw new InvalidArgumentException('File slip gaji tidak valid', 422);
    }
    $maxBytes = 25 * 1024 * 1024;
    if (strlen($bytes) > $maxBytes) {
        throw new InvalidArgumentException('File slip gaji terlalu besar (maksimal 25 MB)', 422);
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $ext = preg_replace('/[^a-z0-9]/', '', $ext);
    $dir = paySlipEnsureUploadDir();
    $storedName = 'payslip_' . date('YmdHis') . '_' . bin2hex(random_bytes(6));
    if ($ext !== '') {
        $storedName .= '.' . $ext;
    }
    $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
    if (@file_put_contents($destination, $bytes) === false) {
        throw new RuntimeException('Gagal menyimpan file slip gaji', 500);
    }
    $mime = trim((string)$mimeHint);
    if ($mime === '' || strpos($mime, '/') === false) {
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($destination) : '';
    }
    return array(
        'name' => $original,
        'path' => 'uploads/pay_slips/' . $storedName,
        'mime' => $mime !== '' ? $mime : 'application/octet-stream'
    );
}

function paySlipSaveFile(array $file)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($original === '' || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('File slip gaji tidak valid', 422);
    }
    $err = (int)(isset($file['error']) ? $file['error'] : 0);
    if ($err !== UPLOAD_ERR_OK) {
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('Ukuran file melebihi batas server (maks 25 MB)', 422);
        }
        throw new InvalidArgumentException('Gagal mengunggah file slip gaji', 422);
    }
    $bytes = @file_get_contents($tmp);
    if ($bytes === false) {
        throw new RuntimeException('Gagal membaca file slip gaji', 500);
    }
    return paySlipStoreFileBytes($original, $bytes, isset($file['type']) ? (string)$file['type'] : '');
}

function paySlipDecodeDataUrl($value, &$mime)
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

function paySlipNormalizeUpload(array $file)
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

function paySlipResolveFile(array $body)
{
    $fieldNames = array('file', 'attachment', 'lampiran', 'dokumen', 'photo', 'image');
    foreach ($fieldNames as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = paySlipNormalizeUpload($_FILES[$key]);
        $err = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
            }
            throw new InvalidArgumentException('Gagal mengunggah file slip gaji', 422);
        }
        return paySlipSaveFile($file);
    }

    foreach (array('file', 'attachment') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $name = isset($body[$key . '_name']) ? trim((string)$body[$key . '_name']) : '';
        $mime = '';
        $bytes = paySlipDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        if ($name === '') {
            $name = 'slip';
        }
        return paySlipStoreFileBytes($name, $bytes, $mime);
    }

    if (isset($body['file_data']) && is_string($body['file_data']) && trim($body['file_data']) !== '') {
        $name = isset($body['file_name']) ? trim((string)$body['file_name']) : '';
        $mime = isset($body['file_mime']) ? trim((string)$body['file_mime']) : '';
        $bytes = paySlipDecodeDataUrl($body['file_data'], $mime);
        if ($bytes !== null) {
            if ($name === '') {
                $name = 'slip';
            }
            return paySlipStoreFileBytes($name, $bytes, $mime);
        }
    }

    return null;
}

function paySlipValidateFields(array $body)
{
    $judul = isset($body['judul']) ? trim((string)$body['judul']) : '';
    $bulanRaw = isset($body['bulan']) ? trim((string)$body['bulan']) : '';
    $tahunRaw = isset($body['tahun']) ? trim((string)$body['tahun']) : '';
    if ($judul === '') {
        throw new InvalidArgumentException('Judul wajib diisi', 422);
    }
    if (!is_numeric($bulanRaw) || !is_numeric($tahunRaw)) {
        throw new InvalidArgumentException('Bulan dan tahun tidak valid', 422);
    }
    $bulan = (int)$bulanRaw;
    $tahun = (int)$tahunRaw;
    if ($bulan < 1 || $bulan > 12 || $tahun < 1900 || $tahun > 2100) {
        throw new InvalidArgumentException('Bulan dan tahun tidak valid', 422);
    }
    $catatan = isset($body['catatan']) ? trim((string)$body['catatan']) : '';
    return array(
        'judul' => mb_substr($judul, 0, 255),
        'bulan' => $bulan,
        'tahun' => $tahun,
        'catatan' => $catatan !== '' ? $catatan : null
    );
}

function paySlipValidateEmployee(PDO $pdo, $employeeId, $companyId)
{
    $employeeId = (int)$employeeId;
    if ($employeeId <= 0) {
        throw new InvalidArgumentException('employee_id wajib diisi', 422);
    }
    $sql = 'SELECT id FROM employees WHERE id = ?';
    $params = array($employeeId);
    if ($companyId !== null) {
        $sql .= ' AND company_id = ?';
        $params[] = (int)$companyId;
    }
    $stmt = $pdo->prepare($sql . ' LIMIT 1');
    $stmt->execute($params);
    if (!$stmt->fetch()) {
        throw new InvalidArgumentException('Karyawan tidak ditemukan pada perusahaan ini', 422);
    }
    return $employeeId;
}

try {
    paySlipEnsureSchema($pdo);
} catch (Throwable $e) {
    error_log('pay_slips.php ensure schema: ' . $e->getMessage());
    Json::error('Gagal menyiapkan data slip gaji', 500);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $rows = array();
        $canRead = $isHr || (int)$employeeId > 0;
        if ($canRead) {
            $sql = paySlipSelect() . ' WHERE 1=1';
            $params = array();
            if ($companyId !== null) {
                $sql .= ' AND ps.company_id = ?';
                $params[] = (int)$companyId;
            }
            if (!$isHr) {
                $sql .= ' AND ps.employee_id = ?';
                $params[] = (int)$employeeId;
            }

            $filterEmployeeId = isset($_GET['employee_id']) ? (int)$_GET['employee_id'] : 0;
            if ($filterEmployeeId > 0) {
                $sql .= ' AND ps.employee_id = ?';
                $params[] = $filterEmployeeId;
            }
            $filterTahun = isset($_GET['tahun']) ? (int)$_GET['tahun'] : 0;
            if ($filterTahun >= 1900 && $filterTahun <= 2100) {
                $sql .= ' AND ps.tahun = ?';
                $params[] = $filterTahun;
            }
            $filterBulan = isset($_GET['bulan']) ? (int)$_GET['bulan'] : 0;
            if ($filterBulan >= 1 && $filterBulan <= 12) {
                $sql .= ' AND ps.bulan = ?';
                $params[] = $filterBulan;
            }
            $kategori = isset($_GET['kategori']) ? trim((string)$_GET['kategori']) : '';
            if ($kategori !== '') {
                $sql .= ' AND ps.judul LIKE ?';
                $params[] = '%' . $kategori . '%';
            }

            $sql .= ' ORDER BY ps.tahun DESC, ps.bulan DESC, ps.id DESC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }

        $data = array();
        foreach ($rows as $row) {
            $data[] = paySlipPrepareRow($row);
        }
        Json::ok('OK', array('data' => $data));
    } catch (Throwable $e) {
        error_log('pay_slips.php GET: ' . $e->getMessage());
        Json::error('Gagal memuat slip gaji', 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = Json::readRequest();
    $action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';

    try {
        if (in_array($action, array('create', 'update', 'delete'), true) && !$isHr) {
            Json::error('Akses ditolak', 403);
        }
        if ($action === 'create') {
            $targetEmployeeId = paySlipValidateEmployee($pdo, isset($body['employee_id']) ? $body['employee_id'] : 0, $companyId);
            $fields = paySlipValidateFields($body);
            $file = paySlipResolveFile($body);

            $stmt = $pdo->prepare(
                'INSERT INTO pay_slips
                 (company_id, employee_id, judul, bulan, tahun, catatan, file_path, file_name, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
            );
            $stmt->execute(array(
                $companyKeyValue,
                $targetEmployeeId,
                $fields['judul'],
                $fields['bulan'],
                $fields['tahun'],
                $fields['catatan'],
                $file ? $file['path'] : null,
                $file ? $file['name'] : null
            ));
            $id = (int)$pdo->lastInsertId();

            $row = paySlipFetchRow($pdo, $id, $companyId);
            Json::out(array(
                'success' => true,
                'message' => 'Slip gaji berhasil disimpan',
                'data' => paySlipPrepareRow($row)
            ), 201);
        }

        if ($action === 'update') {
            $id = isset($body['id']) ? (int)$body['id'] : 0;
            if ($id <= 0) {
                throw new InvalidArgumentException('id wajib diisi', 422);
            }
            $existing = paySlipFetchRow($pdo, $id, $companyId);
            if (!$existing) {
                Json::error('Slip gaji tidak ditemukan', 404);
            }
            $fields = paySlipValidateFields($body);
            $file = paySlipResolveFile($body);

            $updates = array('judul = ?', 'bulan = ?', 'tahun = ?', 'catatan = ?');
            $params = array($fields['judul'], $fields['bulan'], $fields['tahun'], $fields['catatan']);
            if ($file !== null) {
                $updates[] = 'file_path = ?';
                $updates[] = 'file_name = ?';
                $params[] = $file['path'];
                $params[] = $file['name'];
            }
            $updates[] = 'updated_at = NOW()';
            $sql = 'UPDATE pay_slips SET ' . implode(', ', $updates) . ' WHERE id = ?';
            $params[] = $id;
            if ($companyId !== null) {
                $sql .= ' AND company_id = ?';
                $params[] = (int)$companyId;
            }
            $pdo->prepare($sql)->execute($params);

            $row = paySlipFetchRow($pdo, $id, $companyId);
            Json::ok('Slip gaji berhasil diperbarui', array('data' => paySlipPrepareRow($row)));
        }

        if ($action === 'delete') {
            $id = isset($body['id']) ? (int)$body['id'] : 0;
            if ($id <= 0) {
                throw new InvalidArgumentException('id wajib diisi', 422);
            }
            $existing = paySlipFetchRow($pdo, $id, $companyId);
            if (!$existing) {
                Json::error('Slip gaji tidak ditemukan', 404);
            }
            $sql = 'DELETE FROM pay_slips WHERE id = ?';
            $params = array($id);
            if ($companyId !== null) {
                $sql .= ' AND company_id = ?';
                $params[] = (int)$companyId;
            }
            $pdo->prepare($sql)->execute($params);
            Json::ok('Slip gaji berhasil dihapus', array('data' => array('id' => $id)));
        }

        Json::error('Aksi tidak dikenal', 400);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
    } catch (RuntimeException $e) {
        error_log('pay_slips.php POST runtime: ' . $e->getMessage());
        Json::error($e->getMessage(), 500);
    } catch (Throwable $e) {
        error_log('pay_slips.php POST: ' . $e->getMessage());
        Json::error('Gagal memproses slip gaji', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
