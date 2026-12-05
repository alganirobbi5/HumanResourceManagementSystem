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
require_once __DIR__ . '/../common/Attachments.php';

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

function paySlipTableColumns(PDO $pdo, $table)
{
    $columns = array();
    try {
        $stmt = $pdo->query('SHOW COLUMNS FROM `' . str_replace('`', '', $table) . '`');
        if (!$stmt) {
            return $columns;
        }
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if (isset($row['Field'])) {
                $columns[(string)$row['Field']] = $row;
            }
        }
    } catch (Throwable $e) {
        error_log('pay_slips.php show columns ' . $table . ': ' . $e->getMessage());
    }
    return $columns;
}

function paySlipColumnIsNumeric(array $columns, $name)
{
    if (!isset($columns[$name])) {
        return false;
    }
    $type = strtolower((string)(isset($columns[$name]['Type']) ? $columns[$name]['Type'] : ''));
    return (bool)preg_match('/\b(tinyint|smallint|mediumint|int|integer|bigint|decimal|numeric|float|double|real|bit)\b/', $type);
}

function paySlipSafeDefault(array $column)
{
    $type = strtolower(trim((string)(isset($column['Type']) ? $column['Type'] : '')));
    if (strpos($type, 'enum') === 0 || strpos($type, 'set') === 0) {
        if (preg_match("/'([^']*)'/", $type, $match)) {
            return $match[1];
        }
        return '';
    }
    if (paySlipColumnIsNumeric(array('x' => $column), 'x')) {
        return 0;
    }
    if (strpos($type, 'timestamp') === 0 || strpos($type, 'datetime') === 0) {
        return '1970-01-01 00:00:01';
    }
    if (strpos($type, 'date') === 0) {
        return '1970-01-01';
    }
    if (strpos($type, 'time') === 0) {
        return '00:00:00';
    }
    if (strpos($type, 'year') === 0) {
        return 1970;
    }
    return '';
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
        'user_id' => 'INT NOT NULL DEFAULT 0',
        'employee_id' => 'INT NOT NULL DEFAULT 0',
        'judul' => 'VARCHAR(255) NOT NULL DEFAULT ""',
        'title' => 'VARCHAR(255) NOT NULL DEFAULT ""',
        'bulan' => 'TINYINT NOT NULL DEFAULT 1',
        'tahun' => 'SMALLINT NOT NULL DEFAULT 2000',
        'period_month' => 'TINYINT NOT NULL DEFAULT 1',
        'period_year' => 'SMALLINT NOT NULL DEFAULT 2000',
        'period_label' => 'VARCHAR(100) NOT NULL DEFAULT ""',
        'catatan' => 'TEXT NULL',
        'notes' => 'TEXT NULL',
        'file_path' => 'VARCHAR(500) NULL',
        'file_url' => 'VARCHAR(500) NULL',
        'file_name' => 'VARCHAR(255) NULL',
        'created_by' => 'INT NOT NULL DEFAULT 0',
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

    // MySQL Strict Mode: setiap kolom NOT NULL tanpa DEFAULT (mis. period_month)
    // diberi nilai bawaan agar INSERT tidak melempar error 1364.
    $columns = paySlipTableColumns($pdo, 'pay_slips');
    foreach ($columns as $name => $column) {
        if ($name === 'id') {
            continue;
        }
        $null = strtoupper(trim((string)(isset($column['Null']) ? $column['Null'] : '')));
        $default = isset($column['Default']) ? $column['Default'] : null;
        $extra = strtolower((string)(isset($column['Extra']) ? $column['Extra'] : ''));
        if ($null !== 'NO' || $default !== null || strpos($extra, 'auto_increment') !== false) {
            continue;
        }
        try {
            $value = paySlipSafeDefault($column);
            $literal = is_int($value) ? (string)$value : $pdo->quote((string)$value);
            $sql = 'ALTER TABLE `pay_slips` MODIFY COLUMN `' . $name . '` '
                . (isset($column['Type']) ? (string)$column['Type'] : 'VARCHAR(255)')
                . ' NOT NULL DEFAULT ' . $literal;
            if (strpos($extra, 'on update current_timestamp') !== false) {
                $sql .= ' ON UPDATE CURRENT_TIMESTAMP';
            }
            $pdo->exec($sql);
        } catch (Throwable $e) {
            error_log('pay_slips.php schema default ' . $name . ': ' . $e->getMessage());
        }
    }
}

function paySlipSelectColumns(PDO $pdo)
{
    return paySlipTableColumns($pdo, 'pay_slips');
}

function paySlipApplyExistingColumns(PDO $pdo, array $candidate)
{
    $columns = paySlipSelectColumns($pdo);
    $use = array();
    foreach ($candidate as $name => $value) {
        if (!isset($columns[$name])) {
            continue;
        }
        if ($value === null && strtoupper(trim((string)(isset($columns[$name]['Null']) ? $columns[$name]['Null'] : ''))) === 'NO') {
            $value = paySlipSafeDefault($columns[$name]);
        }
        $use[$name] = $value;
    }
    foreach ($columns as $name => $column) {
        if ($name === 'id' || isset($use[$name])) {
            continue;
        }
        $null = strtoupper(trim((string)(isset($column['Null']) ? $column['Null'] : '')));
        $default = isset($column['Default']) ? $column['Default'] : null;
        $extra = strtolower((string)(isset($column['Extra']) ? $column['Extra'] : ''));
        if ($null !== 'NO' || $default !== null || strpos($extra, 'auto_increment') !== false) {
            continue;
        }
        $use[$name] = paySlipSafeDefault($column);
    }
    return $use;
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

function paySlipMonthNumber($raw)
{
    $raw = trim((string)$raw);
    if ($raw === '') {
        return 0;
    }
    if (is_numeric($raw)) {
        $number = (int)$raw;
        return ($number >= 1 && $number <= 12) ? $number : 0;
    }
    $key = strtolower(preg_replace('/[^a-zA-Z]/', '', $raw));
    $months = array(
        'januari' => 1, 'january' => 1, 'jan' => 1,
        'februari' => 2, 'february' => 2, 'feb' => 2,
        'maret' => 3, 'march' => 3, 'mar' => 3,
        'april' => 4, 'apr' => 4,
        'mei' => 5, 'may' => 5,
        'juni' => 6, 'june' => 6, 'jun' => 6,
        'juli' => 7, 'july' => 7, 'jul' => 7,
        'agustus' => 8, 'august' => 8, 'agu' => 8, 'aug' => 8,
        'september' => 9, 'sept' => 9, 'sep' => 9,
        'oktober' => 10, 'october' => 10, 'okt' => 10, 'oct' => 10,
        'november' => 11, 'nov' => 11,
        'desember' => 12, 'december' => 12, 'des' => 12, 'dec' => 12,
    );
    return isset($months[$key]) ? $months[$key] : 0;
}

function paySlipMonthNames()
{
    return array(
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    );
}

function paySlipResolvePeriod(array $body)
{
    $sources = array(isset($_POST) && is_array($_POST) ? $_POST : array(), $body);
    $monthRaw = '';
    $yearRaw = '';
    foreach (array('period_month', 'month', 'bulan', 'bln') as $key) {
        foreach ($sources as $source) {
            if (isset($source[$key]) && trim((string)$source[$key]) !== '') {
                $monthRaw = $source[$key];
                break 2;
            }
        }
    }
    foreach (array('period_year', 'year', 'tahun', 'thn') as $key) {
        foreach ($sources as $source) {
            if (isset($source[$key]) && trim((string)$source[$key]) !== '') {
                $yearRaw = $source[$key];
                break 2;
            }
        }
    }
    $month = paySlipMonthNumber($monthRaw);
    if ($month < 1 || $month > 12) {
        $month = (int)date('n');
    }
    $year = is_numeric($yearRaw) ? (int)$yearRaw : 0;
    if ($year < 1900 || $year > 2100) {
        $year = (int)date('Y');
    }
    $names = paySlipMonthNames();
    return array('month' => $month, 'year' => $year, 'label' => $names[$month] . ' ' . $year);
}

function paySlipPrepareRow(array $row, PDO $pdo = null)
{
    $pick = function ($keys, $default = '') use ($row) {
        foreach ($keys as $key) {
            if (isset($row[$key]) && (string)$row[$key] !== '') {
                return $row[$key];
            }
        }
        return $default;
    };
    $filePath = (string)$pick(array('file_path'), '');
    $fileName = (string)$pick(array('file_name', 'nama_file'), '');
    $ext = $fileName !== '' ? strtolower(pathinfo($fileName, PATHINFO_EXTENSION)) : '';
    $month = (int)$pick(array('period_month', 'bulan'), 0);
    $year = (int)$pick(array('period_year', 'tahun'), 0);
    $names = paySlipMonthNames();
    $title = (string)$pick(array('title', 'judul'), '');
    $notes = (string)$pick(array('notes', 'catatan'), '');
    $storedUrl = (string)$pick(array('file_url'), '');
    $fileUrl = $storedUrl !== '' ? $storedUrl : paySlipUrl($filePath);
    if ($month >= 1 && $month <= 12 && $year >= 1900) {
        $label = (string)$pick(array('period_label'), $names[$month] . ' ' . $year);
    } else {
        $label = (string)$pick(array('period_label'), '');
    }
    return array(
        'id' => isset($row['id']) ? (int)$row['id'] : 0,
        'company_id' => isset($row['company_id']) ? (int)$row['company_id'] : 0,
        'user_id' => isset($row['user_id']) ? (int)$row['user_id'] : 0,
        'employee_id' => isset($row['employee_id']) ? (int)$row['employee_id'] : 0,
        'judul' => $title,
        'title' => $title,
        'bulan' => $month,
        'tahun' => $year,
        'period_month' => $month,
        'period_year' => $year,
        'period_label' => $label,
        'catatan' => $notes,
        'notes' => $notes,
        'created_by' => isset($row['created_by']) ? $row['created_by'] : null,
        'file_url' => $fileUrl,
        'file_path' => $filePath,
        'file_name' => $fileName,
        'nama_file' => $fileName,
        'file_ext' => $ext !== '' ? $ext : null,
        'file_type' => $ext !== '' ? $ext : null,
        'created_at' => isset($row['created_at']) ? (string)$row['created_at'] : null,
        'updated_at' => isset($row['updated_at']) ? (string)$row['updated_at'] : null,
        'employee_name' => isset($row['employee_name']) ? (string)$row['employee_name'] : '',
        'attachments' => $pdo !== null
            ? HrisAttachments::fetch($pdo, 'pay_slip', (int)(isset($row['id']) ? $row['id'] : 0), paySlipAbsoluteUrl(''))
            : array()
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

function paySlipAllowedImage()
{
    return array(
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
    );
}

function paySlipDetectMime($bytes)
{
    $bytes = (string)$bytes;
    if ($bytes === '') {
        return '';
    }
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = (string)@$finfo->buffer($bytes);
            if ($mime !== '') {
                return strtolower(trim($mime));
            }
        }
    }
    if (function_exists('getimagesizefromstring')) {
        $info = @getimagesizefromstring($bytes);
        if (is_array($info) && isset($info['mime'])) {
            return strtolower(trim((string)$info['mime']));
        }
    }
    return '';
}

function paySlipAssertAllowedImage($original, $bytes, $mimeHint = '')
{
    $name = basename((string)$original);
    $ext = strtolower((string)pathinfo($name, PATHINFO_EXTENSION));
    $allowed = paySlipAllowedImage();
    $mime = strtolower(trim((string)$mimeHint));
    $detected = paySlipDetectMime($bytes);

    if (!isset($allowed[$ext])) {
        throw new InvalidArgumentException('Format file tidak didukung. Silakan unggah file JPG, JPEG, atau PNG.', 422);
    }
    $expectedMime = $allowed[$ext];
    $allowedMimes = array('image/jpeg', 'image/png');
    if ($mime !== '' && !in_array($mime, $allowedMimes, true)) {
        throw new InvalidArgumentException('Format file tidak didukung. Silakan unggah file JPG, JPEG, atau PNG.', 422);
    }
    if ($detected === '' || !in_array($detected, $allowedMimes, true)) {
        throw new InvalidArgumentException('Format file tidak didukung. Silakan unggah file JPG, JPEG, atau PNG.', 422);
    }
    // Tolak mismatch ekstensi-konten (mis. PNG diberi nama .jpg atau file palsu)
    if (($ext === 'png' && $detected !== 'image/png') || (($ext === 'jpg' || $ext === 'jpeg') && $detected !== 'image/jpeg')) {
        throw new InvalidArgumentException('Format file tidak didukung. Silakan unggah file JPG, JPEG, atau PNG.', 422);
    }
    if ($mime !== '' && $mime !== $detected) {
        // izinkan jpeg/jpg alias dari client, tapi tetap harus sama kelas image nyata
        $mimeNorm = ($mime === 'image/jpg') ? 'image/jpeg' : $mime;
        $detNorm = ($detected === 'image/jpg') ? 'image/jpeg' : $detected;
        if ($mimeNorm !== $detNorm) {
            throw new InvalidArgumentException('Format file tidak didukung. Silakan unggah file JPG, JPEG, atau PNG.', 422);
        }
    }
    // Validasi struktur gambar nyata
    if (function_exists('getimagesizefromstring')) {
        $img = @getimagesizefromstring((string)$bytes);
        if (!is_array($img) || empty($img[0]) || empty($img[1])) {
            throw new InvalidArgumentException('Format file tidak didukung. Silakan unggah file JPG, JPEG, atau PNG.', 422);
        }
    }
    return $expectedMime;
}

function paySlipStoreFileBytes($original, $bytes, $mimeHint = '')
{
    require_once __DIR__ . '/../helper/UploadStorage.php';
    $safeMime = paySlipAssertAllowedImage($original, $bytes, $mimeHint);
    $stored = UploadStorage::storeBytes($original, $bytes, 'pay_slip', $safeMime, 100 * 1024 * 1024);
    return array(
        'name' => $stored['name'],
        'path' => $stored['path'],
        'mime' => $stored['mime'] !== '' ? $stored['mime'] : $safeMime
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

function paySlipResolveFiles(array $body)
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
        $files[] = paySlipStoreFileBytes($upload['name'], $bytes, $upload['type']);
    }
    if (!$files) {
        $single = paySlipResolveFile($body);
        if ($single !== null) {
            $files[] = $single;
        }
    }
    return $files;
}

function paySlipValidateFields(array $body)
{
    $sources = array(isset($_POST) && is_array($_POST) ? $_POST : array(), $body);
    $title = '';
    foreach (array('title', 'judul', 'kategori', 'nama') as $key) {
        foreach ($sources as $source) {
            if (isset($source[$key]) && trim((string)$source[$key]) !== '') {
                $title = trim((string)$source[$key]);
                break 2;
            }
        }
    }
    $period = paySlipResolvePeriod($body);
    if ($title === '') {
        $title = $period['label'];
    }
    $notes = '';
    foreach (array('notes', 'catatan', 'keterangan') as $key) {
        foreach ($sources as $source) {
            if (isset($source[$key]) && trim((string)$source[$key]) !== '') {
                $notes = trim((string)$source[$key]);
                break 2;
            }
        }
    }
    return array(
        'judul' => mb_substr($title, 0, 255),
        'bulan' => $period['month'],
        'tahun' => $period['year'],
        'period_label' => $period['label'],
        'catatan' => $notes !== '' ? $notes : null
    );
}

function paySlipValidateEmployee(PDO $pdo, $employeeId, $companyId, array $body = array())
{
    $employeeId = (int)$employeeId;
    if ($employeeId <= 0) {
        $sources = array(isset($_POST) && is_array($_POST) ? $_POST : array(), $body);
        foreach (array('user_id', 'userid', 'karyawan_id') as $key) {
            foreach ($sources as $source) {
                if (isset($source[$key]) && (int)$source[$key] > 0 && paySlipHasColumn($pdo, 'employees', 'user_id')) {
                    $sql = 'SELECT id FROM employees WHERE user_id = ?';
                    $params = array((int)$source[$key]);
                    if ($companyId !== null && paySlipHasColumn($pdo, 'employees', 'company_id')) {
                        $sql .= ' AND company_id = ?';
                        $params[] = (int)$companyId;
                    }
                    $stmt = $pdo->prepare($sql . ' LIMIT 1');
                    $stmt->execute($params);
                    $found = $stmt->fetch(PDO::FETCH_ASSOC);
                    if ($found) {
                        $employeeId = (int)$found['id'];
                    }
                    break 2;
                }
            }
        }
    }
    if ($employeeId <= 0) {
        foreach (array('email', 'user_email') as $key) {
            $email = isset($body[$key]) ? trim((string)$body[$key]) : '';
            if ($email === '' && isset($_POST[$key])) {
                $email = trim((string)$_POST[$key]);
            }
            if ($email === '' || !paySlipHasColumn($pdo, 'employees', $key === 'user_email' ? 'email' : $key)) {
                continue;
            }
            $sql = 'SELECT id FROM employees WHERE ' . ($key === 'user_email' ? 'email' : $key) . ' = ?';
            $params = array($email);
            if ($companyId !== null && paySlipHasColumn($pdo, 'employees', 'company_id')) {
                $sql .= ' AND company_id = ?';
                $params[] = (int)$companyId;
            }
            $stmt = $pdo->prepare($sql . ' LIMIT 1');
            $stmt->execute($params);
            $found = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($found) {
                $employeeId = (int)$found['id'];
                break;
            }
        }
    }
    if ($employeeId <= 0) {
        throw new InvalidArgumentException('employee_id wajib diisi', 422);
    }
    $sql = 'SELECT id FROM employees WHERE id = ?';
    $params = array($employeeId);
    if ($companyId !== null && paySlipHasColumn($pdo, 'employees', 'company_id')) {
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

function paySlipInsertQuery(PDO $pdo, array $values)
{
    $columns = array_keys($values);
    $quoted = array();
    foreach ($columns as $column) {
        $quoted[] = '`' . str_replace('`', '', $column) . '`';
    }
    $sql = 'INSERT INTO pay_slips (' . implode(', ', $quoted) . ') VALUES ('
        . implode(', ', array_fill(0, count($values), '?')) . ')';
    $pdo->prepare($sql)->execute(array_values($values));
    return (int)$pdo->lastInsertId();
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
            $data[] = paySlipPrepareRow($row, $pdo);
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
            $targetEmployeeId = paySlipValidateEmployee(
                $pdo,
                isset($body['employee_id']) ? $body['employee_id'] : 0,
                $companyId,
                $body
            );
            $fields = paySlipValidateFields($body);
            $files = paySlipResolveFiles($body);
            $file = !empty($files) ? $files[0] : null;
            $columns = paySlipTableColumns($pdo, 'pay_slips');
            $userId = (int)(isset($user['id']) ? $user['id'] : 0);
            $createdBy = paySlipColumnIsNumeric($columns, 'created_by')
                ? $userId
                : (string)(isset($user['username']) ? $user['username'] : 'system');
            $now = date('Y-m-d H:i:s');
            $sources = array(isset($_POST) && is_array($_POST) ? $_POST : array(), $body);
            $providedPath = '';
            $providedUrl = '';
            $providedName = '';
            foreach (array('file_path', 'path') as $key) {
                foreach ($sources as $source) {
                    if (isset($source[$key]) && trim((string)$source[$key]) !== '') {
                        $providedPath = trim((string)$source[$key]);
                        break 2;
                    }
                }
            }
            foreach (array('file_url', 'fileurl') as $key) {
                foreach ($sources as $source) {
                    if (isset($source[$key]) && trim((string)$source[$key]) !== '') {
                        $providedUrl = trim((string)$source[$key]);
                        break 2;
                    }
                }
            }
            foreach (array('file_name', 'nama_file') as $key) {
                foreach ($sources as $source) {
                    if (isset($source[$key]) && trim((string)$source[$key]) !== '') {
                        $providedName = trim((string)$source[$key]);
                        break 2;
                    }
                }
            }
            if ($providedUrl === '' && $providedPath !== '') {
                $providedUrl = paySlipUrl($providedPath);
            }

            $candidate = array(
                'company_id' => $companyKeyValue,
                'user_id' => $userId,
                'created_by' => $createdBy,
                'employee_id' => $targetEmployeeId,
                'judul' => $fields['judul'],
                'title' => $fields['judul'],
                'bulan' => $fields['bulan'],
                'period_month' => $fields['bulan'],
                'tahun' => $fields['tahun'],
                'period_year' => $fields['tahun'],
                'period_label' => $fields['period_label'],
                'catatan' => $fields['catatan'],
                'notes' => $fields['catatan'],
                'file_path' => $file ? $file['path'] : ($providedPath !== '' ? $providedPath : null),
                'file_url' => $file ? paySlipUrl($file['path']) : ($providedUrl !== '' ? $providedUrl : null),
                'file_name' => $file ? $file['name'] : ($providedName !== '' ? $providedName : null),
                'created_at' => $now,
                'updated_at' => $now,
            );
            $id = paySlipInsertQuery($pdo, paySlipApplyExistingColumns($pdo, $candidate));
            HrisAttachments::save($pdo, 'pay_slip', $id, $files);

            $row = paySlipFetchRow($pdo, $id, $companyId);
            Json::out(array(
                'success' => true,
                'message' => 'Slip gaji berhasil disimpan',
                'data' => paySlipPrepareRow($row, $pdo)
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
            $files = paySlipResolveFiles($body);
            $file = !empty($files) ? $files[0] : null;

            $candidate = array(
                'judul' => $fields['judul'],
                'title' => $fields['judul'],
                'bulan' => $fields['bulan'],
                'period_month' => $fields['bulan'],
                'tahun' => $fields['tahun'],
                'period_year' => $fields['tahun'],
                'period_label' => $fields['period_label'],
                'catatan' => $fields['catatan'],
                'notes' => $fields['catatan'],
                'updated_at' => date('Y-m-d H:i:s'),
            );
            if ($file !== null) {
                $candidate['file_path'] = $file['path'];
                $candidate['file_url'] = paySlipUrl($file['path']);
                $candidate['file_name'] = $file['name'];
            }
            $tableColumns = paySlipTableColumns($pdo, 'pay_slips');
            $updates = array();
            $params = array();
            foreach ($candidate as $column => $value) {
                if (!isset($tableColumns[$column])) {
                    continue;
                }
                $updates[] = '`' . $column . '` = ?';
                $params[] = $value;
            }
            $sql = 'UPDATE pay_slips SET ' . implode(', ', $updates) . ' WHERE id = ?';
            $params[] = $id;
            if ($companyId !== null) {
                $sql .= ' AND company_id = ?';
                $params[] = (int)$companyId;
            }
            $pdo->prepare($sql)->execute($params);
            if ($files) {
                HrisAttachments::replace($pdo, 'pay_slip', $id, $files);
            }

            $row = paySlipFetchRow($pdo, $id, $companyId);
            Json::ok('Slip gaji berhasil diperbarui', array('data' => paySlipPrepareRow($row, $pdo)));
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
            HrisAttachments::replace($pdo, 'pay_slip', $id, array());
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
