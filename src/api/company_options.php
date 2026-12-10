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
require_once __DIR__ . '/../service/CompanyOptionService.php';

$user = Auth::requireApi();
$companyId = Auth::companyId();
$pdo = DBConnection::pdo();
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$service = new CompanyOptionService($pdo);

function companyOptionsRespond(CompanyOptionService $service, $companyId, $groupKey = '', array $extra = array())
{
    $grouped = $service->all($companyId);
    if ($groupKey !== '') {
        $flat = isset($grouped[$groupKey]) ? $grouped[$groupKey] : array();
        $extra['group'] = $groupKey;
        $extra['data'] = $flat;
        $extra[$groupKey] = $flat;
    } else {
        $extra['data'] = $grouped;
        foreach ($grouped as $key => $rows) {
            $extra[$key] = $rows;
        }
    }
    Json::ok('OK', $extra);
}

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $input = isset($_GET['group']) ? trim((string)$_GET['group']) : '';
    $groupKey = '';
    if ($input !== '') {
        foreach (CompanyOptionService::groupKeys() as $key => $group) {
            if ($input === $key || $input === $group) {
                $groupKey = $key;
                break;
            }
        }
        if ($groupKey === '') {
            Json::error('Grup opsi tidak valid', 422);
        }
    }
    try {
        companyOptionsRespond($service, $companyId, $groupKey);
    } catch (PDOException $e) {
        Json::error('Gagal memuat opsi perusahaan', 500);
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!Auth::isHr()) {
        Json::error('Hanya HR yang dapat mengelola opsi perusahaan', 403);
    }
    $body = Json::readRequest();
    $action = isset($body['action']) ? strtolower(trim((string)$body['action'])) : '';
    try {
        if ($action === 'add') {
            $groupInput = isset($body['option_group']) ? (string)$body['option_group']
                : (isset($body['group']) ? (string)$body['group'] : '');
            $group = CompanyOptionService::resolveGroup($groupInput);
            if ($group === '') {
                Json::error('option_group tidak valid', 422);
            }
            $label = isset($body['label'])
                ? (string)$body['label']
                : (isset($body['value'])
                    ? (string)$body['value']
                    : (isset($body['name']) ? (string)$body['name'] : ''));
            $saved = $service->add(
                $companyId,
                $group,
                $label,
                isset($body['deducts_quota']) ? $body['deducts_quota'] : 0,
                isset($body['is_half_day']) ? $body['is_half_day'] : 0
            );
            companyOptionsRespond($service, $companyId, '', array('option' => $saved));
        }

        if ($action === 'delete') {
            $id = isset($body['id']) ? (int)$body['id'] : 0;
            $groupInput = isset($body['option_group']) ? (string)$body['option_group']
                : (isset($body['group']) ? (string)$body['group'] : '');
            $group = CompanyOptionService::resolveGroup($groupInput);
            $label = isset($body['label'])
                ? (string)$body['label']
                : (isset($body['value'])
                    ? (string)$body['value']
                    : (isset($body['name']) ? (string)$body['name'] : ''));
            $deleted = $service->delete($companyId, $group, $id, $label);
            companyOptionsRespond($service, $companyId, '', array('deleted' => $deleted));
        }

        Json::error('Aksi tidak dikenal', 400);
    } catch (InvalidArgumentException $e) {
        Json::error($e->getMessage(), (int)$e->getCode() === 404 ? 404 : 422);
    } catch (PDOException $e) {
        Json::error('Gagal menyimpan opsi perusahaan', 500);
    }
}

Json::error('Method tidak diizinkan', 405);
