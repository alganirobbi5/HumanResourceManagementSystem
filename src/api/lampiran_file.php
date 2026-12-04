<?php

header("Access-Control-Allow-Origin: *");
header("Content-Type: application/octet-stream");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization, X-Requested-With, Accept, Origin");

if (isset($_SERVER['REQUEST_METHOD']) && strtoupper((string)$_SERVER['REQUEST_METHOD']) === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../common/DBConnection.php';

$path = isset($_GET['path']) ? trim((string)$_GET['path']) : '';
$path = str_replace('\\', '/', $path);
$path = preg_replace('#^/+', '', $path);
if ($path === '' || strpos($path, '..') !== false || strpos($path, 'uploads/') !== 0) {
    http_response_code(404);
    exit;
}

$root = realpath(dirname(__DIR__, 2));
$file = $root !== false
    ? realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path))
    : false;
if ($file === false || $root === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
    http_response_code(404);
    exit;
}

$mime = function_exists('mime_content_type') ? mime_content_type($file) : false;
header('Content-Type: ' . ($mime ?: 'application/octet-stream'));
header('Content-Length: ' . (string)filesize($file));
header('Cache-Control: public, max-age=86400');
header('Accept-Ranges: bytes');
readfile($file);
exit;
