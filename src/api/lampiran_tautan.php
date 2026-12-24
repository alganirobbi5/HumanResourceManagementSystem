<?php

/** Memberi tautan sementara untuk membuka lampiran di browser atau pemutar video. */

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
require_once __DIR__ . '/../service/LampiranAksesService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    Json::error('Method tidak diizinkan', 405);
}

Auth::requireApi();
$body = Json::readRequest();
$path = LampiranAksesService::bersihkanPath(isset($body['path']) ? $body['path'] : '');
if ($path === null) {
    Json::error('Lampiran tidak ditemukan', 404);
}

try {
    $akses = new LampiranAksesService();
    if (!$akses->boleh($path)) {
        Json::error('Anda tidak memiliki akses ke lampiran ini', 403);
    }
    $tautan = $akses->buatTautan($path);
} catch (Throwable $e) {
    error_log('lampiran_tautan.php: ' . $e->getMessage());
    Json::error('Gagal menyiapkan tautan lampiran', 500);
}
Json::ok('OK', array('data' => $tautan));
