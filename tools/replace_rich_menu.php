<?php
/**
 * สร้าง Rich Menu ใหม่จาก rich_menu_bg.png แล้วตั้ง default + ผูก user
 * Usage: php tools/replace_rich_menu.php [--link-user=8]
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/lib/line_messaging.php';

$linkUserId = 8;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--link-user=')) {
        $linkUserId = (int)substr($arg, 12);
    }
}

$imagePath = dirname(__DIR__) . '/rich_menu_bg.png';
if (!is_readable($imagePath)) {
    fwrite(STDERR, "missing rich_menu_bg.png\n");
    exit(1);
}

$oldIdFile = dirname(__DIR__) . '/rich_menu_id.txt';
$oldId = is_readable($oldIdFile) ? trim((string)file_get_contents($oldIdFile)) : '';

$data = [
    'size' => ['width' => 2500, 'height' => 843],
    'selected' => true,
    'name' => 'LUEPiN Start Light',
    'chatBarText' => 'เมนู',
    'areas' => [[
        'bounds' => ['x' => 0, 'y' => 0, 'width' => 2500, 'height' => 843],
        'action' => [
            'type' => 'postback',
            'label' => 'เริ่มเลอ',
            'data' => 'action=qr&cmd=menu',
            'displayText' => 'เริ่มเลอ',
        ],
    ]],
];

$ch = curl_init('https://api.line.me/v2/bot/richmenu');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE),
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'Authorization: Bearer ' . LINE_ACCESS_TOKEN,
    ],
]);
$res = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if ($code !== 200) {
    fwrite(STDERR, "create HTTP $code $res\n");
    exit(1);
}
$newId = json_decode((string)$res, true)['richMenuId'] ?? '';
if ($newId === '') {
    fwrite(STDERR, "no richMenuId\n");
    exit(1);
}
echo "created $newId\n";

$ch = curl_init('https://api-data.line.me/v2/bot/richmenu/' . rawurlencode($newId) . '/content');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_POSTFIELDS => file_get_contents($imagePath),
    CURLOPT_HTTPHEADER => [
        'Content-Type: image/png',
        'Authorization: Bearer ' . LINE_ACCESS_TOKEN,
    ],
]);
$res = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
if ($code !== 200) {
    fwrite(STDERR, "upload HTTP $code $res\n");
    exit(1);
}
echo "uploaded image\n";

$ch = curl_init('https://api.line.me/v2/bot/user/all/richmenu/' . rawurlencode($newId));
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . LINE_ACCESS_TOKEN],
]);
$res = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);
echo $code === 200 ? "default set\n" : "default FAIL HTTP $code $res\n";

file_put_contents($oldIdFile, $newId);
echo "saved rich_menu_id.txt\n";

if ($linkUserId > 0) {
    $st = $conn->prepare('SELECT line_user_id, user_name FROM users WHERE id = ? LIMIT 1');
    $st->bind_param('i', $linkUserId);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    $st->close();
    if ($u && trim((string)$u['line_user_id']) !== '') {
        $ok = line_link_user_rich_menu($u['line_user_id']);
        echo ($ok ? 'linked ' : 'link FAIL ') . $u['user_name'] . "\n";
    }
}

if ($oldId !== '' && $oldId !== $newId) {
    $ch = curl_init('https://api.line.me/v2/bot/richmenu/' . rawurlencode($oldId));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => 'DELETE',
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . LINE_ACCESS_TOKEN],
    ]);
    $res = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    echo $code === 200 ? "deleted old $oldId\n" : "delete old HTTP $code $res\n";
}

echo "OK\n";
