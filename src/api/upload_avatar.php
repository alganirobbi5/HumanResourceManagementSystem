<?php

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Auth.php';
header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Foto hanya boleh diganti oleh pemilik akun, HR di perusahaan yang sama,
 * atau super admin.
 */
function bolehGantiAvatar(PDO $pdo, $employeeId, $username)
{
    if ($employeeId !== '') {
        $stmt = $pdo->prepare('SELECT id, company_id FROM users WHERE employee_id = ?');
        $stmt->execute(array((int)$employeeId));
    } else {
        $stmt = $pdo->prepare('SELECT id, company_id FROM users WHERE username = ?');
        $stmt->execute(array($username));
    }
    $targets = $stmt->fetchAll(PDO::FETCH_ASSOC);
    if (!$targets) {
        return false;
    }
    if (Auth::isSuperAdmin()) {
        return true;
    }
    foreach ($targets as $target) {
        if ((int)$target['id'] === (int)Auth::userId()) {
            return true;
        }
    }
    if (!Auth::isHr() || Auth::companyId() === null) {
        return false;
    }
    foreach ($targets as $target) {
        if ((int)$target['company_id'] !== (int)Auth::companyId()) {
            return false;
        }
    }
    return true;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Auth::requireApi();
    $employee_id = isset($_POST['employee_id']) ? trim((string)$_POST['employee_id']) : '';
    $username = isset($_POST['username']) ? trim((string)$_POST['username']) : '';

    if (($employee_id === '' && $username === '') || !isset($_FILES['avatar'])) {
        http_response_code(400);
        echo json_encode(["status" => "error", "message" => "Data tidak lengkap: employee_id/username dan file avatar wajib diisi"]);
        exit;
    }

    if (!bolehGantiAvatar(DBConnection::pdo(), $employee_id, $username)) {
        http_response_code(403);
        echo json_encode(["status" => "error", "message" => "Anda tidak berhak mengganti foto profil ini"]);
        exit;
    }

    $file = $_FILES['avatar'];
    $err = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
    if ($err !== UPLOAD_ERR_OK) {
        $messages = array(
            UPLOAD_ERR_INI_SIZE => 'Ukuran file melebihi batas upload_max_filesize server',
            UPLOAD_ERR_FORM_SIZE => 'Ukuran file melebihi batas form',
            UPLOAD_ERR_PARTIAL => 'File hanya terunggah sebagian',
            UPLOAD_ERR_NO_FILE => 'File avatar tidak ditemukan',
            UPLOAD_ERR_NO_TMP_DIR => 'Folder temporary upload tidak tersedia',
            UPLOAD_ERR_CANT_WRITE => 'Gagal menulis file upload ke disk',
            UPLOAD_ERR_EXTENSION => 'Upload dihentikan oleh ekstensi PHP',
        );
        $msg = isset($messages[$err]) ? $messages[$err] : 'Gagal mengunggah file avatar';
        http_response_code(422);
        echo json_encode(["status" => "error", "message" => $msg]);
        exit;
    }

    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        http_response_code(422);
        echo json_encode(["status" => "error", "message" => "File upload avatar tidak valid"]);
        exit;
    }

    try {
        require_once __DIR__ . '/../helper/UploadStorage.php';
        $pdo = DBConnection::pdo();
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $stored = null;
        try {
            $stored = UploadStorage::storeUploadedFile($_FILES['avatar'], 'profil', 5 * 1024 * 1024);
        } catch (Throwable $e) {
            $stored = null;
        }

        $avatarValue = null;
        $file_name = '';
        if ($stored && !empty($stored['path'])) {
            $avatarValue = $stored['path'];
            $file_name = basename($stored['path']);
        } else {
            $raw = @file_get_contents($tmp);
            if ($raw === false || $raw === '') {
                http_response_code(500);
                echo json_encode(["status" => "error", "message" => "Gagal membaca file avatar yang diunggah"]);
                exit;
            }
            $mime = function_exists('mime_content_type') ? (string)@mime_content_type($tmp) : 'image/jpeg';
            if ($mime === '') $mime = 'image/jpeg';
            $avatarValue = 'data:' . $mime . ';base64,' . base64_encode($raw);
            $file_name = 'avatar_dataurl.jpg';
        }

        if ($employee_id !== '') {
            $stmt = $pdo->prepare("UPDATE users SET avatar = ? WHERE employee_id = ?");
            $stmt->execute([$avatarValue, $employee_id]);
        } else {
            $stmt = $pdo->prepare("UPDATE users SET avatar = ? WHERE username = ?");
            $stmt->execute([$avatarValue, $username]);
        }

        echo json_encode([
            "status" => "success",
            "message" => "Avatar berhasil disimpan",
            "filename" => $file_name,
            "avatar" => $avatarValue,
        ]);
    } catch (PDOException $e) {
        http_response_code(500);
        echo json_encode(["status" => "error", "message" => "Gagal menyimpan avatar: " . $e->getMessage()]);
    }
}
?>

