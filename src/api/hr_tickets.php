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
require_once __DIR__ . '/../common/Config.php';

$user = Auth::requireApi();
$companyId = Auth::companyId();
$companyKeyValue = (int)$companyId;
$userId = (int)Auth::userId();
$employeeId = (int)(Auth::employeeId() ?? 0);
// Hanya HR/Admin yang boleh melihat seluruh tiket. Head/Atasan Divisi adalah
// pemohon, jadi hanya melihat tiket miliknya sendiri.
$isHr = Auth::isHr();
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

function ticketEnsureColumn(PDO $pdo, $table, $column, $definition)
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

function ticketEnsureSchema(PDO $pdo)
{
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS hr_tickets (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            company_id INT NULL,
            employee_id INT NULL,
            user_id INT NULL,
            admin_type VARCHAR(120) NULL,
            title VARCHAR(255) NULL,
            description TEXT NULL,
            needed_date DATE NULL,
            attachment_name VARCHAR(255) NULL,
            attachment_path VARCHAR(255) NULL,
            attachment_mime VARCHAR(100) NULL,
            status VARCHAR(20) NULL DEFAULT "pending",
            hr_reply_note TEXT NULL,
            hr_reply_file_name VARCHAR(255) NULL,
            hr_reply_file_path VARCHAR(255) NULL,
            hr_reply_file_mime VARCHAR(100) NULL,
            responded_by INT NULL,
            responded_at DATETIME NULL,
            ticket_number VARCHAR(40) NULL,
            request_type VARCHAR(80) NULL,
            reason TEXT NULL,
            pipeline_status VARCHAR(30) NULL DEFAULT "submitted",
            chat_locked TINYINT(1) NOT NULL DEFAULT 0,
            closed_at DATETIME NULL,
            closed_by INT NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY idx_hr_tickets_company (company_id),
            KEY idx_hr_tickets_employee (employee_id),
            KEY idx_hr_tickets_user (user_id),
            KEY idx_hr_tickets_status (status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }

    ticketEnsureColumn($pdo, 'hr_tickets', 'company_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'employee_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'user_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'admin_type', 'VARCHAR(120) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'title', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'description', 'TEXT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'needed_date', 'DATE NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'attachment_name', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'attachment_path', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'attachment_mime', 'VARCHAR(100) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'status', 'VARCHAR(20) NULL DEFAULT "pending"');
    ticketEnsureColumn($pdo, 'hr_tickets', 'hr_reply_note', 'TEXT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'hr_reply_file_name', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'hr_reply_file_path', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'hr_reply_file_mime', 'VARCHAR(100) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'attachments_json', 'TEXT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'reply_attachments_json', 'TEXT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'responded_by', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'responded_at', 'DATETIME NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'reply_read_at', 'DATETIME NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'reply_read_by', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'created_by', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'created_by_role', 'VARCHAR(30) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'ticket_number', 'VARCHAR(40) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'request_type', 'VARCHAR(80) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'reason', 'TEXT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'pipeline_status', 'VARCHAR(30) NULL DEFAULT "submitted"');
    ticketEnsureColumn($pdo, 'hr_tickets', 'chat_locked', 'TINYINT(1) NOT NULL DEFAULT 0');
    ticketEnsureColumn($pdo, 'hr_tickets', 'closed_at', 'DATETIME NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'closed_by', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'created_at', 'DATETIME NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'updated_at', 'DATETIME NULL');

    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS hr_ticket_messages (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            ticket_id INT NOT NULL,
            company_id INT NULL,
            sender_user_id INT NULL,
            sender_name VARCHAR(120) NULL,
            sender_role VARCHAR(30) NULL,
            message TEXT NULL,
            attachment_name VARCHAR(255) NULL,
            attachment_path VARCHAR(255) NULL,
            attachment_mime VARCHAR(100) NULL,
            created_at DATETIME NULL,
            KEY idx_ticket_messages_ticket (ticket_id, id),
            KEY idx_ticket_messages_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }
}

function ticketActorName(array $user)
{
    $name = trim((string)(isset($user['display_name']) ? $user['display_name'] : ''));
    if ($name === '') {
        $name = trim((string)(isset($user['username']) ? $user['username'] : ''));
    }
    return mb_substr($name, 0, 120);
}

function ticketBaseUrl()
{
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    $scheme = $https ? 'https' : 'http';
    $host = isset($_SERVER['HTTP_HOST']) && (string)$_SERVER['HTTP_HOST'] !== ''
        ? (string)$_SERVER['HTTP_HOST']
        : (isset($_SERVER['SERVER_NAME']) ? (string)$_SERVER['SERVER_NAME'] : '');
    $prefix = $host !== '' ? $scheme . '://' . $host : '';

    $script = isset($_SERVER['SCRIPT_NAME']) ? str_replace('\\', '/', (string)$_SERVER['SCRIPT_NAME']) : '';
    $pos = strpos($script, '/src/api/');
    if ($pos !== false) {
        return $prefix . rtrim(substr($script, 0, $pos), '/');
    }
    if ($script !== '') {
        return $prefix . rtrim(str_replace('\\', '/', dirname($script)), '/');
    }
    return $prefix;
}

function ticketFileUrl($path)
{
    $path = ltrim(str_replace('\\', '/', (string)$path), '/');
    if ($path === '' || strpos($path, 'data:') === 0) {
        return null;
    }
    $base = ticketBaseUrl();
    if ($base === '' || strpos($base, '://') === false) {
        return '../../' . $path;
    }
    return $base . '/' . $path;
}

function ticketSelect()
{
    return 'SELECT t.*,
                   TRIM(CONCAT_WS(" ", e.first_name, e.last_name)) AS full_name,
                   e.nik AS nik,
                   e.position_name AS position_name,
                   dv.name AS division_name,
                   u.username AS requester_username
            FROM hr_tickets t
            LEFT JOIN employees e ON e.id = t.employee_id
            LEFT JOIN divisions dv ON dv.id = e.division_id
            LEFT JOIN users u ON u.id = t.user_id';
}

function ticketDecodeAttachments($json)
{
    if (!is_string($json) || trim($json) === '') return array();
    $decoded = json_decode($json, true);
    if (!is_array($decoded)) return array();
    $out = array();
    foreach ($decoded as $item) {
        if (!is_array($item)) continue;
        $path = isset($item['path']) ? (string)$item['path'] : '';
        $out[] = array(
            'name' => isset($item['name']) ? (string)$item['name'] : '',
            'path' => $path,
            'mime' => isset($item['mime']) ? (string)$item['mime'] : '',
            'url' => ticketFileUrl($path),
        );
    }
    return $out;
}

function ticketPrepareRow(array $row)
{
    foreach (array('company_id', 'employee_id', 'user_id', 'responded_by', 'reply_read_by', 'created_by') as $key) {
        $row[$key] = isset($row[$key]) && $row[$key] !== null ? (int)$row[$key] : null;
    }
    $row['status'] = isset($row['status']) ? strtolower(trim((string)$row['status'])) : 'pending';
    $row['attachment_url'] = ticketFileUrl(isset($row['attachment_path']) ? $row['attachment_path'] : '');
    $row['reply_file_url'] = ticketFileUrl(isset($row['hr_reply_file_path']) ? $row['hr_reply_file_path'] : '');
    $attachments = ticketDecodeAttachments(isset($row['attachments_json']) ? $row['attachments_json'] : '');
    $replyAttachments = ticketDecodeAttachments(isset($row['reply_attachments_json']) ? $row['reply_attachments_json'] : '');
    if (empty($attachments) && !empty($row['attachment_path'])) {
        $attachments[] = array('name' => isset($row['attachment_name']) ? $row['attachment_name'] : '', 'path' => $row['attachment_path'], 'mime' => isset($row['attachment_mime']) ? $row['attachment_mime'] : '', 'url' => $row['attachment_url']);
    }
    if (empty($replyAttachments) && !empty($row['hr_reply_file_path'])) {
        $replyAttachments[] = array('name' => isset($row['hr_reply_file_name']) ? $row['hr_reply_file_name'] : '', 'path' => $row['hr_reply_file_path'], 'mime' => isset($row['hr_reply_file_mime']) ? $row['hr_reply_file_mime'] : '', 'url' => $row['reply_file_url']);
    }
    $row['attachments'] = $attachments;
    $row['reply_attachments'] = $replyAttachments;
    $row['reply_read_at'] = isset($row['reply_read_at']) && trim((string)$row['reply_read_at']) !== '' ? (string)$row['reply_read_at'] : null;
    $respondedAt = trim((string)(isset($row['responded_at']) ? $row['responded_at'] : ''));
    $replyNote = trim((string)(isset($row['hr_reply_note']) ? $row['hr_reply_note'] : ''));
    $hasReply = $respondedAt !== '' || $replyNote !== '' || !empty($replyAttachments) || trim((string)(isset($row['hr_reply_file_path']) ? $row['hr_reply_file_path'] : '')) !== ''
        || in_array($row['status'], array('approved', 'rejected', 'completed', 'locked', 'closed', 'read', 'seen', 'opened'), true);
    $createdByRole = isset($row['created_by_role']) ? strtolower(trim((string)$row['created_by_role'])) : '';
    $row['created_by_role'] = $createdByRole;
    $row['has_hr_reply'] = $hasReply || $createdByRole === 'hr';
    $row['is_reply_read'] = $row['reply_read_at'] !== null;
    $row['is_chat_locked'] = !empty($row['chat_locked']);
    $row['closed_at'] = isset($row['closed_at']) && trim((string)$row['closed_at']) !== '' ? (string)$row['closed_at'] : null;
    return $row;
}

function ticketFetchRawRow(PDO $pdo, $id, $companyKeyValue)
{
    $stmt = $pdo->prepare('SELECT * FROM hr_tickets WHERE id = ? AND company_id = ? LIMIT 1');
    $stmt->execute(array((int)$id, (int)$companyKeyValue));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : $row;
}

function ticketFetchRow(PDO $pdo, $id, $companyKeyValue)
{
    $stmt = $pdo->prepare(ticketSelect() . ' WHERE t.id = ? AND t.company_id = ? LIMIT 1');
    $stmt->execute(array((int)$id, (int)$companyKeyValue));
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    return $row === false ? null : ticketPrepareRow($row);
}

function ticketMessageShape(array $row)
{
    $path = isset($row['attachment_path']) ? trim((string)$row['attachment_path']) : '';
    $message = array(
        'id' => (int)(isset($row['id']) ? $row['id'] : 0),
        'message' => (string)(isset($row['message']) ? $row['message'] : ''),
        'sender_name' => (string)(isset($row['sender_name']) ? $row['sender_name'] : ''),
        'sender_role' => (string)(isset($row['sender_role']) ? $row['sender_role'] : ''),
        'created_at' => isset($row['created_at']) ? (string)$row['created_at'] : '',
        'attachment' => null,
    );
    if ($path !== '') {
        $name = (string)(isset($row['attachment_name']) ? $row['attachment_name'] : 'lampiran');
        $message['attachment'] = array(
            'id' => (int)(isset($row['id']) ? $row['id'] : 0),
            'file_name' => $name,
            'name' => $name,
            'url' => ticketFileUrl($path),
            'file_url' => ticketFileUrl($path),
            'path' => $path,
            'mime' => (string)(isset($row['attachment_mime']) ? $row['attachment_mime'] : ''),
            'uploaded_by_name' => $message['sender_name'],
            'created_at' => $message['created_at'],
        );
    }
    return $message;
}

function ticketMessages(PDO $pdo, $ticketId, $companyKeyValue)
{
    $stmt = $pdo->prepare('SELECT * FROM hr_ticket_messages WHERE ticket_id = ? AND company_id = ? ORDER BY id ASC');
    $stmt->execute(array((int)$ticketId, (int)$companyKeyValue));
    $messages = array();
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $messages[] = ticketMessageShape($row);
    }
    return $messages;
}

function ticketInsertNotification(PDO $pdo, $companyKeyValue, $recipientUserId, $title, $message, $ticketId)
{
    $recipientUserId = (int)$recipientUserId;
    if ($recipientUserId <= 0) {
        return;
    }
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO notifications
             (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
             VALUES (?, ?, ?, ?, "hr_ticket", "hr_ticket", ?)'
        );
        $stmt->execute(array((int)$companyKeyValue, $recipientUserId, $title, $message, (int)$ticketId));
    } catch (Exception $e) {
    }
}

function ticketNotifyHr(PDO $pdo, $companyKeyValue, $title, $message, $ticketId)
{
    try {
        $sql = 'SELECT id FROM users WHERE role = "hr" AND is_active = 1';
        $params = array();
        if ((int)$companyKeyValue > 0) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyKeyValue;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            ticketInsertNotification($pdo, $companyKeyValue, (int)$row['id'], $title, $message, $ticketId);
        }
    } catch (Exception $e) {
    }
}

function ticketNotifyRequester(PDO $pdo, $companyKeyValue, array $ticket, $title, $message)
{
    $recipientIds = array();
    $employeeId = isset($ticket['employee_id']) ? (int)$ticket['employee_id'] : 0;
    if ($employeeId > 0) {
        try {
            $stmt = $pdo->prepare('SELECT id FROM users WHERE employee_id = ? AND is_active = 1');
            $stmt->execute(array($employeeId));
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $recipientIds[] = (int)$row['id'];
            }
        } catch (PDOException $e) {
        }
    }
    $ownerUserId = isset($ticket['user_id']) ? (int)$ticket['user_id'] : 0;
    if ($ownerUserId > 0) {
        $recipientIds[] = $ownerUserId;
    }
    $seen = array();
    foreach ($recipientIds as $recipientId) {
        if ($recipientId <= 0 || isset($seen[$recipientId])) {
            continue;
        }
        $seen[$recipientId] = true;
        ticketInsertNotification($pdo, $companyKeyValue, $recipientId, $title, $message, (int)$ticket['id']);
    }
}

function ticketMimeMap()
{
    return array(
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'webp' => 'image/webp'
    );
}

function ticketMimeForExtension($ext)
{
    $map = ticketMimeMap();
    return isset($map[$ext]) ? $map[$ext] : 'application/octet-stream';
}

function ticketExtensionForMime($mime)
{
    $map = ticketMimeMap();
    $ext = array_search((string)$mime, $map, true);
    return $ext === false ? '' : (string)$ext;
}

function ticketStoreAttachmentBytes($original, $bytes, $mimeHint = '')
{
    $ext = strtolower(pathinfo((string)$original, PATHINFO_EXTENSION));
    if (!in_array($ext, array_keys(ticketMimeMap()), true)) {
        throw new InvalidArgumentException('Lampiran tiket hanya boleh foto berformat JPG, PNG, atau WEBP', 422);
    }
    require_once __DIR__ . '/../helper/UploadStorage.php';
    $stored = UploadStorage::storeBytes($original, $bytes, 'tiket_hr', $mimeHint, 10 * 1024 * 1024);
    return array('name' => $stored['name'], 'path' => $stored['path'], 'mime' => $stored['mime']);
}

function ticketSaveAttachment(array $file)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($original === '' || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Lampiran tidak valid', 422);
    }
    $err = (int)(isset($file['error']) ? $file['error'] : 0);
    if ($err !== UPLOAD_ERR_OK) {
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
        }
        throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
    }
    $bytes = @file_get_contents($tmp);
    if ($bytes === false) {
        throw new RuntimeException('Gagal membaca lampiran', 500);
    }
    return ticketStoreAttachmentBytes($original, $bytes, isset($file['type']) ? (string)$file['type'] : '');
}

function ticketDecodeDataUrl($value, &$mime)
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

function ticketNormalizeUpload(array $file)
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

function ticketResolveAttachments(array $body, array $keys, $dataKey, $nameKey, $mimeKey)
{
    $items = array();
    foreach ($keys as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = $_FILES[$key];
        if (isset($file['name']) && is_array($file['name'])) {
            $count = count($file['name']);
            for ($i = 0; $i < $count; $i++) {
                $err = (int)(isset($file['error'][$i]) ? $file['error'][$i] : UPLOAD_ERR_NO_FILE);
                if ($err === UPLOAD_ERR_NO_FILE) continue;
                if ($err !== UPLOAD_ERR_OK) {
                    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                        throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
                    }
                    throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
                }
                $items[] = ticketSaveAttachment(array(
                    'name' => $file['name'][$i],
                    'type' => isset($file['type'][$i]) ? $file['type'][$i] : '',
                    'tmp_name' => isset($file['tmp_name'][$i]) ? $file['tmp_name'][$i] : '',
                    'error' => $err,
                    'size' => isset($file['size'][$i]) ? $file['size'][$i] : 0,
                ));
            }
        } else {
            $normalized = ticketNormalizeUpload($file);
            $err = (int)(isset($normalized['error']) ? $normalized['error'] : UPLOAD_ERR_NO_FILE);
            if ($err === UPLOAD_ERR_NO_FILE) continue;
            if ($err !== UPLOAD_ERR_OK) {
                if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
                    throw new InvalidArgumentException('Ukuran file melebihi batas server', 422);
                }
                throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
            }
            $items[] = ticketSaveAttachment($normalized);
        }
    }

    foreach ($keys as $key) {
        if (!isset($body[$key])) continue;
        $vals = is_array($body[$key]) ? $body[$key] : array($body[$key]);
        foreach ($vals as $idx => $val) {
            if (!is_string($val) || trim($val) === '') continue;
            $name = '';
            if (isset($body[$nameKey])) $name = is_array($body[$nameKey]) ? (isset($body[$nameKey][$idx]) ? trim((string)$body[$nameKey][$idx]) : '') : trim((string)$body[$nameKey]);
            $mime = '';
            $bytes = ticketDecodeDataUrl($val, $mime);
            if ($bytes === null) continue;
            if ($name === '') { $ext = ticketExtensionForMime($mime); $name = $ext !== '' ? 'attachment.' . $ext : 'attachment.bin'; }
            $items[] = ticketStoreAttachmentBytes($name, $bytes, $mime);
        }
    }

    if (isset($body[$dataKey])) {
        $vals = is_array($body[$dataKey]) ? $body[$dataKey] : array($body[$dataKey]);
        foreach ($vals as $idx => $val) {
            if (!is_string($val) || trim($val) === '') continue;
            $name = '';
            if (isset($body[$nameKey])) $name = is_array($body[$nameKey]) ? (isset($body[$nameKey][$idx]) ? trim((string)$body[$nameKey][$idx]) : '') : trim((string)$body[$nameKey]);
            $mime = isset($body[$mimeKey]) ? (is_array($body[$mimeKey]) ? (isset($body[$mimeKey][$idx]) ? trim((string)$body[$mimeKey][$idx]) : '') : trim((string)$body[$mimeKey])) : '';
            $bytes = ticketDecodeDataUrl($val, $mime);
            if ($bytes === null) continue;
            if ($name === '') { $ext = ticketExtensionForMime($mime); $name = $ext !== '' ? 'attachment.' . $ext : 'attachment.bin'; }
            $items[] = ticketStoreAttachmentBytes($name, $bytes, $mime);
        }
    }

    return $items;
}

function ticketResolveAttachment(array $body, array $keys, $dataKey, $nameKey, $mimeKey)
{
    $items = ticketResolveAttachments($body, $keys, $dataKey, $nameKey, $mimeKey);
    return empty($items) ? null : $items[0];
}

function ticketGenerateNumber(PDO $pdo, $companyKeyValue)
{
    $year = Config::companyNow()->format('Y');
    $suffix = '/TKT/' . $year;
    $stmt = $pdo->prepare(
        'SELECT MAX(CAST(SUBSTRING_INDEX(ticket_number, "/", 1) AS UNSIGNED)) AS last_no
         FROM hr_tickets WHERE company_id = ? AND ticket_number LIKE ?'
    );
    $stmt->execute(array((int)$companyKeyValue, '%' . $suffix));
    $next = (int)$stmt->fetchColumn() + 1;
    return sprintf('%03d', $next) . $suffix;
}

ticketEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    try {
        $detailId = isset($_GET['ticket_id']) ? (int)$_GET['ticket_id']
            : (isset($_GET['id']) ? (int)$_GET['id'] : 0);

        $sql = ticketSelect() . ' WHERE t.company_id = ?';
        $params = array($companyKeyValue);
        if (!$isHr) {
            if ($employeeId > 0) {
                $sql .= ' AND t.employee_id = ?';
                $params[] = $employeeId;
            } else {
                $sql .= ' AND t.user_id = ?';
                $params[] = $userId;
            }
        }

        if ($detailId > 0) {
            $stmt = $pdo->prepare($sql . ' AND t.id = ? LIMIT 1');
            $stmt->execute(array_merge($params, array($detailId)));
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                Json::error('Pengajuan administrasi tidak ditemukan', 404);
            }
            $detail = ticketPrepareRow($row);
            $detail['messages'] = ticketMessages($pdo, (int)$row['id'], $companyKeyValue);
            Json::ok('OK', array('data' => $detail, 'ticket' => $detail));
        }

        $status = isset($_GET['status']) ? strtolower(trim((string)$_GET['status'])) : '';
        if (in_array($status, array('pending', 'approved', 'rejected', 'locked'), true)) {
            $sql .= ' AND t.status = ?';
            $params[] = $status;
        }

        $search = '';
        foreach (array('search', 'keyword', 'nama') as $key) {
            if (isset($_GET[$key]) && trim((string)$_GET[$key]) !== '') {
                $search = trim((string)$_GET[$key]);
                break;
            }
        }
        if ($search !== '') {
            $kw = '%' . $search . '%';
            $sql .= ' AND (t.admin_type LIKE ? OR t.title LIKE ? OR t.description LIKE ?
                       OR t.ticket_number LIKE ? OR e.first_name LIKE ? OR e.last_name LIKE ?
                       OR e.nik LIKE ? OR u.username LIKE ?)';
            for ($i = 0; $i < 8; $i++) {
                $params[] = $kw;
            }
        }

        $sql .= ' ORDER BY t.created_at DESC, t.id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $summary = array('total' => 0, 'pending' => 0, 'approved' => 0, 'rejected' => 0, 'locked' => 0);
        foreach ($rows as &$row) {
            $row = ticketPrepareRow($row);
            $summary['total']++;
            $rowStatus = isset($row['status']) ? (string)$row['status'] : '';
            if (isset($summary[$rowStatus])) {
                $summary[$rowStatus]++;
            }
        }
        unset($row);

        Json::ok('OK', array(
            'data' => $rows,
            'tickets' => $rows,
            'summary' => $summary
        ));
    } catch (PDOException $e) {
        Json::error('Gagal memuat pengajuan administrasi', 500);
    }
}

$body = Json::readRequest();
$action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';
$actorName = ticketActorName($user);

try {
    if ($action === 'create') {
        $adminType = isset($body['admin_type']) ? trim((string)$body['admin_type']) : '';
        if ($adminType === '') {
            foreach (array('type', 'jenis', 'request_type') as $key) {
                if (isset($body[$key]) && trim((string)$body[$key]) !== '') {
                    $adminType = trim((string)$body[$key]);
                    break;
                }
            }
        }
        $title = isset($body['title']) ? trim((string)$body['title']) : '';
        $description = isset($body['description']) ? trim((string)$body['description']) : '';
        if ($description === '' && isset($body['reason']) && trim((string)$body['reason']) !== '') {
            $description = trim((string)$body['reason']);
        }
        if ($adminType === '' || $title === '' || $description === '') {
            Json::error('admin_type, title, dan description wajib diisi', 422);
        }

        $neededDate = isset($body['needed_date']) ? trim((string)$body['needed_date']) : '';
        if ($neededDate !== '') {
            $parsed = DateTime::createFromFormat('!Y-m-d', $neededDate);
            if (!$parsed || $parsed->format('Y-m-d') !== $neededDate) {
                Json::error('needed_date harus berformat YYYY-MM-DD', 422);
            }
        }

        $attachments = ticketResolveAttachments(
            $body,
            array('attachments', 'attachment', 'file'),
            'attachment_data',
            'attachment_name',
            'attachment_mime'
        );
        $attachment = !empty($attachments) ? $attachments[0] : null;
        $attachmentsJson = !empty($attachments) ? json_encode($attachments, JSON_UNESCAPED_SLASHES) : null;

        $targetEmployeeId = $employeeId;
        $targetUserId = $userId;
        if ($isHr) {
            $requestedEmployeeId = isset($body['employee_id']) ? (int)$body['employee_id'] : 0;
            if ($requestedEmployeeId > 0) {
                $stmtTarget = $pdo->prepare('SELECT id, user_id FROM employees WHERE id = ? AND company_id = ? LIMIT 1');
                $stmtTarget->execute(array($requestedEmployeeId, $companyKeyValue));
                $targetEmployee = $stmtTarget->fetch(PDO::FETCH_ASSOC);
                if (!$targetEmployee) {
                    Json::error('Karyawan penerima surat tidak ditemukan', 422);
                }
                $targetEmployeeId = (int)$targetEmployee['id'];
                $targetUserId = isset($targetEmployee['user_id']) ? (int)$targetEmployee['user_id'] : 0;
            }
        }

        $pdo->beginTransaction();
        $number = ticketGenerateNumber($pdo, $companyKeyValue);
        $stmt = $pdo->prepare(
            'INSERT INTO hr_tickets
             (company_id, employee_id, user_id, admin_type, title, description, needed_date,
              attachment_name, attachment_path, attachment_mime, attachments_json, status,
              ticket_number, request_type, reason, pipeline_status, created_by, created_by_role, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, "pending", ?, ?, ?, "submitted", ?, ?, NOW(), NOW())'
        );
        $stmt->execute(array(
            $companyKeyValue,
            $targetEmployeeId > 0 ? $targetEmployeeId : null,
            $targetUserId > 0 ? $targetUserId : null,
            mb_substr($adminType, 0, 120),
            mb_substr($title, 0, 255),
            $description,
            $neededDate !== '' ? $neededDate : null,
            $attachment ? $attachment['name'] : null,
            $attachment ? $attachment['path'] : null,
            $attachment ? $attachment['mime'] : null,
            $attachmentsJson,
            $number,
            mb_substr($adminType, 0, 80),
            $description,
            $userId > 0 ? $userId : null,
            $isHr ? 'hr' : 'employee'
        ));
        $ticketId = (int)$pdo->lastInsertId();

        ticketNotifyHr(
            $pdo,
            $companyKeyValue,
            'Pengajuan Administrasi Baru',
            $actorName . ' mengajukan ' . $adminType . ': ' . $title,
            $ticketId
        );
        $pdo->commit();

        $row = ticketFetchRow($pdo, $ticketId, $companyKeyValue);
        Json::ok('Pengajuan administrasi berhasil dikirim', array(
            'data' => $row,
            'ticket' => $row,
            'id' => $ticketId,
            'ticket_number' => $number
        ));
    }

    if ($action === 'respond' || $action === 'update_status' || $action === 'reply') {
        if (!$isHr) {
            Json::error('Hanya HR yang dapat menanggapi pengajuan', 403);
        }
        $ticketId = isset($body['id']) ? (int)$body['id']
            : (isset($body['ticket_id']) ? (int)$body['ticket_id'] : 0);
        if ($ticketId <= 0) {
            Json::error('id wajib diisi', 422);
        }
        $status = isset($body['status']) ? strtolower(trim((string)$body['status'])) : '';
        if (!in_array($status, array('approved', 'rejected'), true)) {
            Json::error('status harus approved atau rejected', 422);
        }

        $replyNote = isset($body['hr_reply_note']) ? trim((string)$body['hr_reply_note']) : '';
        if ($replyNote === '' && isset($body['catatan_hr']) && trim((string)$body['catatan_hr']) !== '') {
            $replyNote = trim((string)$body['catatan_hr']);
        }

        $replyFiles = ticketResolveAttachments(
            $body,
            array('reply_files', 'reply_file', 'file'),
            'reply_file_data',
            'reply_file_name',
            'reply_file_mime'
        );
        $reply = !empty($replyFiles) ? $replyFiles[0] : null;
        $replyJson = !empty($replyFiles) ? json_encode($replyFiles, JSON_UNESCAPED_SLASHES) : null;

        $pdo->beginTransaction();
        $ticket = ticketFetchRawRow($pdo, $ticketId, $companyKeyValue);
        if (!$ticket) {
            $pdo->rollBack();
            Json::error('Pengajuan administrasi tidak ditemukan', 404);
        }
        $currentStatus = strtolower(trim((string)(isset($ticket['status']) ? $ticket['status'] : 'pending')));
        $sudahStatusSama = $currentStatus === $status && empty($ticket['chat_locked']);
        if (!$sudahStatusSama && (in_array($currentStatus, array('approved', 'rejected', 'completed', 'locked', 'closed'), true) || !empty($ticket['chat_locked']))) {
            $pdo->rollBack();
            Json::error('Pengajuan sudah diproses atau tiket sudah ditutup', 409);
        }
        if ($sudahStatusSama) {
            // Idempoten: menekan setujui ulang setelah respons pertama hilang
            // tetap dianggap berhasil, bukan gagal.
            $pdo->commit();
            try {
                $row = ticketFetchRow($pdo, $ticketId, $companyKeyValue);
            } catch (Throwable $e) {
                error_log('hr_tickets.php fetch respond ulang: ' . $e->getMessage());
                $row = array('id' => $ticketId, 'status' => $status);
            }
            Json::ok('Pengajuan sudah diproses', array('data' => $row, 'ticket' => $row));
        }

        $stmt = $pdo->prepare(
            'UPDATE hr_tickets
             SET status = ?, hr_reply_note = ?, hr_reply_file_name = ?, hr_reply_file_path = ?,
                 hr_reply_file_mime = ?, reply_attachments_json = ?, responded_by = ?, responded_at = NOW(),
                 updated_at = NOW()
             WHERE id = ? AND company_id = ?'
        );
        $stmt->execute(array(
            $status,
            $replyNote !== '' ? $replyNote : null,
            $reply ? $reply['name'] : null,
            $reply ? $reply['path'] : null,
            $reply ? $reply['mime'] : null,
            $replyJson,
            $userId > 0 ? $userId : null,
            $ticketId,
            $companyKeyValue
        ));

        $ticket['status'] = $status;
        $label = $status === 'approved' ? 'Disetujui' : 'Ditolak';
        $ticketTitle = isset($ticket['title']) ? (string)$ticket['title'] : '';
        try {
            ticketNotifyRequester(
                $pdo,
                $companyKeyValue,
                $ticket,
                'Pengajuan Administrasi ' . $label,
                'Pengajuan ' . $ticketTitle . ' ' . strtolower($label) . ' oleh ' . $actorName
            );
        } catch (Throwable $e) {
            // Notifikasi gagal tidak boleh membatalkan keputusan HR.
            error_log('hr_tickets.php notify respond: ' . $e->getMessage());
        }
        $pdo->commit();

        // Keputusan sudah tersimpan; kegagalan membaca ulang tidak boleh
        // membuat HR melihat pesan gagal.
        try {
            $row = ticketFetchRow($pdo, $ticketId, $companyKeyValue);
        } catch (Throwable $e) {
            error_log('hr_tickets.php fetch respond: ' . $e->getMessage());
            $row = array('id' => $ticketId, 'status' => $status);
        }
        Json::ok('Pengajuan administrasi berhasil ' . strtolower($label), array(
            'data' => $row,
            'ticket' => $row
        ));
    }

    if ($action === 'mark_read' || $action === 'read' || $action === 'seen') {
        $ticketId = isset($body['id']) ? (int)$body['id'] : (isset($body['ticket_id']) ? (int)$body['ticket_id'] : 0);
        if ($ticketId <= 0) {
            Json::error('id wajib diisi', 422);
        }
        $ticket = ticketFetchRawRow($pdo, $ticketId, $companyKeyValue);
        if (!$ticket) {
            Json::error('Pengajuan administrasi tidak ditemukan', 404);
        }
        $ownerEmployeeId = isset($ticket['employee_id']) ? (int)$ticket['employee_id'] : 0;
        $ownerUserId = isset($ticket['user_id']) ? (int)$ticket['user_id'] : 0;
        $isOwner = ($employeeId > 0 && $ownerEmployeeId > 0 && $ownerEmployeeId === $employeeId)
            || ($userId > 0 && $ownerUserId > 0 && $ownerUserId === $userId);
        if (!$isOwner) {
            Json::error('Hanya penerima surat yang dapat menandai sudah dibaca', 403);
        }
        $replyNote = trim((string)(isset($ticket['hr_reply_note']) ? $ticket['hr_reply_note'] : ''));
        $replyFile = trim((string)(isset($ticket['hr_reply_file_path']) ? $ticket['hr_reply_file_path'] : ''));
        $replyAttachments = ticketDecodeAttachments(isset($ticket['reply_attachments_json']) ? $ticket['reply_attachments_json'] : '');
        $respondedAt = trim((string)(isset($ticket['responded_at']) ? $ticket['responded_at'] : ''));
        $status = strtolower(trim((string)(isset($ticket['status']) ? $ticket['status'] : 'pending')));
        $createdByRole = strtolower(trim((string)(isset($ticket['created_by_role']) ? $ticket['created_by_role'] : '')));
        $hasReply = $createdByRole === 'hr'
            || $respondedAt !== ''
            || $replyNote !== ''
            || $replyFile !== ''
            || !empty($replyAttachments)
            || in_array($status, array('approved', 'rejected', 'completed', 'locked', 'closed'), true);
        if (!$hasReply) {
            Json::error('Belum ada surat/balasan HR untuk ditandai dibaca', 409);
        }

        $stmt = $pdo->prepare(
            'UPDATE hr_tickets
             SET reply_read_at = COALESCE(reply_read_at, NOW()),
                 reply_read_by = CASE WHEN reply_read_by IS NULL OR reply_read_by = 0 THEN ? ELSE reply_read_by END,
                 updated_at = NOW()
             WHERE id = ? AND company_id = ?'
        );
        $stmt->execute(array($userId > 0 ? $userId : null, $ticketId, $companyKeyValue));

        $row = ticketFetchRow($pdo, $ticketId, $companyKeyValue);
        Json::ok('Surat ditandai sudah dibaca', array('data' => $row, 'ticket' => $row));
    }

    if ($action === 'close') {
        if (!$isHr) {
            Json::error('Hanya HR yang dapat menutup tiket', 403);
        }
        $ticketId = isset($body['id']) ? (int)$body['id'] : (isset($body['ticket_id']) ? (int)$body['ticket_id'] : 0);
        if ($ticketId <= 0) Json::error('id wajib diisi', 422);
        $ticket = ticketFetchRawRow($pdo, $ticketId, $companyKeyValue);
        if (!$ticket) Json::error('Pengajuan administrasi tidak ditemukan', 404);
        if (!empty($ticket['chat_locked'])) {
            $row = ticketFetchRow($pdo, $ticketId, $companyKeyValue);
            Json::ok('Tiket sudah ditutup', array('data' => $row, 'ticket' => $row));
        }
        $currentStatus = strtolower(trim((string)($ticket['status'] ?? 'pending')));
        if (!in_array($currentStatus, array('approved', 'completed'), true)) {
            Json::error('Hanya pengajuan yang disetujui HR yang dapat ditutup', 409);
        }
        $stmt = $pdo->prepare(
            'UPDATE hr_tickets SET status = "locked", pipeline_status = "locked",
                    chat_locked = 1, closed_at = NOW(), closed_by = ?, updated_at = NOW()
             WHERE id = ? AND company_id = ?'
        );
        $stmt->execute(array($userId > 0 ? $userId : null, $ticketId, $companyKeyValue));
        try {
            ticketNotifyRequester(
                $pdo,
                $companyKeyValue,
                $ticket,
                'Tiket Administrasi Ditutup',
                'Tiket ' . (string)($ticket['ticket_number'] ?? '') . ' telah ditutup oleh ' . $actorName
            );
        } catch (Throwable $e) {
            error_log('hr_tickets.php notify close: ' . $e->getMessage());
        }
        $row = ticketFetchRow($pdo, $ticketId, $companyKeyValue);
        Json::ok('Tiket berhasil ditutup', array('data' => $row, 'ticket' => $row));
    }

    if ($action === 'send_message') {
        $ticketId = isset($body['ticket_id']) ? (int)$body['ticket_id']
            : (isset($body['id']) ? (int)$body['id'] : 0);
        if ($ticketId <= 0) Json::error('ticket_id wajib diisi', 422);
        $ticket = ticketFetchRawRow($pdo, $ticketId, $companyKeyValue);
        if (!$ticket) Json::error('Pengajuan administrasi tidak ditemukan', 404);
        $ownerEmployeeId = (int)($ticket['employee_id'] ?? 0);
        $ownerUserId = (int)($ticket['user_id'] ?? 0);
        $isOwner = ($employeeId > 0 && $ownerEmployeeId > 0 && $ownerEmployeeId === $employeeId)
            || ($userId > 0 && $ownerUserId > 0 && $ownerUserId === $userId);
        if (!$isHr && !$isOwner) Json::error('Akses ditolak', 403);
        if (!empty($ticket['chat_locked']) || in_array(strtolower(trim((string)($ticket['status'] ?? ''))), array('locked', 'closed'), true)) {
            Json::error('Tiket sudah ditutup. Chat tidak dapat digunakan lagi', 403);
        }
        $currentStatus = strtolower(trim((string)($ticket['status'] ?? '')));
        if (!in_array($currentStatus, array('approved', 'completed'), true)) {
            Json::error('Chat tersedia setelah pengajuan disetujui HR', 409);
        }
        $messageText = isset($body['message']) ? trim((string)$body['message']) : '';
        $files = ticketResolveAttachments(
            $body,
            array('attachments', 'attachment', 'file'),
            'attachment_data',
            'attachment_name',
            'attachment_mime'
        );
        if ($messageText === '' && empty($files)) {
            Json::error('Pesan atau foto wajib diisi', 422);
        }
        $file = !empty($files) ? $files[0] : null;
        $stmt = $pdo->prepare(
            'INSERT INTO hr_ticket_messages
             (ticket_id, company_id, sender_user_id, sender_name, sender_role, message,
              attachment_name, attachment_path, attachment_mime, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute(array(
            $ticketId,
            $companyKeyValue,
            $userId > 0 ? $userId : null,
            mb_substr($actorName, 0, 120),
            $isHr ? 'hr' : 'employee',
            $messageText !== '' ? $messageText : null,
            $file ? $file['name'] : null,
            $file ? $file['path'] : null,
            $file ? $file['mime'] : null
        ));
        $messageId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare('SELECT * FROM hr_ticket_messages WHERE id = ? LIMIT 1');
        $stmt->execute(array($messageId));
        $created = $stmt->fetch(PDO::FETCH_ASSOC);
        Json::ok('Pesan berhasil dikirim', array(
            'data' => ticketMessageShape($created === false ? array('id' => $messageId) : $created),
            'message' => ticketMessageShape($created === false ? array('id' => $messageId) : $created),
        ));
    }

    if ($action === 'attach') {
        $ticketId = isset($body['id']) ? (int)$body['id'] : (isset($body['ticket_id']) ? (int)$body['ticket_id'] : 0);
        if ($ticketId <= 0) Json::error('ticket_id wajib diisi', 422);
        $ticket = ticketFetchRawRow($pdo, $ticketId, $companyKeyValue);
        if (!$ticket) Json::error('Pengajuan administrasi tidak ditemukan', 404);
        if (!empty($ticket['chat_locked'])) {
            Json::error('Tiket sudah ditutup. Lampiran tidak dapat ditambahkan', 403);
        }
        $isOwner = ($employeeId > 0 && (int)($ticket['employee_id'] ?? 0) === $employeeId) || ((int)($ticket['user_id'] ?? 0) === $userId);
        if (!$isHr && !$isOwner) Json::error('Akses ditolak', 403);
        $files = ticketResolveAttachments($body, array('attachments', 'attachment', 'file'), 'attachment_data', 'attachment_name', 'attachment_mime');
        if (empty($files)) Json::error('Lampiran tidak valid', 422);
        $existing = ticketDecodeAttachments(isset($ticket['attachments_json']) ? $ticket['attachments_json'] : '');
        foreach ($files as $f) $existing[] = $f;
        $first = $existing[0];
        $stmt = $pdo->prepare('UPDATE hr_tickets SET attachment_name=?, attachment_path=?, attachment_mime=?, attachments_json=?, updated_at=NOW() WHERE id=? AND company_id=?');
        $stmt->execute(array($first['name'], $first['path'], $first['mime'], json_encode($existing, JSON_UNESCAPED_SLASHES), $ticketId, $companyKeyValue));
        $row = ticketFetchRow($pdo, $ticketId, $companyKeyValue);
        Json::ok('Lampiran berhasil ditambahkan', array('data' => $row, 'ticket' => $row));
    }

    Json::error('Aksi tidak dikenal', 400);
} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
} catch (PDOException $e) {
    // Detail database hanya dicatat di log server, jangan dikirim ke client.
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('hr_tickets.php: ' . $e->getMessage());
    Json::error('Gagal memproses pengajuan administrasi', 500);
} catch (RuntimeException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), 500);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('hr_tickets.php: ' . $e->getMessage());
    Json::error('Gagal memproses pengajuan administrasi', 500);
}
