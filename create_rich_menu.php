<?php
/**
 * สร้าง Rich Menu ปุ่มเดียว「เริ่ม」— แสดงถาวรด้านล่างแชท
 * กดแล้วเปิดเมนูหลัก (Quick Reply)
 *
 * Usage: php create_rich_menu.php
 * Optional: php create_rich_menu.php --link-user=8
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/lib/line_messaging.php';

function rich_menu_qr_postback(string $label, string $cmd): array
{
    return [
        'type' => 'postback',
        'label' => $label,
        'data' => 'action=qr&cmd=' . rawurlencode($cmd),
        'displayText' => $label,
    ];
}

/** สร้างรูปพื้นหลัง 2500×843 (compact) — โทนสว่าง ปุ่ม「เริ่มเลอ」อย่างเดียว */
function rich_menu_make_start_image(string $path): bool
{
    if (!function_exists('imagecreatetruecolor')) {
        echo "❌ PHP GD ไม่พร้อม — สร้างรูปไม่ได้\n";
        return false;
    }

    $w = 2500;
    $h = 843;
    $im = imagecreatetruecolor($w, $h);
    if ($im === false) {
        return false;
    }

    $bg = imagecolorallocate($im, 250, 250, 250);     // light
    $lime = imagecolorallocate($im, 226, 232, 0);     // #E2E800
    $textDark = imagecolorallocate($im, 20, 20, 20);
    $border = imagecolorallocate($im, 220, 220, 220);

    imagefilledrectangle($im, 0, 0, $w, $h, $bg);

    $bw = 1100;
    $bh = 300;
    $bx = (int)(($w - $bw) / 2);
    $by = (int)(($h - $bh) / 2);
    imagefilledrectangle($im, $bx, $by, $bx + $bw, $by + $bh, $lime);
    imagerectangle($im, $bx, $by, $bx + $bw, $by + $bh, $border);

    $font = '';
    $candidates = [
        __DIR__ . '/assets/fonts/NotoSansThai-Bold.ttf',
        'C:/Windows/Fonts/cordia.ttf',
        'C:/Windows/Fonts/cordiau.ttf',
        'C:/Windows/Fonts/angsana.ttf',
        'C:/Windows/Fonts/tahoma.ttf',
        'C:/Windows/Fonts/arial.ttf',
    ];
    foreach ($candidates as $c) {
        if (is_readable($c)) {
            $font = $c;
            break;
        }
    }

    if ($font !== '' && function_exists('imagettftext')) {
        $label = 'เริ่มเลอ';
        $size = 96;
        $box = imagettfbbox($size, 0, $font, $label);
        $tw = abs($box[2] - $box[0]);
        $th = abs($box[7] - $box[1]);
        $tx = (int)(($w - $tw) / 2);
        $ty = (int)(($h + $th) / 2) - 8;
        imagettftext($im, $size, 0, $tx, $ty, $textDark, $font, $label);
    } else {
        imagestring($im, 5, (int)(($w / 2) - 40), (int)(($h / 2) - 8), 'START', $textDark);
    }

    $ok = imagepng($im, $path, 6);
    imagedestroy($im);
    return (bool)$ok;
}

function createRichMenu(array $data): ?string
{
    $ch = curl_init('https://api.line.me/v2/bot/richmenu');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($data, JSON_UNESCAPED_UNICODE));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: application/json',
        'Authorization: Bearer ' . LINE_ACCESS_TOKEN,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($httpCode === 200) {
        $resObj = json_decode((string)$response, true);
        return $resObj['richMenuId'] ?? null;
    }
    echo "Error create: HTTP $httpCode | $response\n";
    return null;
}

function uploadRichMenuImage(string $richMenuId, string $imagePath): bool
{
    $mimeType = mime_content_type($imagePath) ?: 'image/png';
    if ($mimeType !== 'image/png' && $mimeType !== 'image/jpeg') {
        echo "Error: รูปต้องเป็น PNG/JPEG (ได้ $mimeType)\n";
        return false;
    }
    $ch = curl_init('https://api-data.line.me/v2/bot/richmenu/' . rawurlencode($richMenuId) . '/content');
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_POSTFIELDS, file_get_contents($imagePath));
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Content-Type: ' . $mimeType,
        'Authorization: Bearer ' . LINE_ACCESS_TOKEN,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200) {
        echo "Error upload: HTTP $httpCode | $response\n";
        return false;
    }
    return true;
}

function setDefaultRichMenu(string $richMenuId): bool
{
    $ch = curl_init('https://api.line.me/v2/bot/user/all/richmenu/' . rawurlencode($richMenuId));
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_POST, true);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . LINE_ACCESS_TOKEN,
    ]);
    $response = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($httpCode !== 200) {
        echo "Error default: HTTP $httpCode | $response\n";
        return false;
    }
    return true;
}

// ---- main ----
if (empty(LINE_ACCESS_TOKEN) || LINE_ACCESS_TOKEN === 'YOUR_LINE_CHANNEL_ACCESS_TOKEN') {
    fwrite(STDERR, "❌ ตั้งค่า LINE_ACCESS_TOKEN จริงก่อนรัน\n");
    exit(1);
}

$linkUserId = 0;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--link-user=')) {
        $linkUserId = (int)substr($arg, 12);
    }
}

$imagePath = __DIR__ . '/rich_menu_bg.png';
$forceImage = in_array('--force-image', $argv, true);
if (!$forceImage && is_readable($imagePath)) {
    echo "0. ใช้รูปที่มีอยู่แล้ว: $imagePath\n\n";
} else {
    echo "0. สร้างรูปพื้นหลังปุ่ม「เริ่ม」...\n";
    if (!rich_menu_make_start_image($imagePath)) {
        if (is_readable($imagePath)) {
            echo "⚠️ GD ไม่พร้อม — ใช้รูปที่มีอยู่แล้วต่อ\n\n";
        } else {
            fwrite(STDERR, "❌ สร้างรูปไม่สำเร็จ และไม่มี rich_menu_bg.png\n");
            exit(1);
        }
    } else {
        echo "✅ บันทึก $imagePath\n\n";
    }
}

// Compact rich menu: ปุ่มเดียวเต็มพื้นที่
$richMenuData = [
    'size' => [
        'width' => 2500,
        'height' => 843,
    ],
    'selected' => true,
    'name' => 'LUEPiN Start',
    'chatBarText' => 'เมนู',
    'areas' => [
        [
            'bounds' => ['x' => 0, 'y' => 0, 'width' => 2500, 'height' => 843],
            'action' => rich_menu_qr_postback('เริ่มเลอ', 'menu'),
        ],
    ],
];

echo "1. สร้าง Rich Menu บน LINE...\n";
$richMenuId = createRichMenu($richMenuData);
if (!$richMenuId) {
    exit(1);
}
echo "✅ richMenuId=$richMenuId\n";
file_put_contents(__DIR__ . '/rich_menu_id.txt', $richMenuId);
echo "📝 บันทึก rich_menu_id.txt\n\n";

echo "2. อัปโหลดรูป...\n";
if (!uploadRichMenuImage($richMenuId, $imagePath)) {
    exit(1);
}
echo "✅ อัปโหลดรูปแล้ว\n\n";

echo "3. ตั้งเป็น Default Rich Menu...\n";
if (setDefaultRichMenu($richMenuId)) {
    echo "✅ ตั้ง default แล้ว (เพื่อนทุกคนจะเห็น)\n";
} else {
    echo "⚠️ ตั้ง default ไม่สำเร็จ — จะผูกทีละ user แทน\n";
}

if ($linkUserId > 0) {
    $st = $conn->prepare('SELECT line_user_id, user_name FROM users WHERE id = ? LIMIT 1');
    $st->bind_param('i', $linkUserId);
    $st->execute();
    $u = $st->get_result()->fetch_assoc();
    $st->close();
    if ($u && trim((string)$u['line_user_id']) !== '') {
        echo "4. ผูกเมนูให้ {$u['user_name']} ...\n";
        $ok = line_link_user_rich_menu($u['line_user_id']);
        echo $ok ? "✅ ผูกแล้ว\n" : "⚠️ ผูกไม่สำเร็จ\n";
    } else {
        echo "⚠️ ไม่พบ line_user_id ของ user_id=$linkUserId\n";
    }
}

echo "\nเสร็จแล้ว — เปิดแชทเลขา AI ควรเห็นแถบ「เมนู」ด้านล่าง กด「เริ่ม」แล้วจะขึ้น Quick Reply หลัก\n";
