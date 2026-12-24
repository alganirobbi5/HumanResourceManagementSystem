<?php

// Peta Google untuk aplikasi.
// GET ?zoom&north&south&east&west : apakah peta Google aktif + teks hak cipta.
// GET ?z&x&y                      : gambar petanya.

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../service/GoogleMapTileService.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    Json::error('Method tidak diizinkan', 405);
}
Auth::requireApi();
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

function petaAngka($name, $min, $max, $filter)
{
    $value = isset($_GET[$name]) ? filter_var($_GET[$name], $filter) : false;
    if ($value === false || $value < $min || $value > $max) {
        Json::error($name . ' tidak valid', 422);
    }
    return $value;
}

$service = new GoogleMapTileService();
$tile = isset($_GET['z']);

if ($tile) {
    $z = petaAngka('z', 0, 22, FILTER_VALIDATE_INT);
    $x = petaAngka('x', 0, (1 << $z) - 1, FILTER_VALIDATE_INT);
    $y = petaAngka('y', 0, (1 << $z) - 1, FILTER_VALIDATE_INT);
} else {
    $zoom = petaAngka('zoom', 0, 22, FILTER_VALIDATE_INT);
    $north = petaAngka('north', -90, 90, FILTER_VALIDATE_FLOAT);
    $south = petaAngka('south', -90, 90, FILTER_VALIDATE_FLOAT);
    $east = petaAngka('east', -180, 180, FILTER_VALIDATE_FLOAT);
    $west = petaAngka('west', -180, 180, FILTER_VALIDATE_FLOAT);
}

if (!$service->configured()) {
    if ($tile) {
        Json::error('Peta Google belum diaktifkan', 404);
    }
    Json::ok('Peta Google belum diaktifkan', array('data' => array('aktif' => false)));
}

try {
    if ($tile) {
        $image = $service->tile($z, $x, $y);
        if (strpos($image['type'], 'image/') !== 0) {
            throw new RuntimeException('Respons peta Google bukan gambar');
        }
        header('Content-Type: ' . $image['type']);
        // Masa simpan mengikuti ketentuan Google.
        header_remove('Pragma');
        header_remove('Expires');
        header('Cache-Control: ' . ($image['cache_control'] !== '' ? $image['cache_control'] : 'no-store'));
        echo $image['body'];
        exit;
    }
    Json::ok('OK', array('data' => array(
        'aktif' => true,
        'copyright' => $service->copyright($zoom, $north, $south, $east, $west),
    )));
} catch (RuntimeException $e) {
    error_log('peta_google.php: ' . $e->getMessage());
    if ($tile) {
        Json::error('Peta Google tidak dapat dimuat', 502);
    }
    Json::ok('Peta Google tidak dapat dimuat', array('data' => array('aktif' => false)));
}
