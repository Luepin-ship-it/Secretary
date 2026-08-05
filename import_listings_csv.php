<?php
/**
 * Preview / import listing จาก CSV → ตาราง owners
 * ค่าเริ่มต้น: โหมด preview 10 แถว (ยังไม่เขียน DB)
 *
 * URL: import_listings_csv.php
 */
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/brand_mark.php';
require_once __DIR__ . '/lib/listing_csv_import.php';

auth_require_login();
$user = auth_current_user($conn);
if (!$user) {
    header('Location: login.php');
    exit;
}

$defaultCandidates = [
    'C:\\Users\\ningp\\Downloads\\Listing Tan - ชีต1 (1).csv',
    'C:\\Users\\ningp\\Downloads\\Listing Tan - ชีต1.csv',
];
$defaultPath = $defaultCandidates[0];
foreach ($defaultCandidates as $cand) {
    if (is_readable($cand) && (!is_readable($defaultPath) || filemtime($cand) >= filemtime($defaultPath))) {
        $defaultPath = $cand;
    }
}
$previewLimit = max(5, min(20, (int)($_REQUEST['n'] ?? 10)));
$error = '';
$parsed = null;
$sourceLabel = '';
$uploadedTmp = '';

$req = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : $_GET;
// ค่าเริ่มต้นข้าม Sold/Cancel — ติ๊ก include_closed เพื่อนำเข้าด้วย
$skipClosed = empty($req['include_closed']);
$filterPrefixes = trim((string)($req['prefixes'] ?? ''));
$filterCodes = trim((string)($req['codes'] ?? ''));
$fromLeads = !empty($req['from_leads']);

$parseOpts = ['skip_closed' => $skipClosed];
if ($filterPrefixes !== '') {
    $parseOpts['prefixes'] = $filterPrefixes;
}
if ($filterCodes !== '') {
    $parseOpts['codes'] = $filterCodes;
}
if ($fromLeads) {
    $missing = ListingCsvImport::leadCodesMissingFromOwners($conn, (int)$user['id']);
    if ($missing === []) {
        $error = 'โหมดตาม Lead: ไม่มีรหัสจาก Lead ที่ยังขาดในคลังทรัพย์ของคุณ';
    } else {
        $parseOpts['codes'] = $missing;
    }
}

if ($error === '') {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_FILES['csv']['tmp_name']) && is_uploaded_file($_FILES['csv']['tmp_name'])) {
        $uploadedTmp = $_FILES['csv']['tmp_name'];
        $sourceLabel = $_FILES['csv']['name'] ?? 'uploaded.csv';
        try {
            $parsed = ListingCsvImport::parse($uploadedTmp, $parseOpts);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    } elseif (is_readable($defaultPath)) {
        $sourceLabel = $defaultPath;
        try {
            $parsed = ListingCsvImport::parse($defaultPath, $parseOpts);
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }
    } else {
        $error = 'ยังไม่มีไฟล์ — อัปโหลด CSV หรือวางไฟล์ที่: ' . $defaultPath;
    }
}

$previewRows = $parsed ? array_slice($parsed['rows'], 0, $previewLimit) : [];
$skippedPreview = $parsed ? array_slice($parsed['skipped'], 0, 20) : [];
$skipPhone = 0;
$skipOwner = 0;
$skipClosedCount = 0;
$skipFilter = 0;
$skipOther = 0;
if ($parsed) {
    foreach ($parsed['skipped'] as $s) {
        $reason = (string)($s['reason'] ?? '');
        if (str_contains($reason, 'เบอร์')) {
            $skipPhone++;
        } elseif (str_contains($reason, 'Owner') || str_contains($reason, 'ชื่อ')) {
            $skipOwner++;
        } elseif (str_contains($reason, 'Sold/Cancel')) {
            $skipClosedCount++;
        } elseif (str_contains($reason, 'prefix') || str_contains($reason, 'รายการรหัส')) {
            $skipFilter++;
        } else {
            $skipOther++;
        }
    }
}

function h($s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}
?>
<!doctype html>
<html lang="th">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>Preview CSV Listing</title>
  <script src="https://cdn.tailwindcss.com/3.4.17"></script>
  <link href="https://fonts.googleapis.com/css2?family=DM+Sans:wght@400;500;700&family=Noto+Sans+Thai:wght@400;500;700&display=swap" rel="stylesheet">
  <link href="<?php echo htmlspecialchars(brand_mark_font_link()); ?>" rel="stylesheet">
  <style>
    body {
      font-family: 'Noto Sans Thai', 'DM Sans', sans-serif;
      background: linear-gradient(180deg, #FAFAFA 0%, #F0F0F0 100%);
      color: #141414;
    }
    <?php echo brand_mark_css(); ?>
    table { border-collapse: collapse; }
    th, td { border-bottom: 1px solid #E5E5E5; }
    .mono { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; }
  </style>
</head>
<body class="min-h-screen p-4 sm:p-6">
  <div class="max-w-6xl mx-auto">
    <div class="flex items-center justify-between gap-3 mb-5">
      <div>
        <?php render_luepin_mark('md', 'light'); ?>
        <h1 class="text-xl font-bold mt-2">Preview CSV → Listing (owners)</h1>
        <p class="text-sm text-[#7A7A7A] mt-1">ดู mapping ก่อน import จริง — ตอนนี้ยังไม่เขียนฐานข้อมูล</p>
      </div>
      <a href="dashboard.php#products" class="text-sm underline text-[#4A4A4A] hover:text-[#141414]">← Dashboard</a>
    </div>

    <div class="bg-white border border-[#E5E5E5] rounded-2xl p-4 sm:p-5 shadow-sm mb-4">
      <form method="post" enctype="multipart/form-data" class="space-y-3">
        <div class="flex flex-col sm:flex-row gap-3 sm:items-end">
          <label class="flex-1 text-sm">
            <span class="font-bold text-[#141414]">อัปโหลด CSV</span>
            <input type="file" name="csv" accept=".csv,text/csv" class="mt-1 block w-full text-sm file:mr-3 file:py-2 file:px-3 file:rounded-lg file:border-0 file:bg-[#E2E800] file:text-[#141414] file:font-bold">
          </label>
          <button type="submit" class="h-10 px-4 rounded-xl bg-[#141414] text-white text-sm font-bold">อ่านไฟล์</button>
        </div>
        <div class="grid sm:grid-cols-2 gap-3 text-sm">
          <label class="block">
            <span class="font-bold text-[#141414]">Prefix ที่รับ (คั่นด้วย comma)</span>
            <input type="text" name="prefixes" value="<?php echo h($filterPrefixes); ?>" placeholder="เช่น DIT,BEAM,FEW" class="mt-1 w-full h-10 px-3 rounded-xl border border-[#E5E5E5]">
          </label>
          <label class="block">
            <span class="font-bold text-[#141414]">รหัสเฉพาะ (คั่นด้วย comma)</span>
            <input type="text" name="codes" value="<?php echo h($filterCodes); ?>" placeholder="เช่น DIT009,BEAM505" class="mt-1 w-full h-10 px-3 rounded-xl border border-[#E5E5E5]">
          </label>
        </div>
        <div class="flex flex-col sm:flex-row gap-3 text-sm">
          <label class="inline-flex items-center gap-2">
            <input type="checkbox" name="include_closed" value="1" <?php echo !$skipClosed ? 'checked' : ''; ?>>
            <span>รวม Sold / Cancel ด้วย <span class="text-[#7A7A7A]">(ค่าเริ่มต้นข้าม)</span></span>
          </label>
          <label class="inline-flex items-center gap-2">
            <input type="checkbox" name="from_leads" value="1" <?php echo $fromLeads ? 'checked' : ''; ?>>
            <span>เฉพาะรหัสจาก Lead ที่ยังไม่มีในคลัง</span>
          </label>
        </div>
      </form>
      <p class="text-xs text-[#7A7A7A] mt-3">
        ถ้าไม่อัปโหลด จะลองอ่านจาก path ค่าเริ่มต้นอัตโนมัติ<br>
        <span class="mono break-all"><?php echo h($defaultPath); ?></span><br>
        Import จริง: <span class="mono">php tools/import_listing_csv_filtered.php --user=<?php echo (int)$user['id']; ?> --from-leads</span>
      </p>
    </div>

    <?php if ($error !== ''): ?>
      <div class="mb-4 px-4 py-3 rounded-xl bg-red-50 border border-red-200 text-red-700 text-sm">
        <?php echo h($error); ?>
      </div>
    <?php endif; ?>

    <?php if ($parsed): ?>
      <div class="grid sm:grid-cols-2 lg:grid-cols-3 gap-3 mb-4">
        <div class="bg-white border border-[#E5E5E5] rounded-xl p-3 sm:col-span-2 lg:col-span-1">
          <p class="text-[10px] font-bold text-[#7A7A7A]">แหล่งไฟล์</p>
          <p class="text-xs mt-1 break-all"><?php echo h($sourceLabel); ?></p>
        </div>
        <div class="bg-white border border-[#E5E5E5] rounded-xl p-3">
          <p class="text-[10px] font-bold text-[#7A7A7A]">แถวมีรหัส</p>
          <p class="text-lg font-bold mt-1"><?php echo (int)$parsed['total_data_rows']; ?></p>
        </div>
        <div class="bg-white border border-[#E5E5E5] rounded-xl p-3">
          <p class="text-[10px] font-bold text-[#7A7A7A]">พร้อม import</p>
          <p class="text-lg font-bold mt-1 text-[#141414]"><?php echo count($parsed['rows']); ?></p>
        </div>
        <div class="bg-white border border-[#E5E5E5] rounded-xl p-3">
          <p class="text-[10px] font-bold text-[#7A7A7A]">ข้าม Sold/Cancel</p>
          <p class="text-lg font-bold mt-1"><?php echo (int)$skipClosedCount; ?></p>
        </div>
        <div class="bg-white border border-[#E5E5E5] rounded-xl p-3">
          <p class="text-[10px] font-bold text-[#7A7A7A]">ข้าม filter / อื่นๆ</p>
          <p class="text-lg font-bold mt-1"><?php echo (int)($skipPhone + $skipOwner + $skipFilter + $skipOther); ?></p>
          <p class="text-[10px] text-[#7A7A7A] mt-0.5">รหัสรับได้ทุก PREFIX+เลข</p>
        </div>
        <div class="bg-white border border-[#E5E5E5] rounded-xl p-3">
          <p class="text-[10px] font-bold text-[#7A7A7A]">แถวว่างท้ายไฟล์</p>
          <p class="text-lg font-bold mt-1 text-[#7A7A7A]"><?php echo (int)($parsed['empty_rows'] ?? 0); ?></p>
        </div>
      </div>

      <div class="bg-white border border-[#E5E5E5] rounded-2xl p-4 sm:p-5 shadow-sm mb-4">
        <div class="flex items-center justify-between gap-2 mb-3">
          <h2 class="font-bold">Preview <?php echo count($previewRows); ?> listing แรก</h2>
          <p class="text-xs text-[#7A7A7A]">บัญชี: <?php echo h($user['user_name'] ?? ''); ?> (id <?php echo (int)$user['id']; ?>)</p>
        </div>
        <p class="text-xs text-[#7A7A7A] mb-3">
          Mapping: Owner's Name → owner_name · Owner's Tel → phone (string) ·
          Property Name → project · Asking Price → asking_price (ตัด ,)
        </p>
        <div class="overflow-x-auto">
          <table class="w-full text-left text-xs min-w-[900px]">
            <thead>
              <tr class="text-[10px] uppercase tracking-wide text-[#7A7A7A]">
                <th class="py-2 pr-3">Line</th>
                <th class="py-2 pr-3">Code</th>
                <th class="py-2 pr-3">Owner</th>
                <th class="py-2 pr-3">Phone</th>
                <th class="py-2 pr-3">Project TH / EN</th>
                <th class="py-2 pr-3">Asking</th>
                <th class="py-2 pr-3">Rent</th>
                <th class="py-2 pr-3">Status</th>
                <th class="py-2">Type</th>
              </tr>
            </thead>
            <tbody>
              <?php foreach ($previewRows as $r): ?>
                <tr class="align-top">
                  <td class="py-2.5 pr-3 text-[#7A7A7A]"><?php echo (int)$r['source_line']; ?></td>
                  <td class="py-2.5 pr-3 mono font-bold"><?php echo h($r['code_list']); ?></td>
                  <td class="py-2.5 pr-3"><?php echo h($r['owner_name']); ?></td>
                  <td class="py-2.5 pr-3 mono"><?php echo h($r['phone']); ?></td>
                  <td class="py-2.5 pr-3">
                    <div><?php echo h($r['project_name_th'] ?: '—'); ?></div>
                    <div class="text-[#7A7A7A]"><?php echo h($r['project_name_en'] ?: '—'); ?></div>
                  </td>
                  <td class="py-2.5 pr-3 mono"><?php echo h($r['asking_price'] !== '' ? number_format((float)$r['asking_price']) : '—'); ?></td>
                  <td class="py-2.5 pr-3 mono"><?php echo h($r['rental_price'] !== '' ? number_format((float)$r['rental_price']) : '—'); ?></td>
                  <td class="py-2.5 pr-3"><?php echo h($r['sales_status']); ?></td>
                  <td class="py-2.5"><?php echo h($r['property_type']); ?></td>
                </tr>
              <?php endforeach; ?>
              <?php if (!$previewRows): ?>
                <tr><td colspan="9" class="py-6 text-center text-[#7A7A7A]">ไม่มีแถวที่ผ่าน validation</td></tr>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>

      <?php if ($skippedPreview): ?>
        <div class="bg-white border border-[#E5E5E5] rounded-2xl p-4 sm:p-5 shadow-sm mb-4">
          <h2 class="font-bold mb-2">แถวที่ข้าม (ตัวอย่าง <?php echo count($skippedPreview); ?> / <?php echo count($parsed['skipped']); ?>)</h2>
          <ul class="space-y-1.5 text-xs">
            <?php foreach ($skippedPreview as $s): ?>
              <li class="flex gap-2">
                <span class="mono text-[#7A7A7A] shrink-0">บรรทัด <?php echo (int)$s['line']; ?></span>
                <span class="font-bold"><?php echo h($s['reason']); ?></span>
                <span class="text-[#7A7A7A]">
                  code=<?php echo h($s['raw']['code'] ?? ''); ?> ·
                  owner=<?php echo h($s['raw']['owner_name'] ?? ''); ?> ·
                  phone=<?php echo h($s['raw']['phone'] ?? ''); ?>
                </span>
              </li>
            <?php endforeach; ?>
          </ul>
        </div>
      <?php endif; ?>

      <div class="bg-[#FFFDE6] border border-[#E2E800] rounded-2xl p-4 text-sm">
        <p class="font-bold">ขั้นถัดไป</p>
        <p class="text-[#4A4A4A] mt-1">
          เช็ก preview ว่าชื่อ / เบอร์ (มี 0 นำหน้า) / โครงการ / ราคา ตรงไหม
          ถ้าโอเค บอกให้ทำปุ่ม Import จริงเข้าบัญชีนี้ได้ — ตอนนี้ยังไม่ยัด DB
        </p>
      </div>
    <?php endif; ?>
  </div>
</body>
</html>
