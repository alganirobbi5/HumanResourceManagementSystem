<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, PUT, DELETE, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Requested-With, Accept, Origin, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../common/DBConnection.php';

try {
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
$GLOBALS['accountTimezone'] = $accountTimezone;
$GLOBALS['storedTimezone'] = $storedTimezone;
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
    } catch (Throwable $e) { error_log('room_chat DDL chat_rooms: ' . $e->getMessage()); }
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
            attachment_path VARCHAR(500) NULL,
            attachment_mime VARCHAR(120) NULL,
            attachment_url VARCHAR(500) NULL,
            attachment_type VARCHAR(120) NULL,
            created_at DATETIME NULL,
            KEY idx_chat_messages_room (room_id),
            KEY idx_chat_messages_company (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (Throwable $e) { error_log('room_chat DDL chat_messages: ' . $e->getMessage()); }
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS room_chat_reads (
            id INT AUTO_INCREMENT PRIMARY KEY,
            message_id INT NOT NULL,
            user_id INT NOT NULL,
            read_at DATETIME NOT NULL,
            UNIQUE KEY uq_msg_user (message_id, user_id),
            INDEX idx_msg (message_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (Throwable $e) { error_log('room_chat DDL room_chat_reads: ' . $e->getMessage()); }
    foreach (array(
        array('chat_rooms','company_id','INT NOT NULL DEFAULT 0'),
        array('chat_rooms','room_type','VARCHAR(30) NOT NULL DEFAULT "company_general"'),
        array('chat_rooms','room_name','VARCHAR(120) NULL'),
        array('chat_rooms','description','TEXT NULL'),
        array('chat_rooms','avatar_url','VARCHAR(255) NULL'),
        array('chat_rooms','user_one_id','INT NULL'),
        array('chat_rooms','user_two_id','INT NULL'),
        array('chat_rooms','created_at','DATETIME NULL'),
        array('chat_rooms','updated_at','DATETIME NULL'),
        array('chat_messages','room_id','INT NOT NULL'),
        array('chat_messages','company_id','INT NOT NULL DEFAULT 0'),
        array('chat_messages','sender_user_id','INT NULL'),
        array('chat_messages','sender_name','VARCHAR(120) NULL'),
        array('chat_messages','sender_role','VARCHAR(30) NULL'),
        array('chat_messages','message','TEXT NULL'),
        array('chat_messages','attachment_name','VARCHAR(255) NULL'),
        array('chat_messages','attachment_path','VARCHAR(500) NULL'),
        array('chat_messages','attachment_mime','VARCHAR(120) NULL'),
        array('chat_messages','attachment_url','VARCHAR(500) NULL'),
        array('chat_messages','attachment_type','VARCHAR(120) NULL'),
        array('chat_messages','created_at','DATETIME NULL'),
        array('chat_messages','reply_to_id','INT NULL'),
        array('chat_messages','is_forwarded','TINYINT(1) NOT NULL DEFAULT 0'),
        array('chat_messages','sender_id','INT NULL'),
        array('chat_messages','employee_id','INT NULL'),
    ) as $col) {
        try { chatEnsureColumn($pdo, $col[0], $col[1], $col[2]); }
        catch (Throwable $e) { error_log('room_chat DDL alter ' . $col[0] . '.' . $col[1] . ': ' . $e->getMessage()); }
    }
    chatMigrateRoomTypeColumns($pdo);
}

function chatMigrateRoomTypeColumns(PDO $pdo)
{
    try {
        $stmt = $pdo->prepare(
            'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.COLUMNS
             WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = ?'
        );
        $stmt->execute(array('room_type'));
        $tables = $stmt->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        $tables = array('chat_rooms');
    }
    if (!is_array($tables) || count($tables) === 0) {
        $tables = array('chat_rooms');
    }
    foreach ($tables as $table) {
        $table = preg_replace('/[^a-zA-Z0-9_]/', '', (string)$table);
        if ($table === '') {
            continue;
        }
        try {
            $pdo->exec("ALTER TABLE `" . $table . "` MODIFY COLUMN `room_type` VARCHAR(50) NOT NULL DEFAULT 'group'");
        } catch (Throwable $e) {
            error_log('room_chat DDL room_type ' . $table . ': ' . $e->getMessage());
        }
    }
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
    } catch (Throwable $e) { error_log('room_chat DDL chat_room_members: ' . $e->getMessage()); }
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS room_chat_groups (
            id INT AUTO_INCREMENT PRIMARY KEY,
            company_id INT NOT NULL,
            name VARCHAR(150) NOT NULL DEFAULT "Ruang Obrolan Karyawan",
            description TEXT NULL,
            avatar_url VARCHAR(255) NULL,
            created_by INT NOT NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            UNIQUE KEY uq_company_group (company_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (Throwable $e) { error_log('room_chat DDL room_chat_groups: ' . $e->getMessage()); }
    foreach (array(
        array('room_chat_groups', 'name', 'VARCHAR(150) NOT NULL DEFAULT "Ruang Obrolan Karyawan"'),
        array('room_chat_groups', 'description', 'TEXT NULL'),
        array('room_chat_groups', 'avatar_url', 'VARCHAR(255) NULL'),
        array('room_chat_groups', 'updated_at', 'TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'),
    ) as $col) {
        try { chatEnsureColumn($pdo, $col[0], $col[1], $col[2]); }
        catch (Throwable $e) { error_log('room_chat DDL alter ' . $col[0] . '.' . $col[1] . ': ' . $e->getMessage()); }
    }
    try {
        if (chatTableHasColumn($pdo, 'room_chat_groups', 'updated_at')) {
            $pdo->exec('UPDATE room_chat_groups SET updated_at = COALESCE(updated_at, created_at, NOW()) WHERE updated_at IS NULL');
        }
    } catch (Throwable $e) { error_log('room_chat DDL room_chat_groups updated_at backfill: ' . $e->getMessage()); }
    try {
        $pdo->exec('CREATE TABLE IF NOT EXISTS room_chat_group_members (
            id INT AUTO_INCREMENT PRIMARY KEY,
            group_id INT NOT NULL,
            user_id INT NOT NULL,
            status ENUM(\'active\',\'left\') NOT NULL DEFAULT \'active\',
            joined_at DATETIME NOT NULL,
            left_at DATETIME NULL,
            UNIQUE KEY uq_group_user (group_id, user_id),
            INDEX idx_group_status (group_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    } catch (Throwable $e) { error_log('room_chat DDL room_chat_group_members: ' . $e->getMessage()); }
}

function chatUsersSelectBase(PDO $pdo)
{
    $hasEmp = chatTableHasColumn($pdo, 'users', 'employee_id');
    $hasPhoto = chatTableHasColumn($pdo, 'employees', 'photo');
    $hasPos = chatTableHasColumn($pdo, 'employees', 'position_name');
    $hasDesig = chatTableHasColumn($pdo, 'employees', 'designation_id');
    $hasDesigTable = chatTableHasColumn($pdo, 'employee_designations', 'title');
    $nameExpr = $hasEmp
        ? 'COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), u.username)'
        : 'u.username';
    $avatarExpr = ($hasEmp && $hasPhoto) ? 'e.photo' : 'NULL';
    $jabatanParts = array();
    if ($hasEmp && $hasPos) $jabatanParts[] = 'NULLIF(e.position_name, "")';
    if ($hasEmp && $hasDesig && $hasDesigTable) $jabatanParts[] = 'NULLIF(dg.title, "")';
    $jabatanParts[] = 'u.role';
    $jabatanExpr = 'COALESCE(' . implode(', ', $jabatanParts) . ')';
    $join = ' FROM users u';
    if ($hasEmp) {
        $join .= ' LEFT JOIN employees e ON e.id = u.employee_id';
        if ($hasDesig && $hasDesigTable) {
            $join .= ' LEFT JOIN employee_designations dg ON dg.id = e.designation_id';
        }
    }
    return array(
        'select' => 'SELECT u.id, u.username, u.role, ' . $nameExpr . ' AS full_name, ' . $avatarExpr . ' AS avatar_url, ' . $jabatanExpr . ' AS jabatan',
        'join' => $join,
        'hasEmp' => $hasEmp,
    );
}

function chatUsersActiveWhere(PDO $pdo)
{
    $conds = array();
    if (chatTableHasColumn($pdo, 'users', 'is_active')) $conds[] = 'u.is_active = 1';
    if (chatTableHasColumn($pdo, 'employees', 'status')) $conds[] = '(e.status IS NULL OR e.status = 1)';
    return $conds ? (' WHERE ' . implode(' AND ', $conds)) : '';
}

function chatCompanyUsersQuery(PDO $pdo)
{
    $base = chatUsersSelectBase($pdo);
    $where = chatUsersActiveWhere($pdo);
    $companyExpr = '0';
    $hasUCompany = chatTableHasColumn($pdo, 'users', 'company_id');
    $hasECompany = $base['hasEmp'] && chatTableHasColumn($pdo, 'employees', 'company_id');
    if ($hasUCompany && $hasECompany) $companyExpr = 'COALESCE(u.company_id, e.company_id, 0)';
    elseif ($hasUCompany) $companyExpr = 'COALESCE(u.company_id, 0)';
    elseif ($hasECompany) $companyExpr = 'COALESCE(e.company_id, 0)';
    $companyCond = $companyExpr . ' = ?';
    if ($where === '') $where = ' WHERE ' . $companyCond;
    else $where .= ' AND ' . $companyCond;
    return $base['select'] . $base['join'] . $where;
}

function chatAllUsersQuery(PDO $pdo)
{
    $base = chatUsersSelectBase($pdo);
    return $base['select'] . $base['join'] . chatUsersActiveWhere($pdo);
}

function chatIsHrdAdminRole($role)
{
    return in_array(strtolower(trim((string)$role)), array('hr', 'hrd', 'admin', 'super_admin', 'superadmin'), true);
}

function chatFindCompanyHrdUserId(PDO $pdo, $companyId)
{
    try {
        $stmt = $pdo->prepare(chatCompanyUsersQuery($pdo) . ' AND u.role IN ("hr","hrd","admin","super_admin") ORDER BY FIELD(u.role,"hr","hrd","admin","super_admin"), u.id ASC LIMIT 1');
        $stmt->execute(array((int)$companyId));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) return (int)$row['id'];
    } catch (Exception $e) {
    }
    try {
        $stmt = $pdo->prepare(chatAllUsersQuery($pdo) . ' AND u.role IN ("hr","hrd","admin","super_admin") ORDER BY FIELD(u.role,"hr","hrd","admin","super_admin"), u.id ASC LIMIT 1');
        $stmt->execute();
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? (int)$row['id'] : 0;
    } catch (Exception $e) {
        return 0;
    }
}

function chatPublicUrl($path)
{
    if (class_exists('UploadStorage')) {
        $u = UploadStorage::normalizeAttachmentUrl($path);
        if ($u !== null) return $u;
    }
    $path = trim(str_replace('\\', '/', (string)$path));
    if ($path === '' || strpos($path, 'data:') === 0) return null;
    if (preg_match('/^https?:\/\//i', $path)) return $path;
    $path = preg_replace('#^/var/www/html/HRM/?#i', '', $path);
    $path = ltrim($path, '/');
    $pos = strpos($path, 'uploads/');
    if ($pos !== false) $path = substr($path, $pos);
    if ($path === '') return null;
    return 'https://hris.deswaintegragroup.id/HRM/' . ltrim($path, '/');
}

function chatEnsureCompanyGroup(PDO $pdo, $companyId, $currentUserId)
{
    $companyId = (int)$companyId;
    $currentUserId = (int)$currentUserId;
    $stmt = $pdo->prepare('SELECT * FROM room_chat_groups WHERE company_id = ? LIMIT 1');
    $stmt->execute(array($companyId));
    $group = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$group) {
        $creatorId = chatFindCompanyHrdUserId($pdo, $companyId);
        if ($creatorId <= 0) $creatorId = $currentUserId;
        $now = gmdate('Y-m-d H:i:s');
        $pdo->prepare('INSERT INTO room_chat_groups (company_id, name, description, avatar_url, created_by, created_at, updated_at) VALUES (?, ?, NULL, NULL, ?, ?, ?)')
            ->execute(array($companyId, 'Ruang Obrolan Karyawan', $creatorId, $now, $now));
        $groupId = (int)$pdo->lastInsertId();
        $stmt = $pdo->prepare('SELECT * FROM room_chat_groups WHERE id = ? LIMIT 1');
        $stmt->execute(array($groupId));
        $group = $stmt->fetch(PDO::FETCH_ASSOC);
    }
    if (!$group) {
        throw new RuntimeException('Gagal menyiapkan grup perusahaan', 500);
    }
    $groupId = (int)$group['id'];

    $creatorId = (int)(isset($group['created_by']) ? $group['created_by'] : 0);
    if ($creatorId <= 0) {
        $creatorId = chatFindCompanyHrdUserId($pdo, $companyId);
        if ($creatorId <= 0) $creatorId = $currentUserId;
        try {
            $pdo->prepare('UPDATE room_chat_groups SET created_by = ? WHERE id = ? AND (created_by IS NULL OR created_by = 0)')
                ->execute(array($creatorId, $groupId));
            $group['created_by'] = $creatorId;
        } catch (Throwable $e) { error_log('room_chat ensureCompanyGroup creator: ' . $e->getMessage()); }
    }

    try {
        chatAutoSeedGroupMembersIfEmpty($pdo, $groupId, $companyId);
    } catch (Throwable $e) { error_log('room_chat ensureCompanyGroup members: ' . $e->getMessage()); }
    return $group;
}

function chatGetCompanyGroup(PDO $pdo, $companyId, $currentUserId)
{
    $group = chatEnsureCompanyGroup($pdo, $companyId, $currentUserId);
    $stmt = $pdo->prepare('SELECT * FROM room_chat_groups WHERE id = ? LIMIT 1');
    $stmt->execute(array((int)$group['id']));
    $fresh = $stmt->fetch(PDO::FETCH_ASSOC);
    return $fresh ? $fresh : $group;
}

function chatAutoSeedGroupMembersIfEmpty(PDO $pdo, $groupId, $companyId)
{
    $groupId = (int)$groupId;
    $companyId = (int)$companyId;
    $countStmt = $pdo->prepare('SELECT COUNT(*) FROM room_chat_group_members WHERE group_id = ? AND status = "active"');
    $countStmt->execute(array($groupId));
    if ((int)$countStmt->fetchColumn() > 0) {
        return;
    }

    $userRows = array();
    try {
        $hasEmpTable = chatTableHasColumn($pdo, 'employees', 'user_id');
        $empCompanyCol = null;
        if (chatTableHasColumn($pdo, 'employees', 'company_id')) {
            $empCompanyCol = 'e.company_id';
        } elseif (chatTableHasColumn($pdo, 'employees', 'companyid')) {
            $empCompanyCol = 'e.companyid';
        }
        $userCompanyCol = null;
        if (chatTableHasColumn($pdo, 'users', 'company_id')) {
            $userCompanyCol = 'u.company_id';
        } elseif (chatTableHasColumn($pdo, 'users', 'companyid')) {
            $userCompanyCol = 'u.companyid';
        }

        $sql = 'SELECT u.id AS user_id, ' . ($hasEmpTable ? 'e.id AS employee_id' : 'NULL AS employee_id')
            . ' FROM users u';
        if ($hasEmpTable) {
            $sql .= ' LEFT JOIN employees e ON e.user_id = u.id';
        }
        $where = array();
        $params = array();
        if (chatTableHasColumn($pdo, 'users', 'is_active')) {
            $where[] = 'u.is_active = 1';
        }
        if ($hasEmpTable && chatTableHasColumn($pdo, 'employees', 'status')) {
            $where[] = '(e.status IS NULL OR e.status = 1)';
        }
        $filterCol = $hasEmpTable && $empCompanyCol !== null ? $empCompanyCol : $userCompanyCol;
        if ($companyId > 0 && $filterCol !== null) {
            $companySql = $sql;
            $companyWhere = $where;
            $companyWhere[] = $filterCol . ' = ?';
            $companyParams = $params;
            $companyParams[] = $companyId;
            if ($companyWhere) {
                $companySql .= ' WHERE ' . implode(' AND ', $companyWhere);
            }
            $companySql .= ' ORDER BY u.id ASC';
            $stmt = $pdo->prepare($companySql);
            $stmt->execute($companyParams);
            $userRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        }
        if (count($userRows) === 0 && ($companyId <= 0 || $filterCol === null)) {
            $fallbackSql = $sql;
            if ($where) {
                $fallbackSql .= ' WHERE ' . implode(' AND ', $where);
            }
            $fallbackSql .= ' ORDER BY u.id ASC';
            $stmt = $pdo->query($fallbackSql);
            $userRows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : array();
        }
    } catch (Throwable $e) {
        error_log('room_chat autoSeed query: ' . $e->getMessage());
        $userRows = array();
    }

    if (count($userRows) === 0 && $companyId <= 0) {
        try {
            $stmt = $pdo->query('SELECT id AS user_id, NULL AS employee_id FROM users ORDER BY id ASC');
            $userRows = $stmt ? $stmt->fetchAll(PDO::FETCH_ASSOC) : array();
        } catch (Throwable $e) {
            error_log('room_chat autoSeed final fallback: ' . $e->getMessage());
            $userRows = array();
        }
    }

    $ins = $pdo->prepare('INSERT INTO room_chat_group_members (group_id, user_id, status, joined_at, left_at)
                          VALUES (?, ?, "active", NOW(), NULL)
                          ON DUPLICATE KEY UPDATE status = "active", joined_at = NOW(), left_at = NULL');
    foreach ($userRows as $u) {
        $uid = (int)(isset($u['user_id']) ? $u['user_id'] : (isset($u['id']) ? $u['id'] : 0));
        if ($uid > 0) {
            $ins->execute(array($groupId, $uid));
        }
    }
}

function chatGroupMembership(PDO $pdo, $groupId, $userId)
{
    try {
        $stmt = $pdo->prepare('SELECT status, left_at FROM room_chat_group_members WHERE group_id = ? AND user_id = ? LIMIT 1');
        $stmt->execute(array((int)$groupId, (int)$userId));
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? $row : null;
    } catch (Exception $e) {
        return null;
    }
}

function chatUserLeftAtForRoom(PDO $pdo, array $room, $userId)
{
    if ((string)(isset($room['room_type']) ? $room['room_type'] : '') !== 'company_general') {
        return null;
    }
    $group = chatGetCompanyGroup($pdo, (int)$room['company_id'], (int)$userId);
    $membership = chatGroupMembership($pdo, (int)$group['id'], (int)$userId);
    if ($membership && $membership['status'] === 'left' && !empty($membership['left_at'])) {
        return (string)$membership['left_at'];
    }
    return null;
}

function chatGroupMembersPayload(PDO $pdo, $groupId)
{
    $base = chatUsersSelectBase($pdo);
    $stmt = $pdo->prepare(
        'SELECT m.user_id, m.status, u.role, u.username,'
        . ($base['hasEmp'] ? ' u.employee_id AS employee_id,' : ' NULL AS employee_id,')
        . ' ' . preg_replace('/^SELECT\s+u\.id,\s*u\.username,\s*u\.role,\s*/', '', $base['select'])
        . ' ' . str_replace(' FROM users u', ' FROM room_chat_group_members m JOIN users u ON u.id = m.user_id', $base['join'])
        . ' JOIN room_chat_groups g ON g.id = m.group_id'
        . ' WHERE m.group_id = ? AND COALESCE(u.company_id, g.company_id) = g.company_id'
        . ' ORDER BY full_name ASC, m.user_id ASC'
    );
    $stmt->execute(array((int)$groupId));
    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    $active = array();
    $all = array();
    foreach ($rows as $r) {
        $item = array(
            'user_id' => (int)$r['user_id'],
            'employee_id' => isset($r['employee_id']) ? (int)$r['employee_id'] : 0,
            'name' => isset($r['full_name']) ? (string)$r['full_name'] : (isset($r['username']) ? (string)$r['username'] : ''),
            'username' => isset($r['username']) ? (string)$r['username'] : '',
            'jabatan' => isset($r['jabatan']) ? (string)$r['jabatan'] : '',
            'avatar_url' => !empty($r['avatar_url']) ? chatPublicUrl($r['avatar_url']) : null,
            'status' => (string)$r['status'],
        );
        $all[] = $item;
        if ($r['status'] === 'active') {
            $active[] = $item;
        }
    }
    return array('active' => $active, 'all' => $all);
}

function chatAvailableGroupUsers(PDO $pdo, $companyId, $groupId)
{
    $sql = chatCompanyUsersQuery($pdo) . ' AND NOT EXISTS (
            SELECT 1 FROM room_chat_group_members gm
            WHERE gm.group_id = ? AND gm.user_id = u.id AND gm.status = "active"
        ) ORDER BY full_name ASC, u.id ASC';
    $rows = array();
    try {
        $stmt = $pdo->prepare($sql);
        $stmt->execute(array((int)$companyId, (int)$groupId));
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $rows = array();
    }
    if (count($rows) === 0 && (int)$companyId <= 0) {
        try {
            $fallbackSql = chatAllUsersQuery($pdo) . ' AND NOT EXISTS (
                SELECT 1 FROM room_chat_group_members gm
                WHERE gm.group_id = ? AND gm.user_id = u.id AND gm.status = "active"
            ) ORDER BY full_name ASC, u.id ASC';
            $stmt = $pdo->prepare($fallbackSql);
            $stmt->execute(array((int)$groupId));
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        } catch (Throwable $e) {
            $rows = array();
        }
    }
    $out = array();
    foreach ($rows as $r) {
        $out[] = array(
            'user_id' => (int)$r['id'],
            'name' => isset($r['full_name']) ? (string)$r['full_name'] : (isset($r['username']) ? (string)$r['username'] : ''),
            'username' => isset($r['username']) ? (string)$r['username'] : '',
            'jabatan' => isset($r['jabatan']) ? (string)$r['jabatan'] : '',
            'avatar_url' => !empty($r['avatar_url']) ? chatPublicUrl($r['avatar_url']) : null,
        );
    }
    return $out;
}

function chatGroupInfoPayload(PDO $pdo, $companyId, $currentUserId, $currentRole = '')
{
    $group = chatGetCompanyGroup($pdo, $companyId, $currentUserId);
    $groupId = (int)$group['id'];
    $membersData = chatGroupMembersPayload($pdo, $groupId);
    $activeMembers = array();
    foreach ($membersData['active'] as $m) {
        $isCreator = ((int)$m['user_id'] === (int)$group['created_by']);
        $activeMembers[] = array(
            'user_id' => (int)$m['user_id'],
            'employee_id' => isset($m['employee_id']) ? (int)$m['employee_id'] : 0,
            'name' => $m['name'],
            'username' => isset($m['username']) ? (string)$m['username'] : '',
            'jabatan' => $m['jabatan'],
            'avatar_url' => $m['avatar_url'],
            'is_creator' => $isCreator,
        );
    }
    $membership = chatGroupMembership($pdo, $groupId, $currentUserId);
    $isMember = $membership && $membership['status'] === 'active';
    $leftAt = ($membership && $membership['status'] === 'left' && !empty($membership['left_at'])) ? (string)$membership['left_at'] : null;
    $leftAtIso = null;
    if ($leftAt !== null) {
        list($leftAtIso,) = chatFormatTime($leftAt, $GLOBALS['accountTimezone'], $GLOBALS['storedTimezone']);
    }
    $isActualCreator = ((int)$group['created_by'] === (int)$currentUserId);
    $isHrOrAdmin = chatIsHrdAdminRole($currentRole);
    $canManage = ($isActualCreator || $isHrOrAdmin);
    $updatedAtIso = null;
    if (!empty($group['updated_at'])) {
        list($updatedAtIso,) = chatFormatTime($group['updated_at'], $GLOBALS['accountTimezone'], $GLOBALS['storedTimezone']);
    } elseif (!empty($group['created_at'])) {
        list($updatedAtIso,) = chatFormatTime($group['created_at'], $GLOBALS['accountTimezone'], $GLOBALS['storedTimezone']);
    }
    return array(
        'id' => $groupId,
        'name' => isset($group['name']) ? (string)$group['name'] : 'Ruang Obrolan Karyawan',
        'description' => isset($group['description']) && $group['description'] !== null ? (string)$group['description'] : '',
        'avatar_url' => !empty($group['avatar_url']) ? chatPublicUrl($group['avatar_url']) : null,
        'created_by' => (int)$group['created_by'],
        'is_creator' => $canManage,
        'is_actual_creator' => $isActualCreator,
        'is_hr_or_admin' => $isHrOrAdmin,
        'can_manage' => $canManage,
        'is_member' => (bool)$isMember,
        'left_at' => $leftAtIso,
        'member_count' => count($activeMembers),
        'updated_at' => $updatedAtIso,
        'members' => $activeMembers,
        'available_users' => chatAvailableGroupUsers($pdo, $companyId, $groupId),
    );
}

function chatSaveImageUpload($field, $dirRelative = 'uploads/room_chat')
{
    if (!isset($_FILES[$field]) || !is_array($_FILES[$field])) return null;
    $file = $_FILES[$field];
    $err = (int)(isset($file['error']) ? $file['error'] : UPLOAD_ERR_NO_FILE);
    if ($err === UPLOAD_ERR_NO_FILE) return null;
    if ($err !== UPLOAD_ERR_OK) throw new InvalidArgumentException('Gagal mengunggah file', 422);
    require_once __DIR__ . '/../helper/UploadStorage.php';
    $stored = UploadStorage::storeUploadedFile($file, 'room_chat', 5 * 1024 * 1024);
    return $stored ? $stored['path'] : null;
}

function chatResolveAvatarUpload(array $body = array())
{
    if (isset($body['avatar_base64']) && trim((string)$body['avatar_base64']) !== '') {
        $mime = '';
        $bytes = chatDecodeDataUrl($body['avatar_base64'], $mime);
        $info = $bytes !== null && $bytes !== '' ? @getimagesizefromstring($bytes) : false;
        $extensions = array('image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp');
        if (!$info || !isset($extensions[$info['mime']])) {
            throw new InvalidArgumentException('Foto grup harus berupa gambar JPG, PNG, atau WEBP', 422);
        }
        require_once __DIR__ . '/../helper/UploadStorage.php';
        $stored = UploadStorage::storeBytes(
            'grup.' . $extensions[$info['mime']],
            $bytes,
            'room_chat',
            $info['mime'],
            5 * 1024 * 1024
        );
        return $stored['path'];
    }
    foreach (array('avatar', 'file', 'photo') as $field) {
        $saved = chatSaveImageUpload($field);
        if ($saved !== null && $saved !== '') {
            return $saved;
        }
    }
    return null;
}

function chatExtractUrls($text)
{
    $text = (string)$text;
    if ($text === '') return array();
    preg_match_all('/(https?:\/\/[^\s]+|www\.[^\s]+)/i', $text, $m);
    $urls = array();
    foreach ((isset($m[1]) ? $m[1] : array()) as $u) {
        $u = rtrim($u, ".,);]}>\"'");
        if ($u === '') continue;
        if (stripos($u, 'www.') === 0) $u = 'http://' . $u;
        if (!in_array($u, $urls, true)) $urls[] = $u;
    }
    return $urls;
}

function chatMediaCategory($name, $mime)
{
    $ext = strtolower(pathinfo((string)$name, PATHINFO_EXTENSION));
    $mime = strtolower((string)$mime);
    $photos = array('jpg','jpeg','png','gif','webp');
    $videos = array('mp4','mov','avi','mkv','webm');
    $docs = array('pdf','doc','docx','xls','xlsx','ppt','pptx','txt','csv','zip','rar');
    if (in_array($ext, $photos, true) || strpos($mime, 'image/') === 0) return 'photos';
    if (in_array($ext, $videos, true) || strpos($mime, 'video/') === 0) return 'videos';
    if (in_array($ext, $docs, true)) return 'docs';
    return null;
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
    if ($type === 'group') {
        try {
            $stmt = $pdo->prepare('SELECT COUNT(*) FROM chat_room_members WHERE room_id = ? AND user_id <> ?');
            $stmt->execute(array((int)$room['id'], (int)(isset($msg['sender_user_id']) ? $msg['sender_user_id'] : 0)));
            return (int)$stmt->fetchColumn();
        } catch (Exception $e) {
            return 0;
        }
    }
    if ($type === 'company_general') {
        try {
            $companyId = (int)(isset($room['company_id']) ? $room['company_id'] : 0);
            $senderId = (int)(isset($msg['sender_user_id']) ? $msg['sender_user_id'] : 0);
            $group = chatEnsureCompanyGroup($pdo, $companyId, $senderId > 0 ? $senderId : 0);
            $stmt = $pdo->prepare('SELECT COUNT(DISTINCT m.user_id) FROM room_chat_group_members m JOIN room_chat_groups g ON g.id = m.group_id JOIN users u ON u.id = m.user_id WHERE m.group_id = ? AND m.status = "active" AND m.user_id <> ? AND COALESCE(u.company_id, g.company_id) = g.company_id');
            $stmt->execute(array((int)$group['id'], $senderId));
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
        'attachment_url' => $attUrl,
        'attachment_name' => isset($message['attachment_name']) ? $message['attachment_name'] : null,
        'attachment_type' => isset($message['attachment_type']) && (string)$message['attachment_type'] !== ''
            ? (string)$message['attachment_type'] : (isset($message['attachment_mime']) ? (string)$message['attachment_mime'] : null),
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
    return 'r.id, r.company_id, r.room_type, r.room_name, r.description, r.avatar_url, r.user_one_id, r.user_two_id,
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

function chatResolveExportRoom(PDO $pdo, $companyKey, $userId)
{
    $roomType = isset($_GET['room_type']) ? strtolower(trim((string)$_GET['room_type'])) : 'group';
    if ($roomType === 'direct' || $roomType === 'personal' || $roomType === 'private') {
        $targetId = 0;
        foreach (array('target_user_id', 'peer_user_id', 'user_id', 'receiver_id') as $key) {
            if (isset($_GET[$key]) && (int)$_GET[$key] > 0) {
                $targetId = (int)$_GET[$key];
                break;
            }
        }
        if ($targetId <= 0 || $targetId === $userId) {
            Json::error('target_user_id tidak valid', 422);
        }
        $targetStmt = $pdo->prepare(
            'SELECT u.id, COALESCE(u.company_id, e.company_id, 0) AS company_id
             FROM users u LEFT JOIN employees e ON e.id = u.employee_id
             WHERE u.id = ? AND u.is_active = 1 AND (e.status IS NULL OR e.status = 1) LIMIT 1'
        );
        $targetStmt->execute(array($targetId));
        $target = $targetStmt->fetch(PDO::FETCH_ASSOC);
        if (!$target || (int)$target['company_id'] !== (int)$companyKey) {
            Json::error('Pengguna tujuan tidak ditemukan dalam perusahaan yang sama', 404);
        }
        $one = min((int)$userId, $targetId);
        $two = max((int)$userId, $targetId);
        $find = $pdo->prepare(
            'SELECT * FROM chat_rooms
             WHERE company_id = ? AND room_type = "direct" AND user_one_id = ? AND user_two_id = ?
             ORDER BY id DESC LIMIT 1'
        );
        $find->execute(array((int)$companyKey, $one, $two));
        $room = $find->fetch(PDO::FETCH_ASSOC);
        if (!$room) {
            Json::error('Obrolan personal tidak ditemukan', 404);
        }
        return $room;
    }
    return chatFindRoom($pdo, $companyKey, chatEnsureGeneral($pdo, $companyKey));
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
    return chatPublicUrl($path);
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
    require_once __DIR__ . '/../helper/UploadStorage.php';
    $stored = UploadStorage::storeBytes($original, $bytes, 'room_chat', $mimeHint, 50 * 1024 * 1024);
    return array(
        'name' => $stored['name'],
        'path' => $stored['path'],
        'mime' => $stored['mime']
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
    $fieldNames = array('file', 'attachment', 'media', 'photo', 'document', 'lampiran', 'dokumen', 'image', 'attachments');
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

/** Grup buatan pengguna: anggota ada di chat_room_members, bukan grup perusahaan. */
function chatIsCustomGroup($room)
{
    return is_array($room) && isset($room['room_type']) && (string)$room['room_type'] === 'group';
}

function chatCustomGroupRole(PDO $pdo, $roomId, $userId)
{
    $stmt = $pdo->prepare('SELECT role FROM chat_room_members WHERE room_id = ? AND user_id = ? LIMIT 1');
    $stmt->execute(array((int)$roomId, (int)$userId));
    $value = $stmt->fetchColumn();
    return $value === false ? null : (string)$value;
}

function chatCustomGroupPayload(PDO $pdo, array $room, $userId, $role)
{
    $roomId = (int)$room['id'];
    $base = chatUsersSelectBase($pdo);
    $stmt = $pdo->prepare(
        $base['select'] . ', u.employee_id, m.role AS member_role'
        . str_replace(' FROM users u', ' FROM chat_room_members m JOIN users u ON u.id = m.user_id', $base['join'])
        . ' WHERE m.room_id = ? ORDER BY full_name ASC, u.id ASC'
    );
    $stmt->execute(array($roomId));
    $members = array();
    $creatorId = 0;
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $isAdmin = (string)$row['member_role'] === 'admin';
        if ($isAdmin && $creatorId === 0) {
            $creatorId = (int)$row['id'];
        }
        $members[] = array(
            'user_id' => (int)$row['id'],
            'employee_id' => (int)$row['employee_id'],
            'name' => (string)$row['full_name'],
            'username' => (string)$row['username'],
            'jabatan' => (string)$row['jabatan'],
            'avatar_url' => !empty($row['avatar_url']) ? chatPublicUrl($row['avatar_url']) : null,
            'is_creator' => $isAdmin,
        );
    }
    $myRole = chatCustomGroupRole($pdo, $roomId, $userId);
    $canManage = $myRole === 'admin' || ($myRole !== null && chatIsHrdAdminRole($role));
    return array(
        'id' => $roomId,
        'room_id' => $roomId,
        'room_type' => 'group',
        'is_group' => true,
        'room_name' => (string)$room['room_name'],
        'name' => (string)$room['room_name'],
        'description' => isset($room['description']) ? (string)$room['description'] : '',
        'avatar_url' => !empty($room['avatar_url']) ? chatPublicUrl($room['avatar_url']) : null,
        'created_by' => $creatorId,
        'is_creator' => $canManage,
        'is_actual_creator' => $creatorId === (int)$userId,
        'is_hr_or_admin' => chatIsHrdAdminRole($role),
        'can_manage' => $canManage,
        'is_member' => $myRole !== null,
        'left_at' => null,
        'member_count' => count($members),
        'members' => $members,
    );
}

/** Info grup sesuai ruang yang dibuka: grup buatan sendiri atau grup perusahaan. */
function chatRoomGroupPayload(PDO $pdo, $room, $companyKey, $userId, $role)
{
    if (chatIsCustomGroup($room)) {
        return chatCustomGroupPayload($pdo, $room, $userId, $role);
    }
    $payload = chatGroupInfoPayload($pdo, $companyKey, $userId, $role);
    $payload['group_id'] = $payload['id'];
    if ($room) {
        $payload['id'] = (int)$room['id'];
        $payload['room_id'] = (int)$room['id'];
        $payload['room_type'] = (string)$room['room_type'];
    }
    $payload['is_group'] = true;
    return $payload;
}

function chatInputUserIds(array $body)
{
    $raw = array();
    foreach (array('user_ids', 'member_user_ids', 'members') as $key) {
        if (isset($body[$key])) {
            $raw = $body[$key];
            break;
        }
    }
    if (is_string($raw)) {
        $raw = json_decode($raw, true);
    }
    $ids = array();
    foreach (is_array($raw) ? $raw : array() as $item) {
        $id = (int)(is_array($item)
            ? (isset($item['user_id']) ? $item['user_id'] : (isset($item['id']) ? $item['id'] : 0))
            : $item);
        if ($id > 0 && !in_array($id, $ids, true)) {
            $ids[] = $id;
        }
    }
    return $ids;
}

/** Ubah, tambah, keluarkan, atau keluar dari grup buatan pengguna. */
function chatHandleCustomGroup(PDO $pdo, $action, array $room, array $body, $companyKey, $userId, $role)
{
    $roomId = (int)$room['id'];
    $myRole = chatCustomGroupRole($pdo, $roomId, $userId);
    if ($myRole === null) {
        Json::error('Room chat tidak ditemukan', 404);
    }
    $canManage = $myRole === 'admin' || chatIsHrdAdminRole($role);

    if ($action === 'leave_group') {
        $pdo->prepare('DELETE FROM chat_room_members WHERE room_id = ? AND user_id = ?')
            ->execute(array($roomId, (int)$userId));
        // Grup tetap punya pengelola setelah pembuatnya keluar.
        $admins = $pdo->prepare('SELECT COUNT(*) FROM chat_room_members WHERE room_id = ? AND role = "admin"');
        $admins->execute(array($roomId));
        if ((int)$admins->fetchColumn() === 0) {
            $pdo->prepare('UPDATE chat_room_members SET role = "admin" WHERE room_id = ? ORDER BY id LIMIT 1')
                ->execute(array($roomId));
        }
        Json::ok('Anda telah keluar dari grup', array('data' => array('room_id' => $roomId, 'is_member' => false)));
    }

    $message = 'Info grup diperbarui';
    if ($action === 'update_group_info') {
        $sets = array();
        $params = array();
        $avatarPath = chatResolveAvatarUpload($body);
        if (array_key_exists('name', $body) || $avatarPath !== null) {
            if (!$canManage) {
                Json::error('Hanya pembuat grup atau HR/Admin yang dapat mengubah nama atau foto grup', 403);
            }
        }
        if (array_key_exists('name', $body)) {
            $name = trim((string)$body['name']);
            if ($name === '') {
                Json::error('Nama grup wajib diisi', 422);
            }
            $sets[] = 'room_name = ?';
            $params[] = mb_substr($name, 0, 120);
        }
        if (array_key_exists('description', $body)) {
            $sets[] = 'description = ?';
            $params[] = trim((string)$body['description']);
        }
        if ($avatarPath !== null) {
            $sets[] = 'avatar_url = ?';
            $params[] = $avatarPath;
        }
        if ($sets) {
            $params[] = $roomId;
            $pdo->prepare('UPDATE chat_rooms SET ' . implode(', ', $sets) . ' WHERE id = ?')->execute($params);
        }
    } elseif ($action === 'add_group_members') {
        if (!$canManage) {
            Json::error('Hanya pembuat grup atau HR/Admin yang dapat menambahkan anggota', 403);
        }
        $valid = $pdo->prepare(chatCompanyUsersQuery($pdo) . ' AND u.id = ? LIMIT 1');
        $insert = $pdo->prepare('INSERT IGNORE INTO chat_room_members (room_id, user_id, role, created_at) VALUES (?, ?, "member", NOW())');
        foreach (chatInputUserIds($body) as $uid) {
            $valid->execute(array($companyKey, $uid));
            if ($valid->fetch(PDO::FETCH_ASSOC)) {
                $insert->execute(array($roomId, $uid));
            }
        }
        $message = 'Anggota grup diperbarui';
    } elseif ($action === 'remove_group_member') {
        if (!$canManage) {
            Json::error('Hanya pembuat grup atau HR/Admin yang dapat mengeluarkan anggota', 403);
        }
        $target = isset($body['user_id']) ? (int)$body['user_id'] : 0;
        if ($target <= 0) {
            Json::error('user_id wajib diisi', 422);
        }
        $targetRole = chatCustomGroupRole($pdo, $roomId, $target);
        if ($targetRole === null) {
            Json::error('Anggota tidak ditemukan di grup', 404);
        }
        if ($target === (int)$userId || $targetRole === 'admin') {
            Json::error('Pembuat grup tidak dapat dikeluarkan', 400);
        }
        $pdo->prepare('DELETE FROM chat_room_members WHERE room_id = ? AND user_id = ?')
            ->execute(array($roomId, $target));
        $message = 'Anggota dikeluarkan dari grup';
    }
    $fresh = chatFindRoom($pdo, $companyKey, $roomId);
    Json::ok($message, array('data' => chatCustomGroupPayload($pdo, $fresh, $userId, $role)));
}

chatEnsureSchema($pdo);

// Aplikasi mengirim aksi baca ini lewat POST beserta room_id.
$chatInput = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? array_merge((array)Json::readBody(), is_array($_POST) ? $_POST : array())
    : $_GET;
$chatReadAction = isset($chatInput['action']) ? strtolower(trim((string)$chatInput['action'])) : '';
if ($chatReadAction === 'group_members') {
    $chatReadAction = 'group_info';
}
$chatIsRead = $_SERVER['REQUEST_METHOD'] === 'GET'
    || in_array($chatReadAction, array('group_info', 'message_info', 'export_chat'), true);

if ($chatIsRead) {
    $actionGet = $chatReadAction;
    $roomId = isset($chatInput['room_id']) ? (int)$chatInput['room_id'] : 0;
    try {
        chatEnsureGeneral($pdo, $companyKey);
        $companyGroup = chatEnsureCompanyGroup($pdo, $companyKey, $userId);

        if ($actionGet === 'group_info' || $actionGet === 'group_detail' || $actionGet === 'detail_grup') {
            $infoRoom = chatFindRoom($pdo, $companyKey, $roomId > 0 ? $roomId : chatEnsureGeneral($pdo, $companyKey));
            if (!$infoRoom || !chatCanAccess($pdo, $infoRoom, $companyKey, $userId)) Json::error('Room chat tidak ditemukan', 404);
            if ((string)$infoRoom['room_type'] === 'direct') Json::error('Obrolan ini bukan grup', 422);
            $groupInfo = chatRoomGroupPayload($pdo, $infoRoom, $companyKey, $userId, $role);
            Json::ok('OK', array_merge($groupInfo, array('data' => $groupInfo)));
        }

        if ($actionGet === 'group_media') {
            $room = chatFindRoom($pdo, $companyKey, chatEnsureGeneral($pdo, $companyKey));
            if (!$room || !chatCanAccess($pdo, $room, $companyKey, $userId)) Json::error('Room chat tidak ditemukan', 404);
            $leftAt = chatUserLeftAtForRoom($pdo, $room, $userId);
            $sql = 'SELECT m.*, COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), m.sender_name, u.username, "User") AS sender_display
                    FROM chat_messages m
                    LEFT JOIN users u ON u.id = m.sender_user_id
                    LEFT JOIN employees e ON e.id = u.employee_id
                    WHERE m.room_id = ?';
            $params = array((int)$room['id']);
            if ($leftAt !== null) { $sql .= ' AND m.created_at <= ?'; $params[] = $leftAt; }
            $sql .= ' ORDER BY m.id ASC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $links = array(); $photos = array(); $videos = array(); $docs = array();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                list($iso, $label) = chatFormatTime(isset($m['created_at']) ? $m['created_at'] : null, $accountTimezone, $storedTimezone);
                $senderDisplay = (string)(isset($m['sender_display']) ? $m['sender_display'] : '');
                $msgText = isset($m['message']) ? (string)$m['message'] : '';
                foreach (chatExtractUrls($msgText) as $url) {
                    $links[] = array(
                        'id' => (int)$m['id'],
                        'url' => $url,
                        'message' => $msgText,
                        'sender_name' => $senderDisplay,
                        'created_at_iso' => $iso,
                        'time_label' => $label,
                    );
                }
                $attName = isset($m['attachment_name']) ? (string)$m['attachment_name'] : '';
                $attPath = isset($m['attachment_path']) ? (string)$m['attachment_path'] : '';
                $attMime = isset($m['attachment_mime']) ? (string)$m['attachment_mime'] : '';
                if ($attPath !== '' && $attName !== '') {
                    $cat = chatMediaCategory($attName, $attMime);
                    if ($cat !== null) {
                        $item = array(
                            'id' => (int)$m['id'],
                            'file_name' => $attName,
                            'file_url' => chatPublicUrl($attPath),
                            'file_mime' => $attMime,
                            'sender_name' => $senderDisplay,
                            'created_at_iso' => $iso,
                            'time_label' => $label,
                            'message' => $msgText,
                        );
                        if ($cat === 'photos') $photos[] = $item;
                        elseif ($cat === 'videos') $videos[] = $item;
                        elseif ($cat === 'docs') $docs[] = $item;
                    }
                }
            }
            Json::ok('OK', array('data' => array('links' => $links, 'photos' => $photos, 'videos' => $videos, 'docs' => $docs)));
        }

        if ($actionGet === 'export_chat') {
            $room = $roomId > 0 ? chatFindRoom($pdo, $companyKey, $roomId) : chatResolveExportRoom($pdo, $companyKey, $userId);
            if (!$room || !chatCanAccess($pdo, $room, $companyKey, $userId)) Json::error('Room chat tidak ditemukan', 404);
            $leftAt = chatUserLeftAtForRoom($pdo, $room, $userId);
            $sql = 'SELECT m.*, COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), m.sender_name, u.username, "User") AS sender_display
                    FROM chat_messages m
                    LEFT JOIN users u ON u.id = m.sender_user_id
                    LEFT JOIN employees e ON e.id = u.employee_id
                    WHERE m.room_id = ?';
            $params = array((int)$room['id']);
            if ($leftAt !== null) { $sql .= ' AND m.created_at <= ?'; $params[] = $leftAt; }
            $sql .= ' ORDER BY m.created_at ASC, m.id ASC';
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            $lines = array();
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $dt = isset($m['created_at']) ? (string)$m['created_at'] : '';
                $label = $dt;
                try {
                    $source = $storedTimezone !== '' ? $storedTimezone : 'UTC';
                    if ($dt !== '') {
                        $d = new DateTimeImmutable($dt, new DateTimeZone($source));
                        $d = $d->setTimezone(new DateTimeZone($accountTimezone));
                        $label = $d->format('d/m/Y H:i');
                    }
                } catch (Exception $e) {
                }
                $senderDisplay = trim((string)(isset($m['sender_display']) ? $m['sender_display'] : ''));
                if ($senderDisplay === '') $senderDisplay = 'User';
                $msgText = trim((string)(isset($m['message']) ? $m['message'] : ''));
                $line = '[' . $label . '] ' . $senderDisplay . ': ' . $msgText;
                $attName = isset($m['attachment_name']) ? trim((string)$m['attachment_name']) : '';
                if ($attName !== '') $line .= ($msgText !== '' ? ' ' : '') . '[Lampiran: ' . $attName . ']';
                $lines[] = $line;
            }
            $content = implode("\n", $lines);
            $roomLabel = isset($room['room_type']) && (string)$room['room_type'] === 'direct' ? 'direct' : 'group';
            $filename = 'export_chat_' . $roomLabel . '_' . date('Ymd_His') . '.txt';
            Json::out(array(
                'status' => true,
                'success' => true,
                'filename' => $filename,
                'content' => $content,
                'data' => array('filename' => $filename, 'content' => $content),
            ));
        }

        if ($actionGet === 'message_info') {
            $messageId = isset($chatInput['message_id']) ? (int)$chatInput['message_id'] : 0;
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
            $avatarColumn = chatTableHasColumn($pdo, 'users', 'avatar') ? 'u.avatar' : 'NULL';
            try {
                $rs = $pdo->prepare(
                    'SELECT rr.user_id, rr.read_at, u.role, COALESCE(NULLIF(CONCAT_WS(" ", e.first_name, e.last_name), ""), u.username) AS name, ' . $avatarColumn . ' AS avatar_url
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
                        'avatar_url' => !empty($rr['avatar_url']) ? chatPublicUrl($rr['avatar_url']) : null,
                        'read_at' => $rLabel,
                        'read_at_iso' => $rIso,
                        'read_time_label' => $rLabel,
                    );
                }
            } catch (Exception $e) {
            }
            Json::ok('OK', array(
                'data' => array(
                    'message_id' => $messageId,
                    'message' => chatShapeMessage($pdo, $room, $msg, $userId, $accountTimezone, $user, $storedTimezone),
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
            $leftAt = chatUserLeftAtForRoom($pdo, $room, $userId);
            if ($leftAt === null) {
                chatMarkRoomRead($pdo, $roomId, $userId, $accountTimezone, $storedTimezone);
            }
            $sql = 'SELECT * FROM chat_messages WHERE room_id = ?';
            $params = array($roomId);
            if ($leftAt !== null) {
                $sql .= ' AND created_at <= ?';
                $params[] = $leftAt;
            }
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
        $groupPayload = chatGroupInfoPayload($pdo, $companyKey, $userId, $role);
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
            if (chatIsCustomGroup($room)) {
                $custom = chatCustomGroupPayload($pdo, $room, $userId, $role);
                foreach (array('name', 'description', 'avatar_url', 'member_count', 'is_creator', 'created_by') as $key) {
                    $room[$key] = $custom[$key];
                }
            } elseif ((string)$room['room_type'] === 'company_general') {
                $room['room_name'] = (string)$groupPayload['name'];
                $room['name'] = (string)$groupPayload['name'];
                $room['description'] = $groupPayload['description'];
                $room['avatar_url'] = $groupPayload['avatar_url'];
                $room['member_count'] = (int)$groupPayload['member_count'];
                $room['updated_at_group'] = $groupPayload['updated_at'];
                $room['group_id'] = (int)$groupPayload['id'];
            }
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
                'room_name' => (string)$groupPayload['name'],
                'name' => (string)$groupPayload['name'],
                'description' => $groupPayload['description'],
                'avatar_url' => $groupPayload['avatar_url'],
                'member_count' => (int)$groupPayload['member_count'],
                'updated_at_group' => $groupPayload['updated_at'],
                'group_id' => (int)$groupPayload['id'],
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
             WHERE u.is_active = 1 AND (e.status IS NULL OR e.status = 1) AND COALESCE(u.company_id, e.company_id, 0) = ? AND u.id <> ?
             ORDER BY u.username, u.id'
        );
        $peerStmt->execute(array($companyKey, $userId));
        $peers = $peerStmt->fetchAll(PDO::FETCH_ASSOC);

        $payload = array(
            'company_room' => $companyRoom,
            'rooms' => is_array($rooms) ? $rooms : array(),
            'direct_rooms' => is_array($directRooms) ? $directRooms : array(),
            'peers' => is_array($peers) ? $peers : array(),
            'group' => $companyRoom,
            'direct_chats' => is_array($directRooms) ? $directRooms : array(),
            'conversations' => is_array($rooms) ? $rooms : array(),
        );
        Json::ok('OK', array(
            'data' => $payload,
            'company_room' => $payload['company_room'],
            'rooms' => $payload['rooms'],
            'direct_rooms' => $payload['direct_rooms'],
            'peers' => $payload['peers'],
            'group' => $payload['group'],
            'direct_chats' => $payload['direct_chats'],
            'conversations' => $payload['conversations'],
        ));
    } catch (Throwable $e) {
        error_log('room_chat GET: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(array('status' => false, 'success' => false, 'message' => 'Error room_chat: ' . $e->getMessage()));
        exit;
    }
}

$jsonBody = Json::readBody();
$body = array_merge(
    is_array($jsonBody) ? $jsonBody : array(),
    isset($_POST) && is_array($_POST) ? $_POST : array()
);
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
             WHERE u.is_active = 1 AND (e.status IS NULL OR e.status = 1) AND COALESCE(u.company_id, e.company_id, 0) = ? AND u.id = ? LIMIT 1'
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
             WHERE u.id = ? AND u.is_active = 1 AND (e.status IS NULL OR e.status = 1) LIMIT 1'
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
             WHERE u.id = ? AND u.is_active = 1 AND (e.status IS NULL OR e.status = 1) LIMIT 1'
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
        if ((string)$room['room_type'] === 'company_general') {
            $group = chatGetCompanyGroup($pdo, $companyKey, $userId);
            $membership = chatGroupMembership($pdo, (int)$group['id'], $userId);
            if ($membership && $membership['status'] === 'left') {
                Json::error('Anda telah keluar dari grup ini dan tidak dapat mengirim pesan', 403);
            }
        }
        if ($replyToId !== null) {
            $chk = $pdo->prepare('SELECT id FROM chat_messages WHERE id = ? AND room_id = ? LIMIT 1');
            $chk->execute(array($replyToId, $roomId));
            if (!$chk->fetch()) $replyToId = null;
        }
        $now = chatNow($accountTimezone, $storedTimezone);
        $senderEmployeeId = isset($user['employee_id']) ? (int)$user['employee_id'] : 0;
        if ($senderEmployeeId <= 0) $senderEmployeeId = null;
        $attachmentUrl = $attachment ? chatAttachmentUrl($attachment['path']) : null;
        $attachmentName = $attachment ? $attachment['name'] : null;
        $attachmentMime = $attachment ? $attachment['mime'] : null;
        $attachmentType = $attachment ? $attachment['mime'] : null;
        $columns = array(
            'room_id', 'company_id', 'sender_user_id', 'sender_id', 'employee_id',
            'sender_name', 'sender_role', 'message', 'attachment_name',
            'attachment_path', 'attachment_mime', 'created_at', 'reply_to_id', 'is_forwarded'
        );
        $values = array(
            $roomId,
            $companyKey,
            $userId,
            $userId,
            $senderEmployeeId,
            $senderName,
            $role,
            $message !== '' ? mb_substr($message, 0, 5000) : null,
            $attachmentName,
            $attachment ? $attachment['path'] : null,
            $attachmentMime,
            $now,
            $replyToId,
            0
        );
        if (chatTableHasColumn($pdo, 'chat_messages', 'attachment_url')) {
            $columns[] = 'attachment_url';
            $values[] = $attachmentUrl;
        }
        if (chatTableHasColumn($pdo, 'chat_messages', 'attachment_type')) {
            $columns[] = 'attachment_type';
            $values[] = $attachmentType;
        }
        $placeholders = implode(', ', array_fill(0, count($columns), '?'));
        $pdo->beginTransaction();
        $stmt = $pdo->prepare(
            'INSERT INTO chat_messages (' . implode(', ', $columns) . ') VALUES (' . $placeholders . ')'
        );
        $stmt->execute($values);
        $messageId = (int)$pdo->lastInsertId();
        $pdo->prepare('UPDATE chat_rooms SET updated_at = ? WHERE id = ? AND company_id = ?')
            ->execute(array($now, $roomId, $companyKey));
        $pdo->commit();
        Json::ok('Pesan terkirim', array('data' => array(
            'id' => $messageId,
            'room_id' => $roomId,
            'room_type' => isset($room['room_type']) ? (string)$room['room_type'] : '',
            'sender_user_id' => $userId,
            'sender_name' => $senderName,
            'sender_role' => $role,
            'message' => $message,
            'attachment_name' => $attachmentName,
            'attachment_path' => $attachment ? $attachment['path'] : null,
            'attachment_url' => $attachmentUrl,
            'attachment_type' => $attachmentType,
            'attachment_mime' => $attachmentMime,
            'file_url' => $attachmentUrl,
            'file_name' => $attachmentName,
            'file_type' => $attachmentType,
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
        if (chatUserLeftAtForRoom($pdo, $room, $userId) === null) {
            chatMarkRoomRead($pdo, $roomId, $userId, $accountTimezone, $storedTimezone);
        }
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
        if (!is_array($targetsRaw)) $targetsRaw = array();
        $targetRoomIds = isset($body['target_room_ids']) ? $body['target_room_ids'] : array();
        if (is_string($targetRoomIds)) $targetRoomIds = json_decode($targetRoomIds, true);
        foreach (is_array($targetRoomIds) ? $targetRoomIds : array() as $targetRoomIdInput) {
            if ((int)$targetRoomIdInput > 0) $targetsRaw[] = array('room_id' => (int)$targetRoomIdInput);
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
            if (is_array($t) && !empty($t['room_id'])) {
                $targetRoomId = (int)$t['room_id'];
                $directTarget = chatFindRoom($pdo, $companyKey, $targetRoomId);
                if (!$directTarget || chatUserLeftAtForRoom($pdo, $directTarget, $userId) !== null) continue;
            } elseif ($isGroupTarget) {
                $targetRoomId = chatEnsureGeneral($pdo, $companyKey);
                $group = chatGetCompanyGroup($pdo, $companyKey, $userId);
                $membership = chatGroupMembership($pdo, (int)$group['id'], $userId);
                if ($membership && $membership['status'] === 'left') continue;
            } else {
                $receiverId = (int)(is_array($t) ? (isset($t['receiver_id']) ? $t['receiver_id'] : (isset($t['user_id']) ? $t['user_id'] : 0)) : $t);
                if ($receiverId <= 0 || $receiverId === $userId) continue;
                $ts = $pdo->prepare('SELECT u.id, COALESCE(u.company_id, e.company_id, 0) AS company_id FROM users u LEFT JOIN employees e ON e.id = u.employee_id WHERE u.id = ? AND u.is_active = 1 AND (e.status IS NULL OR e.status = 1) LIMIT 1');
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

    if (in_array($action, array('update_group_info', 'add_group_members', 'remove_group_member', 'leave_group'), true)
        && isset($body['room_id']) && (int)$body['room_id'] > 0) {
        $groupRoom = chatFindRoom($pdo, $companyKey, (int)$body['room_id']);
        if (!$groupRoom || !chatCanAccess($pdo, $groupRoom, $companyKey, $userId)) {
            Json::error('Room chat tidak ditemukan', 404);
        }
        if ((string)$groupRoom['room_type'] === 'direct') {
            Json::error('Obrolan ini bukan grup', 422);
        }
        if (chatIsCustomGroup($groupRoom)) {
            chatHandleCustomGroup($pdo, $action, $groupRoom, $body, $companyKey, $userId, $role);
        }
    }

    if ($action === 'update_group_info') {
        $group = chatGetCompanyGroup($pdo, $companyKey, $userId);
        $membership = chatGroupMembership($pdo, (int)$group['id'], $userId);
        if (!$membership || $membership['status'] !== 'active') {
            Json::error('Anda bukan anggota aktif grup ini', 403);
        }
        $isCreator = ((int)$group['created_by'] === (int)$userId);
        $isHrOrAdmin = chatIsHrdAdminRole($role);
        $canManage = ($isCreator || $isHrOrAdmin);
        $updates = array();
        $params = array();
        if (array_key_exists('description', $body) || isset($_POST['description'])) {
            $desc = array_key_exists('description', $body) ? $body['description'] : $_POST['description'];
            $updates[] = 'description = ?';
            $params[] = $desc === null ? null : trim((string)$desc);
        }
        $nameSent = array_key_exists('name', $body) || isset($_POST['name']);
        $avatarPath = chatResolveAvatarUpload($body);
        if ($nameSent || $avatarPath !== null) {
            if (!$canManage) Json::error('Hanya pembuat grup atau HR/Admin yang dapat mengubah nama atau foto grup', 403);
            if ($nameSent) {
                $name = trim((string)(array_key_exists('name', $body) ? $body['name'] : $_POST['name']));
                if ($name === '') Json::error('Nama grup wajib diisi', 422);
                $updates[] = 'name = ?';
                $params[] = mb_substr($name, 0, 150);
            }
            if ($avatarPath !== null) {
                $updates[] = 'avatar_url = ?';
                $params[] = chatPublicUrl($avatarPath);
            }
        }
        if ($updates) {
            $updates[] = 'updated_at = NOW()';
            $params[] = (int)$group['id'];
            $pdo->prepare('UPDATE room_chat_groups SET ' . implode(', ', $updates) . ' WHERE id = ?')->execute($params);
        }
        Json::ok('Info grup diperbarui', array('data' => chatGroupInfoPayload($pdo, $companyKey, $userId, $role)));
    }

    if ($action === 'add_group_members') {
        $group = chatGetCompanyGroup($pdo, $companyKey, $userId);
        $isCreator = ((int)$group['created_by'] === (int)$userId);
        $isHrOrAdmin = chatIsHrdAdminRole($role);
        if (!$isCreator && !$isHrOrAdmin) {
            Json::error('Hanya pembuat grup atau HR/Admin yang dapat menambahkan anggota', 403);
        }
        $ids = chatInputUserIds($body);
        $validStmt = $pdo->prepare(chatCompanyUsersQuery($pdo) . ' AND u.id = ? LIMIT 1');
        $ins = $pdo->prepare('INSERT INTO room_chat_group_members (group_id, user_id, status, joined_at, left_at) VALUES (?, ?, "active", NOW(), NULL)
                              ON DUPLICATE KEY UPDATE status = "active", joined_at = NOW(), left_at = NULL');
        $added = 0;
        foreach ($ids as $uid) {
            $validStmt->execute(array($companyKey, $uid));
            if ($validStmt->fetch(PDO::FETCH_ASSOC)) {
                $ins->execute(array((int)$group['id'], $uid));
                $added++;
            }
        }
        if ($added > 0) {
            try { $pdo->prepare('UPDATE room_chat_groups SET updated_at = NOW() WHERE id = ?')->execute(array((int)$group['id'])); }
            catch (Throwable $e) { error_log('room_chat add_group_members updated_at: ' . $e->getMessage()); }
        }
        $payload = chatGroupInfoPayload($pdo, $companyKey, $userId, $role);
        $payload['added_count'] = $added;
        Json::ok('Anggota grup diperbarui', array('data' => $payload));
    }

    if ($action === 'remove_group_member') {
        $group = chatGetCompanyGroup($pdo, $companyKey, $userId);
        $isCreator = ((int)$group['created_by'] === (int)$userId);
        $isHrOrAdmin = chatIsHrdAdminRole($role);
        if (!$isCreator && !$isHrOrAdmin) {
            Json::error('Hanya pembuat grup atau HR/Admin yang dapat mengeluarkan anggota', 403);
        }
        $targetUserId = isset($body['user_id']) ? (int)$body['user_id'] : (isset($body['target_user_id']) ? (int)$body['target_user_id'] : 0);
        if ($targetUserId <= 0) {
            Json::error('user_id wajib diisi', 422);
        }
        if ($targetUserId === (int)$group['created_by'] || $targetUserId === (int)$userId) {
            Json::error('Pembuat grup tidak dapat mengeluarkan dirinya sendiri', 400);
        }
        $chk = $pdo->prepare('SELECT status FROM room_chat_group_members WHERE group_id = ? AND user_id = ? LIMIT 1');
        $chk->execute(array((int)$group['id'], $targetUserId));
        $mem = $chk->fetch(PDO::FETCH_ASSOC);
        if (!$mem) {
            Json::error('Anggota tidak ditemukan di grup', 404);
        }
        if ($mem['status'] === 'left') {
            Json::ok('Anggota sudah dikeluarkan', array('data' => chatGroupInfoPayload($pdo, $companyKey, $userId, $role)));
        }
        $stmt = $pdo->prepare('UPDATE room_chat_group_members SET status = "left", left_at = NOW() WHERE group_id = ? AND user_id = ?');
        $stmt->execute(array((int)$group['id'], $targetUserId));
        try { $pdo->prepare('UPDATE room_chat_groups SET updated_at = NOW() WHERE id = ?')->execute(array((int)$group['id'])); }
        catch (Throwable $e) { error_log('room_chat remove_group_member updated_at: ' . $e->getMessage()); }
        Json::ok('Anggota dikeluarkan dari grup', array('data' => chatGroupInfoPayload($pdo, $companyKey, $userId, $role)));
    }

    if ($action === 'leave_group') {
        $group = chatGetCompanyGroup($pdo, $companyKey, $userId);
        $stmt = $pdo->prepare('UPDATE room_chat_group_members SET status = "left", left_at = NOW() WHERE group_id = ? AND user_id = ?');
        $stmt->execute(array((int)$group['id'], $userId));
        if ($stmt->rowCount() <= 0) {
            $ins = $pdo->prepare('INSERT INTO room_chat_group_members (group_id, user_id, status, joined_at, left_at) VALUES (?, ?, "left", NOW(), NOW())
                                  ON DUPLICATE KEY UPDATE status = "left", left_at = NOW()');
            $ins->execute(array((int)$group['id'], $userId));
        }
        try { $pdo->prepare('UPDATE room_chat_groups SET updated_at = NOW() WHERE id = ?')->execute(array((int)$group['id'])); }
        catch (Throwable $e) { error_log('room_chat leave_group updated_at: ' . $e->getMessage()); }
        Json::ok('Anda telah keluar dari grup', array('data' => chatGroupInfoPayload($pdo, $companyKey, $userId, $role)));
    }

    Json::error('Aksi tidak dikenal', 400);
} catch (InvalidArgumentException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    Json::error($e->getMessage(), (int)$e->getCode() === 422 ? 422 : 400);
} catch (RuntimeException $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('room_chat runtime: ' . $e->getMessage());
    Json::error($e->getMessage(), 500);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    error_log('room_chat: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('status' => false, 'success' => false, 'message' => 'Error room_chat: ' . $e->getMessage()));
    exit;
}

} catch (Throwable $e) {
    error_log('room_chat fatal: ' . $e->getMessage() . ' at ' . $e->getFile() . ':' . $e->getLine());
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(array('status' => false, 'success' => false, 'message' => 'Error room_chat: ' . $e->getMessage()));
    exit;
}