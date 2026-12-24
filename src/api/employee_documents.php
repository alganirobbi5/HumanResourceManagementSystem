<?php

/**
 * Dokumen pribadi karyawan (CV, ijazah, sertifikat, dll).
 *
 * - GET  : daftar dokumen milik sendiri; HR boleh meminta milik karyawan lain
 *          dengan ?employee_id=, atau seluruh dokumen karyawan ?semua=1.
 * - POST : unggah dokumen (multipart, field `file`) atau hapus dokumen.
 *          Karyawan hanya dapat mengubah dokumen miliknya sendiri (HR read-only
 *          untuk dokumen karyawan lain).
 */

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
require_once __DIR__ . '/../helper/UploadStorage.php';

$user = Auth::requireApi();
$isHr = Auth::isHr() || Auth::isSuperAdmin();
$ownEmployeeId = isset($user['employee_id']) && $user['employee_id'] !== null
    ? (int)$user['employee_id'] : 0;
$userId = isset($user['id']) ? (int)$user['id'] : 0;

$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec("CREATE TABLE IF NOT EXISTS employee_documents (
    id INT AUTO_INCREMENT PRIMARY KEY,
    company_id INT NULL,
    employee_id INT NOT NULL,
    user_id INT NULL,
    judul VARCHAR(150) NULL,
    kategori VARCHAR(50) NULL,
    file_name VARCHAR(255) NULL,
    file_path VARCHAR(255) NOT NULL,
    mime VARCHAR(100) NULL,
    size INT NULL,
    uploaded_by INT NULL,
    status TINYINT(1) NOT NULL DEFAULT 1,
    created_at DATETIME NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_employee_documents (employee_id, status),
    KEY idx_employee_documents_company (company_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

function employeeDocMap(array $row)
{
    return array(
        'id' => (int)$row['id'],
        'employee_id' => (int)$row['employee_id'],
        'judul' => (string)(isset($row['judul']) ? $row['judul'] : ''),
        'kategori' => (string)(isset($row['kategori']) ? $row['kategori'] : ''),
        'file_name' => (string)(isset($row['file_name']) ? $row['file_name'] : ''),
        'file_path' => (string)$row['file_path'],
        'mime' => (string)(isset($row['mime']) ? $row['mime'] : ''),
        'size' => isset($row['size']) ? (int)$row['size'] : 0,
        'created_at' => (string)(isset($row['created_at']) ? $row['created_at'] : ''),
        'employee_name' => (string)(isset($row['employee_name']) ? $row['employee_name'] : ''),
        'employee_username' => (string)(isset($row['employee_username']) ? $row['employee_username'] : ''),
        'employee_nik' => (string)(isset($row['employee_nik']) ? $row['employee_nik'] : ''),
    );
}

function employeeDocCompanyId(PDO $pdo, int $employeeId)
{
    $stmt = $pdo->prepare('SELECT company_id FROM employees WHERE id = ? LIMIT 1');
    $stmt->execute(array($employeeId));
    $value = $stmt->fetchColumn();
    return $value === false || $value === null ? null : (int)$value;
}

$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $semua = isset($_GET['semua'])
        && in_array(strtolower(trim((string)$_GET['semua'])), array('1', 'true', 'yes'), true);
    if ($semua && $isHr) {
        $companyId = Auth::companyId();
        $sql = 'SELECT d.*,
                       TRIM(CONCAT(e.first_name, " ", e.last_name)) AS employee_name,
                       e.user_name AS employee_username,
                       e.nik AS employee_nik
                FROM employee_documents d
                INNER JOIN employees e ON e.id = d.employee_id
                WHERE d.status = 1';
        $params = array();
        if ($companyId !== null) {
            $sql .= ' AND COALESCE(d.company_id, e.company_id) = ?';
            $params[] = $companyId;
        }
        $sql .= ' ORDER BY TRIM(CONCAT(e.first_name, " ", e.last_name)), d.id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = array_map('employeeDocMap', $stmt->fetchAll(PDO::FETCH_ASSOC));
        Json::ok('OK', array('data' => $rows, 'documents' => $rows, 'read_only' => true));
    }

    $employeeId = isset($_GET['employee_id']) ? (int)$_GET['employee_id'] : 0;
    if ($employeeId <= 0) {
        $employeeId = $ownEmployeeId;
    }
    if ($employeeId <= 0) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 422);
    }
    if ($employeeId !== $ownEmployeeId && !$isHr) {
        Json::error('Anda hanya dapat melihat dokumen sendiri', 403);
    }
    $stmt = $pdo->prepare(
        'SELECT d.*,
                TRIM(CONCAT(e.first_name, " ", e.last_name)) AS employee_name,
                e.user_name AS employee_username,
                e.nik AS employee_nik
         FROM employee_documents d
         LEFT JOIN employees e ON e.id = d.employee_id
         WHERE d.employee_id = ? AND d.status = 1
         ORDER BY d.id DESC'
    );
    $stmt->execute(array($employeeId));
    $rows = array_map('employeeDocMap', $stmt->fetchAll(PDO::FETCH_ASSOC));
    Json::ok('OK', array(
        'data' => $rows,
        'documents' => $rows,
        'read_only' => $employeeId !== $ownEmployeeId,
    ));
}

if ($method !== 'POST') {
    Json::error('Method tidak diizinkan', 405);
}

$contentType = isset($_SERVER['CONTENT_TYPE'])
    ? strtolower((string)$_SERVER['CONTENT_TYPE']) : '';
$data = strpos($contentType, 'multipart/form-data') !== false
    ? $_POST
    : Json::readRequest();
$action = strtolower(trim((string)(isset($data['action']) ? $data['action'] : 'upload')));

if ($action === 'delete' || $action === 'hapus') {
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    if ($id <= 0) {
        Json::error('id dokumen wajib diisi', 422);
    }
    $stmt = $pdo->prepare('SELECT * FROM employee_documents WHERE id = ? LIMIT 1');
    $stmt->execute(array($id));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$row) {
        Json::error('Dokumen tidak ditemukan', 404);
    }
    if ((int)$row['employee_id'] !== $ownEmployeeId || $ownEmployeeId <= 0) {
        Json::error('Anda hanya dapat menghapus dokumen sendiri', 403);
    }
    $pdo->prepare('UPDATE employee_documents SET status = 0 WHERE id = ?')
        ->execute(array($id));
    Json::ok('Dokumen berhasil dihapus');
}

$employeeId = isset($data['employee_id']) ? (int)$data['employee_id'] : 0;
if ($employeeId <= 0) {
    $employeeId = $ownEmployeeId;
}
if ($employeeId <= 0) {
    Json::error('employee_id wajib diisi', 422);
}
if ($employeeId !== $ownEmployeeId || $ownEmployeeId <= 0) {
    Json::error('Anda hanya dapat mengunggah dokumen sendiri', 403);
}

$file = isset($_FILES['file'])
    ? $_FILES['file']
    : (isset($_FILES['dokumen']) ? $_FILES['dokumen'] : null);
if ($file === null || (int)$file['error'] === UPLOAD_ERR_NO_FILE) {
    Json::error('File dokumen wajib diunggah', 422);
}

$original = basename((string)$file['name']);
$ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
$allowed = array(
    'pdf', 'doc', 'docx', 'jpg', 'jpeg', 'png', 'webp',
    'txt', 'xls', 'xlsx', 'ppt', 'pptx',
);
if (!in_array($ext, $allowed, true)) {
    Json::error(
        'Format dokumen tidak didukung (PDF, DOC/DOCX, XLS/XLSX, PPT, TXT, JPG/PNG/WEBP)',
        422
    );
}

try {
    $stored = UploadStorage::storeUploadedFile($file, 'dokumen_pribadi', 20 * 1024 * 1024);
} catch (Exception $e) {
    Json::error('Gagal menyimpan dokumen: ' . $e->getMessage(), 422);
}
if (!$stored || empty($stored['path'])) {
    Json::error('Gagal menyimpan dokumen', 500);
}

$judul = trim((string)(isset($data['judul']) ? $data['judul'] : ''));
if ($judul === '') {
    $judul = pathinfo($original, PATHINFO_FILENAME);
}
$kategori = trim((string)(isset($data['kategori']) ? $data['kategori'] : ''));
$companyId = employeeDocCompanyId($pdo, $employeeId);

$stmt = $pdo->prepare(
    'INSERT INTO employee_documents
        (company_id, employee_id, user_id, judul, kategori, file_name, file_path, mime, size, uploaded_by, status, created_at)
     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1, NOW())'
);
$stmt->execute(array(
    $companyId,
    $employeeId,
    $userId,
    $judul,
    $kategori !== '' ? $kategori : null,
    $original,
    $stored['path'],
    isset($stored['mime']) ? $stored['mime'] : '',
    isset($stored['size']) ? (int)$stored['size'] : 0,
    $userId,
));
Json::ok('Dokumen berhasil diunggah', array(
    'data' => array('id' => (int)$pdo->lastInsertId()),
));
