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

function chatTableHasColumn(PDO $pdo, $table, $column)
{
    try {
        $stmt = $pdo->prepare(
            'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1'
        );
        $stmt->execute(array($table, $column));
        return $stmt->fetchColumn() !== false;
    } catch (Exception $e) {
        return false;
    }
}

function chatResolveAccountTimezone(PDO $pdo, array $user, $companyKey)
{
    $tz = 'Asia/Jakarta';
    $candidates = array();
    if (isset($user['timezone']) && trim((string)$user['timezone']) !== '') {
        $candidates[] = trim((string)$user['timezone']);
    }
    try {
        if ($companyKey > 0 && chatTableHasColumn($pdo, 'companies', 'timezone')) {
            $st = $pdo->prepare('SELECT timezone FROM companies WHERE id = ? LIMIT 1');
            $st->execute(array((int)$companyKey));
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['timezone'])) $candidates[] = trim((string)$row['timezone']);
        }
    } catch (Exception $e) {
    }
    try {
        if ($companyKey > 0 && chatTableHasColumn($pdo, 'company_profile', 'timezone')) {
            $st = $pdo->prepare('SELECT timezone FROM company_profile WHERE company_id = ? LIMIT 1');
            $st->execute(array((int)$companyKey));
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if ($row && !empty($row['timezone'])) $candidates[] = trim((string)$row['timezone']);
        }
    } catch (Exception $e) {
    }
    $lat = null; $lng = null;
    try {
        if ($companyKey > 0) {
            $st = $pdo->prepare('SELECT latitude, longitude FROM office_locations WHERE company_id = ? ORDER BY id ASC LIMIT 1');
            $st->execute(array((int)$companyKey));
            $loc = $st->fetch(PDO::FETCH_ASSOC);
            if ($loc && is_numeric($loc['latitude']) && is_numeric($loc['longitude'])) {
                $lat = (float)$loc['latitude'];
                $lng = (float)$loc['longitude'];
            }
        }
    } catch (Exception $e) {
    }
    foreach ($candidates as $cand) {
        if (in_array($cand, timezone_identifiers_list(), true)) {
            $tz = $cand;
            break;
        }
        $uc = strtoupper($cand);
        if ($uc === 'WITA') { $tz = 'Asia/Makassar'; break; }
        if ($uc === 'WIT') { $tz = 'Asia/Jayapura'; break; }
        if ($uc === 'WIB') { $tz = 'Asia/Jakarta'; break; }
    }
    if ($tz === 'Asia/Jakarta' && $lng !== null) {
        if ($lng >= 120.0 && $lng < 131.0) $tz = 'Asia/Makassar';
        elseif ($lng >= 131.0) $tz = 'Asia/Jayapura';
        else $tz = 'Asia/Jakarta';
    }
    return $tz;
}

function chatResolveStoredTimezone(PDO $pdo)
{
    try {
        $dbNow = $pdo->query('SELECT NOW()')->fetchColumn();
        $utcNow = gmdate('Y-m-d H:i:s');
        if ($dbNow !== false && $dbNow !== '') {
            $dbDt = new DateTimeImmutable((string)$dbNow, new DateTimeZone('UTC'));
            $utcDt = new DateTimeImmutable($utcNow, new DateTimeZone('UTC'));
            $diff = $dbDt->getTimestamp() - $utcDt->getTimestamp();
            $offsetMinutes = (int)round($diff / 60);
            $sign = $offsetMinutes < 0 ? '-' : '+';
            $abs = abs($offsetMinutes);
            return $sign . str_pad((string)intdiv($abs, 60), 2, '0', STR_PAD_LEFT)
                . ':' . str_pad((string)($abs % 60), 2, '0', STR_PAD_LEFT);
        }
    } catch (Exception $e) {
    }
    return 'UTC';
}

$accountTimezone = chatResolveAccountTimezone($pdo, $user, $companyKey);
$storedTimezone = chatResolveStoredTimezone($pdo);
date_default_timezone_set($accountTimezone);

function chatEnsureColumn(PDO $pdo, $table, $column, $definition)
{
    try {
        if (chatTableHasColumn($pdo, $table, $column)) {
            return;
        }
        $pdo->exec('ALTER TABLE `' . $table . '` ADD COLUMN `' . $column . '` ' . $definition);
    } catch (Exception $e) {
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
    } catch (Exception $e) {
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
    } catch (Exception $e) {
    }
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS room_chat_reads (
            id INT AUTO_INCREMENT PRIMARY KEY,
            message_id INT NOT NULL,
            user_id INT NOT NULL,
            read_at DATETIME NOT NULL,
            UNIQUE KEY uq_msg_user (message_id, user_id),
            INDEX idx_msg (message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (Exception $e) {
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
    chatEnsureColumn($pdo, 'chat_messages', 'reply_to_id', 'INT NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'is_forwarded', 'TINYINT(1) NOT NULL DEFAULT 0');
    chatEnsureColumn($pdo, 'chat_messages', 'sender_id', 'INT NULL');
    chatEnsureColumn($pdo, 'chat_messages', 'employee_id', 'INT NULL');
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

function chatFormatTime($dt, $tz, $sourceTz = null)
{
    if ($dt === null || $dt === '') return array(null, null);
    try {
        $source = $sourceTz !== null && $sourceTz !== '' ? $sourceTz : 'UTC';
        $d = new DateTimeImmutable((string)$dt, new DateTimeZone($source));
        $d = $d->setTimezone(new DateTimeZone($tz));
        return array($d->format(DateTimeInterface::ATOM), $d->format('H:i'));
    } catch (Exception $e) {
        return array((string)$dt, null);
    }
}

function chatNow($tz, $sourceTz = null)
{
    try {
        $source = $sourceTz !== null && $sourceTz !== '' ? $sourceTz : 'UTC';
        return (new DateTimeImmutable('now', new DateTimeZone($tz)))
            ->setTimezone(new DateTimeZone($source))
            ->format('Y-m-d H:i:s');
    } catch (Exception $e) {
        return gmdate('Y-m-d H:i:s');
    }
}

function chatMarkRoomRead(PDO $pdo, $roomId, $userId, $tz, $sourceTz = null)
{
    try {
        $now = chatNow($tz, $sourceTz);
        $stmt = $pdo->prepare(
            'INSERT IGNORE INTO room_chat_reads (message_id, user_id, read_at)
             SELECT m.id, ?, ? FROM chat_messages m
             WHERE m.room_id = ? AND (m.sender_user_id IS NULL OR m.sender_user_id <> ?)'
        );
        $stmt->execute(array((int)$userId, $now, (int)$roomId, (int)$userId));
    } catch (Exception $e) {
    }
}

function chatTotalRecipients(PDO $pdo, array $room, array $msg)
{
    $type = isset($room['room_type']) ? (string)$room['room_type'] : '';
    if ($type === 'direct') {
        return 1;
    }
    if ($type === 'group' || $type === 'company_general') {
        try {
            $companyId = (int)(isset($room['company_id']) ? $room['company_id'] : 0);
            $senderId = (int)(isset($msg['sender_user_id']) ? $msg['sender_user_id'] : 0);
            $stmt = $pdo->prepare(
                'SELECT COUNT(DISTINCT u.id) FROM users u
                 LEFT JOIN employees e ON e.id = u.employee_id
                 WHERE u.is_active = 1 AND COALESCE(u.company_id, e.company_id, 0) = ? AND u.id <> ?'
            );
            $stmt->execute(array($companyId, $senderId));
            return (int)$stmt->fetchColumn();
        } catch (Exception $e) {
            return 0;
        }
    }
    return 0;
}

function chatReadCount(PDO $pdo, $messageId, $senderId)
{
    try {
        $stmt = $pdo->prepare('SELECT COUNT(DISTINCT user_id) FROM room_chat_reads WHERE message_id = ? AND user_id <> ?');
        $stmt->execute(array((int)$messageId, (int)$senderId));
        return (int)$stmt->fetchColumn();
    } catch (Exception $e) {
        return 0;
    }
}

function chatReplyPreview(PDO $pdo, $replyToId, $tz)
{
    if ($replyToId === null || (int)$replyToId <= 0) return null;
    try {
        $stmt = $pdo->prepare('SELECT id, sender_user_id, sender_name, message, attachment_name, attachment_mime FROM chat_messages WHERE id = ? LIMIT 1');
        $stmt->execute(array((int)$replyToId));
        $r = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$r) return null;
        $attMime = isset($r['attachment_mime']) ? (string)$r['attachment_mime'] : '';
        $attName = isset($r['attachment_name']) ? $r['attachment_name'] : null;
        $fileType = null;
        if ($attName !== null && $attName !== '') {
            $fileType = (strpos($attMime, 'image/') === 0) ? 'image' : 'document';
        }
        return array(
            'id' => (int)$r['id'],
            'sender_id' => isset($r['sender_user_id']) ? (int)$r['sender_user_id'] : 0,
            'sender_name' => isset($r['sender_name']) ? (string)$r['sender_name'] : '',
            'message' => isset($r['message']) ? (string)$r['message'] : '',
            'file_name' => $attName,
            'file_type' => $fileType,
        );
    } catch (Exception $e) {
        return null;
    }
}

function chatMessageSenderId(array $message)
{
    foreach (array('sender_user_id', 'sender_id', 'user_id') as $key) {
        if (isset($message[$key]) && (int)$message[$key] > 0) {
            return (int)$message[$key];
        }
    }
    return 0;
}

function chatMessageIsMine(array $message, $userId, array $viewer)
{
    $userId = (int)$userId;
    foreach (array('sender_user_id', 'sender_id', 'user_id') as $key) {
        if (isset($message[$key]) && (int)$message[$key] > 0 && (int)$message[$key] === $userId) {
            return true;
        }
    }
    $viewerEmployeeId = isset($viewer['employee_id']) ? (int)$viewer['employee_id'] : 0;
    if ($viewerEmployeeId > 0) {
        foreach (array('employee_id', 'sender_employee_id') as $key) {
            if (isset($message[$key]) && (int)$message[$key] > 0 && (int)$message[$key] === $viewerEmployeeId) {
                return true;
            }
        }
    }
    $explicitSender = chatMessageSenderId($message);
    if ($explicitSender > 0 && $explicitSender !== $userId) {
        return false;
    }
    $senderName = strtolower(trim((string)(isset($message['sender_name']) ? $message['sender_name'] : '')));
    if ($senderName === '') {
        return false;
    }
    $names = array();
    foreach (array('display_name', 'username', 'first_name', 'last_name') as $key) {
        if (isset($viewer[$key]) && trim((string)$viewer[$key]) !== '') {
            $names[] = strtolower(trim((string)$viewer[$key]));
        }
    }
    if (isset($viewer['first_name'], $viewer['last_name'])) {
        $full = strtolower(trim((string)$viewer['first_name'] . ' ' . (string)$viewer['last_name']));
        if ($full !== '') $names[] = $full;
    }
    return in_array($senderName, $names, true);
}

function chatShapeMessage(PDO $pdo, array $room, array $message, $userId, $tz, array $viewer, $sourceTz = null)
{
    $msgText = isset($message['message']) ? (string)$message['message'] : '';
    $attPath = isset($message['attachment_path']) ? (string)$message['attachment_path'] : '';
    $attUrl = $attPath !== '' ? chatAttachmentUrl($attPath) : null;
    $attMime = isset($message['attachment_mime']) ? (string)$message['attachment_mime'] : '';
    $fileType = null;
    if ($attUrl !== null) {
        $fileType = (strpos($attMime, 'image/') === 0) ? 'image' : 'document';
    }
    $senderId = chatMessageSenderId($message);
    $totalRecipients = chatTotalRecipients($pdo, $room, $message);
    $readCount = chatReadCount($pdo, (int)$message['id'], $senderId);
    $isReadByAll = ($totalRecipients > 0 && $readCount >= $totalRecipients);
    list($createdIso, $timeLabel) = chatFormatTime(
        isset($message['created_at']) ? $message['created_at'] : null,
        $tz,
        $sourceTz
    );
    $replyToId = isset($message['reply_to_id']) && $message['reply_to_id'] !== null ? (int)$message['reply_to_id'] : null;
    return array(
        'id' => (int)$message['id'],
        'room_type' => isset($room['room_type']) ? (string)$room['room_type'] : '',
        'room_id' => (int)$room['id'],
        'sender_id' => $senderId,
        'sender_name' => isset($message['sender_name']) ? (string)$message['sender_name'] : '',
        'sender_role' => isset($message['sender_role']) ? (string)$message['sender_role'] : '',
        'receiver_id' => null,
        'message' => $msgText,
        'file_url' => $attUrl,
        'file_name' => isset($message['attachment_name']) ? $message['attachment_name'] : null,
        'file_type' => $fileType,
        'is_mine' => chatMessageIsMine($message, $userId, $viewer),
        'created_at' => isset($message['created_at']) ? $message['created_at'] : null,
        'created_at_iso' => $createdIso,
        'time_label' => $timeLabel,
        'reply_to_id' => $replyToId,
        'reply_preview' => chatReplyPreview($pdo, $replyToId, $tz),
        'is_forwarded' => !empty($message['is_forwarded']) ? 1 : 0,
        'read_count' => $readCount,
        'total_recipients' => $totalRecipients,
        'is_read_by_all' => $isReadByAll,
    );
}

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
    $actionGet = isset($_GET['action']) ? strtolower(trim((string)$_GET['action'])) : '';
    $roomId = isset($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
    try {
        chatEnsureGeneral($pdo, $companyKey);

        if ($actionGet === 'message_info') {
            $messageId = isset($_GET['message_id']) ? (int)$_GET['message_id'] : 0;
            if ($messageId <= 0) Json::error('message_id wajib diisi', 422);
            $stmt = $pdo->prepare('SELECT m.*, r.room_type, r.company_id AS room_company_id, r.user_one_id, r.user_two_id
                                   FROM chat_messages m JOIN chat_rooms r ON r.id = m.room_id
                                   WHERE m.id = ? AND r.company_id = ? LIMIT 1');
            $stmt->execute(array($messageId, $companyKey));
            $msg = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$msg) Json::error('Pesan tidak ditemukan', 404);
            $room = array('id' => (int)$msg['room_id'], 'room_type' => $msg['room_type'], 'company_id' => (int)$msg['room_company_id'], 'user_one_id' => $msg['user_one_id'], 'user_two_id' => $msg['user_two_id']);
            if (!chatCanAccess($pdo, $room, $companyKey, $userId)) Json::error('Akses ditolak', 403);
            $totalRecipients = chatTotalRecipients($pdo, $room, $msg);
            $readCount = chatReadCount($pdo, $messageId, (int)$msg['sender_user_id']);
            $readers = array();
            try {
                $rs = $pdo->prepare(
                    'SELECT rr.user_id, rr.read_at, u.role, COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), u.username) AS name, e.photo AS avatar_url
                     FROM room_chat_reads rr
                     JOIN users u ON u.id = rr.user_id
                     LEFT JOIN employees e ON e.id = u.employee_id
                     WHERE rr.message_id = ? AND rr.user_id <> ?
                     ORDER BY rr.read_at ASC'
                );
                $rs->execute(array($messageId, (int)$msg['sender_user_id']));
                foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $rr) {
                    list($rIso, $rLabel) = chatFormatTime($rr['read_at'], $accountTimezone, $storedTimezone);
                    $readers[] = array(
                        'user_id' => (int)$rr['user_id'],
                        'name' => (string)$rr['name'],
                        'role' => isset($rr['role']) ? $rr['role'] : null,
                        'jabatan' => isset($rr['role']) ? $rr['role'] : null,
                        'avatar_url' => isset($rr['avatar_url']) ? $rr['avatar_url'] : null,
                        'read_at_iso' => $rIso,
                        'read_time_label' => $rLabel,
                    );
                }
            } catch (Exception $e) {
            }
            Json::ok('OK', array(
                'data' => array(
                    'message_id' => $messageId,
                    'read_count' => $readCount,
                    'total_recipients' => $totalRecipients,
                    'is_read_by_all' => ($totalRecipients > 0 && $readCount >= $totalRecipients),
                    'readers' => $readers,
                )
            ));
        }

        if ($roomId > 0) {
            $room = chatFindRoom($pdo, $companyKey, $roomId);
            if (!$room || !chatCanAccess($pdo, $room, $companyKey, $userId)) {
                Json::error('Room chat tidak ditemukan', 404);
            }
            chatMarkRoomRead($pdo, $roomId, $userId, $accountTimezone, $storedTimezone);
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
                $outMsgs[] = chatShapeMessage($pdo, $room, $message, $userId, $accountTimezone, $user, $storedTimezone);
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
            list($lastIso, $lastLabel) = chatFormatTime(
                isset($room['last_message_at']) ? $room['last_message_at'] : null,
                $accountTimezone,
                $storedTimezone
            );
            $room['last_message_at_iso'] = $lastIso;
            $room['last_message_time_label'] = $lastLabel;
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
                'last_message_at_iso' => null,
                'last_message_time_label' => null,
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

    if ($action === 'delete_conversation') {
        $roomId = isset($body['room_id']) ? (int)$body['room_id'] : 0;
        $targetId = 0;
        foreach (array('target_user_id', 'receiver_id', 'peer_user_id', 'user_id', 'with_user_id') as $targetKey) {
            if (isset($body[$targetKey]) && (int)$body[$targetKey] > 0) {
                $targetId = (int)$body[$targetKey];
                break;
            }
        }
        if ($roomId <= 0 && $targetId <= 0) {
            Json::error('target_user_id atau room_id wajib diisi', 422);
        }
        if ($roomId > 0) {
            $room = chatFindRoom($pdo, $companyKey, $roomId);
            if (!$room || !chatCanAccess($pdo, $room, $companyKey, $userId)) {
                Json::error('Room chat tidak ditemukan', 404);
            }
            if ((string)$room['room_type'] !== 'direct') {
                Json::error('Hanya obrolan personal yang dapat dihapus', 422);
            }
            $targetId = (int)$room['user_one_id'] === $userId
                ? (int)$room['user_two_id']
                : (int)$room['user_one_id'];
        }
        if ($targetId <= 0 || $targetId === $userId) {
            Json::error('target_user_id tidak valid', 422);
        }
        $targetStmt = $pdo->prepare(
            'SELECT u.id, COALESCE(u.company_id, e.company_id, 0) AS company_id
             FROM users u LEFT JOIN employees e ON e.id = u.employee_id
             WHERE u.id = ? AND u.is_active = 1 LIMIT 1'
        );
        $targetStmt->execute(array($targetId));
        $targetRow = $targetStmt->fetch(PDO::FETCH_ASSOC);
        if (!$targetRow || (int)$targetRow['company_id'] !== $companyKey) {
            Json::error('Pengguna tujuan tidak ditemukan dalam perusahaan yang sama', 404);
        }
        $one = min($userId, $targetId);
        $two = max($userId, $targetId);
        $find = $pdo->prepare(
            'SELECT id FROM chat_rooms
             WHERE company_id = ? AND room_type = "direct" AND user_one_id = ? AND user_two_id = ? ORDER BY id'
        );
        $find->execute(array($companyKey, $one, $two));
        $roomIds = array();
        foreach ($find->fetchAll(PDO::FETCH_COLUMN) as $foundRoomId) {
            $foundRoomId = (int)$foundRoomId;
            if ($roomId <= 0 || $foundRoomId === $roomId) {
                $roomIds[] = $foundRoomId;
            }
        }
        if (!$roomIds) {
            Json::ok('Obrolan personal berhasil dihapus', array('data' => array(
                'target_user_id' => $targetId, 'room_ids' => array(), 'deleted_count' => 0
            )));
        }
        $placeholders = implode(', ', array_fill(0, count($roomIds), '?'));
        $pdo->beginTransaction();
        $reads = $pdo->prepare(
            'DELETE FROM room_chat_reads WHERE message_id IN
             (SELECT id FROM chat_messages WHERE room_id IN (' . $placeholders . '))'
        );
        $reads->execute($roomIds);
        $messages = $pdo->prepare('DELETE FROM chat_messages WHERE room_id IN (' . $placeholders . ')');
        $messages->execute($roomIds);
        $deletedMessages = $messages->rowCount();
        $roomsDelete = $pdo->prepare(
            'DELETE FROM chat_rooms WHERE id IN (' . $placeholders . ') AND room_type = "direct" AND company_id = ?'
        );
        $roomsDelete->execute(array_merge($roomIds, array($companyKey)));
        $pdo->commit();
        Json::ok('Obrolan personal berhasil dihapus', array('data' => array(
            'target_user_id' => $targetId,
            'room_ids' => $roomIds,
            'deleted_count' => (int)$deletedMessages
        )));
    }

    if ($action === 'send') {
        $roomId = isset($body['room_id']) ? (int)$body['room_id'] : 0;
        $message = isset($body['message']) ? trim((string)$body['message']) : '';
        $replyToId = isset($body['reply_to_id']) && (int)$body['reply_to_id'] > 0 ? (int)$body['reply_to_id'] : null;
        $attachment = chatResolveAttachment($body);
        if ($roomId <= 0 || ($message === '' && $attachment === null)) {
            Json::error('room_id serta pesan atau lampiran wajib diisi', 422);
        }
        chatEnsureGeneral($pdo, $companyKey);
        $room = chatFindRoom($pdo, $companyKey, $roomId);
        if (!$room || !chatCanAccess($pdo, $room, $companyKey, $userId)) {
            Json::error('Room chat tidak ditemukan', 404);
        }
        if ($replyToId !== null) {
            $chk = $pdo->prepare('SELECT id FROM chat_messages WHERE id = ? AND room_id = ? LIMIT 1');
            $chk->execute(array($replyToId, $roomId));
            if (!$chk->fetch()) $replyToId = null;
        }
        $now = chatNow($accountTimezone, $storedTimezone);
        $senderEmployeeId = isset($user['employee_id']) ? (int)$user['employee_id'] : 0;
        if ($senderEmployeeId <= 0) $senderEmployeeId = null;
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO chat_messages
             (room_id, company_id, sender_user_id, sender_id, employee_id, sender_name, sender_role, message,
              attachment_name, attachment_path, attachment_mime, created_at, reply_to_id, is_forwarded)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 0)'
        );
        $stmt->execute(array(
            $roomId,
            $companyKey,
            $userId,
            $userId,
            $senderEmployeeId,
            $senderName,
            $role,
            $message !== '' ? mb_substr($message, 0, 5000) : null,
            $attachment ? $attachment['name'] : null,
            $attachment ? $attachment['path'] : null,
            $attachment ? $attachment['mime'] : null,
            $now,
            $replyToId
        ));
        $messageId = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE chat_rooms SET updated_at = ? WHERE id = ? AND company_id = ?')
            ->execute(array($now, $roomId, $companyKey));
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
            'attachment_mime' => $attachment ? $attachment['mime'] : null,
            'reply_to_id' => $replyToId,
            'is_forwarded' => 0,
            'created_at' => $now,
            'created_at_iso' => chatFormatTime($now, $accountTimezone, $storedTimezone)[0],
            'time_label' => chatFormatTime($now, $accountTimezone, $storedTimezone)[1],
            'is_mine' => true,
        )));
    }

    if ($action === 'mark_read') {
        $roomId = isset($body['room_id']) ? (int)$body['room_id'] : 0;
        if ($roomId <= 0) Json::error('room_id wajib diisi', 422);
        $room = chatFindRoom($pdo, $companyKey, $roomId);
        if (!$room || !chatCanAccess($pdo, $room, $companyKey, $userId)) Json::error('Room chat tidak ditemukan', 404);
        chatMarkRoomRead($pdo, $roomId, $userId, $accountTimezone, $storedTimezone);
        Json::ok('OK', array('data' => array('room_id' => $roomId)));
    }

    if ($action === 'delete_message') {
        $messageId = isset($body['message_id']) ? (int)$body['message_id'] : 0;
        if ($messageId <= 0) Json::error('message_id wajib diisi', 422);
        $stmt = $pdo->prepare('SELECT m.*, r.company_id AS room_company_id FROM chat_messages m JOIN chat_rooms r ON r.id = m.room_id WHERE m.id = ? AND r.company_id = ? LIMIT 1');
        $stmt->execute(array($messageId, $companyKey));
        $msg = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$msg) Json::error('Pesan tidak ditemukan', 404);
        if ((int)$msg['sender_user_id'] !== $userId) Json::error('Anda hanya dapat menghapus pesan sendiri', 403);
        $attachmentPath = isset($msg['attachment_path']) ? (string)$msg['attachment_path'] : '';
        $pdo->beginTransaction();
        $pdo->prepare('DELETE FROM room_chat_reads WHERE message_id = ?')->execute(array($messageId));
        $pdo->prepare('DELETE FROM chat_messages WHERE id = ? AND sender_user_id = ?')->execute(array($messageId, $userId));
        $pdo->commit();
        if ($attachmentPath !== '' && strpos($attachmentPath, 'data:') !== 0) {
            try {
                $chk = $pdo->prepare('SELECT COUNT(*) FROM chat_messages WHERE attachment_path = ?');
                $chk->execute(array($attachmentPath));
                if ((int)$chk->fetchColumn() === 0) {
                    $abs = __DIR__ . '/../../' . ltrim(str_replace('\\', '/', $attachmentPath), '/');
                    if (is_file($abs)) @unlink($abs);
                }
            } catch (Exception $e) {
            }
        }
        Json::ok('Pesan dihapus', array('data' => array('message_id' => $messageId)));
    }

    if ($action === 'forward_message') {
        $messageId = isset($body['message_id']) ? (int)$body['message_id'] : 0;
        $targetsRaw = isset($body['targets']) ? $body['targets'] : array();
        if (is_string($targetsRaw)) {
            $decoded = json_decode($targetsRaw, true);
            $targetsRaw = is_array($decoded) ? $decoded : array();
        }
        if ($messageId <= 0 || !is_array($targetsRaw) || count($targetsRaw) === 0) {
            Json::error('message_id dan targets wajib diisi', 422);
        }
        $stmt = $pdo->prepare('SELECT m.*, r.company_id AS room_company_id FROM chat_messages m JOIN chat_rooms r ON r.id = m.room_id WHERE m.id = ? AND r.company_id = ? LIMIT 1');
        $stmt->execute(array($messageId, $companyKey));
        $src = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$src) Json::error('Pesan sumber tidak ditemukan', 404);
        $srcRoom = chatFindRoom($pdo, $companyKey, (int)$src['room_id']);
        if (!$srcRoom || !chatCanAccess($pdo, $srcRoom, $companyKey, $userId)) Json::error('Akses pesan sumber ditolak', 403);
        $now = chatNow($accountTimezone, $storedTimezone);
        $forwardEmployeeId = isset($user['employee_id']) ? (int)$user['employee_id'] : 0;
        if ($forwardEmployeeId <= 0) $forwardEmployeeId = null;
        $createdIds = array();
        foreach ($targetsRaw as $t) {
            $targetRoomId = 0;
            $isGroupTarget = ($t === 'group' || (is_array($t) && isset($t['room_type']) && $t['room_type'] === 'group') || (is_array($t) && isset($t['group']) && $t['group']));
            if ($isGroupTarget) {
                $targetRoomId = chatEnsureGeneral($pdo, $companyKey);
            } else {
                $receiverId = (int)(is_array($t) ? (isset($t['receiver_id']) ? $t['receiver_id'] : (isset($t['user_id']) ? $t['user_id'] : 0)) : $t);
                if ($receiverId <= 0 || $receiverId === $userId) continue;
                $ts = $pdo->prepare('SELECT u.id, COALESCE(u.company_id, e.company_id, 0) AS company_id FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ? AND u.is_active = 1 LIMIT 1');
                $ts->execute(array($receiverId));
                $tu = $ts->fetch(PDO::FETCH_ASSOC);
                if (!$tu || (int)$tu['company_id'] !== $companyKey) continue;
                $one = min($userId, $receiverId); $two = max($userId, $receiverId);
                $find = $pdo->prepare('SELECT id FROM chat_rooms WHERE company_id = ? AND room_type = "direct" AND user_one_id = ? AND user_two_id = ? LIMIT 1');
                $find->execute(array($companyKey, $one, $two));
                $targetRoomId = (int)$find->fetchColumn();
                if ($targetRoomId <= 0) {
                    $pdo->prepare('INSERT INTO chat_rooms (company_id, room_type, room_name, user_one_id, user_two_id, created_at, updated_at) VALUES (?, "direct", "Direct", ?, ?, ?, ?)')
                        ->execute(array($companyKey, $one, $two, $now, $now));
                    $targetRoomId = (int)$pdo->lastInsertId();
                }
            }
            if ($targetRoomId <= 0) continue;
            $targetRoom = chatFindRoom($pdo, $companyKey, $targetRoomId);
            if (!$targetRoom || !chatCanAccess($pdo, $targetRoom, $companyKey, $userId)) continue;
            $ins = $pdo->prepare('INSERT INTO chat_messages (room_id, company_id, sender_user_id, sender_id, employee_id, sender_name, sender_role, message, attachment_name, attachment_path, attachment_mime, created_at, reply_to_id, is_forwarded) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NULL, 1)');
            $ins->execute(array($targetRoomId, $companyKey, $userId, $userId, $forwardEmployeeId, $senderName, $role, $src['message'], $src['attachment_name'], $src['attachment_path'], $src['attachment_mime'], $now));
            $createdIds[] = (int)$pdo->lastInsertId();
            $pdo->prepare('UPDATE chat_rooms SET updated_at = ? WHERE id = ? AND company_id = ?')->execute(array($now, $targetRoomId, $companyKey));
        }
        Json::ok('Pesan diteruskan', array('data' => array('forwarded_count' => count($createdIds), 'message_ids' => $createdIds)));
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
