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

function chatRoomFields()
{
    return 'r.id, r.company_id, r.room_type, r.room_name, r.user_one_id, r.user_two_id,
            r.created_at, r.updated_at,
            (SELECT m.message FROM chat_messages m WHERE m.room_id = r.id ORDER BY m.id DESC LIMIT 1) AS last_message,
            (SELECT m.created_at FROM chat_messages m WHERE m.room_id = r.id ORDER BY m.id DESC LIMIT 1) AS last_message_at';
}

function chatCanAccess(array $room, $companyKey, $userId)
{
    return (int)$room['company_id'] === (int)$companyKey
        && ($room['room_type'] === 'company_general'
            || (int)$room['user_one_id'] === (int)$userId
            || (int)$room['user_two_id'] === (int)$userId);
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

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $roomId = isset($_GET['room_id']) ? (int)$_GET['room_id'] : 0;
    try {
        chatEnsureGeneral($pdo, $companyKey);
        if ($roomId > 0) {
            $room = chatFindRoom($pdo, $companyKey, $roomId);
            if (!$room || !chatCanAccess($room, $companyKey, $userId)) {
                Json::error('Room chat tidak ditemukan', 404);
            }
            $sql = 'SELECT * FROM chat_messages WHERE room_id = ?';
            $params = array($roomId);
            $afterId = isset($_GET['after_id']) ? (int)$_GET['after_id'] : 0;
            if ($afterId > 0) {
                $sql .= ' AND id > ?';
                $params[] = $afterId;
            }
            $sql .= ' ORDER BY created_at ASC, id ASC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            Json::ok('OK', array(
                'data' => $stmt->fetchAll(PDO::FETCH_ASSOC),
                'room' => array(
                    'id' => (int)$room['id'],
                    'room_type' => $room['room_type'],
                    'room_name' => $room['room_name']
                )
            ));
        }

        $roomStmt = $pdo->prepare(
            'SELECT ' . chatRoomFields() . ' FROM chat_rooms r
             WHERE r.company_id = ?
               AND (r.room_type = "company_general" OR r.user_one_id = ? OR r.user_two_id = ?)
             ORDER BY r.updated_at DESC, r.id DESC'
        );
        $roomStmt->execute(array($companyKey, $userId, $userId));
        $rooms = $roomStmt->fetchAll(PDO::FETCH_ASSOC);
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
                'last_message_at' => null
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
        if ($roomId <= 0 || $message === '') {
            Json::error('room_id dan pesan wajib diisi', 422);
        }
        chatEnsureGeneral($pdo, $companyKey);
        $room = chatFindRoom($pdo, $companyKey, $roomId);
        if (!$room || !chatCanAccess($room, $companyKey, $userId)) {
            Json::error('Room chat tidak ditemukan', 404);
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO chat_messages (room_id, company_id, sender_user_id, sender_name, sender_role, message, created_at)
             VALUES (?, ?, ?, ?, ?, ?, NOW())'
        );
        $stmt->execute(array($roomId, $companyKey, $userId, $senderName, $role, mb_substr($message, 0, 5000)));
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
            'message' => $message
        )));
    }

    Json::error('Aksi tidak dikenal', 400);
} catch (PDOException $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error('Gagal memproses room chat', 500);
}
