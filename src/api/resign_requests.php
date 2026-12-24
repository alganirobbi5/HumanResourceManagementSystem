<?php

/**
 * Pengajuan resign karyawan.
 *
 * - Karyawan mengirim pengajuan (alasan + periode resign + lampiran surat).
 * - Head/Atasan Divisi karyawan menyetujui atau menolak lebih dulu.
 * - Setelah disetujui leader, pengajuan masuk ke HR untuk diproses final.
 * - HR juga bisa membuat data resign langsung untuk karyawan lama.
 * - Saat disetujui: akun dinonaktifkan, data karyawan tetap tersimpan, dan
 *   status kepegawaian ditandai "resign". HR bisa mengaktifkan kembali.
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
require_once __DIR__ . '/../service/EmployeeAccountService.php';
require_once __DIR__ . '/../helper/UploadStorage.php';
require_once __DIR__ . '/../service/NotificationService.php';

// Selalu balas JSON yang jelas dan catat detailnya ke error log server,
// supaya kegagalan tidak menjadi "HTTP 500 dengan body kosong".
set_exception_handler(function ($e) {
    error_log('resign_requests.php: ' . get_class($e) . ': ' . $e->getMessage());
    Json::error('Gagal memproses pengajuan resign', 500);
});
register_shutdown_function(function () {
    $err = error_get_last();
    $fatal = array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR);
    if ($err && in_array($err['type'], $fatal, true) && !headers_sent()) {
        error_log('resign_requests.php fatal: ' . $err['message']);
        Json::error('Gagal memproses pengajuan resign', 500);
    }
});

$user = Auth::requireApi();
$method = $_SERVER['REQUEST_METHOD'];
$db = new DBConnection();
$pdo = $db->getPdo();
$companyId = Auth::companyId();
$isHr = Auth::isHr() || Auth::isSuperAdmin();
$userId = (int)$user['id'];
$leaderService = new LeaveLeaderService();
$isApprover = $isHr || $leaderService->isLeader($userId, $companyId);
$ownEmployeeId = isset($user['employee_id']) && $user['employee_id'] !== null
    ? (int)$user['employee_id'] : 0;

try {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS resign_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        employee_id INT NOT NULL,
        user_id INT NULL,
        company_id INT NULL,
        reason TEXT NULL,
        resign_start_date DATE NULL,
        resign_date DATE NULL,
        attachment VARCHAR(255) NULL,
        attachment_name VARCHAR(255) NULL,
        status VARCHAR(20) NOT NULL DEFAULT "pending",
        leader_id INT NULL,
        leader_reviewed_at DATETIME NULL,
        leader_note TEXT NULL,
        reviewed_by INT NULL,
        reviewed_at DATETIME NULL,
        review_note TEXT NULL,
        created_at DATETIME NULL,
        updated_at DATETIME NULL,
        KEY idx_resign_status (status),
        KEY idx_resign_employee (employee_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
    );
} catch (PDOException $e) {
    // Tabel mungkin sudah disiapkan lewat migrasi atau akun DB tidak punya
    // izin CREATE. Dicek di bawah supaya pesannya jelas.
}
$tabelResignAda = false;
try {
    $tabelResignAda = (bool)$db->selectOne('SHOW TABLES LIKE "resign_requests"');
} catch (PDOException $e) {
}

// Pemeriksaan ringan: memastikan file terbaru benar-benar terpasang di server
// dan tabelnya tersedia. Hanya bisa diakses user yang sudah login.
if ($method === 'GET' && isset($_GET['health']) && (string)$_GET['health'] === '1') {
    Json::ok('OK', array(
        'file_version' => '2026-12-21.1',
        'table_exists' => $tabelResignAda,
    ));
}

if (!$tabelResignAda) {
    Json::error(
        'Tabel resign_requests belum tersedia. Jalankan migrasi database terlebih dahulu.',
        500
    );
}

// Kolom periode notice dan lampiran surat resign ditambahkan otomatis agar
// instalasi lama tetap berjalan tanpa migrasi manual.
foreach (array(
    'resign_start_date' => 'DATE NULL',
    'attachment' => 'VARCHAR(255) NULL',
    'attachment_name' => 'VARCHAR(255) NULL',
    'leader_id' => 'INT NULL',
    'leader_reviewed_at' => 'DATETIME NULL',
    'leader_note' => 'TEXT NULL',
) as $kolom => $definisi) {
    try {
        $cek = $pdo->query('SHOW COLUMNS FROM resign_requests LIKE ' . $pdo->quote($kolom));
        if ($cek && $cek->fetch() === false) {
            $pdo->exec('ALTER TABLE resign_requests ADD COLUMN ' . $kolom . ' ' . $definisi);
        }
    } catch (PDOException $e) {
    }
}

function resignMapRow(array $row)
{
    $nama = trim(trim((string)(isset($row['first_name']) ? $row['first_name'] : '')) . ' ' .
        trim((string)(isset($row['last_name']) ? $row['last_name'] : '')));
    if ($nama === '') {
        $nama = (string)(isset($row['username']) ? $row['username'] : '');
    }
    return array_merge($row, array(
        'id' => (int)$row['id'],
        'employee_id' => (int)$row['employee_id'],
        'user_id' => isset($row['user_id']) && $row['user_id'] !== null ? (int)$row['user_id'] : null,
        'nama_lengkap' => $nama,
        'nik' => (string)(isset($row['nik']) ? $row['nik'] : ''),
        'department_name' => (string)(isset($row['department_name']) ? $row['department_name'] : ''),
        'status' => strtolower((string)$row['status']),
    ));
}

/**
 * Efek samping saat resign final: akun dinonaktifkan, status karyawan menjadi
 * resign, jabatan leader dicabut, dan aktivitas dicatat di audit log.
 */
function resignFinalize($db, $employeeId, $actorUserId, $requestId)
{
    $targetUser = $db->selectOne(
        'SELECT id FROM users WHERE employee_id = ? LIMIT 1',
        array($employeeId)
    );
    $targetUserId = $targetUser ? (int)$targetUser['id'] : 0;
    if ($targetUserId > 0) {
        try {
            $db->run(
                'UPDATE users SET is_active = 0, api_token = NULL WHERE id = ?',
                array($targetUserId)
            );
        } catch (PDOException $e) {
            $db->run('UPDATE users SET is_active = 0 WHERE id = ?', array($targetUserId));
        }
        try {
            $db->run(
                'UPDATE user_tokens SET revoked_at = NOW() WHERE revoked_at IS NULL AND user_id = ?',
                array($targetUserId)
            );
        } catch (PDOException $e) {
        }
    }
    try {
        $db->run(
            'UPDATE employees SET status = 0, employment_status = "resign" WHERE id = ?',
            array($employeeId)
        );
    } catch (PDOException $e) {
        $db->run('UPDATE employees SET status = 0 WHERE id = ?', array($employeeId));
    }
    try {
        $db->run('DELETE FROM leave_leaders WHERE employee_id = ?', array($employeeId));
    } catch (PDOException $e) {
    }
    try {
        $db->run(
            'INSERT INTO audit_logs (actor_user_id, action, entity_type, entity_id, before_data, after_data, created_at)
             VALUES (?, "employee_resign", "employee", ?, NULL, ?, NOW())',
            array($actorUserId, $employeeId, json_encode(array('resign_request_id' => $requestId), JSON_UNESCAPED_UNICODE))
        );
    } catch (PDOException $e) {
    }
}

/**
 * Simpan lampiran surat resign dari request multipart. Hanya foto
 * (JPG/PNG/WEBP) dan PDF yang diterima.
 */
function resignUploadLampiran($file)
{
    if (!is_array($file) || !isset($file['error']) || (int)$file['error'] === UPLOAD_ERR_NO_FILE) {
        return array(null, null);
    }
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    if ($tmp === '' || $original === '') {
        Json::error('Lampiran surat resign tidak valid', 422);
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $mime = function_exists('mime_content_type')
        ? strtolower((string)@mime_content_type($tmp))
        : strtolower((string)(isset($file['type']) ? $file['type'] : ''));
    $allowedExt = array('jpg', 'jpeg', 'png', 'webp', 'pdf');
    $allowedMime = array('image/jpeg', 'image/png', 'image/webp', 'application/pdf');
    if (!in_array($ext, $allowedExt, true) || !in_array($mime, $allowedMime, true)) {
        Json::error('Lampiran hanya boleh berupa foto (JPG/PNG/WEBP) atau PDF', 422);
    }
    try {
        $stored = UploadStorage::storeUploadedFile($file, 'resign', 10 * 1024 * 1024);
    } catch (Exception $e) {
        Json::error('Gagal menyimpan lampiran surat resign', 422);
    }
    if (!$stored || empty($stored['path'])) {
        Json::error('Gagal menyimpan lampiran surat resign', 422);
    }
    return array((string)$stored['path'], $original);
}

function resignDateValid($value)
{
    return $value !== ''
        && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)
        && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

/**
 * Tahap pertama resign hanya untuk head divisi karyawan. Pengajuan lama milik
 * karyawan tanpa head tetap dapat diproses pemberi persetujuan terdaftar.
 */
function resignCanReview($leaderService, array $row, $userId, $companyId)
{
    $heads = $leaderService->ownDivisionHeads((int)$row['employee_id'], $companyId);
    if (!$heads) {
        return strtolower((string)$row['status']) === 'pending_leader'
            && $leaderService->isRegisteredLeader($userId, $companyId);
    }
    foreach ($heads as $head) {
        if ((int)$head['user_id'] === (int)$userId) {
            return true;
        }
    }
    return false;
}

$selectSql = 'SELECT rr.*, e.first_name, e.last_name, e.nik, u.username,
                     d.name AS department_name
              FROM resign_requests rr
              LEFT JOIN employees e ON e.id = rr.employee_id
              LEFT JOIN users u ON u.id = rr.user_id
              LEFT JOIN departments d ON d.id = e.department_id';

if ($method === 'GET') {
    $params = array();
    $sql = $selectSql;
    $scope = isset($_GET['scope']) ? strtolower(trim((string)$_GET['scope'])) : '';
    $saringUntukHead = false;
    if ($scope === 'me') {
        // Halaman self-service (termasuk HR) hanya menampilkan pengajuan sendiri.
        if ($ownEmployeeId <= 0) {
            Json::error('Akun ini tidak terhubung ke data karyawan', 422);
        }
        $sql .= ' WHERE rr.employee_id = ?';
        $params[] = $ownEmployeeId;
    } elseif ($isHr) {
        $sql .= ' WHERE 1 = 1';
        if ($companyId !== null) {
            $sql .= ' AND (rr.company_id = ? OR rr.company_id IS NULL)';
            $params[] = $companyId;
        }
        $status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';
        if (in_array($status, array('pending_leader', 'pending', 'approved', 'rejected', 'cancelled'), true)) {
            $sql .= ' AND rr.status = ?';
            $params[] = $status;
        }
    } elseif ($isApprover) {
        // Disaring lagi di bawah: hanya karyawan divisinya, yang ia proses, atau miliknya.
        $saringUntukHead = true;
        $sql .= ' WHERE 1 = 1';
        if ($companyId !== null) {
            $sql .= ' AND (rr.company_id = ? OR rr.company_id IS NULL)';
            $params[] = $companyId;
        }
        $status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';
        if (in_array($status, array('pending_leader', 'pending', 'approved', 'rejected', 'cancelled'), true)) {
            $sql .= ' AND rr.status = ?';
            $params[] = $status;
        }
    } else {
        if ($ownEmployeeId <= 0) {
            Json::error('Akun ini tidak terhubung ke data karyawan', 422);
        }
        $sql .= ' WHERE rr.employee_id = ?';
        $params[] = $ownEmployeeId;
    }
    $sql .= ' ORDER BY rr.id DESC';
    $rows = $db->selectAll($sql, $params);
    if ($saringUntukHead) {
        $rows = array_values(array_filter($rows, function ($row) use ($leaderService, $userId, $companyId, $ownEmployeeId) {
            return (int)$row['employee_id'] === $ownEmployeeId
                || (int)$row['leader_id'] === $userId
                || resignCanReview($leaderService, $row, $userId, $companyId);
        }));
    }
    $pending = 0;
    foreach ($rows as $row) {
        if (strtolower((string)$row['status']) === 'pending') {
            $pending++;
        }
    }
    Json::ok('OK', array(
        'data' => array_map('resignMapRow', $rows),
        'summary' => array('total' => count($rows), 'pending' => $pending),
    ));
}

if ($method !== 'POST') {
    Json::error('Method tidak diizinkan', 405);
}

$contentType = isset($_SERVER['CONTENT_TYPE'])
    ? strtolower((string)$_SERVER['CONTENT_TYPE']) : '';
$isMultipart = strpos($contentType, 'multipart/form-data') !== false;
$data = $isMultipart ? $_POST : Json::readRequest();
$action = strtolower(trim((string)(isset($data['action']) ? $data['action'] : 'create')));

if ($action === 'create') {
    $targetEmployeeId = $ownEmployeeId;
    $byHr = false;
    if ($isHr && isset($data['employee_id']) && (int)$data['employee_id'] > 0) {
        $targetEmployeeId = (int)$data['employee_id'];
        $byHr = true;
    }
    if ($targetEmployeeId <= 0) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 422);
    }
    $targetEmployee = $db->selectOne(
        'SELECT id, company_id FROM employees WHERE id = ? LIMIT 1',
        array($targetEmployeeId)
    );
    if (!$targetEmployee) {
        Json::error('Karyawan tidak ditemukan', 404);
    }
    if ($companyId !== null && !empty($targetEmployee['company_id'])
        && (int)$targetEmployee['company_id'] !== (int)$companyId) {
        Json::error('Karyawan bukan milik perusahaan Anda', 403);
    }

    $reason = isset($data['reason']) ? trim((string)$data['reason']) : '';
    if (mb_strlen($reason) < 5) {
        Json::error('Alasan resign wajib diisi (minimal 5 karakter)', 422);
    }
    if (mb_strlen($reason) > 1000) {
        Json::error('Alasan resign maksimal 1000 karakter', 422);
    }

    $resignStart = trim((string)(isset($data['resign_start_date'])
        ? $data['resign_start_date']
        : (isset($data['start_date']) ? $data['start_date'] : '')));
    $resignDate = trim((string)(isset($data['resign_date'])
        ? $data['resign_date']
        : (isset($data['end_date']) ? $data['end_date'] : '')));
    // Kompatibilitas klien lama yang hanya mengirim satu tanggal.
    if ($resignStart === '' && $resignDate !== '') $resignStart = $resignDate;
    if ($resignDate === '' && $resignStart !== '') $resignDate = $resignStart;
    if (!resignDateValid($resignStart) || !resignDateValid($resignDate)) {
        Json::error(
            'Tanggal mulai dan tanggal akhir resign wajib diisi (YYYY-MM-DD)',
            422
        );
    }
    if ($resignStart > $resignDate) {
        Json::error('Tanggal mulai resign tidak boleh setelah tanggal akhir', 422);
    }

    $attachment = null;
    $attachmentName = null;
    $fileInput = isset($_FILES['attachment'])
        ? $_FILES['attachment']
        : (isset($_FILES['lampiran']) ? $_FILES['lampiran'] : null);
    if ($fileInput !== null) {
        list($attachment, $attachmentName) = resignUploadLampiran($fileInput);
    }

    $status = 'pending';
    $leaderId = null;
    $leaderReviewedAt = null;
    $leaderNote = null;
    $reviewedBy = null;
    $reviewedAt = null;
    $reviewNote = null;

    if ($byHr) {
        // Data historis yang dimasukkan HR langsung final.
        $status = 'approved';
        $reviewedBy = $userId;
        $reviewedAt = date('Y-m-d H:i:s');
        $reviewNote = 'Data resign dimasukkan HR';
    } else {
        // Tanpa head divisi (atau pemohon adalah ketuanya) langsung ke HR.
        $status = $leaderService->ownDivisionHeads($targetEmployeeId, $companyId) ? 'pending_leader' : 'pending';
        $pending = $db->selectOne(
            'SELECT id FROM resign_requests
             WHERE employee_id = ? AND status IN ("pending_leader", "pending") LIMIT 1',
            array($targetEmployeeId)
        );
        if ($pending) {
            Json::error('Masih ada pengajuan resign yang sedang diproses', 409);
        }
    }

    $targetUser = $db->selectOne(
        'SELECT id FROM users WHERE employee_id = ? LIMIT 1',
        array($targetEmployeeId)
    );
    $recordUserId = $byHr && $targetUser ? (int)$targetUser['id'] : $userId;

    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->beginTransaction();
    try {
        $db->run(
            'INSERT INTO resign_requests
                (employee_id, user_id, company_id, reason, resign_start_date, resign_date,
                 attachment, attachment_name, status, leader_id, leader_reviewed_at,
                 leader_note, reviewed_by, reviewed_at, review_note, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())',
            array(
                $targetEmployeeId, $recordUserId, $companyId, $reason,
                $resignStart, $resignDate, $attachment, $attachmentName,
                $status, $leaderId, $leaderReviewedAt, $leaderNote,
                $reviewedBy, $reviewedAt, $reviewNote,
            )
        );
        $newId = (int)$pdo->lastInsertId();
        if ($status === 'approved') {
            resignFinalize($db, $targetEmployeeId, $userId, $newId);
        }
        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Json::error('Gagal menyimpan pengajuan resign', 500);
    }

    if (!$byHr) {
        $heads = $status === 'pending_leader'
            ? $leaderService->ownDivisionHeads($targetEmployeeId, $companyId) : array();
        (new NotificationService())->resignWaiting($newId, $targetEmployeeId, $status, $heads);
    }

    Json::ok(
        $byHr
            ? 'Data resign berhasil disimpan'
            : 'Pengajuan resign berhasil dikirim',
        array('data' => array(
            'id' => $newId,
            'status' => $status,
            'attachment' => $attachment,
        ))
    );
}

if ($action === 'cancel') {
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    $row = $id > 0 ? $db->selectOne('SELECT * FROM resign_requests WHERE id = ? LIMIT 1', array($id)) : null;
    if (!$row) {
        Json::error('Pengajuan resign tidak ditemukan', 404);
    }
    if ((int)$row['employee_id'] !== $ownEmployeeId) {
        Json::error('Anda hanya dapat membatalkan pengajuan sendiri', 403);
    }
    if (!in_array(strtolower((string)$row['status']), array('pending_leader', 'pending'), true)) {
        Json::error('Pengajuan yang sudah diproses tidak dapat dibatalkan', 422);
    }
    $db->run(
        'UPDATE resign_requests SET status = "cancelled", updated_at = NOW() WHERE id = ?',
        array($id)
    );
    $statusLama = strtolower((string)$row['status']);
    $heads = $statusLama === 'pending_leader'
        ? $leaderService->ownDivisionHeads((int)$row['employee_id'], $companyId) : array();
    (new NotificationService())->resignWaiting($id, (int)$row['employee_id'], $statusLama, $heads, true);
    Json::ok('Pengajuan resign dibatalkan');
}

if ($action === 'leader_review') {
    if (!$isApprover) {
        Json::error('Hanya Head/Atasan Divisi yang dapat memproses pengajuan resign', 403);
    }
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    if ($id <= 0) {
        Json::error('id pengajuan wajib diisi', 422);
    }
    $status = isset($data['status']) ? strtolower(trim((string)$data['status'])) : '';
    if (in_array($status, array('setuju', 'disetujui', 'terima', 'approved'), true)) {
        $status = 'pending';
    } elseif (in_array($status, array('tolak', 'ditolak', 'rejected'), true)) {
        $status = 'rejected';
    }
    if (!in_array($status, array('pending', 'rejected'), true)) {
        Json::error('status harus disetujui atau ditolak', 422);
    }
    $note = isset($data['note']) ? trim((string)$data['note']) : '';
    if ($status === 'rejected' && $note === '') {
        Json::error('Alasan penolakan wajib diisi', 422);
    }
    $row = $db->selectOne($selectSql . ' WHERE rr.id = ? LIMIT 1', array($id));
    if (!$row) {
        Json::error('Pengajuan resign tidak ditemukan', 404);
    }
    if ($companyId !== null && $row['company_id'] !== null
        && (int)$row['company_id'] !== (int)$companyId) {
        Json::error('Pengajuan resign bukan milik perusahaan Anda', 403);
    }
    if (!$isHr && !resignCanReview($leaderService, $row, $userId, $companyId)) {
        Json::error('Pengajuan resign ini milik karyawan divisi lain', 403);
    }
    if (strtolower((string)$row['status']) !== 'pending_leader') {
        Json::error('Pengajuan ini tidak sedang menunggu persetujuan Head/Atasan Divisi', 422);
    }
    $db->run(
        'UPDATE resign_requests
         SET status = ?, leader_id = ?, leader_reviewed_at = NOW(), leader_note = ?, updated_at = NOW()
         WHERE id = ?',
        array($status, $userId, $note, $id)
    );
    (new NotificationService())->resignDecided($row, $status, false, $note);
    Json::ok(
        $status === 'pending'
            ? 'Pengajuan diteruskan ke HR'
            : 'Pengajuan resign ditolak Head/Atasan Divisi',
        array('data' => array('id' => $id, 'status' => $status))
    );
}

if ($action === 'review' || $action === 'approve' || $action === 'reject') {
    if (!$isHr) {
        Json::error('Hanya HR yang dapat memproses pengajuan resign', 403);
    }
    $id = isset($data['id']) ? (int)$data['id'] : 0;
    if ($id <= 0) {
        Json::error('id pengajuan wajib diisi', 422);
    }
    $status = isset($data['status']) ? strtolower(trim((string)$data['status'])) : '';
    if ($action === 'approve') $status = 'approved';
    if ($action === 'reject') $status = 'rejected';
    if (in_array($status, array('setuju', 'disetujui', 'terima'), true)) $status = 'approved';
    if (in_array($status, array('tolak', 'ditolak'), true)) $status = 'rejected';
    if (!in_array($status, array('approved', 'rejected'), true)) {
        Json::error('status harus approved atau rejected', 422);
    }
    $note = isset($data['note']) ? trim((string)$data['note']) : '';
    if ($status === 'rejected' && $note === '') {
        Json::error('Alasan penolakan wajib diisi', 422);
    }
    $row = $db->selectOne($selectSql . ' WHERE rr.id = ? LIMIT 1', array($id));
    if (!$row) {
        Json::error('Pengajuan resign tidak ditemukan', 404);
    }
    if ($companyId !== null && $row['company_id'] !== null && (int)$row['company_id'] !== (int)$companyId) {
        Json::error('Pengajuan resign bukan milik perusahaan Anda', 403);
    }
    if (strtolower((string)$row['status']) !== 'pending') {
        Json::error('Pengajuan ini sudah diproses', 422);
    }

    $employeeId = (int)$row['employee_id'];
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->beginTransaction();
    try {
        $db->run(
            'UPDATE resign_requests
             SET status = ?, reviewed_by = ?, reviewed_at = NOW(), review_note = ?, updated_at = NOW()
             WHERE id = ?',
            array($status, $userId, $note, $id)
        );

        if ($status === 'approved') {
            resignFinalize($db, $employeeId, $userId, $id);
        }

        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Json::error('Gagal memproses pengajuan resign', 500);
    }

    (new NotificationService())->resignDecided($row, $status, true, $note);
    Json::ok(
        $status === 'approved' ? 'Resign disetujui' : 'Pengajuan resign ditolak',
        array('data' => array('id' => $id, 'status' => $status))
    );
}

if ($action === 'reactivate') {
    if (!$isHr) {
        Json::error('Hanya HR yang dapat mengaktifkan kembali karyawan', 403);
    }
    $employeeId = isset($data['employee_id']) ? (int)$data['employee_id'] : 0;
    if ($employeeId <= 0) {
        Json::error('employee_id wajib diisi', 422);
    }
    $target = $db->selectOne('SELECT id, company_id FROM employees WHERE id = ? LIMIT 1', array($employeeId));
    if (!$target || ($companyId !== null && !empty($target['company_id'])
        && (int)$target['company_id'] !== (int)$companyId)) {
        Json::error('Karyawan tidak ditemukan', 404);
    }
    $targetUser = $db->selectOne('SELECT id FROM users WHERE employee_id = ? LIMIT 1', array($employeeId));
    if ($targetUser) {
        try {
            $db->run(
                'UPDATE users SET is_active = 1, deleted_at = NULL, deleted_reason = NULL WHERE id = ?',
                array((int)$targetUser['id'])
            );
        } catch (PDOException $e) {
            $db->run('UPDATE users SET is_active = 1 WHERE id = ?', array((int)$targetUser['id']));
        }
    }
    try {
        $db->run(
            'UPDATE employees SET status = 1, employment_status = "active" WHERE id = ?',
            array($employeeId)
        );
    } catch (PDOException $e) {
        $db->run('UPDATE employees SET status = 1 WHERE id = ?', array($employeeId));
    }
    Json::ok('Karyawan berhasil diaktifkan kembali');
}

Json::error('Aksi tidak dikenali', 400);
