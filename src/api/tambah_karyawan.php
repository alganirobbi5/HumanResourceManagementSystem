<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/json; charset=UTF-8");
header("Access-Control-Allow-Methods: POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../service/EmployeeAccountService.php';

$hr = Auth::requireApiHr();

$data = Json::readRequest();
$username = isset($data['user_name']) ? $data['user_name'] : (isset($data['username']) ? $data['username'] : '');
$positionName = isset($data['position_name']) ? trim((string)$data['position_name']) : '';
$designationInput = isset($data['designation_id']) ? $data['designation_id'] : (isset($data['designation']) ? $data['designation'] : '');
$designationEmpty = $designationInput === null || trim((string)$designationInput) === '' || trim((string)$designationInput) === '0';
if ($positionName === '' && $designationEmpty) {
    $positionName = 'Employee';
    try {
        require_once __DIR__ . '/../service/CompanyMasterService.php';
        require_once __DIR__ . '/../common/DBConnection.php';
        $master = new CompanyMasterService(DBConnection::pdo());
        foreach ($master->designations(Auth::companyId()) as $designationRow) {
            if (strtolower(trim((string)$designationRow['title'])) === 'employee') {
                $designationInput = (int)$designationRow['id'];
                $designationEmpty = false;
                break;
            }
        }
    } catch (Exception $e) {
    }
}
$payload = array(
    'first_name' => isset($data['first_name']) ? $data['first_name'] : (isset($data['firstName']) ? $data['firstName'] : ''),
    'last_name' => isset($data['last_name']) ? $data['last_name'] : (isset($data['lastName']) ? $data['lastName'] : ''),
    'user_name' => $username,
    'username' => $username,
    'password' => isset($data['password']) ? $data['password'] : '',
    'email' => isset($data['email']) ? $data['email'] : (isset($data['confirm_email']) ? $data['confirm_email'] : ''),
    'mobile_no' => isset($data['mobile_no']) ? $data['mobile_no']
        : (isset($data['phone']) ? $data['phone']
        : (isset($data['contact']) ? $data['contact']
        : (isset($data['no_hp']) ? $data['no_hp']
        : (isset($data['whatsapp']) ? $data['whatsapp']
        : (isset($data['number']) ? $data['number'] : ''))))),
    'gender' => isset($data['gender']) ? $data['gender'] : '',
    'department_id' => isset($data['department_id']) ? $data['department_id'] : (isset($data['department']) ? $data['department'] : ''),
    'designation_id' => $designationInput,
    'division_id' => isset($data['division_id']) ? $data['division_id'] : null,
    'position_name' => $positionName,
    'status' => isset($data['status']) ? $data['status'] : 1,
    'create_by' => isset($hr['username']) ? $hr['username'] : null,
    'company_id' => Auth::companyId(),
);

try {
    $service = new EmployeeAccountService();
    $employeeId = $service->create($payload);
    Json::out(array(
        'success' => true,
        'message' => 'Karyawan berhasil ditambahkan',
        'data' => array('employee_id' => $employeeId)
    ), 201);
} catch (InvalidArgumentException $e) {
    Json::error($e->getMessage(), 422);
} catch (RuntimeException $e) {
    $pesan = (int)$e->getCode() === 409
        ? $e->getMessage()
        : 'Gagal menambahkan karyawan';
    Json::error($pesan, (int)$e->getCode() === 409 ? 409 : 500);
} catch (Throwable $e) {
    error_log('tambah_karyawan.php: ' . $e->getMessage());
    Json::error('Gagal menambahkan karyawan', 500);
}
