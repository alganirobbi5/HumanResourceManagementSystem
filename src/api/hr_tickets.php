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
$isHr = Auth::isHr();
$userId = (int)Auth::userId();
$employeeId = (int)($user['employee_id'] ?? 0);
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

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
}

function ticketNotifyUser(PDO $pdo, $companyId, $userId, $title, $message, $ticketId)
{
    if (!$userId) {
        return;
    }
    $stmt = $pdo->prepare(
        'INSERT INTO notifications (company_id, recipient_user_id, title, message, type, related_entity_type, related_entity_id)
         VALUES (?, ?, ?, ?, "hr_ticket", "hr_ticket", ?)'
    );
    $stmt->execute(array($companyId, (int)$userId, $title, $message, (int)$ticketId));
}

function ticketSaveAttachment(array $file)
{
    $original = isset($file['name']) ? basename((string)$file['name']) : '';
    if ($original === '' || !is_uploaded_file(isset($file['tmp_name']) ? $file['tmp_name'] : '')) {
        throw new InvalidArgumentException('Lampiran tidak valid', 422);
    }
    if ((int)($file['error'] ?? 0) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Gagal mengunggah lampiran', 422);
    }
    if ((int)($file['size'] ?? 0) > 10 * 1024 * 1024) {
        throw new InvalidArgumentException('Lampiran terlalu besar (maksimal 10 MB)', 422);
    }
    $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $allowed = array('pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx');
    if (!in_array($ext, $allowed, true)) {
        throw new InvalidArgumentException('Jenis lampiran tidak didukung', 422);
    }
    $mime = function_exists('mime_content_type') ? (string)mime_content_type($file['tmp_name']) : '';
    if ($mime === '') {
        $mime = 'application/octet-stream';
    }
    $dir = __DIR__ . '/../../uploads/tickets';
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        throw new RuntimeException('Folder lampiran tidak tersedia', 500);
    }
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $original);
    $storedName = date('YmdHis') . '_' . bin2hex(random_bytes(4)) . '_' . $safeName;
    if (!move_uploaded_file($file['tmp_name'], $dir . DIRECTORY_SEPARATOR . $storedName)) {
        throw new RuntimeException('Gagal menyimpan lampiran', 500);
    }
    return array(
        'name' => $original,
        'path' => 'uploads/tickets/' . $storedName,
        'mime' => $mime
    );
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
            $msgStmt = $pdo->prepare('SELECT * FROM hr_ticket_messages WHERE ticket_id = ? ORDER BY created_at ASC, id ASC');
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
    if ($action === 'create') {
        $requestType = isset($body['request_type']) ? trim((string)$body['request_type']) : '';
        $reason = isset($body['reason']) ? trim((string)$body['reason']) : '';
        if ($requestType === '' || $reason === '') {
            Json::error('Jenis permintaan dan alasan wajib diisi', 422);
        }
        $pdo->beginTransaction();
        $number = ticketGenerateNumber($pdo);
        $stmt = $pdo->prepare(
            'INSERT INTO hr_tickets
             (ticket_number, company_id, employee_id, user_id, request_type, reason, pipeline_status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, "submitted", NOW(), NOW())'
        );
        $stmt->execute(array($number, $companyId, $employeeId, $userId, mb_substr($requestType, 0, 80), $reason));
        $ticketId = (int)$pdo->lastInsertId();
        $msg = $pdo->prepare(
            'INSERT INTO hr_ticket_messages (ticket_id, sender_user_id, sender_name, sender_role, message, created_at)
             VALUES (?, ?, ?, ?, ?, NOW())'
        );
        $msg->execute(array($ticketId, $userId, $actorName, $actorRole, $reason));
        ticketNotifyHr($pdo, $companyId, 'Tiket HR Baru', $actorName . ' membuka tiket ' . $number . ': ' . $requestType, $ticketId);
        $pdo->commit();
        Json::ok('Tiket berhasil dibuat', array('data' => array(
            'ticket_id' => $ticketId,
            'ticket_number' => $number,
            'pipeline_status' => 'submitted'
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
        $hasFile = !empty($_FILES['attachment']) && (int)($_FILES['attachment']['error'] ?? 0) !== UPLOAD_ERR_NO_FILE;
        if ($message === '' && !$hasFile) {
            Json::error('Pesan atau lampiran wajib diisi', 422);
        }
        $attachment = $hasFile ? ticketSaveAttachment($_FILES['attachment']) : null;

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
