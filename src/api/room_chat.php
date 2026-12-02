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

$user = Auth::requireApi();
$companyKey = Auth::companyId() !== null ? (int)Auth::companyId() : 0;
$userId = (int)Auth::userId();
$role = strtolower((string)Auth::role());
$senderName = trim((string)(isset($user['display_name']) ? $user['display_name'] : $user['username']));
if ($senderName === '') {
    $senderName = (string)$user['username'];
}
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function chatEnsureColumn(PDO $pdo, $table, $column, $definition)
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

function chatEnsureSchema(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS chat_rooms (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            company_id INT NOT NULL DEFAULT 0,
            room_type VARCHAR(30) NOT NULL DEFAULT "company_general",
            room_name VARCHAR(120) NULL,
            user_one_id INT NULL,
            user_two_id INT NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY idx_chat_rooms_company (company_id),
            KEY idx_chat_rooms_users (user_one_id, user_two_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS chat_messages (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            room_id INT NOT NULL,
            company_id INT NOT NULL DEFAULT 0,
            sender_user_id INT NULL,
            sender_name VARCHAR(120) NULL,
            sender_role VARCHAR(30) NULL,
            message TEXT NULL,
            attachment_name VARCHAR(255) NULL,
            attachment_path VARCHAR(255) NULL,
            attachment_mime VARCHAR(100) NULL,
            created_at DATETIME NULL,
            KEY idx_chat_messages_room (room_id),
            KEY idx_chat_messages_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }
    chatEnsureColumn($pdo, 'chat_rooms', 'company_id', 'INT NOT NULL DEFAULT 0');
    chatEnsureColumn($pdo, 'chat_rooms', 'room_type', 'VARCHAR(30) NOT NULL DEFAULT "company_general"');
    chatEnsureColumn($pdo, 'chat_rooms', 'room_name', 'VARCHAR(120) NULL');
    chatEnsureColumn($pdo, 'chat_rooms', 'user_one_id', 'INT NULL');
    chatEnsureColumn($pdo, 'chat_rooms', 'user_two_id', 'INT NULL');
    chatEnsureColumn($pdo, 'chat_rooms', 'created_at', 'DATETIME NULL');
    chatEnsureColumn($pdo, 'chat_rooms', 'updated_at', 'DATETIME NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'room_id', 'INT NOT NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'company_id', 'INT NOT NULL DEFAULT 0');
    chatEnsureColumn($pdo, 'chat_messages', 'sender_user_id', 'INT NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'sender_name', 'VARCHAR(120) NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'sender_role', 'VARCHAR(30) NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'message', 'TEXT NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'attachment_name', 'VARCHAR(255) NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'attachment_path', 'VARCHAR(255) NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'attachment_mime', 'VARCHAR(100) NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'created_at', 'DATETIME NULL');
}

function chatEnsureGroupSchema(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS chat_room_members (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            room_id INT NOT NULL,
            user_id INT NOT NULL,
            role VARCHAR(30) NULL DEFAULT "member",
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_chat_room_member (room_id, user_id),
            KEY idx_chat_room_member_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }
}

chatEnsureSchema($pdo);
chatEnsureGroupSchema($pdo);
function chatRoomFields()
{
    return 'r.id, r.company_id, r.room_type, r.room_name, r.user_one_id, r.user_two_id,
            r.created_at, r.updated_at,
            (SELECT COALESCE(m.message, CONCAT("[Lampiran] ", COALESCE(m.attachment_name, "file")))
             FROM chat_messages m WHERE m.room_id = r.id ORDER BY m.id DESC LIMIT 1) AS last_message,
            (SELECT m.created_at FROM chat_messages m WHERE m.room_id = r.id ORDER BY m.id DESC LIMIT 1) AS last_message_at';
}

function chatIsMember(PDO $pdo, $roomId, $userId)
{
    $stmt = $pdo->prepare('SELECT 1 FROM chat_room_members WHERE room_id = ? AND user_id = ? LIMIT 1');
    $stmt->execute(array((int)$roomId, (int)$userId));
    return $stmt->fetchColumn() !== false;
}

function chatCanAccess(PDO $pdo, array $room, $companyKey, $userId)
{
    if ((int)$room['company_id'] !== (int)$companyKey) {
        return false;
    }
    $type = isset($room['room_type']) ? (string)$room['room_type'] : '';
    if ($type === 'company_general') return true;
    if ($type === 'direct') {
        return (int)$room['user_one_id'] === (int)$userId
            || (int)$room['user_two_id'] === (int)$userId;
    }
    if ($type === 'group') {
        return chatIsMember($pdo, (int)$room['id'], $userId);
    }
    return (int)$room['user_one_id'] === (int)$userId
        || (int)$room['user_two_id'] === (int)$userId;
}

function chatFindRoom(PDO $pdo, $companyKey, $roomId)
{
    $stmt = $pdo->prepare('SELECT * FROM chat_rooms WHERE id = ? AND company_id = ? LIMIT 1');
    $stmt->execute(array((int)$roomId, (int)$companyKey));
    return $stmt->fetch(PDO::FETCH_ASSOC);
}

function chatEnsureGeneral(PDO $pdo, $companyKey)
{
    $stmt = $pdo->prepare(
        'SELECT id FROM chat_rooms WHERE company_id = ? AND room_type = "company_general" ORDER BY id LIMIT 1'
    );
    $stmt->execute(array((int)$companyKey));
    $id = (int)$stmt->fetchColumn();
    if ($id > 0) {
        return $id;
    }
    $pdo->prepare(
        'INSERT INTO chat_rooms (company_id, room_type, room_name, created_at, updated_at)
         VALUES (?, "company_general", "Ruang Obrolan Karyawan", NOW(), NOW())'
    )->execute(array((int)$companyKey));
    return (int)$pdo->lastInsertId();
}

function chatAttachmentUrl($path)
{
    $path = (string)$path;
    if ($path === '' || strpos($path, 'data:') === 0) {
        return null;
    }
    return '../../' . ltrim(str_replace('\\', '/', $path), '/');
}

function chatMimeMap()
{
    return array(
        'pdf' => 'application/pdf',
        'doc' => 'application/msword',
        'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'xls' => 'application/vnd.ms-excel',
        'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp',
        'mp4' => 'video/mp4',
        'mov' => 'video/quicktime',
        'mkv' => 'video/x-matroska'
    );
}

function chatMimeForExtension($ext)
{
    $map = chatMimeMap();
    return isset($map[$ext]) ? $map[$ext] : 'application/octet-stream';
}

function chatExtensionForMime($mime)
{
    $ext = array_search((string)$mime, chatMimeMap(), true);
    return $ext === false ? '' : (string)$ext;
}

function chatStoreAttachmentBytes($original, $bytes, $mimeHint = '')
{
    $original = basename((string)$original);
    $bytes = (string)$bytes;
    if ($original === '' || $bytes === '') {
        throw new InvalidArgumentException('Lampiran tidak valid', 422);
    }
    if (strlen($bytes) > 10 * 1024 * 1024) {
        throw new InvalidArgumentException('Lampiran terlalu besar (maksimal 10 MB)', 422);
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!in_array($ext, array_keys(chatMimeMap()), true)) {
        throw new InvalidArgumentException('Jenis lampiran tidak didukung', 422);
    }
    $dir = __DIR__ . '/../../uploads/chat';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('Folder lampiran chat tidak tersedia', 500);
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $original);
    if ($safeName === '' || $safeName === '.' || $safeName === '..') {
        $safeName = 'attachment.' . $ext;
    }
    $storedName = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '_' . $safeName;
    $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
    if (@file_put_contents($destination, $bytes) === false) {
        throw new RuntimeException('Gagal menyimpan lampiran chat', 500);
    }
    $mime = trim((string)$mimeHint);
    if ($mime === '' || strpos($mime, '/') === false) {
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($destination) : '';
    }
    if ($mime === '' || $mime === 'application/octet-stream') {
        $mime = chatMimeForExtension($ext);
    }
    return array(
        'name' => $original,
        'path' => 'uploads/chat/' . $storedName,
        'mime' => $mime
    );
}

function chatSaveAttachment(array $file)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($original === '' || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Lampiran tidak valid', 422);
    }
    if ((int)(isset($file['error']) ? $file['error'] : 0) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
    }
    $bytes = @file_get_contents($tmp);
    if ($bytes === false) {
        throw new RuntimeException('Gagal membaca lampiran', 500);
    }
    return chatStoreAttachmentBytes(
        $original,
        $bytes,
        isset($file['type']) ? (string)$file['type'] : ''
    );
}

function chatDecodeDataUrl($value, &$mime)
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

function chatNormalizeUpload(array $file)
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

function chatResolveAttachment(array $body)
{
    $fieldNames = array('file', 'attachment', 'lampiran', 'dokumen', 'photo', 'image', 'attachments');
    foreach ($fieldNames as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = chatNormalizeUpload($_FILES[$key]);
        $err = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
        if ($err === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        if ($err !== UPLOAD_ERR_OK) {
            if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
            }
            throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
        }
        return chatSaveAttachment($file);
    }

    foreach (array('attachment', 'file') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $name = isset($body[$key . '_name']) ? trim((string)$body[$key . '_name']) : '';
        $mime = '';
        $bytes = chatDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        if ($name === '') {
            $ext = chatExtensionForMime($mime);
            $name = $ext !== '' ? 'attachment.' . $ext : 'attachment.bin';
        }
        return chatStoreAttachmentBytes($name, $bytes, $mime);
    }

    if (isset($body['attachment_data']) && is_string($body['attachment_data']) && trim($body['attachment_data']) !== '') {
        $name = isset($body['attachment_name']) ? trim((string)$body['attachment_name']) : '';
        $mime = isset($body['attachment_mime']) ? trim((string)$body['attachment_mime']) : '';
        $bytes = chatDecodeDataUrl($body['attachment_data'], $mime);
        if ($bytes !== null) {
            if ($name === '') {
                $ext = chatExtensionForMime($mime);
                $name = $ext !== '' ? 'attachment.' . $ext : 'attachment.bin';
            }
            return chatStoreAttachmentBytes($name, $bytes, $mime);
        }
    }

    return null;
}

chatEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $roomId = isset($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
    try {
        chatEnsureGeneral($pdo, $companyKey);
        if ($roomId > 0) {
            $room = chatFindRoom($pdo, $companyKey, $roomId);
            if (!$room || !chatCanAccess($pdo, $room, $companyKey, $userId)) {
                Json::error('Room chat tidak ditemukan', 404);
            }
            $sql = 'SELECT * FROM chat_messages WHERE room_id = ?';
            $params = array($roomId);
            $afterId = isset($_GET['after_id']) ? (int)$_GET['after_id'] : 0;
            if ($afterId > 0) {
                $sql .= ' AND id > ?';
                $params[] = $afterId;
            }
            $sql .= ' ORDER BY id ASC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $messages = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $outMsgs = array();
            foreach ($messages as $message) {
                $msgText = isset($message['message']) ? (string)$message['message'] : '';
                $attPath = isset($message['attachment_path']) ? (string)$message['attachment_path'] : '';
                if ($msgText === '' && $attPath === '') {
                    continue;
                }
                $attUrl = $attPath !== '' ? chatAttachmentUrl($attPath) : null;
                $attMime = isset($message['attachment_mime']) ? (string)$message['attachment_mime'] : '';
                $fileType = null;
                if ($attUrl !== null) {
                    $fileType = (strpos($attMime, 'image/') === 0) ? 'image' : 'document';
                }
                $outMsgs[] = array(
                    'id' => (int)$message['id'],
                    'room_type' => isset($room['room_type']) ? (string)$room['room_type'] : '',
                    'room_id' => (int)$room['id'],
                    'sender_id' => isset($message['sender_user_id']) ? (int)$message['sender_user_id'] : 0,
                    'sender_name' => isset($message['sender_name']) ? (string)$message['sender_name'] : '',
                    'sender_role' => isset($message['sender_role']) ? (string)$message['sender_role'] : '',
                    'receiver_id' => null,
                    'message' => $msgText,
                    'file_url' => $attUrl,
                    'file_name' => isset($message['attachment_name']) ? $message['attachment_name'] : null,
                    'file_type' => $fileType,
                    'is_mine' => (isset($message['sender_user_id']) && (int)$message['sender_user_id'] === $userId),
                    'created_at' => isset($message['created_at']) ? $message['created_at'] : null,
                );
            }
            Json::ok('OK', array(
                'data' => $outMsgs,
                'room' => array(
                    'id' => (int)$room['id'],
                    'room_type' => $room['room_type'],
                    'room_name' => $room['room_name']
                )
            ));
        }

        $roomStmt = $pdo->prepare(
            'SELECT ' . chatRoomFields() . ',
                    CASE
                        WHEN r.room_type = "direct" AND r.user_one_id = ? THEN r.user_two_id
                        WHEN r.room_type = "direct" AND r.user_two_id = ? THEN r.user_one_id
                        ELSE NULL
                    END AS peer_user_id,
                    COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), u.username) AS peer_name,
                    u.role AS peer_role
             FROM chat_rooms r
             LEFT JOIN users u ON u.id = CASE
                 WHEN r.room_type = "direct" AND r.user_one_id = ? THEN r.user_two_id
                 WHEN r.room_type = "direct" AND r.user_two_id = ? THEN r.user_one_id
                 ELSE NULL
             END
             LEFT JOIN employees e ON e.id = u.employee_id
             WHERE r.company_id = ?
               AND (
                    r.room_type = "company_general"
                    OR r.user_one_id = ?
                    OR r.user_two_id = ?
                    OR (r.room_type = "group" AND EXISTS (
                        SELECT 1 FROM chat_room_members crm
                        WHERE crm.room_id = r.id AND crm.user_id = ?
                    ))
               )
             ORDER BY COALESCE((SELECT MAX(m.created_at) FROM chat_messages m WHERE m.room_id = r.id), r.updated_at) DESC, r.id DESC'
        );
        $roomStmt->execute(array($userId, $userId, $userId, $userId, $companyKey, $userId, $userId, $userId));
        $rooms = $roomStmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rooms as &$room) {
            $room['peer_user_id'] = isset($room['peer_user_id']) && $room['peer_user_id'] !== null ? (int)$room['peer_user_id'] : null;
            $room['is_group'] = in_array((string)$room['room_type'], array('company_general', 'group'), true);
        }
        unset($room);
        $companyRoom = null;
        $directRooms = array();
        foreach ($rooms as $room) {
            if ($room['room_type'] === 'company_general') {
                if ($companyRoom === null) {
                    $companyRoom = $room;
                }
            } else {
                $directRooms[] = $room;
            }
        }
        if ($companyRoom === null) {
            $companyRoom = array(
                'id' => 0,
                'company_id' => $companyKey,
                'room_type' => 'company_general',
                'room_name' => 'Ruang Obrolan Karyawan',
                'last_message' => null,
                'last_message_at' => null,
                'is_group' => true
            );
        }

        $peerStmt = $pdo->prepare(
            'SELECT u.id, u.username, u.role,
                    CONCAT_WS(" ", e.first_name, e.last_name) AS full_name
             FROM users u
             LEFT JOIN employees e ON e.id = u.employee_id
             WHERE u.is_active = 1 AND COALESCE(u.company_id, e.company_id, 0) = ? AND u.id <> ?
             ORDER BY u.username, u.id'
        );
        $peerStmt->execute(array($companyKey, $userId));
        $peers = $peerStmt->fetchAll(PDO::FETCH_ASSOC);

        Json::ok('OK', array(
            'data' => array(
                'company_room' => $companyRoom,
                'rooms' => $rooms,
                'direct_rooms' => $directRooms,
                'peers' => $peers
            ),
            'company_room' => $companyRoom,
            'rooms' => $rooms,
            'direct_rooms' => $directRooms,
            'peers' => $peers
        ));
    } catch (PDOException $e) {
        Json::error('Gagal memuat room chat', 500);
    }
}

$body = Json::readRequest();
$action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';

try {
    if ($action === 'create_group') {
        $nama = isset($body['name']) ? trim((string)$body['name']) : (isset($body['room_name']) ? trim((string)$body['room_name']) : '');
        if ($nama === '') {
            Json::error('Nama grup wajib diisi', 422);
        }
        $memberIdsRaw = isset($body['member_user_ids']) ? $body['member_user_ids'] : (isset($body['members']) ? $body['members'] : array());
        if (is_string($memberIdsRaw)) {
            $decodedMembers = json_decode($memberIdsRaw, true);
            $memberIdsRaw = is_array($decodedMembers) ? $decodedMembers : array();
        }
        if (!is_array($memberIdsRaw)) $memberIdsRaw = array();
        $memberIds = array();
        foreach ($memberIdsRaw as $m) {
            $id = (int)(is_array($m) ? (isset($m['user_id']) ? $m['user_id'] : (isset($m['id']) ? $m['id'] : 0)) : $m);
            if ($id > 0 && $id !== $userId && !in_array($id, $memberIds, true)) {
                $memberIds[] = $id;
            }
        }
        $peerStmt = $pdo->prepare(
            'SELECT u.id FROM users u
             LEFT JOIN employees e ON e.id = u.employee_id
             WHERE u.is_active = 1 AND COALESCE(u.company_id, e.company_id, 0) = ? AND u.id = ? LIMIT 1'
        );
        $validMemberIds = array($userId);
        foreach ($memberIds as $mid) {
            $peerStmt->execute(array($companyKey, $mid));
            if ($peerStmt->fetch(PDO::FETCH_ASSOC)) {
                $validMemberIds[] = $mid;
            }
        }
        if (count($validMemberIds) < 2) {
            Json::error('Pilih minimal 1 anggota grup', 422);
        }
        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO chat_rooms (company_id, room_type, room_name, created_at, updated_at)
             VALUES (?, "group", ?, NOW(), NOW())'
        )->execute(array($companyKey, mb_substr($nama, 0, 120)));
        $roomId = (int)$pdo->lastInsertId();
        $insertMember = $pdo->prepare('INSERT IGNORE INTO chat_room_members (room_id, user_id, role, created_at) VALUES (?, ?, ?, NOW())');
        foreach ($validMemberIds as $mid) {
            $insertMember->execute(array($roomId, $mid, $mid === $userId ? 'admin' : 'member'));
        }
        $pdo->commit();
        $room = chatFindRoom($pdo, $companyKey, $roomId);
        $room['is_group'] = true;
        Json::ok('Grup berhasil dibuat', array('data' => $room));
    }

    if ($action === 'open_direct') {
        $targetId = isset($body['target_user_id']) ? (int)$body['target_user_id'] : 0;
        if ($targetId <= 0 || $targetId === $userId) {
            Json::error('target_user_id tidak valid', 422);
        }
        $targetStmt = $pdo->prepare(
            'SELECT u.id, u.username, u.role, COALESCE(u.company_id, e.company_id, 0) AS company_id
             FROM users u LEFT JOIN employees e ON e.id = u.employee_id
             WHERE u.id = ? AND u.is_active = 1 LIMIT 1'
        );
        $targetStmt->execute(array($targetId));
        $target = $targetStmt->fetch(PDO::FETCH_ASSOC);
        if (!$target || (int)$target['company_id'] !== $companyKey) {
            Json::error('Pengguna tujuan tidak ditemukan dalam perusahaan yang sama', 404);
        }
        $one = min($userId, $targetId);
        $two = max($userId, $targetId);
        $find = $pdo->prepare(
            'SELECT id FROM chat_rooms
             WHERE company_id = ? AND room_type = "direct" AND user_one_id = ? AND user_two_id = ? LIMIT 1'
        );
        $find->execute(array($companyKey, $one, $two));
        $roomId = (int)$find->fetchColumn();
        if ($roomId <= 0) {
            $name = $senderName . ' & ' . (string)$target['username'];
            $pdo->prepare(
                'INSERT INTO chat_rooms (company_id, room_type, room_name, user_one_id, user_two_id, created_at, updated_at)
                 VALUES (?, "direct", ?, ?, ?, NOW(), NOW())'
            )->execute(array($companyKey, mb_substr($name, 0, 120), $one, $two));
            $roomId = (int)$pdo->lastInsertId();
        }
        $room = chatFindRoom($pdo, $companyKey, $roomId);
        Json::ok('Room chat siap digunakan', array('data' => $room));
    }

    if ($action === 'send') {
        $roomId = isset($body['room_id']) ? (int)$body['room_id'] : 0;
        $message = isset($body['message']) ? trim((string)$body['message']) : '';
        $attachment = chatResolveAttachment($body);
        if ($roomId <= 0 || ($message === '' && $attachment === null)) {
            Json::error('room_id serta pesan atau lampiran wajib diisi', 422);
        }
        chatEnsureGeneral($pdo, $companyKey);
        $room = chatFindRoom($pdo, $companyKey, $roomId);
        if (!$room || !chatCanAccess($pdo, $room, $companyKey, $userId)) {
            Json::error('Room chat tidak ditemukan', 404);
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO chat_messages
             (room_id, company_id, sender_user_id, sender_name, sender_role, message,
              attachment_name, attachment_path, attachment_mime, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute(array(
            $roomId,
            $companyKey,
            $userId,
            $senderName,
            $role,
            $message !== '' ? mb_substr($message, 0, 5000) : null,
            $attachment ? $attachment['name'] : null,
            $attachment ? $attachment['path'] : null,
            $attachment ? $attachment['mime'] : null
        ));
        $messageId = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE chat_rooms SET updated_at = NOW() WHERE id = ? AND company_id = ?')
            ->execute(array($roomId, $companyKey));
        $pdo->commit();
        Json::ok('Pesan terkirim', array('data' => array(
            'id' => $messageId,
            'room_id' => $roomId,
            'sender_user_id' => $userId,
            'sender_name' => $senderName,
            'sender_role' => $role,
            'message' => $message,
            'attachment_name' => $attachment ? $attachment['name'] : null,
            'attachment_path' => $attachment ? $attachment['path'] : null,
            'attachment_url' => $attachment ? chatAttachmentUrl($attachment['path']) : null,
            'attachment_mime' => $attachment ? $attachment['mime'] : null
        )));
    }

    Json::error('Aksi tidak dikenal', 400);
} catch (InvalidArgumentException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
} catch (RuntimeException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), 500);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error('Gagal memproses room chat', 500);
}
