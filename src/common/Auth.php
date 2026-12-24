<?php

require_once __DIR__ . '/DBConnection.php';
require_once __DIR__ . '/Json.php';
require_once __DIR__ . '/../service/LeaveLeaderService.php';

class Auth
{
    private static $profile = null;
    private static $resolved = false;
    private static $currentToken = null;

    public static function start()
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
    }

    private static function ensureTokenTable($db)
    {
        try {
            $db->run('CREATE TABLE IF NOT EXISTS user_tokens (
                id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
                user_id INT NOT NULL,
                token VARCHAR(64) NOT NULL,
                device_label VARCHAR(120) NULL DEFAULT NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                last_used_at DATETIME NULL DEFAULT NULL,
                expires_at DATETIME NULL DEFAULT NULL,
                revoked_at DATETIME NULL DEFAULT NULL,
                UNIQUE KEY uq_user_tokens_token (token),
                KEY idx_user_tokens_user (user_id),
                KEY idx_user_tokens_active (revoked_at, expires_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        } catch (Exception $e) {
        }
    }

    private static function tokenFromRequest()
    {
        $header = '';
        if (isset($_SERVER['HTTP_AUTHORIZATION'])) {
            $header = (string)$_SERVER['HTTP_AUTHORIZATION'];
        } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $header = (string)$_SERVER['REDIRECT_HTTP_AUTHORIZATION'];
        }
        if ($header === '' && function_exists('getallheaders')) {
            $allHeaders = getallheaders();
            if (is_array($allHeaders)) {
                foreach ($allHeaders as $name => $value) {
                    if (strtolower((string)$name) === 'authorization') {
                        $header = (string)$value;
                        break;
                    }
                }
            }
        }
        if ($header === '' && isset($_SERVER['HTTP_X_AUTHORIZATION'])) {
            $header = (string)$_SERVER['HTTP_X_AUTHORIZATION'];
            if (stripos($header, 'Bearer ') !== 0) {
                $header = 'Bearer ' . $header;
            }
        }
        if (preg_match('/Bearer\s+(\S+)/', $header, $m)) {
            $token = trim((string)$m[1]);
            if ($token !== '') {
                return $token;
            }
        }
        foreach (array($_POST, $_GET) as $source) {
            if (!is_array($source)) {
                continue;
            }
            foreach (array('token', 'api_token', 'access_token') as $key) {
                if (isset($source[$key]) && trim((string)$source[$key]) !== '') {
                    return trim((string)$source[$key]);
                }
            }
        }
        return null;
    }

    private static function issueApiToken($userId, $deviceLabel = null)
    {
        $db = new DBConnection();
        self::ensureTokenTable($db);
        $token = bin2hex(random_bytes(32));
        $label = $deviceLabel !== null ? mb_substr(trim((string)$deviceLabel), 0, 120) : null;
        try {
            $db->run(
                'INSERT INTO user_tokens (user_id, token, device_label, created_at, last_used_at, expires_at, revoked_at)
                 VALUES (?, ?, ?, NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 90 DAY), NULL)',
                array((int)$userId, $token, $label)
            );
        } catch (Exception $e) {
        }
        try {
            $db->run('UPDATE users SET api_token = ? WHERE id = ?', array($token, (int)$userId));
        } catch (Exception $e) {
        }
        return $token;
    }

    private static function revokeApiToken($token)
    {
        $token = trim((string)$token);
        if ($token === '') return;
        $db = new DBConnection();
        self::ensureTokenTable($db);
        try {
            $db->run('UPDATE user_tokens SET revoked_at = NOW() WHERE token = ? AND revoked_at IS NULL', array($token));
        } catch (Exception $e) {
        }
        try {
            $db->run('UPDATE users SET api_token = NULL WHERE api_token = ?', array($token));
        } catch (Exception $e) {
        }
    }

    private static function findUserIdByToken($token)
    {
        $token = trim((string)$token);
        if ($token === '') return null;
        $db = new DBConnection();
        self::ensureTokenTable($db);
        try {
            $row = $db->selectOne(
                'SELECT ut.user_id
                 FROM user_tokens ut
                 INNER JOIN users u ON u.id = ut.user_id
                 WHERE ut.token = ?
                   AND ut.revoked_at IS NULL
                   AND (ut.expires_at IS NULL OR ut.expires_at > NOW())
                   AND u.is_active = 1
                 LIMIT 1',
                array($token)
            );
            if ($row && isset($row['user_id'])) {
                try {
                    $db->run('UPDATE user_tokens SET last_used_at = NOW() WHERE token = ?', array($token));
                } catch (Exception $e) {
                }
                return (int)$row['user_id'];
            }
        } catch (Exception $e) {
        }
        // fallback kompatibilitas token lama di kolom users.api_token
        try {
            $row = $db->selectOne('SELECT id FROM users WHERE api_token = ? AND is_active = 1', array($token));
            if ($row && isset($row['id'])) {
                return (int)$row['id'];
            }
        } catch (Exception $e) {
        }
        return null;
    }

    public static function login(array $user)
    {
        self::start();
        session_regenerate_id(true);

        $token = self::issueApiToken((int)$user['id'], 'web');

        $_SESSION['user_id'] = (int)$user['id'];
        $_SESSION['user_role'] = $user['role'];
        $_SESSION['user_name'] = $user['username'];
        $_SESSION['employee_id'] = $user['employee_id'] !== null ? (int)$user['employee_id'] : null;
        $_SESSION['display_name'] = $user['display_name'];
        $_SESSION['api_token'] = $token;

        if ($user['role'] === 'hr') {
            $_SESSION['admin_name'] = $user['display_name'];
        } else {
            unset($_SESSION['admin_name'], $_SESSION['admin_password']);
        }
        self::$currentToken = $token;
    }

    public static function logout()
    {
        self::start();
        $token = isset($_SESSION['api_token']) ? (string)$_SESSION['api_token'] : (self::$currentToken !== null ? (string)self::$currentToken : '');
        if ($token !== '') {
            try {
                self::revokeApiToken($token);
            } catch (Exception $e) {
            }
        }
        $_SESSION = array();
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
        self::$profile = null;
        self::$resolved = false;
        self::$currentToken = null;
    }

    /**
     * Sesi dari login versi lama hanya berisi admin_name (tanpa user_id).
     * Buatkan/pakai baris users agar halaman baru tidak memaksa login ulang.
     */
    private static function legacySessionUpgrade()
    {
        $name = isset($_SESSION['admin_name']) ? trim((string)$_SESSION['admin_name']) : '';
        if ($name === '') {
            return null;
        }
        try {
            $db = new DBConnection();

            // Bila ada profil karyawan dengan NIK yang sama, hubungkan otomatis.
            $employee = $db->selectOne(
                'SELECT id FROM employees WHERE user_name = ? ORDER BY id LIMIT 1',
                array($name)
            );
            $employeeId = $employee ? (int)$employee['id'] : null;

            $existing = $db->selectOne('SELECT id, employee_id FROM users WHERE username = ? LIMIT 1', array($name));
            if ($existing) {
                if ($existing['employee_id'] === null && $employeeId !== null) {
                    $db->run('UPDATE users SET employee_id = ? WHERE id = ?', array($employeeId, (int)$existing['id']));
                }
                return (int)$existing['id'];
            }

            $hash = password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT);
            $hasPasswordColumn = (bool)$db->selectOne("SHOW COLUMNS FROM users LIKE 'Password'");
            if ($hasPasswordColumn) {
                $secret = '';
                if ($employeeId !== null) {
                    $row = $db->selectOne('SELECT password FROM employees WHERE id = ? LIMIT 1', array($employeeId));
                    if ($row && isset($row['password'])) {
                        $secret = (string)$row['password'];
                    }
                }
                if ($secret === '') {
                    $row = $db->selectOne('SELECT password FROM admins WHERE name = ? LIMIT 1', array($name));
                    if ($row && isset($row['password'])) {
                        $secret = (string)$row['password'];
                    }
                }
                $id = $db->insert(
                    "INSERT INTO users (username, email, password_hash, `Password`, role, employee_id, is_active)
                     VALUES (?, NULL, ?, ?, 'hr', ?, 1)",
                    array($name, $hash, $secret, $employeeId)
                );
            } else {
                $id = $db->insert(
                    "INSERT INTO users (username, email, password_hash, role, employee_id, is_active)
                     VALUES (?, NULL, ?, 'hr', ?, 1)",
                    array($name, $hash, $employeeId)
                );
            }
            return (int)$id;
        } catch (Exception $e) {
            return null;
        }
    }

    /** Identitas dari sesi web atau header Authorization: Bearer (untuk mobile nanti). */
    public static function identify()
    {
    if (self::$resolved) {
        return self::$profile;
    }
    self::$resolved = true;
    self::start();

    $userId = null;
    $bearerToken = self::tokenFromRequest();
    if ($bearerToken !== null) {
        $userId = self::findUserIdByToken($bearerToken);
        if ($userId !== null) {
            self::$currentToken = $bearerToken;
        }
    }

    if (!$userId && !empty($_SESSION['user_id'])) {
        $userId = (int)$_SESSION['user_id'];
    }

    // Lepas session lock sesegera mungkin agar request Web paralel tidak menggantung.
    if (session_status() === PHP_SESSION_ACTIVE) {
        @session_write_close();
    }

    if (!$userId && !empty($_SESSION['admin_name'])) {
        $userId = self::legacySessionUpgrade();
        if (!$userId) {
            self::$profile = array(
                'id' => 1,
                'username' => $_SESSION['admin_name'],
                'role' => 'hr',
                'display_name' => $_SESSION['admin_name'],
                'employee_id' => null,
                'company_id' => isset($_SESSION['company_id']) ? (int)$_SESSION['company_id'] : null,
                'company_code' => isset($_SESSION['company_code']) ? $_SESSION['company_code'] : null,
                'company_name' => isset($_SESSION['company_name']) ? $_SESSION['company_name'] : null
            );
            return self::$profile;
        }
    }

    if (!$userId) {
        self::$profile = null;
        return null;
    }

        $db = new DBConnection();
        $companySelect = ', NULL AS company_id, NULL AS company_code, NULL AS company_name';
        $companyJoin = '';
        try {
            if ($db->getPdo()->query("SHOW TABLES LIKE 'companies'")->fetchColumn()) {
                $userCompany = $db->getPdo()->query("SHOW COLUMNS FROM users LIKE 'company_id'")->fetchColumn();
                $employeeCompany = $db->getPdo()->query("SHOW COLUMNS FROM employees LIKE 'company_id'")->fetchColumn();
                $companyColumn = $userCompany ? 'u.company_id' : ($employeeCompany ? 'e.company_id' : 'NULL');
                $companySelect = ', ' . $companyColumn . ' AS company_id, c.company_code, c.company_name';
                $companyJoin = ' LEFT JOIN companies c ON c.id = ' . $companyColumn;
            }
        } catch (PDOException $e) {
            $companySelect = ', NULL AS company_id, NULL AS company_code, NULL AS company_name';
            $companyJoin = '';
        }
        try {
            $row = $db->selectOne(
                'SELECT u.id, u.username, u.role, u.employee_id, u.is_active' . $companySelect . ',
                        e.first_name, e.last_name, e.department_id, e.designation_id, e.division_id,
                        e.position_name, e.nik, e.mobile_no AS phone, e.user_name AS employee_nik,
                        d.name AS department_name, dv.name AS division_name, dg.title AS designation_name, dg.title AS designation_title
                 FROM users u
                 LEFT JOIN employees e ON e.id = u.employee_id'
                . $companyJoin . '
                 LEFT JOIN departments d ON d.id = e.department_id
                 LEFT JOIN divisions dv ON dv.id = e.division_id
                 LEFT JOIN employee_designations dg ON dg.id = e.designation_id
                 WHERE u.id = ? AND u.is_active = 1',
                array($userId)
            );
        } catch (Throwable $e) {
            error_log('Auth::identify profile query: ' . $e->getMessage());
            try {
                $row = $db->selectOne(
                    'SELECT u.id, u.username, u.role, u.employee_id, u.is_active' . $companySelect . ',
                            e.first_name, e.last_name, e.department_id, e.designation_id,
                            d.name AS department_name, dg.title AS designation_name, dg.title AS designation_title
                     FROM users u
                     LEFT JOIN employees e ON e.id = u.employee_id'
                    . $companyJoin . '
                     LEFT JOIN departments d ON d.id = e.department_id
                     LEFT JOIN employee_designations dg ON dg.id = e.designation_id
                     WHERE u.id = ? AND u.is_active = 1',
                    array($userId)
                );
                if (is_array($row)) {
                    $row += array(
                        'division_id' => null,
                        'position_name' => null,
                        'nik' => null,
                        'phone' => null,
                        'employee_nik' => null,
                        'division_name' => null,
                    );
                }
            } catch (Throwable $e2) {
                error_log('Auth::identify fallback profile query: ' . $e2->getMessage());
                $row = null;
            }
        }
        if (!$row) {
            self::$profile = null;
            return null;
        }
        // Kolom admin_id opsional agar endpoint lama tetap bekerja sebelum migrasi.
        $row['admin_id'] = null;
        try {
            $adminRow = $db->selectOne('SELECT admin_id FROM users WHERE id = ? LIMIT 1', array($userId));
            if ($adminRow && $adminRow['admin_id'] !== null) {
                $row['admin_id'] = (int)$adminRow['admin_id'];
            }
        } catch (Exception $e) {
            $row['admin_id'] = null;
        }

        $row['display_name'] = trim($row['first_name'] . ' ' . $row['last_name']) !== ''
            ? trim($row['first_name'] . ' ' . $row['last_name'])
            : $row['username'];

        // Selaraskan sesi (termasuk hasil upgrade sesi lama) agar menu & halaman konsisten.
        $_SESSION['user_id'] = (int)$row['id'];
        $_SESSION['user_role'] = $row['role'];
        $_SESSION['employee_id'] = $row['employee_id'] !== null ? (int)$row['employee_id'] : null;
        $_SESSION['company_id'] = $row['company_id'] !== null ? (int)$row['company_id'] : null;
        $_SESSION['company_code'] = $row['company_code'];
        $_SESSION['company_name'] = $row['company_name'];
        $_SESSION['display_name'] = $row['display_name'];

        self::$profile = $row;
        return self::$profile;
    }

    public static function check()
    {
        return self::identify() !== null;
    }

    public static function user()
    {
        return self::identify();
    }

    public static function userId()
    {
        $u = self::identify();
        return $u && isset($u['id']) ? (int)$u['id'] : null;
    }

    public static function employeeId()
    {
        $u = self::identify();
        return $u ? $u['employee_id'] : null;
    }

    /** admin_id dari identitas API yang terautentikasi (bukan dari client). */
    public static function adminId()
    {
        $u = self::identify();
        return $u && isset($u['admin_id']) && $u['admin_id'] !== null
            ? (int)$u['admin_id']
            : null;
    }

    public static function role()
    {
        $u = self::identify();
        if (!$u || !isset($u['role'])) {
            return null;
        }
        return strtolower(trim((string)$u['role']));
    }

    public static function isHr()
    {
        $u = self::identify();
        if (!$u || !isset($u['role'])) {
            return false;
        }
        return in_array(strtolower(trim((string)$u['role'])), array('hr', 'hrd', 'admin'), true);
    }

    /** Didaftarkan HR sebagai pemberi persetujuan atau berhak HR/Admin. */
    public static function isSlt()
    {
        $u = self::identify();
        if (!$u) {
            return false;
        }
        if (in_array(strtolower(trim((string)$u['role'])), array('hr', 'hrd', 'admin', 'super_admin'), true)) {
            return true;
        }
        try {
            $leaders = new LeaveLeaderService();
            return $leaders->isRegisteredLeader((int)$u['id'], self::companyId());
        } catch (Exception $e) {
            return false;
        }
    }

    public static function canApprove()
    {
        return self::isHr() || self::isSlt();
    }

    public static function requireApiApprover()
    {
        $u = self::requireApi();
        if (!self::canApprove()) {
            Json::error('Anda tidak memiliki izin persetujuan', 403);
        }
        return $u;
    }

    public static function isSuperAdmin()
    {
        $u = self::identify();
        return $u && $u['role'] === 'super_admin';
    }

    public static function companyId()
    {
        $u = self::identify();
        if (!$u || !isset($u['company_id']) || $u['company_id'] === null) {
            return null;
        }
        return (int)$u['company_id'];
    }

    public static function companyCode()
    {
        $u = self::identify();
        return $u && isset($u['company_code']) ? $u['company_code'] : null;
    }

    public static function companyName()
    {
        $u = self::identify();
        return $u && isset($u['company_name']) ? $u['company_name'] : null;
    }

    public static function requireApiSuperAdmin()
    {
        $u = self::requireApi();
        if (!self::isSuperAdmin()) {
            Json::error('Hanya super_admin yang dapat melakukan aksi ini', 403);
        }
        return $u;
    }

    public static function requireLogin()
    {
        if (!self::check()) {
            self::redirect('../../index.php');
        }
    }

    public static function requireHr()
    {
        self::requireLogin();
        if (!self::isHr()) {
            self::redirect('../../index.php?msg=Anda tidak memiliki akses ke halaman tersebut');
        }
    }

    /** Pesan khusus bila Bearer token milik akun yang sudah dihapus Admin. */
    private static function deletedAccountMessage()
    {
        $token = self::tokenFromRequest();
        if ($token === null) {
            return null;
        }
        try {
            $db = new DBConnection();
            $row = $db->selectOne(
                'SELECT u.deleted_at FROM user_tokens t
                 INNER JOIN users u ON u.id = t.user_id
                 WHERE t.token = ? AND u.deleted_at IS NOT NULL LIMIT 1',
                array($token)
            );
            if ($row) {
                return 'Akun tersebut telah dihapus oleh Admin';
            }
        } catch (Exception $e) {
        }
        return null;
    }

    /** Token dicabut karena akun login di perangkat lain. */
    private static function sessionReplaced()
    {
        $token = self::tokenFromRequest();
        if ($token === null) {
            return false;
        }
        try {
            $db = new DBConnection();
            $row = $db->selectOne(
                'SELECT user_id, revoked_at FROM user_tokens WHERE token = ? LIMIT 1',
                array($token)
            );
            if (!$row || $row['revoked_at'] === null) {
                return false;
            }
            $aktif = $db->selectOne(
                'SELECT 1 FROM user_tokens WHERE user_id = ? AND revoked_at IS NULL LIMIT 1',
                array((int)$row['user_id'])
            );
            return $aktif !== false && $aktif !== null;
        } catch (Exception $e) {
            return false;
        }
    }

    /** Untuk endpoint JSON: hentikan dengan 401 bila belum login. */
    public static function requireApi()
    {
        $u = self::identify();
        if (!$u) {
            if (self::sessionReplaced()) {
                Json::error(
                    'Akun anda telah di loginkan di perangkat lain',
                    401,
                    array('status' => false, 'code' => 'SESSION_REPLACED')
                );
            }
            $deletedMessage = self::deletedAccountMessage();
            if ($deletedMessage !== null) {
                Json::error($deletedMessage, 401, array('status' => false, 'code' => 'ACCOUNT_DELETED'));
            }
            Json::error('Sesi berakhir, silakan login ulang', 401, array('status' => false, 'code' => 'UNAUTHENTICATED'));
        }
        return $u;
    }

    public static function requireApiHr()
    {
        $u = self::requireApi();
        if (!self::isHr()) {
            Json::error('Anda tidak memiliki izin untuk melakukan aksi ini', 403);
        }
        return $u;
    }

    /** Endpoint khusus Admin HR: butuh role hr DAN relasi admin eksplisit. */
    public static function requireApiAdmin()
    {
        $u = self::requireApiHr();
        $adminId = self::adminId();
        if ($adminId === null) {
            Json::error('Identitas Admin HR tidak tersedia', 403);
        }
        return $u;
    }

    public static function redirect($url)
    {
        if (!headers_sent()) {
            header('Location: ' . $url);
        } else {
            echo '<script>window.location.href=' . json_encode($url) . ';</script>';
        }
        exit;
    }
}
