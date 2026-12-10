<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';

$user = Auth::requireApi();
$method = $_SERVER['REQUEST_METHOD'];
$db = new DBConnection();
$isHr = Auth::isHr();
$companyId = Auth::companyId();
$userId = (int)$user['id'];
$employeeId = isset($user['employee_id']) && $user['employee_id'] !== null
    ? (int)$user['employee_id']
    : null;
$displayName = isset($user['display_name']) ? trim((string)$user['display_name']) : '';
if ($displayName === '') {
    $displayName = isset($user['username']) ? (string)$user['username'] : 'HR';
}

function planRuteShape(array $row)
{
    return array(
        'id' => (int)$row['id'],
        'judul' => (string)$row['judul'],
        'tanggal' => (string)$row['tanggal'],
        'alamat' => (string)$row['alamat'],
        'user_id' => (int)$row['user_id'],
        'employee_id' => isset($row['employee_id']) && $row['employee_id'] !== null
            ? (int)$row['employee_id']
            : null,
        'created_by' => (string)(isset($row['created_by_name']) ? $row['created_by_name'] : ''),
        'created_at' => (string)(isset($row['created_at']) ? $row['created_at'] : ''),
        'updated_at' => isset($row['updated_at']) && $row['updated_at'] !== null
            ? (string)$row['updated_at']
            : '',
        'latitude' => isset($row['latitude']) && $row['latitude'] !== null
            ? (float)$row['latitude']
            : null,
        'longitude' => isset($row['longitude']) && $row['longitude'] !== null
            ? (float)$row['longitude']
            : null,
        'deskripsi' => (string)(isset($row['deskripsi']) ? $row['deskripsi'] : ''),
        'edit_reason' => (string)(isset($row['edit_reason']) ? $row['edit_reason'] : ''),
        'edited_at' => isset($row['edited_at']) && $row['edited_at'] !== null
            ? (string)$row['edited_at']
            : '',
    );
}

function planRuteTanggalValid($value)
{
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
        return false;
    }
    return checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
}

function planRuteValidasi(array $data)
{
    $judul = isset($data['judul']) ? trim((string)$data['judul']) : '';
    $tanggal = isset($data['tanggal']) ? trim((string)$data['tanggal']) : '';
    $alamat = isset($data['alamat']) ? trim((string)$data['alamat']) : '';
    if ($judul === '' || mb_strlen($judul) > 160) {
        Json::error('judul wajib diisi (maksimal 160 karakter)', 422);
    }
    if (!planRuteTanggalValid($tanggal)) {
        Json::error('tanggal tidak valid (YYYY-MM-DD)', 422);
    }
    if ($alamat === '' || mb_strlen($alamat) > 1000) {
        Json::error('alamat wajib diisi (maksimal 1000 karakter)', 422);
    }
    $latitude = null;
    $longitude = null;
    if (isset($data['latitude']) && $data['latitude'] !== '' && $data['latitude'] !== null) {
        $latitude = (float)$data['latitude'];
        if ($latitude < -90 || $latitude > 90) {
            Json::error('latitude tidak valid', 422);
        }
    }
    if (isset($data['longitude']) && $data['longitude'] !== '' && $data['longitude'] !== null) {
        $longitude = (float)$data['longitude'];
        if ($longitude < -180 || $longitude > 180) {
            Json::error('longitude tidak valid', 422);
        }
    }
    if (($latitude === null) !== ($longitude === null)) {
        Json::error('latitude dan longitude harus diisi bersamaan', 422);
    }
    $deskripsi = isset($data['deskripsi']) ? trim((string)$data['deskripsi']) : '';
    if (mb_strlen($deskripsi) > 2000) {
        Json::error('deskripsi maksimal 2000 karakter', 422);
    }
    return array($judul, $tanggal, $alamat, $latitude, $longitude, $deskripsi);
}

try {
    foreach (array(
        'latitude' => 'DECIMAL(10,7) NULL',
        'longitude' => 'DECIMAL(10,7) NULL',
        'deskripsi' => 'TEXT NULL',
        'edit_reason' => 'TEXT NULL',
        'edited_at' => 'DATETIME NULL',
    ) as $kolom => $definisi) {
        try {
            $dbPdo = $db->getPdo();
            $stmtKolom = $dbPdo->prepare('SHOW COLUMNS FROM plan_rute LIKE ?');
            $stmtKolom->execute(array($kolom));
            if ($stmtKolom->fetch() === false) {
                $dbPdo->exec(
                    'ALTER TABLE plan_rute ADD COLUMN `' . $kolom . '` ' . $definisi
                );
            }
        } catch (PDOException $e) {
        }
    }

    if ($method === 'GET') {
        if ($isHr && $companyId !== null) {
            $rows = $db->selectAll(
                'SELECT * FROM plan_rute WHERE company_id = ? ORDER BY tanggal DESC, id DESC',
                array($companyId)
            );
        } elseif ($isHr) {
            $rows = $db->selectAll(
                'SELECT * FROM plan_rute ORDER BY tanggal DESC, id DESC'
            );
        } else {
            $rows = $db->selectAll(
                'SELECT * FROM plan_rute WHERE user_id = ? ORDER BY tanggal DESC, id DESC',
                array($userId)
            );
        }
        Json::ok('OK', array(
            'data' => array_map('planRuteShape', $rows),
            'is_hr' => $isHr,
        ));
    }

    if ($isHr) {
        Json::error('HR hanya dapat melihat Route Plan', 403);
    }

    $data = Json::readRequest();
    $action = isset($data['action']) ? trim((string)$data['action']) : 'create';

    if ($action === 'create') {
        list($judul, $tanggal, $alamat, $latitude, $longitude, $deskripsi) = planRuteValidasi($data);
        $newId = $db->insert(
            'INSERT INTO plan_rute
                (company_id, user_id, employee_id, judul, tanggal, alamat,
                 latitude, longitude, deskripsi, created_by_name, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())',
            array(
                $companyId,
                $userId,
                $employeeId,
                $judul,
                $tanggal,
                $alamat,
                $latitude,
                $longitude,
                $deskripsi,
                mb_substr($displayName, 0, 120),
            )
        );
        Json::ok('Route Plan berhasil dibuat', array(
            'data' => array('id' => (int)$newId),
        ));
    }

    $id = isset($data['id']) ? (int)$data['id'] : 0;
    if ($id <= 0) {
        Json::error('id wajib diisi', 422);
    }
    $row = $db->selectOne('SELECT * FROM plan_rute WHERE id = ? LIMIT 1', array($id));
    if (!$row) {
        Json::error('Route Plan tidak ditemukan', 404);
    }
    $pemilik = (int)$row['user_id'] === $userId;
    $perusahaanSama = $companyId !== null
        && $row['company_id'] !== null
        && (int)$row['company_id'] === $companyId;
    if (!$isHr && !$pemilik) {
        Json::error('Akses ditolak', 403);
    }
    if ($isHr && $companyId !== null && !$perusahaanSama) {
        Json::error('Akses ditolak', 403);
    }

    if ($action === 'update') {
        $alasan = isset($data['edit_reason']) ? trim((string)$data['edit_reason']) : '';
        if ($alasan === '') {
            Json::error('Alasan perubahan wajib diisi', 422);
        }
        if (mb_strlen($alasan) > 500) {
            Json::error('Alasan perubahan maksimal 500 karakter', 422);
        }
        list($judul, $tanggal, $alamat, $latitude, $longitude, $deskripsi) = planRuteValidasi($data);
        $db->run(
            'UPDATE plan_rute
             SET judul = ?, tanggal = ?, alamat = ?, latitude = ?, longitude = ?,
                 deskripsi = ?, edit_reason = ?, edited_at = NOW(), updated_at = NOW()
             WHERE id = ?',
            array(
                $judul,
                $tanggal,
                $alamat,
                $latitude,
                $longitude,
                $deskripsi,
                $alasan,
                $id,
            )
        );
        Json::ok('Route Plan berhasil diperbarui');
    }

    if ($action === 'delete') {
        $db->run('DELETE FROM plan_rute WHERE id = ?', array($id));
        Json::ok('Route Plan berhasil dihapus');
    }

    Json::error('Aksi tidak dikenal', 400);
} catch (PDOException $e) {
    error_log('plan_rute.php: ' . $e->getMessage());
    Json::error('Gagal memproses Route Plan', 500);
} catch (Throwable $e) {
    error_log('plan_rute.php: ' . $e->getMessage());
    Json::error('Gagal memproses Route Plan', 500);
}
