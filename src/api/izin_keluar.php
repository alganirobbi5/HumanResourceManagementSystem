<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../service/IzinKeluarService.php';
require_once __DIR__ . '/../service/LeaveLeaderService.php';
require_once __DIR__ . '/../service/NotificationService.php';
require_once __DIR__ . '/../service/AdminLeaveIdentityService.php';
require_once __DIR__ . '/../service/CompanyOptionService.php';

$user = Auth::requireApi();
$userId = Auth::userId();
$service = new IzinKeluarService();
$leaders = new LeaveLeaderService();
$companyId = Auth::companyId();
$method = $_SERVER['REQUEST_METHOD'];

if ($method === 'GET') {
    $scopeRaw = isset($_GET['scope']) ? $_GET['scope'] : (isset($_GET['mode']) ? $_GET['mode'] : (isset($_GET['view']) ? $_GET['view'] : 'personal'));
    $scope = strtolower(trim((string)$scopeRaw));
    if (in_array($scope, array('', 'me', 'mine', 'self', 'personal', 'pribadi'), true)) {
        $scope = 'personal';
    }
    $filters = $_GET;
    $status = isset($_GET['status']) ? trim((string)$_GET['status']) : null;
    $tanggal = isset($_GET['tanggal']) ? trim((string)$_GET['tanggal']) : null;
    $isHr = Auth::isHr();
    $isPrivileged = $isHr || Auth::isSlt() || Auth::isSuperAdmin();
    $isLeader = $leaders->isLeader($userId, $companyId);
    $mineFlag = isset($_GET['mine']) ? strtolower(trim((string)$_GET['mine'])) : '';
    $forceSelf = in_array($mineFlag, array('1', 'true', 'yes'), true);
    $employeeId = !empty($user['employee_id']) ? (int)$user['employee_id'] : null;

    if ($forceSelf) {
        $scope = 'personal';
    }

    if ($scope === 'all' || $scope === 'hr') {
        if (!$isPrivileged) {
            $scope = 'personal';
        } else {
            Json::ok('OK', array('data' => $service->listAll($status, $tanggal, $companyId, $filters)));
        }
    }

    if ($scope === 'leader') {
        if (!$isLeader) {
            Json::error(LeaveLeaderService::NOT_LEADER_MESSAGE, 403);
        }
        Json::ok('OK', array('data' => $service->listForLeader($userId, $status, $tanggal, $companyId, $filters)));
    }

    // Default/personal: wajib hanya data akun sendiri, termasuk HR/HRD/Admin.
    if ($employeeId === null || $employeeId <= 0) {
        Json::ok('OK', array('data' => array()));
    }
    Json::ok('OK', array('data' => $service->listByEmployee($employeeId, $status, $companyId, $filters)));
}

if ($method === 'POST') {
    $userRole = strtolower(trim((string)(isset($user['role']) ? $user['role'] : Auth::role())));
    if (in_array($userRole, array('hr', 'hrd'), true)) {
        Json::error('Akun HR hanya dapat melihat riwayat cuti dan izin, tidak memiliki akses menyetujui atau membalas pengajuan', 403);
    }
    $pemohonEmployeeId = AdminLeaveIdentityService::ensureEmployeeId(
        DBConnection::pdo(),
        $user,
        $companyId
    );
    if (!$pemohonEmployeeId) {
        Json::error('Akun ini tidak terhubung ke data karyawan', 400);
    }
    $data = Json::readRequest();
    $leaderInput = 0;
    foreach (array('leader_user_id', 'leader_id', 'slt_id', 'approver_id') as $leaderKey) {
        if (isset($data[$leaderKey]) && (int)$data[$leaderKey] > 0) {
            $leaderInput = (int)$data[$leaderKey];
            break;
        }
    }
    $leaderUserId = $leaders->resolveLeaderUserId($leaderInput, $companyId);
    $data['leader_user_id'] = $leaderUserId;
    if ($leaderUserId > 0 && $leaderUserId === (int)$user['id']) {
        Json::error('Tidak dapat memilih diri sendiri sebagai Leader persetujuan', 422);
    }
    $kategoriInput = isset($data['kategori']) ? trim((string)$data['kategori'])
        : (isset($data['category']) ? trim((string)$data['category']) : '');
    if ($kategoriInput !== '' && $companyId !== null) {
        $kategori = CompanyOptionService::resolveLabel(
            CompanyOptionService::GROUP_IZIN,
            $kategoriInput,
            $companyId,
            DBConnection::pdo()
        );
        if ($kategori === null) {
            Json::error('Kategori izin keluar tidak valid', 422);
        }
        $data['kategori'] = $kategori;
    }
    try {
        $row = $service->createRequest((int)$pemohonEmployeeId, $data, $companyId, (int)$user['id']);
        try {
            $namaPemohon = trim((string)(isset($row['nama_lengkap']) ? $row['nama_lengkap'] : ''));
            if ($namaPemohon === '' && isset($row['user_name'])) {
                $namaPemohon = (string)$row['user_name'];
            }
            if ($namaPemohon === '') {
                $namaPemohon = 'Karyawan';
            }
            $jamKeluar = substr((string)(isset($row['jam_keluar']) ? $row['jam_keluar'] : ''), 0, 5);
            $notifikasi = new NotificationService();
            $notifikasi->notifyUser(
                (int)$leaderUserId,
                'Pengajuan Izin Keluar Baru',
                $namaPemohon . ' mengajukan izin keluar pada ' . (string)(isset($row['tanggal']) ? $row['tanggal'] : '') . ' pukul ' . $jamKeluar . ' menunggu persetujuan.',
                'izin_keluar',
                'izin_keluar',
                (int)(isset($row['id']) ? $row['id'] : 0)
            );
        } catch (Exception $e) {
        }
        Json::ok('Pengajuan izin keluar berhasil disimpan dan menunggu persetujuan', array('data' => $row));
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 404 ? 404 : 422);
    } catch (RuntimeException $e) {
        Json::error($e->getMessage(), 409);
    } catch (Exception $e) {
        Json::error('Gagal menyimpan pengajuan izin keluar', 500);
    }
}

Json::error('Method tidak diizinkan', 405);

