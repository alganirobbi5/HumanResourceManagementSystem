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
require_once __DIR__ . '/../service/CompanyOptionService.php';

$user = Auth::requireApi();
$companyId = Auth::companyId();
$isHr = Auth::isHr();
$userId = (int)Auth::userId();
$employeeId = (int)($user['employee_id'] ?? 0);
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
            ticket_number VARCHAR(40) NOT NULL,
            company_id INT NULL,
            employee_id INT NULL,
            user_id INT NULL,
            request_type VARCHAR(80) NOT NULL,
            reason TEXT NOT NULL,
            pipeline_status VARCHAR(30) NOT NULL DEFAULT "submitted",
            letter_number VARCHAR(80) NULL,
            effective_date DATE NULL,
            target_employee_id INT NULL,
            handled_by_user_id INT NULL,
            handled_by_name VARCHAR(120) NULL,
            hr_attachment_name VARCHAR(255) NULL,
            hr_attachment_path VARCHAR(255) NULL,
            hr_attachment_mime VARCHAR(100) NULL,
            created_at DATETIME NULL,
            updated_at DATETIME NULL,
            KEY idx_hr_tickets_company (company_id),
            KEY idx_hr_tickets_employee (employee_id),
            KEY idx_hr_tickets_user (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS hr_ticket_messages (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            ticket_id INT NOT NULL,
            sender_user_id INT NULL,
            sender_name VARCHAR(120) NULL,
            sender_role VARCHAR(30) NULL,
            message TEXT NULL,
            attachment_name VARCHAR(255) NULL,
            attachment_path VARCHAR(255) NULL,
            attachment_mime VARCHAR(100) NULL,
            created_at DATETIME NULL,
            KEY idx_hr_ticket_messages_ticket (ticket_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (PDOException $e) {
    }
    ticketEnsureColumn($pdo, 'hr_tickets', 'ticket_number', 'VARCHAR(40) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'company_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'employee_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'user_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'request_type', 'VARCHAR(80) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'reason', 'TEXT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'pipeline_status', 'VARCHAR(30) NULL DEFAULT "submitted"');
    ticketEnsureColumn($pdo, 'hr_tickets', 'letter_number', 'VARCHAR(80) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'effective_date', 'DATE NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'target_employee_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'handled_by_user_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'handled_by_name', 'VARCHAR(120) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'hr_attachment_name', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'hr_attachment_path', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'hr_attachment_mime', 'VARCHAR(100) NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'created_at', 'DATETIME NULL');
    ticketEnsureColumn($pdo, 'hr_tickets', 'updated_at', 'DATETIME NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'ticket_id', 'INT NOT NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'sender_user_id', 'INT NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'sender_name', 'VARCHAR(120) NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'sender_role', 'VARCHAR(30) NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'message', 'TEXT NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'attachment_name', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'attachment_path', 'VARCHAR(255) NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'attachment_mime', 'VARCHAR(100) NULL');
    ticketEnsureColumn($pdo, 'hr_ticket_messages', 'created_at', 'DATETIME NULL');
}

function ticketActorName(array $user)
{
    $name = trim((string)(isset($user['display_name']) ? $user['display_name'] : ''));
    return $name !== '' ? $name : (string)$user['username'];
}

function ticketUrl($path)
{
    $path = (string)$path;
    if ($path === '' || strpos($path, 'data:') === 0) {
        return null;
    }
    return '../../' . ltrim(str_replace('\\', '/', $path), '/');
}

function ticketSelect($withMessages = false)
{
    return 'SELECT t.*, e.first_name, e.last_name, e.user_name,
                   CONCAT_WS(" ", e.first_name, e.last_name) AS employee_name,
                   u.username
            FROM hr_tickets t
            LEFT JOIN employees e ON e.id = t.employee_id
            LEFT JOIN users u ON u.id = t.user_id';
}

function ticketNotifyHr(PDO $pdo, $companyId, $title, $message, $ticketId)
{
    try {
        $sql = 'SELECT id FROM users WHERE role = "hr" AND is_active = 1';
        $params = array();
        if ($companyId !== null) {
            $sql .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $st = $pdo->prepare(
                'INSERT INTO notifications (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
                 VALUES (?, ?, ?, ?, "hr_ticket", "hr_ticket", ?)'
            );
            $st->execute(array($companyId, (int)$row['id'], $title, $message, (int)$ticketId));
        }
    } catch (Exception $e) {
    }
}

function ticketNotifyUser(PDO $pdo, $companyId, $userId, $title, $message, $ticketId)
{
    if (!$userId) {
        return;
    }
    try {
        $stmt = $pdo->prepare(
            'INSERT INTO notifications (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
             VALUES (?, ?, ?, ?, "hr_ticket", "hr_ticket", ?)'
        );
        $stmt->execute(array($companyId, (int)$userId, $title, $message, (int)$ticketId));
    } catch (Exception $e) {
    }
}

function ticketMimeMap()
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
    $original = basename((string)$original);
    $bytes = (string)$bytes;
    if ($original === '' || $bytes === '') {
        throw new InvalidArgumentException('Lampiran tidak valid', 422);
    }
    if (strlen($bytes) > 10 * 1024 * 1024) {
        throw new InvalidArgumentException('Lampiran terlalu besar (maksimal 10 MB)', 422);
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    if (!in_array($ext, array_keys(ticketMimeMap()), true)) {
        throw new InvalidArgumentException('Jenis lampiran tidak didukung', 422);
    }
    $dir = __DIR__ . '/../../uploads/tickets';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('Folder lampiran tidak tersedia', 500);
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $original);
    if ($safeName === '' || $safeName === '.' || $safeName === '..') {
        $safeName = 'attachment.' . $ext;
    }
    $storedName = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '_' . $safeName;
    $destination = $dir . DIRECTORY_SEPARATOR . $storedName;
    if (@file_put_contents($destination, $bytes) === false) {
        throw new RuntimeException('Gagal menyimpan lampiran', 500);
    }
    $mime = trim((string)$mimeHint);
    if ($mime === '' || strpos($mime, '/') === false) {
        $mime = function_exists('mime_content_type') ? (string)@mime_content_type($destination) : '';
    }
    if ($mime === '' || $mime === 'application/octet-stream') {
        $mime = ticketMimeForExtension($ext);
    }
    return array(
        'name' => $original,
        'path' => 'uploads/tickets/' . $storedName,
        'mime' => $mime
    );
}

function ticketSaveAttachment(array $file)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    $tmp = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
    if ($original === '' || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Lampiran tidak valid', 422);
    }
    if ((int)($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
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

function ticketResolveAttachment(array $body)
{
    foreach (array('attachment', 'file') as $key) {
        if (!isset($_FILES[$key]) || !is_array($_FILES[$key])) {
            continue;
        }
        $file = ticketNormalizeUpload($_FILES[$key]);
        if ((int)($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            continue;
        }
        return ticketSaveAttachment($file);
    }

    foreach (array('attachment', 'file') as $key) {
        if (!isset($body[$key]) || !is_string($body[$key]) || trim($body[$key]) === '') {
            continue;
        }
        $name = isset($body[$key . '_name']) ? trim((string)$body[$key . '_name']) : '';
        $mime = '';
        $bytes = ticketDecodeDataUrl($body[$key], $mime);
        if ($bytes === null) {
            continue;
        }
        if ($name === '') {
            $ext = ticketExtensionForMime($mime);
            $name = $ext !== '' ? 'attachment.' . $ext : 'attachment.bin';
        }
        return ticketStoreAttachmentBytes($name, $bytes, $mime);
    }

    if (isset($body['attachment_data']) && is_string($body['attachment_data']) && trim($body['attachment_data']) !== '') {
        $name = isset($body['attachment_name']) ? trim((string)$body['attachment_name']) : '';
        $mime = isset($body['attachment_mime']) ? trim((string)$body['attachment_mime']) : '';
        $bytes = ticketDecodeDataUrl($body['attachment_data'], $mime);
        if ($bytes !== null) {
            if ($name === '') {
                $ext = ticketExtensionForMime($mime);
                $name = $ext !== '' ? 'attachment.' . $ext : 'attachment.bin';
            }
            return ticketStoreAttachmentBytes($name, $bytes, $mime);
        }
    }

    return null;
}

function ticketGenerateNumber(PDO $pdo)
{
    $now = Config::companyNow();
    $prefix = 'TKT-' . $now->format('Y') . $now->format('m') . '-';
    $stmt = $pdo->prepare(
        'SELECT MAX(CAST(SUBSTRING_INDEX(ticket_number, "-", -1) AS UNSIGNED)) AS last_no
         FROM hr_tickets WHERE ticket_number LIKE ?'
    );
    $stmt->execute(array($prefix . '%'));
    $next = (int)$stmt->fetchColumn() + 1;
    return $prefix . sprintf('%03d', $next);
}

ticketEnsureSchema($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $ticketId = isset($_GET['ticket_id']) ? (int)$_GET['ticket_id']
        : (isset($_GET['id']) ? (int)$_GET['id'] : 0);

    try {
        if ($ticketId > 0) {
            $sql = ticketSelect() . ' WHERE t.id = ?';
            $params = array($ticketId);
            if ($companyId !== null) {
                $sql .= ' AND t.company_id = ?';
                $params[] = (int)$companyId;
            }
            if (!$isHr) {
                $sql .= ' AND (t.user_id = ? OR t.employee_id = ?)';
                $params[] = $userId;
                $params[] = $employeeId;
            }
            $stmt = $pdo->prepare($sql . ' LIMIT 1');
            $stmt->execute($params);
            $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ticket) {
                Json::error('Tiket tidak ditemukan', 404);
            }
            $ticket['attachment_url'] = ticketUrl($ticket['hr_attachment_path']);
            $msgStmt = $pdo->prepare(
                'SELECT id, ticket_id, sender_user_id, sender_name, sender_role, message,
                        attachment_name, attachment_path, attachment_mime, created_at
                 FROM hr_ticket_messages WHERE ticket_id = ? ORDER BY created_at ASC, id ASC'
            );
            $msgStmt->execute(array($ticketId));
            $messages = $msgStmt->fetchAll(PDO::FETCH_ASSOC);
            foreach ($messages as &$msg) {
                $msg['attachment_url'] = ticketUrl($msg['attachment_path']);
            }
            unset($msg);
            Json::ok('OK', array('data' => $ticket, 'messages' => $messages));
        }

        $sql = ticketSelect() . ' WHERE 1=1';
        $params = array();
        if ($companyId !== null) {
            $sql .= ' AND t.company_id = ?';
            $params[] = (int)$companyId;
        }
        if (!$isHr) {
            $sql .= ' AND (t.user_id = ? OR t.employee_id = ?)';
            $params[] = $userId;
            $params[] = $employeeId;
        }
        $pipeline = isset($_GET['pipeline_status']) ? trim((string)$_GET['pipeline_status']) : '';
        if (in_array($pipeline, array('submitted', 'in_progress', 'attached', 'completed'), true)) {
            $sql .= ' AND t.pipeline_status = ?';
            $params[] = $pipeline;
        }
        $search = '';
        foreach (array('search', 'nama') as $key) {
            if (isset($_GET[$key]) && trim((string)$_GET[$key]) !== '') {
                $search = trim((string)$_GET[$key]);
                break;
            }
        }
        if ($search !== '') {
            $kw = '%' . $search . '%';
            $sql .= ' AND (t.request_type LIKE ? OR t.ticket_number LIKE ? OR t.reason LIKE ?
                      OR e.first_name LIKE ? OR e.last_name LIKE ? OR e.user_name LIKE ? OR u.username LIKE ?)';
            for ($i = 0; $i < 7; $i++) {
                $params[] = $kw;
            }
        }
        $sql .= ' ORDER BY t.updated_at DESC, t.id DESC';
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        $tickets = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($tickets as &$ticket) {
            $ticket['attachment_url'] = ticketUrl($ticket['hr_attachment_path']);
        }
        unset($ticket);
        Json::ok('OK', array('data' => $tickets));
    } catch (PDOException $e) {
        Json::error('Gagal memuat tiket', 500);
    }
}

$body = Json::readRequest();
$action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';
$actorName = ticketActorName($user);
$actorRole = strtolower((string)Auth::role());

try {
    if ($action === 'update_type') {
        if (!$isHr) {
            Json::error('Hanya HR yang dapat mengubah jenis request', 403);
        }
        $ticketId = isset($body['ticket_id']) ? (int)$body['ticket_id']
            : (isset($body['id']) ? (int)$body['id'] : 0);
        $requestType = isset($body['request_type']) ? trim((string)$body['request_type'])
            : (isset($body['type']) ? trim((string)$body['type']) : '');
        if ($ticketId <= 0 || $requestType === '') {
            Json::error('ticket_id dan jenis request wajib diisi', 422);
        }
        $select = 'SELECT id, ticket_number, request_type FROM hr_tickets WHERE id = ?';
        $params = array($ticketId);
        if ($companyId !== null) {
            $select .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        $stmt = $pdo->prepare($select . ' LIMIT 1');
        $stmt->execute($params);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) {
            Json::error('Tiket tidak ditemukan', 404);
        }
        $requestType = mb_substr($requestType, 0, 80);
        $pdo->prepare(
            'UPDATE hr_tickets SET request_type = ?, updated_at = NOW() WHERE id = ?'
        )->execute(array($requestType, $ticketId));
        Json::ok('Jenis request tiket diperbarui', array('data' => array(
            'ticket_id' => $ticketId,
            'request_type' => $requestType
        )));
    }

    if ($action === 'create') {
        $requestType = isset($body['request_type']) ? trim((string)$body['request_type']) : '';
        $reason = isset($body['reason']) ? trim((string)$body['reason']) : '';
        if ($requestType === '' || $reason === '') {
            Json::error('Jenis permintaan dan alasan wajib diisi', 422);
        }
        if ($companyId !== null) {
            $resolvedType = CompanyOptionService::resolveLabel(
                CompanyOptionService::GROUP_TICKET,
                $requestType,
                $companyId,
                $pdo
            );
            if ($resolvedType === null) {
                Json::error('Jenis permintaan tidak valid', 422);
            }
            $requestType = $resolvedType;
        }
        $attachment = ticketResolveAttachment($body);
        $pipeline = isset($body['pipeline_status']) ? strtolower(trim((string)$body['pipeline_status'])) : '';
        $validPipeline = array('submitted', 'in_progress', 'attached', 'completed');
        if ($pipeline !== '' && !in_array($pipeline, $validPipeline, true)) {
            Json::error('Status pipeline tidak valid', 422);
        }
        if (!$isHr) {
            $pipeline = '';
        }
        if ($pipeline === '' && $isHr && $attachment !== null) {
            $pipeline = 'attached';
        }
        $initialPipeline = $pipeline !== '' ? $pipeline : 'submitted';

        $letterNumber = isset($body['letter_number']) ? trim((string)$body['letter_number']) : '';
        $effectiveDate = isset($body['effective_date']) ? trim((string)$body['effective_date']) : '';
        $targetEmployeeId = isset($body['target_employee_id']) ? (int)$body['target_employee_id'] : 0;

        if ($effectiveDate !== '') {
            $parsedDate = DateTime::createFromFormat('!Y-m-d', $effectiveDate);
            if (!$parsedDate || $parsedDate->format('Y-m-d') !== $effectiveDate) {
                Json::error('effective_date harus berformat Y-m-d', 422);
            }
        }
        if ($targetEmployeeId > 0) {
            $targetSql = 'SELECT id FROM employees WHERE id = ?';
            $targetParams = array($targetEmployeeId);
            if ($companyId !== null) {
                $targetSql .= ' AND company_id = ?';
                $targetParams[] = (int)$companyId;
            }
            $targetStmt = $pdo->prepare($targetSql . ' LIMIT 1');
            $targetStmt->execute($targetParams);
            if (!$targetStmt->fetch()) {
                Json::error('target_employee_id tidak ditemukan pada perusahaan ini', 422);
            }
        }

        $pdo->beginTransaction();
        $number = ticketGenerateNumber($pdo);
        $stmt = $pdo->prepare(
            'INSERT INTO hr_tickets
             (ticket_number, company_id, employee_id, user_id, request_type, reason, pipeline_status,
              letter_number, effective_date, target_employee_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())'
        );
        $stmt->execute(array(
            $number,
            $companyId,
            $employeeId,
            $userId,
            mb_substr($requestType, 0, 80),
            $reason,
            $initialPipeline,
            $letterNumber !== '' ? mb_substr($letterNumber, 0, 80) : null,
            $effectiveDate !== '' ? $effectiveDate : null,
            $targetEmployeeId > 0 ? $targetEmployeeId : null
        ));
        $ticketId = (int)$pdo->lastInsertId();
        $msg = $pdo->prepare(
            'INSERT INTO hr_ticket_messages
             (ticket_id, sender_user_id, sender_name, sender_role, message, attachment_name, attachment_path, attachment_mime, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $msg->execute(array(
            $ticketId, $userId, $actorName, $actorRole, $reason,
            $attachment ? $attachment['name'] : null,
            $attachment ? $attachment['path'] : null,
            $attachment ? $attachment['mime'] : null
        ));
        if ($isHr && $attachment !== null) {
            $update = $pdo->prepare(
                'UPDATE hr_tickets
                 SET hr_attachment_name = ?, hr_attachment_path = ?, hr_attachment_mime = ?, updated_at = NOW()
                 WHERE id = ?'
            );
            $update->execute(array($attachment['name'], $attachment['path'], $attachment['mime'], $ticketId));
        }
        ticketNotifyHr($pdo, $companyId, 'Tiket HR Baru', $actorName . ' membuka tiket ' . $number . ': ' . $requestType, $ticketId);
        $pdo->commit();
        Json::ok('Tiket berhasil dibuat', array('data' => array(
            'ticket_id' => $ticketId,
            'ticket_number' => $number,
            'pipeline_status' => $initialPipeline,
            'letter_number' => $letterNumber !== '' ? $letterNumber : null,
            'effective_date' => $effectiveDate !== '' ? $effectiveDate : null,
            'target_employee_id' => $targetEmployeeId > 0 ? $targetEmployeeId : null,
            'attachment_name' => $attachment ? $attachment['name'] : null,
            'attachment_path' => $attachment ? $attachment['path'] : null,
            'attachment_url' => $attachment ? ticketUrl($attachment['path']) : null,
            'attachment_mime' => $attachment ? $attachment['mime'] : null
        )));
    }

    if ($action === 'send_message') {
        $ticketId = isset($body['ticket_id']) ? (int)$body['ticket_id']
            : (isset($body['id']) ? (int)$body['id'] : 0);
        if ($ticketId <= 0) {
            Json::error('ticket_id wajib diisi', 422);
        }
        $select = 'SELECT * FROM hr_tickets WHERE id = ?';
        $params = array($ticketId);
        if ($companyId !== null) {
            $select .= ' AND company_id = ?';
            $params[] = (int)$companyId;
        }
        if (!$isHr) {
            $select .= ' AND (user_id = ? OR employee_id = ?)';
            $params[] = $userId;
            $params[] = $employeeId;
        }
        $stmt = $pdo->prepare($select . ' LIMIT 1');
        $stmt->execute($params);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) {
            Json::error('Tiket tidak ditemukan', 404);
        }

        $message = isset($body['message']) ? trim((string)$body['message']) : '';
        $attachment = ticketResolveAttachment($body);
        if ($message === '' && $attachment === null) {
            Json::error('Pesan atau lampiran wajib diisi', 422);
        }

        $pipeline = isset($body['pipeline_status']) ? strtolower(trim((string)$body['pipeline_status'])) : '';
        $validPipeline = array('submitted', 'in_progress', 'attached', 'completed');
        if ($pipeline !== '' && !in_array($pipeline, $validPipeline, true)) {
            Json::error('Status pipeline tidak valid', 422);
        }

        $pdo->beginTransaction();
        $updates = array('updated_at = NOW()');
        $updateParams = array();
        if ($isHr) {
            $updates[] = 'handled_by_user_id = ?';
            $updateParams[] = $userId;
            $updates[] = 'handled_by_name = ?';
            $updateParams[] = $actorName;
            if ($pipeline !== '') {
                $updates[] = 'pipeline_status = ?';
                $updateParams[] = $pipeline;
            }
            if ($attachment !== null) {
                $updates[] = 'hr_attachment_name = ?';
                $updateParams[] = $attachment['name'];
                $updates[] = 'hr_attachment_path = ?';
                $updateParams[] = $attachment['path'];
                $updates[] = 'hr_attachment_mime = ?';
                $updateParams[] = $attachment['mime'];
                if ($pipeline !== 'completed') {
                    $updates[] = 'pipeline_status = "attached"';
                }
            }
        }
        $updateParams[] = $ticketId;
        $pdo->prepare('UPDATE hr_tickets SET ' . implode(', ', $updates) . ' WHERE id = ?')->execute($updateParams);

        $msgStmt = $pdo->prepare(
            'INSERT INTO hr_ticket_messages
             (ticket_id, sender_user_id, sender_name, sender_role, message, attachment_name, attachment_path, attachment_mime, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $msgStmt->execute(array(
            $ticketId, $userId, $actorName, $actorRole,
            $message !== '' ? $message : null,
            $attachment ? $attachment['name'] : null,
            $attachment ? $attachment['path'] : null,
            $attachment ? $attachment['mime'] : null
        ));

        if ($isHr) {
            ticketNotifyUser(
                $pdo,
                $companyId,
                (int)$ticket['user_id'],
                'Tiket HR Dibalas',
                'Tiket ' . $ticket['ticket_number'] . ' memiliki balasan dari HR.',
                $ticketId
            );
        } else {
            ticketNotifyHr(
                $pdo,
                $companyId,
                'Pesan Tiket HR Baru',
                $actorName . ' mengirim pesan pada tiket ' . $ticket['ticket_number'],
                $ticketId
            );
        }
        $pdo->commit();
        Json::ok('Pesan berhasil dikirim', array('data' => array('ticket_id' => $ticketId)));
    }

    if ($action === 'update_status') {
        if (!$isHr) Json::error('Hanya HR yang dapat mengubah status tiket', 403);
        $ticketId = isset($body['ticket_id']) ? (int)$body['ticket_id']
            : (isset($body['id']) ? (int)$body['id'] : 0);
        $status = strtolower(trim((string)($body['status'] ?? $body['pipeline_status'] ?? '')));
        $valid = array('submitted', 'in_progress', 'attached', 'completed');
        if ($ticketId <= 0 || !in_array($status, $valid, true)) {
            Json::error('ticket_id dan status wajib valid', 422);
        }
        $select = 'SELECT * FROM hr_tickets WHERE id = ?';
        $params = array($ticketId);
        if ($companyId !== null) { $select .= ' AND company_id = ?'; $params[] = (int)$companyId; }
        $stmt = $pdo->prepare($select . ' LIMIT 1');
        $stmt->execute($params);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) Json::error('Tiket tidak ditemukan', 404);
        $pdo->prepare('UPDATE hr_tickets SET pipeline_status = ?, updated_at = NOW() WHERE id = ?')
            ->execute(array($status, $ticketId));
        ticketNotifyUser($pdo, $companyId, (int)$ticket['user_id'], 'Status Tiket Diperbarui',
            'Tiket ' . $ticket['ticket_number'] . ' kini berstatus ' . $status, $ticketId);
        Json::ok('Status tiket diperbarui', array('data' => array('ticket_id' => $ticketId, 'status' => $status)));
    }

    if ($action === 'attach') {
        $ticketId = isset($body['ticket_id']) ? (int)$body['ticket_id']
            : (isset($body['id']) ? (int)$body['id'] : 0);
        if ($ticketId <= 0) Json::error('ticket_id wajib diisi', 422);
        $select = 'SELECT * FROM hr_tickets WHERE id = ?';
        $params = array($ticketId);
        if ($companyId !== null) { $select .= ' AND company_id = ?'; $params[] = (int)$companyId; }
        if (!$isHr) { $select .= ' AND (user_id = ? OR employee_id = ?)'; $params[] = $userId; $params[] = $employeeId; }
        $stmt = $pdo->prepare($select . ' LIMIT 1');
        $stmt->execute($params);
        $ticket = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$ticket) Json::error('Tiket tidak ditemukan', 404);
        $attachment = ticketResolveAttachment($body);
        if ($attachment === null) Json::error('Lampiran wajib diisi', 422);
        $pdo->beginTransaction();
        $msgStmt = $pdo->prepare(
            'INSERT INTO hr_ticket_messages (ticket_id, sender_user_id, sender_name, sender_role, message, attachment_name, attachment_path, attachment_mime, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, NOW())'
        );
        $msgStmt->execute(array($ticketId, $userId, ticketActorName($user), $isHr ? 'hr' : 'employee', null,
            $attachment['name'], $attachment['path'], $attachment['mime']));
        $msgId = (int)$pdo->lastInsertId();
        $updates = array('updated_at = NOW()', 'hr_attachment_name = ?', 'hr_attachment_path = ?', 'hr_attachment_mime = ?');
        $uparams = array($attachment['name'], $attachment['path'], $attachment['mime']);
        if (($ticket['pipeline_status'] ?? '') !== 'completed') $updates[] = 'pipeline_status = "attached"';
        $uparams[] = $ticketId;
        $pdo->prepare('UPDATE hr_tickets SET ' . implode(', ', $updates) . ' WHERE id = ?')->execute($uparams);
        $pdo->commit();
        Json::ok('Lampiran berhasil diunggah', array('data' => array(
            'id' => $msgId,
            'file_name' => $attachment['name'],
            'url' => ticketUrl($attachment['path']),
            'mime' => $attachment['mime'],
        )));
    }

    Json::error('Aksi tidak dikenal', 400);
} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
} catch (PDOException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error('Gagal memproses tiket', 500);
} catch (RuntimeException $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), 500);
}
