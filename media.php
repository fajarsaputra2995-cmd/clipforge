<?php

require_once __DIR__ . '/bootstrap.php';

$jobId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($_GET['job'] ?? ''));
$file = basename((string) ($_GET['file'] ?? ''));

if ($jobId === '' || $file === '' || !preg_match('/^clip\d+(_v\d+)?\.(mp4|srt)$/', $file)) {
    http_response_code(400);
    exit('Invalid media request');
}

$path = $storage->jobDir($jobId) . DIRECTORY_SEPARATOR . $file;
if (!is_file($path)) {
    http_response_code(404);
    exit('Media not found');
}

$ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
$mime = $ext === 'mp4' ? 'video/mp4' : 'application/x-subrip; charset=utf-8';
$size = filesize($path);

header('Content-Type: ' . $mime);
header('Accept-Ranges: bytes');
header('Cache-Control: public, max-age=3600');

if ($ext === 'srt') {
    header('Content-Length: ' . $size);
    readfile($path);
    exit;
}

// HTTP Range support for smooth HTML5 <video> seeking
$start = 0;
$end = $size - 1;

if (isset($_SERVER['HTTP_RANGE']) && preg_match('/bytes=(\d*)-(\d*)/', $_SERVER['HTTP_RANGE'], $m)) {
    if ($m[1] !== '') {
        $start = (int) $m[1];
    }
    if ($m[2] !== '') {
        $end = (int) $m[2];
    }
    $end = min($end, $size - 1);
    if ($start > $end || $start >= $size) {
        http_response_code(416);
        header("Content-Range: bytes */{$size}");
        exit;
    }
    http_response_code(206);
    header("Content-Range: bytes {$start}-{$end}/{$size}");
}

$length = $end - $start + 1;
header("Content-Length: {$length}");

$fp = fopen($path, 'rb');
fseek($fp, $start);
$remaining = $length;
while ($remaining > 0 && !feof($fp)) {
    $chunk = min(65536, $remaining);
    echo fread($fp, $chunk);
    $remaining -= $chunk;
    flush();
}
fclose($fp);
