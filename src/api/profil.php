<?php

require_once __DIR__ . '/../common/DBConnection.php';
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
require_once __DIR__ . '/../service/EmployeeLeaveQuotaService.php';
require_once __DIR__ . '/../service/EffectivePositionService.php';

function profilApplyEffectivePosition(array &$profil)
{
    $designation = isset($profil['designation_title']) ? trim((string)$profil['designation_title']) : '';
    if ($designation === '' && isset($profil['designation_name'])) {
        $designation = trim((string)$profil['designation_name']);
    }
    $effective = EffectivePositionService::resolve(
        isset($profil['position_name']) ? $profil['position_name'] : '',
        $designation,
        !empty($profil['is_leader']),
        isset($profil['role']) ? $profil['role'] : '',
        $designation
    );
    $profil['position_name'] = $effective['position_name'];
    $profil['designation_title'] = $effective['designation_title'];
    $profil['designation_name'] = $effective['designation_name'];
    $profil['jabatan'] = $effective['jabatan'];
    $profil['effective_position'] = $effective['effective_position'];
}

function profilAccessFlags()
{
    $isHr = Auth::isHr();
    $isSlt = Auth::isSlt();
    return array(
        'is_hr' => $isHr,
        'is_slt' => $isSlt,
        'can_approve' => ($isHr || $isSlt),
    );
}

$user = Auth::requireApi();
$isHr = Auth::isHr();
$employee_id_from_client = isset($_GET['employee_id']) ? $_GET['employee_id'] : null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $body = Json::readRequest();
    if (array_key_exists('username', $body)
        && in_array(strtolower((string)Auth::role()), array('employee', 'leader'), true)) {
        Json::error('Akun karyawan tidak diizinkan mengubah username, hubungi HR', 403);
    }
    $hasEmail = array_key_exists('email', $body);
    $email = $hasEmail ? trim((string)$body['email']) : '';
    $phone = null;
    foreach (array('phone', 'mobile_no', 'contact', 'no_hp', 'whatsapp', 'number') as $phoneKey) {
        if (array_key_exists($phoneKey, $body)) {
            $phone = trim((string)$body[$phoneKey]);
            break;
        }
    }
    $hasNama = array_key_exists('nama_lengkap', $body) || array_key_exists('first_name', $body) || array_key_exists('last_name', $body);
    $namaLengkap = trim((string)(isset($body['nama_lengkap']) ? $body['nama_lengkap'] : ''));
    $firstName = trim((string)(isset($body['first_name']) ? $body['first_name'] : ''));
    $lastName = trim((string)(isset($body['last_name']) ? $body['last_name'] : ''));
    if ($hasNama && $namaLengkap === '' && $firstName === '' && $lastName === '') {
        Json::error('Nama wajib diisi', 422);
    }
    if ($hasNama && $namaLengkap !== '' && $firstName === '' && $lastName === '') {
        $parts = preg_split('/\s+/', $namaLengkap, 2);
        $firstName = $parts[0];
        $lastName = isset($parts[1]) ? $parts[1] : '';
    }
    if ($hasEmail && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        Json::error('Alamat email tidak valid', 422);
    }
    if (!$hasEmail && $phone === null && !$hasNama) {
        Json::error('Tidak ada data profil yang diperbarui', 422);
    }
    if ($phone !== null && strlen($phone) > 15) {
        Json::error('Nomor HP maksimal 15 karakter', 422);
    }
    if (($phone !== null || $hasNama) && !$user['employee_id']) {
        // HR tanpa employee: izinkan hanya email/username melalui jalur lain; nama/phone butuh employee
        if ($hasNama) Json::error('Akun ini tidak terhubung ke data karyawan', 422);
        if ($phone !== null) Json::error('Akun ini tidak terhubung ke data karyawan', 422);
    }

    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $updatedIn = '';

    try {
        if ($hasEmail) {
            if ($user['employee_id']) {
                $col = $pdo->query("SHOW COLUMNS FROM employees LIKE 'email'");
                if ($col && $col->fetch()) {
                    $stmt = $pdo->prepare('UPDATE employees SET email = ? WHERE id = ?');
                    $stmt->execute(array($email, (int)$user['employee_id']));
                    $updatedIn = 'employees';
                }
            }
            $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'email'");
            if ($col && $col->fetch()) {
                $stmt = $pdo->prepare('UPDATE users SET email = ? WHERE id = ?');
                $stmt->execute(array($email, (int)$user['id']));
                if ($updatedIn === '') {
                    $updatedIn = 'users';
                }
            }
            if ($updatedIn === '') {
                Json::error('Kolom email belum tersedia pada database', 500);
            }
        }
        if ($phone !== null) {
            $phoneColumn = 'mobile_no';
            foreach (array('mobile_no', 'phone', 'contact', 'no_hp') as $candidate) {
                $col = $pdo->query("SHOW COLUMNS FROM employees LIKE '" . $candidate . "'");
                if ($col && $col->fetch()) {
                    $phoneColumn = $candidate;
                    break;
                }
            }
            $pdo->prepare('UPDATE employees SET ' . $phoneColumn . ' = ? WHERE id = ?')
                ->execute(array($phone, (int)$user['employee_id']));
        }
        if ($hasNama && $user['employee_id']) {
            $pdo->prepare('UPDATE employees SET first_name = ?, last_name = ? WHERE id = ?')
                ->execute(array($firstName, $lastName, (int)$user['employee_id']));
            try {
                $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'display_name'");
                if ($col && $col->fetch()) {
                    $full = trim($firstName . ' ' . $lastName);
                    $pdo->prepare('UPDATE users SET display_name = ? WHERE employee_id = ? OR id = ?')
                        ->execute(array($full, (int)$user['employee_id'], (int)$user['id']));
                }
            } catch (PDOException $e) {}
            $updatedIn = $updatedIn === '' ? 'employees' : $updatedIn . ',employees';
        }
    } catch (PDOException $e) {
        Json::error('Gagal menyimpan profil: ' . $e->getMessage(), 500);
    }

    Json::ok('Profil berhasil disimpan', array(
        'email' => $hasEmail ? $email : null,
        'phone' => $phone,
        'tersimpan_di' => $updatedIn,
    ));
    exit;
}

// Super Admin tidak punya data karyawan: profilnya diambil dari akun login.
$isSuperAdminTanpaKaryawan = Auth::isSuperAdmin() && empty($user['employee_id']);

// Karyawan biasa hanya boleh melihat profil sendiri
if (!$isHr && !$isSuperAdminTanpaKaryawan) {
    // Ambil profil dari employee_id di session, abaikan parameter dari client
    $my_employee_id = $user['employee_id'];
    if (!$my_employee_id) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 400);
    }

    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stmt = $pdo->prepare("SELECT u.username, u.role, e.id, e.first_name, e.last_name, e.email, e.mobile_no AS phone,
                                  e.user_name, e.nik, COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0)) AS division_id, e.department_id, e.designation_id, e.position_name,
                                  e.birth_place, e.birth_date, e.address, e.employment_status, e.join_date,
                                  e.ktp_number, e.npwp_number, e.bpjs_kesehatan, e.bpjs_ketenagakerjaan,
                                  e.bank_name, e.bank_account, e.emergency_contact_name, e.emergency_contact_phone,
                                  e.status, u.avatar,
                                  d.name AS department_name, dv.name AS division_name, dg.title AS designation_name,
                                  CASE WHEN " . LeaveLeaderService::headExistsSql($pdo) . " THEN 1 ELSE 0 END AS is_leader
                           FROM users u
                           JOIN employees e ON e.id = u.employee_id
                           LEFT JOIN departments d ON d.id = e.department_id
                           LEFT JOIN divisions dv ON dv.id = COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0))
                           LEFT JOIN employee_designations dg ON dg.id = e.designation_id
                           LEFT JOIN leave_leaders ll ON ll.user_id = u.id
                            WHERE u.employee_id = ? LIMIT 1");
    $stmt->execute([$my_employee_id]);
    $profil = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$profil) {
        Json::error('Profil tidak ditemukan', 404);
    }

    profilApplyEffectivePosition($profil);
    $profil['nama_lengkap'] = trim($profil['first_name'] . ' ' . $profil['last_name']);
    $profil['phone'] = (string)(isset($profil['phone']) ? $profil['phone'] : '');

    // Kuota cuti akun yang sedang login (sumber utama: employee_leaves).
    $quotaService = new EmployeeLeaveQuotaService($pdo);
    $quota = $quotaService->summary($my_employee_id, $profil['username'], $profil['nama_lengkap']);
    $profil['sisa_cuti'] = $quota['remaining_leave'];
    $profil['username'] = $quota['username'];
    $profil['full_name'] = $quota['full_name'];
    $profil['remaining_leave'] = $quota['remaining_leave'];
    $profil['total_leave_yearly'] = $quota['total_leave_yearly'];
    $profil['used_leave'] = $quota['used_leave'];

    $profil = array_merge($profil, profilAccessFlags());
    http_response_code(200);
    echo json_encode([
        "success" => true,
        "message" => "Profil berhasil diambil",
        "data" => $profil
    ]);
    exit;
}

// HR dapat melihat profil karyawan lain, TAPI hanya jika employee_id valid di request
// dan sesuai aturan role
if ($isHr && $employee_id_from_client) {
    // Validasi: employee_id dari client harus berupa angka
    $target_employee_id = (int)$employee_id_from_client;
    $companyId = Auth::companyId();

    $pdo = DBConnection::pdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

    $stmt = $pdo->prepare("SELECT u.username, u.role, e.id, e.first_name, e.last_name, e.email, e.mobile_no AS phone,
                                  e.user_name, e.nik, COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0)) AS division_id, e.department_id, e.designation_id, e.position_name,
                                  e.birth_place, e.birth_date, e.address, e.employment_status, e.join_date,
                                  e.ktp_number, e.npwp_number, e.bpjs_kesehatan, e.bpjs_ketenagakerjaan,
                                  e.bank_name, e.bank_account, e.emergency_contact_name, e.emergency_contact_phone,
                                  e.status, u.avatar,
                                  d.name AS department_name, dv.name AS division_name, dg.title AS designation_name,
                                  CASE WHEN " . LeaveLeaderService::headExistsSql($pdo) . " THEN 1 ELSE 0 END AS is_leader
                           FROM users u
                           JOIN employees e ON e.id = u.employee_id
                           LEFT JOIN departments d ON d.id = e.department_id
                           LEFT JOIN divisions dv ON dv.id = COALESCE(NULLIF(d.division_id, 0), NULLIF(e.division_id, 0))
                           LEFT JOIN employee_designations dg ON dg.id = e.designation_id
                           LEFT JOIN leave_leaders ll ON ll.user_id = u.id
                            WHERE u.employee_id = ?" . ($companyId !== null ? ' AND e.company_id = ?' : '') . " LIMIT 1");
    $stmt->execute($companyId !== null
        ? array($target_employee_id, (int)$companyId)
        : array($target_employee_id));
    $profil = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$profil) {
        http_response_code(404);
        echo json_encode([
            "success" => false,
            "message" => "Profil karyawan tujuan tidak ditemukan"
        ]);
        exit;
    }

    profilApplyEffectivePosition($profil);
    $profil['nama_lengkap'] = trim($profil['first_name'] . ' ' . $profil['last_name']);
    $profil['phone'] = (string)(isset($profil['phone']) ? $profil['phone'] : '');

    // Kuota cuti karyawan tujuan (sumber utama: employee_leaves).
    $quotaService = new EmployeeLeaveQuotaService($pdo);
    $quota = $quotaService->summary($target_employee_id, $profil['username'], $profil['nama_lengkap']);
    $profil['sisa_cuti'] = $quota['remaining_leave'];
    $profil['username'] = $quota['username'];
    $profil['full_name'] = $quota['full_name'];
    $profil['remaining_leave'] = $quota['remaining_leave'];
    $profil['total_leave_yearly'] = $quota['total_leave_yearly'];
    $profil['used_leave'] = $quota['used_leave'];

    $profil = array_merge($profil, profilAccessFlags());
    http_response_code(200);
    echo json_encode([
        "success" => true,
        "message" => "Profil karyawan berhasil diambil",
        "data" => $profil
    ]);
    exit;
}

// Admin HR tanpa employee_id: profil diambil dari identitas akun yang login.
if ($isSuperAdminTanpaKaryawan || ($isHr && !$employee_id_from_client)) {
    $jabatanAkun = $isSuperAdminTanpaKaryawan ? 'Super Admin' : 'HR';
    $email = null;
    try {
        $pdo = DBConnection::pdo();
        $col = $pdo->query("SHOW COLUMNS FROM users LIKE 'email'");
        if ($col && $col->fetch()) {
            $stmt = $pdo->prepare(
                'SELECT u.email AS user_email, e.email AS employee_email
                 FROM users u LEFT JOIN employees e ON e.id = u.employee_id
                 WHERE u.id = ? LIMIT 1'
            );
            $stmt->execute(array((int)$user['id']));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $email = $row['user_email'] !== null && $row['user_email'] !== ''
                    ? $row['user_email']
                    : $row['employee_email'];
            }
        } else {
            $stmt = $pdo->prepare(
                'SELECT e.email FROM users u LEFT JOIN employees e ON e.id = u.employee_id
                 WHERE u.id = ? LIMIT 1'
            );
            $stmt->execute(array((int)$user['id']));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            $email = $row ? $row['email'] : null;
        }
    } catch (PDOException $e) {
        $email = null;
    }

    $adminAccessFlags = profilAccessFlags();
    $adminFirstName = trim((string)$user['display_name']);
    $adminLastName = '';
    if (!empty($user['admin_id'])) {
        try {
            $adminStmt = DBConnection::pdo()->prepare(
                'SELECT first_name, last_name FROM admins WHERE id = ? LIMIT 1'
            );
            $adminStmt->execute(array((int)$user['admin_id']));
            $adminRow = $adminStmt->fetch(PDO::FETCH_ASSOC);
            if ($adminRow) {
                if (trim((string)$adminRow['first_name']) !== '') {
                    $adminFirstName = trim((string)$adminRow['first_name']);
                }
                $adminLastName = trim((string)$adminRow['last_name']);
            }
        } catch (PDOException $e) {
        }
    }
    $adminNamaLengkap = trim($adminFirstName . ' ' . $adminLastName);
    if ($adminNamaLengkap === '') $adminNamaLengkap = trim((string)$user['display_name']);
    Json::ok('Profil berhasil diambil', array('data' => array(
        'username' => $user['username'],
        'role' => $user['role'],
        'nama_lengkap' => $adminNamaLengkap,
        'first_name' => $adminFirstName,
        'last_name' => $adminLastName,
        'email' => $email,
        'phone' => '',
        'jabatan' => $jabatanAkun,
        'position_name' => $jabatanAkun,
        'designation_title' => $jabatanAkun,
        'designation_name' => $jabatanAkun,
        'effective_position' => $jabatanAkun,
        'is_hr' => $adminAccessFlags['is_hr'],
        'is_slt' => $adminAccessFlags['is_slt'],
        'can_approve' => $adminAccessFlags['can_approve'],
        'sisa_cuti' => 0,
        'full_name' => $user['display_name'],
        'remaining_leave' => 0,
        'total_leave_yearly' => 0,
        'used_leave' => 0,
    )));
}

// Jika tidak ada kondisi di atas terpenuhi
Json::error('Anda tidak berwenang mengakses profil ini', 403);
?>