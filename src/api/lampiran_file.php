<?php

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type, Authorization, X-Authorization, X-Requested-With, Accept, Origin, Range");

if (isset($_SERVER['REQUEST_METHOD']) && strtoupper((string)$_SERVER['REQUEST_METHOD']) === 'OPTIONS') {
    http_response_code(200);
    exit;
}

require_once __DIR__ . '/../common/DBConnection.php';
require_once __DIR__ . '/../common/Auth.php';
require_once __DIR__ . '/../common/Json.php';
require_once __DIR__ . '/../service/LampiranAksesService.php';

$path = LampiranAksesService::bersihkanPath(isset($_GET['path']) ? $_GET['path'] : '');
if ($path === null) {
    http_response_code(404);
    exit;
}

// Buka hanya untuk file publik, tautan sementara yang sah, atau akun yang berhak.
$akses = new LampiranAksesService();
$publik = $akses->publik($path);
if (!$publik && !$akses->tautanSah(
    $path,
    isset($_GET['exp']) ? $_GET['exp'] : 0,
    isset($_GET['sig']) ? $_GET['sig'] : ''
)) {
    Auth::requireApi();
    if (!$akses->boleh($path)) {
        Json::error('Anda tidak memiliki akses ke lampiran ini', 403);
    }
}
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$root = realpath(dirname(__DIR__, 2));
$file = $root !== false
    ? realpath($root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $path))
    : false;
if ($file === false || $root === false || strpos($file, $root . DIRECTORY_SEPARATOR) !== 0 || !is_file($file)) {
    http_response_code(404);
    exit;
}

$size = (int)filesize($file);
$ext = strtolower((string)pathinfo($file, PATHINFO_EXTENSION));
$mimeMap = array(
  'pdf'=>'application/pdf','doc'=>'application/msword','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  'xls'=>'application/vnd.ms-excel','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  'ppt'=>'application/vnd.ms-powerpoint','pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp','gif'=>'image/gif','bmp'=>'image/bmp','heic'=>'image/heic','svg'=>'image/svg+xml',
  'txt'=>'text/plain','csv'=>'text/csv','rtf'=>'application/rtf','json'=>'application/json','xml'=>'application/xml',
  'mp4'=>'video/mp4','m4v'=>'video/x-m4v','mov'=>'video/quicktime','webm'=>'video/webm','mkv'=>'video/x-matroska','avi'=>'video/x-msvideo','3gp'=>'video/3gpp','mpg'=>'video/mpeg','mpeg'=>'video/mpeg','ogg'=>'video/ogg'
);
$mime = isset($mimeMap[$ext]) ? $mimeMap[$ext] : '';
if ($mime === '') {
    $detected = function_exists('mime_content_type') ? (string)@mime_content_type($file) : '';
    $mime = $detected !== '' ? $detected : 'application/octet-stream';
}

$rawName = isset($_GET['name']) ? trim((string)$_GET['name']) : '';
$safeName = $rawName !== '' ? basename($rawName) : basename($file);
$safeName = preg_replace('/[\x00-\x1F\x7F]/u', '_', $safeName);
if ($safeName === '' || $safeName === '.' || $safeName === '..') {
    $safeName = 'lampiran';
}
$inline = strpos($mime, 'image/') === 0
    || strpos($mime, 'video/') === 0
    || $mime === 'application/pdf'
    || strpos($mime, 'text/') === 0;
$disposition = $inline ? 'inline' : 'attachment';
if ($safeName !== '') {
    header('Content-Disposition: ' . $disposition . '; filename="' . str_replace(array('"', "\r", "\n"), '', $safeName) . '"; filename*=UTF-8\'\'' . rawurlencode($safeName));
}

$start = 0;
$end = $size > 0 ? $size - 1 : 0;
$status = 200;

if ($size > 0 && isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=\s*(\d*)-(\d*)/i', (string)$_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] === '' && $m[2] !== '') {
        $suffix = (int)$m[2];
        if ($suffix <= 0) {
            header('Content-Range: bytes */' . $size);
            http_response_code(416);
            exit;
        }
        $start = max(0, $size - $suffix);
        $end = $size - 1;
    } else {
        $start = (int)$m[1];
        $end = ($m[2] !== '') ? (int)$m[2] : $size - 1;
        if ($end >= $size) $end = $size - 1;
    }
    if ($start > $end || $start >= $size || $start < 0) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    $status = 206;
}

$length = ($end - $start) + 1;
http_response_code($status);
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)$length);
header('X-Content-Type-Options: nosniff');
header('Cache-Control: ' . ($publik ? 'public, max-age=3600' : 'private, no-store, max-age=0'));
header('Accept-Ranges: bytes');
if ($status === 206) {
    header('Content-Range: bytes ' . $start . '-' . $end . '/' . $size);
}

$fp = fopen($file, 'rb');
if ($fp === false) {
    http_response_code(500);
    exit;
}
if ($start > 0) {
    fseek($fp, $start);
}
$remaining = $length;
while ($remaining > 0 && !feof($fp)) {
    $chunk = fread($fp, min(8192, $remaining));
    if ($chunk === false || $chunk === '') break;
    echo $chunk;
    $remaining -= strlen($chunk);
    if (function_exists('ob_flush')) @ob_flush();
    flush();
}
fclose($fp);
exit;
