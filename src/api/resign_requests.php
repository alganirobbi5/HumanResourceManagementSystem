<?php

/**
 * Pengajuan resign karyawan.
 *
 * - Karyawan mengirim pengajuan (alasan + tanggal resign).
 * - HR melihat log pengajuan, lalu menyetujui atau menolak.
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
        resign_date DATE NULL,
        status VARCHAR(20) NOT NULL DEFAULT "pending",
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
        'file_version' => '2026-12-18.2',
        'table_exists' => $tabelResignAda,
    ));
}

if (!$tabelResignAda) {
    Json::error(
        'Tabel resign_requests belum tersedia. Jalankan migrasi database terlebih dahulu.',
        500
    );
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

$selectSql = 'SELECT rr.*, e.first_name, e.last_name, e.nik, u.username,
                     d.name AS department_name
              FROM resign_requests rr
              LEFT JOIN employees e ON e.id = rr.employee_id
              LEFT JOIN users u ON u.id = rr.user_id
              LEFT JOIN departments d ON d.id = e.department_id';

if ($method === 'GET') {
    $params = array();
    $sql = $selectSql;
    if ($isHr) {
        $sql .= ' WHERE 1 = 1';
        if ($companyId !== null) {
            $sql .= ' AND (rr.company_id = ? OR rr.company_id IS NULL)';
            $params[] = $companyId;
        }
        $status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';
        if (in_array($status, array('pending', 'approved', 'rejected', 'cancelled'), true)) {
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

$data = Json::readRequest();
$action = strtolower(trim((string)(isset($data['action']) ? $data['action'] : 'create')));

if ($action === 'create') {
    if ($ownEmployeeId <= 0) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 422);
    }
    $reason = isset($data['reason']) ? trim((string)$data['reason']) : '';
    if (mb_strlen($reason) < 5) {
        Json::error('Alasan resign wajib diisi (minimal 5 karakter)', 422);
    }
    if (mb_strlen($reason) > 1000) {
        Json::error('Alasan resign maksimal 1000 karakter', 422);
    }
    $resignDate = isset($data['resign_date']) ? trim((string)$data['resign_date']) : '';
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $resignDate, $m)
        || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
        Json::error('Tanggal resign wajib diisi dengan format YYYY-MM-DD', 422);
    }
    $pending = $db->selectOne(
        'SELECT id FROM resign_requests WHERE employee_id = ? AND status = "pending" LIMIT 1',
        array($ownEmployeeId)
    );
    if ($pending) {
        Json::error('Masih ada pengajuan resign yang menunggu persetujuan HR', 409);
    }
    $db->run(
        'INSERT INTO resign_requests
            (employee_id, user_id, company_id, reason, resign_date, status, created_at, updated_at)
         VALUES (?, ?, ?, ?, ?, "pending", NOW(), NOW())',
        array($ownEmployeeId, $userId, $companyId, $reason, $resignDate)
    );
    Json::ok('Pengajuan resign berhasil dikirim', array(
        'data' => array('id' => (int)$pdo->lastInsertId()),
    ));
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
    if (strtolower((string)$row['status']) !== 'pending') {
        Json::error('Pengajuan yang sudah diproses tidak dapat dibatalkan', 422);
    }
    $db->run(
        'UPDATE resign_requests SET status = "cancelled", updated_at = NOW() WHERE id = ?',
        array($id)
    );
    Json::ok('Pengajuan resign dibatalkan');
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
            $targetUser = $db->selectOne(
                'SELECT id FROM users WHERE employee_id = ? LIMIT 1',
                array($employeeId)
            );
            $targetUserId = $targetUser ? (int)$targetUser['id'] : (int)$row['user_id'];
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
                    array($userId, $employeeId, json_encode(array('resign_request_id' => $id), JSON_UNESCAPED_UNICODE))
                );
            } catch (PDOException $e) {
            }
        }

        $pdo->commit();
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        Json::error('Gagal memproses pengajuan resign', 500);
    }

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
