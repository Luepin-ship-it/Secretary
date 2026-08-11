<?php
/** แปลง cover_image_url / Drive link → URL แสดงใน dashboard */

require_once __DIR__ . '/gdrive_cover_resolver.php';

function gdrive_file_id_from_url(string $url): ?string
{
    // โฟลเดอร์ไม่ใช่ไฟล์รูป
    if (preg_match('#/folders/([a-zA-Z0-9_-]+)#', $url)) {
        return null;
    }
    if (preg_match('#/file/d/([a-zA-Z0-9_-]+)#', $url, $m)) {
        return $m[1];
    }
    if (preg_match('#/d/([a-zA-Z0-9_-]+)#', $url, $m)) {
        return $m[1];
    }
    if (preg_match('#[?&]id=([a-zA-Z0-9_-]+)#', $url, $m)) {
        return $m[1];
    }
    return null;
}

/** ขนาด thumbnail ที่อนุญาต (กัน path traversal / พารามิเตอร์มั่ว) */
function gdrive_normalize_sz(string $sz): string
{
    $sz = strtolower(trim($sz));
    if (preg_match('/^w(1\d{2}|[2-9]\d{2}|1\d{3}|2000)$/', $sz)) {
        return $sz;
    }
    return 'w400';
}

/**
 * แปลงลิงก์ Drive (ไฟล์หรือโฟลเดอร์) → URL ไฟล์รูปปกที่เก็บใน DB ได้
 * โฟลเดอร์ที่แชร์ Anyone with link จะหยิกรูปแรกในโฟลเดอร์
 */
function gdrive_resolve_cover_file_url(string $link, string $codeList = '', ?string $driveRootId = null, ?string $apiKey = null): string
{
    $link = trim($link);
    if ($link === '') {
        return '';
    }
    $resolved = GdriveCoverResolver::resolveAtImport($link, $codeList, $driveRootId, $apiKey);
    return $resolved ?? '';
}

/** URL ใน <img src> — ผ่าน proxy ของเรา (Google บล็อก hotlink จาก localhost) */
function gdrive_cover_display_url(string $url, string $sz = 'w400'): string
{
    if ($url === '') {
        return '';
    }

    $id = gdrive_file_id_from_url($url);
    if ($id === null) {
        // ลิงก์โฟลเดอร์ / รหัสโฟลเดอร์ → resolve เป็นไฟล์ก่อน
        $resolved = gdrive_resolve_cover_file_url($url);
        if ($resolved === '') {
            return '';
        }
        $id = gdrive_file_id_from_url($resolved);
        if ($id === null) {
            return '';
        }
    }

    $sz = gdrive_normalize_sz($sz);
    return 'cover.php?id=' . rawurlencode($id) . '&sz=' . rawurlencode($sz);
}

/**
 * URL รูปสำหรับ LINE Flex — ต้องเป็น https สาธารณะที่ LINE server โหลดได้โดยตรง
 */
function gdrive_line_image_url(string $url): string
{
    if ($url === '') {
        return '';
    }
    $id = gdrive_file_id_from_url($url);
    if ($id === null) {
        $resolved = gdrive_resolve_cover_file_url($url);
        $id = $resolved !== '' ? gdrive_file_id_from_url($resolved) : null;
    }
    if ($id !== null) {
        return 'https://drive.google.com/thumbnail?id=' . rawurlencode($id) . '&sz=w800';
    }
    if (preg_match('#^https://#i', $url)) {
        return $url;
    }
    return '';
}

function gdrive_cover_cache_dir(): string
{
    $dir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'cache' . DIRECTORY_SEPARATOR . 'covers';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    return $dir;
}

/** ดึงรูปจาก Google Drive (ใช้ใน cover.php) */
function gdrive_fetch_image(string $fileId, string $sz = 'w400'): ?array
{
    if (!preg_match('/^[a-zA-Z0-9_-]{10,}$/', $fileId)) {
        return null;
    }

    $sz = gdrive_normalize_sz($sz);
    $cacheBase = gdrive_cover_cache_dir() . DIRECTORY_SEPARATOR . $fileId . '_' . $sz;
    $cacheBin = $cacheBase . '.bin';
    $cacheType = $cacheBase . '.type';
    $ttl = 7 * 86400;

    if (is_file($cacheBin) && (time() - (int)filemtime($cacheBin)) < $ttl) {
        $body = @file_get_contents($cacheBin);
        if (is_string($body) && $body !== '') {
            $type = is_file($cacheType) ? trim((string)@file_get_contents($cacheType)) : 'image/jpeg';
            if ($type === '') {
                $type = 'image/jpeg';
            }
            return ['body' => $body, 'type' => $type, 'cached' => true];
        }
    }

    $sources = [
        "https://drive.google.com/thumbnail?id=$fileId&sz=$sz",
        "https://lh3.googleusercontent.com/d/$fileId=$sz",
        "https://drive.google.com/uc?export=view&id=$fileId",
    ];

    foreach ($sources as $src) {
        $ch = curl_init($src);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (compatible; LUEPiN/1.0)',
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $type = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);

        if ($code === 200 && is_string($body) && $body !== '' && strpos($type, 'image/') === 0) {
            @file_put_contents($cacheBin, $body, LOCK_EX);
            @file_put_contents($cacheType, $type, LOCK_EX);
            return ['body' => $body, 'type' => $type, 'cached' => false];
        }
    }
    return null;
}
