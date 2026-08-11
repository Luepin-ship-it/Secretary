<?php
/** Proxy รูปปก Google Drive — เบราว์เซอร์โหลดจาก localhost แทน drive.google.com โดยตรง */
require_once __DIR__ . '/lib/gdrive_cover.php';

$id = trim($_GET['id'] ?? '');
$sz = gdrive_normalize_sz((string)($_GET['sz'] ?? 'w400'));
$img = gdrive_fetch_image($id, $sz);
if ($img === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: public, max-age=300');
    echo 'Cover not found';
    exit;
}

header('Content-Type: ' . $img['type']);
header('Cache-Control: public, max-age=86400, immutable');
if (!empty($img['cached'])) {
    header('X-Cover-Cache: HIT');
} else {
    header('X-Cover-Cache: MISS');
}
echo $img['body'];
