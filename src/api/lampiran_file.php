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

$size = filesize($file);
$ext = strtolower((string)pathinfo($file, PATHINFO_EXTENSION));
$mimeMap = array(
  'pdf'=>'application/pdf','doc'=>'application/msword','docx'=>'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
  'xls'=>'application/vnd.ms-excel','xlsx'=>'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  'ppt'=>'application/vnd.ms-powerpoint','pptx'=>'application/vnd.openxmlformats-officedocument.presentationml.presentation',
  'png'=>'image/png','jpg'=>'image/jpeg','jpeg'=>'image/jpeg','webp'=>'image/webp','gif'=>'image/gif','bmp'=>'image/bmp','heic'=>'image/heic','svg'=>'image/svg+xml',
  'txt'=>'text/plain','csv'=>'text/csv','rtf'=>'application/rtf','json'=>'application/json','xml'=>'application/xml',
  'mp4'=>'video/mp4','m4v'=>'video/x-m4v','mov'=>'video/quicktime','webm'=>'video/webm','mkv'=>'video/x-matroska','avi'=>'video/x-msvideo','3gp'=>'video/3gpp','mpg'=>'video/mpeg','mpeg'=>'video/mpeg','ogg'=>'video/ogg'
);
$mime = isset($mimeMap[$ext]) ? $mimeMap[$ext] : (function_exists('mime_content_type') ? mime_content_type($file) : false);
$mime = $mime ?: 'application/octet-stream';
$start = 0;
$end = $size > 0 ? $size - 1 : 0;
$status = 200;

if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=\s*(\d*)-(\d*)/i', (string)$_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] !== '') {
        $start = (int)$m[1];
    }
    if ($m[2] !== '') {
        $end = (int)$m[2];
    } elseif ($m[1] !== '') {
        $end = $size - 1;
    }
    if ($start > $end || $start >= $size) {
        header('Content-Range: bytes */' . $size);
        http_response_code(416);
        exit;
    }
    if ($end >= $size) $end = $size - 1;
    $status = 206;
}

$length = ($end - $start) + 1;
http_response_code($status);
header('Content-Type: ' . $mime);
header('Content-Length: ' . (string)$length);
header('Cache-Control: public, max-age=86400');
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
