<?php
/**
 * Import listing CSV ทั้งไฟล์ → owners
 * ข้ามรหัสที่มีใน DB แล้ว (ไม่อัปเดตซ้ำ)
 *
 * Usage: php tools/import_listing_csv_rest.php [user_id]
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/lib/listing_csv_import.php';
require_once dirname(__DIR__) . '/lib/contact_normalize.php';
require_once dirname(__DIR__) . '/lib/map_coords.php';
require_once dirname(__DIR__) . '/lib/gdrive_cover.php';
require_once dirname(__DIR__) . '/lib/gdrive_cover_resolver.php';

@set_time_limit(0);

$userId = (int)($argv[1] ?? 8);

$candidates = [
    'c:/Users/ningp/Downloads/Listing Tan - ชีต1 (1).csv',
    'c:/Users/ningp/Downloads/Listing Tan - ชีต1.csv',
];
$path = '';
foreach ($candidates as $cand) {
    if (is_readable($cand)) {
        if ($path === '' || filemtime($cand) > filemtime($path)) {
            $path = $cand;
        }
    }
}
if ($path === '') {
    fwrite(STDERR, "CSV not readable\n");
    exit(1);
}

$stmt = $conn->prepare('SELECT id, user_name, encryption_key, google_drive_id FROM users WHERE id = ? LIMIT 1');
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
$stmt->close();
if (!$user) {
    fwrite(STDERR, "user_id=$userId not found\n");
    exit(1);
}
$key = $user['encryption_key'];
$driveRoot = trim((string)($user['google_drive_id'] ?? ''));
$driveApiKey = defined('GOOGLE_DRIVE_API_KEY') ? trim((string)GOOGLE_DRIVE_API_KEY) : '';

$chkCol = $conn->query("SHOW COLUMNS FROM owners LIKE 'is_corner_unit'");
if ($chkCol && $chkCol->num_rows === 0) {
    $conn->query("ALTER TABLE owners ADD COLUMN is_corner_unit TINYINT DEFAULT NULL COMMENT '1=หลังมุม 0=ไม่ใช่หลังมุม'");
}

function enc_or_null($val, $key) {
    return ($val === null || $val === '') ? null : encrypt_data($val, $key);
}

$headerMap = [
    'code_listing' => 'code_list',
    'status' => 'sales_status',
    'วันที่รับลิส' => 'listing_date_raw',
    'สถานะลงการตลาด' => 'marketing_status',
    'วันที่ลงการตลาด' => 'marketing_date_raw',
    'property type' => 'property_type',
    'property name (th)' => 'project_name_th',
    'property name (en)' => 'project_name_en',
    "owner's name" => 'owner_name',
    "owner's tel" => 'phone',
    "owner's line" => 'line_id',
    'area' => 'zone',
    'รถไฟฟ้า' => 'bts_mrt_srt',
    'bed' => 'bed',
    'bath' => 'bath',
    'unit no.' => 'unit_no',
    'unit no' => 'unit_no',
    'rai ไร่' => 'area_rai',
    'ngan งาน' => 'area_ngan',
    'sq.w. ตร.ว.' => 'area_sqwa',
    'sq.m. ตร.ม.' => 'area_sqm',
    'floor' => 'floor',
    'parking' => 'parking',
    'corner unit' => 'corner_unit',
    'direction' => 'direction',
    'asking price' => 'asking_price',
    'rental price' => 'rental_price',
    'net' => 'net_price',
    'price remark' => 'selling_condition',
    'photos' => 'photos_link',
    'map' => 'map_url',
    'date update' => 'last_contact_date_raw',
    'detail update' => 'contact_summary',
    'remark' => 'incomplete_details',
];

$existing = [];
$ex = $conn->prepare('SELECT code_list FROM owners WHERE user_id = ?');
$ex->bind_param('i', $userId);
$ex->execute();
$res = $ex->get_result();
while ($row = $res->fetch_assoc()) {
    $existing[ListingCsvImport::normalizeCodeList($row['code_list'])] = true;
}
$ex->close();

$fh = ListingCsvImport::openCsv($path);
$headerRow = fgetcsv($fh);
if ($headerRow === false) {
    fwrite(STDERR, "CSV header missing\n");
    exit(1);
}
$idx = [];
foreach ($headerRow as $i => $h) {
    $norm = ListingCsvImport::normalizeHeader((string)$h);
    if (isset($headerMap[$norm])) {
        $idx[$headerMap[$norm]] = $i;
    }
}

$get = static function (array $cells, array $idx, string $field): string {
    if (!isset($idx[$field])) {
        return '';
    }
    return ListingCsvImport::cleanCell($cells[$idx[$field]] ?? '');
};

echo "=== Import REST listings → {$user['user_name']} (user_id=$userId) ===\n";
echo "CSV: $path\n";
echo "Already in DB: " . count($existing) . " (ข้าม ไม่เขียนทับ)\n\n";

$inserted = 0;
$skippedExisting = 0;
$skippedInvalid = 0;
$coverOk = 0;
$fail = 0;
$line = 1;

$ins = $conn->prepare(
    'INSERT INTO owners (
        user_id, code_list, owner_name_enc, project_name_th_enc, project_name_en_enc, project_enc,
        listing_date, marketing_status, marketing_date, property_type_enc,
        phone_enc, line_id_enc, zone_enc, location_grade_enc, bts_mrt_srt_enc,
        bed_enc, bath_enc, unit_no_enc, area_rai_enc, area_ngan_enc, area_sqwa_enc, area_sqm_enc,
        floor_enc, parking_enc, direction_enc, asking_price_enc, rental_price_enc, owner_asking_price_enc,
        map_url_enc, photos_link_enc, incomplete_details_enc, contact_summary_enc, last_contact_date,
        selling_timeline_enc, price_consult_enc, selling_reason_enc, sold_price_enc,
        availability_status, sales_status, owner_urgency, selling_condition, lat, lng, cover_image_url
    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)'
);

while (($cells = fgetcsv($fh)) !== false) {
    $line++;
    $code = ListingCsvImport::normalizeCodeList($get($cells, $idx, 'code_list'));
    if ($code === '') {
        continue;
    }
    if (isset($existing[$code])) {
        $skippedExisting++;
        continue;
    }

    $ownerName = $get($cells, $idx, 'owner_name');
    if ($ownerName === '') {
        $skippedInvalid++;
        echo "SKIP L$line $code — ไม่มีชื่อ Owner\n";
        continue;
    }

    $phone = ListingCsvImport::cleanPhone($get($cells, $idx, 'phone'));
    $contacts = repair_owner_contacts([
        'phone' => $phone,
        'line_id' => $get($cells, $idx, 'line_id'),
        'zone' => $get($cells, $idx, 'zone'),
    ]);
    $phoneFinal = $contacts['phone'] !== '' ? $contacts['phone'] : $phone;
    $projectTh = $get($cells, $idx, 'project_name_th');
    $projectEn = $get($cells, $idx, 'project_name_en');
    $projectLegacy = $projectEn !== '' ? $projectEn : $projectTh;
    $sellCond = $get($cells, $idx, 'selling_condition');
    if ($sellCond === '') {
        $sellCond = '50/50 Transfer Fee';
    }
    $photosLink = $get($cells, $idx, 'photos_link');
    $mapUrl = $get($cells, $idx, 'map_url');
    $corner = ListingCsvImport::normalizeCornerUnit($get($cells, $idx, 'corner_unit'));

    $coverResolved = gdrive_resolve_cover_file_url(
        $photosLink,
        $code,
        $driveRoot !== '' ? $driveRoot : null,
        $driveApiKey !== '' ? $driveApiKey : null
    );
    $coverUrl = $coverResolved !== '' ? $coverResolved : null;
    [$ownerLat, $ownerLng] = map_coords_for_import($mapUrl);

    $ownerNameEnc = enc_or_null($ownerName, $key);
    $projectThEnc = enc_or_null($projectTh, $key);
    $projectEnEnc = enc_or_null($projectEn, $key);
    $projectEnc = enc_or_null($projectLegacy, $key);
    $phoneEnc = enc_or_null($phoneFinal, $key);
    $lineEnc = enc_or_null($contacts['line_id'], $key);
    $propEnc = enc_or_null($get($cells, $idx, 'property_type'), $key);
    $zoneEnc = enc_or_null($contacts['zone'] !== '' ? $contacts['zone'] : $get($cells, $idx, 'zone'), $key);
    $gradeEnc = null;
    $btsEnc = enc_or_null($get($cells, $idx, 'bts_mrt_srt'), $key);
    $bedEnc = enc_or_null($get($cells, $idx, 'bed'), $key);
    $bathEnc = enc_or_null($get($cells, $idx, 'bath'), $key);
    $unitEnc = enc_or_null($get($cells, $idx, 'unit_no'), $key);
    $raiEnc = enc_or_null($get($cells, $idx, 'area_rai'), $key);
    $nganEnc = enc_or_null($get($cells, $idx, 'area_ngan'), $key);
    $sqwaEnc = enc_or_null(ListingCsvImport::cleanPrice($get($cells, $idx, 'area_sqwa')), $key);
    $sqmEnc = enc_or_null(ListingCsvImport::cleanPrice($get($cells, $idx, 'area_sqm')), $key);
    $floorEnc = enc_or_null($get($cells, $idx, 'floor'), $key);
    $parkEnc = enc_or_null($get($cells, $idx, 'parking'), $key);
    $dirEnc = enc_or_null($get($cells, $idx, 'direction'), $key);
    $askEnc = enc_or_null(ListingCsvImport::cleanPrice($get($cells, $idx, 'asking_price')), $key);
    $rentEnc = enc_or_null(ListingCsvImport::cleanPrice($get($cells, $idx, 'rental_price')), $key);
    $ownerAskEnc = enc_or_null(ListingCsvImport::cleanPrice($get($cells, $idx, 'net_price')), $key);
    $mapEnc = enc_or_null($mapUrl, $key);
    $photosEnc = enc_or_null($photosLink, $key);
    $incEnc = enc_or_null($get($cells, $idx, 'incomplete_details'), $key);
    $contactEnc = enc_or_null($get($cells, $idx, 'contact_summary'), $key);
    $timelineEnc = null;
    $consultEnc = null;
    $reasonEnc = null;
    $soldPriceEnc = null;

    $listingDate = ListingCsvImport::parseDate($get($cells, $idx, 'listing_date_raw')) ?? date('Y-m-d');
    $marketingStatus = $get($cells, $idx, 'marketing_status');
    $marketingStatus = $marketingStatus !== '' ? $marketingStatus : null;
    $marketingDate = ListingCsvImport::parseDate($get($cells, $idx, 'marketing_date_raw'));
    $lastContact = ListingCsvImport::parseDate($get($cells, $idx, 'last_contact_date_raw'));
    $salesStatus = $get($cells, $idx, 'sales_status') ?: 'Sale';
    $avail = 'ยังขายอยู่';
    $urgency = null;

    $ins->bind_param(
        'issssssssssssssssssssssssssssssssssssssssdds',
        $userId, $code, $ownerNameEnc, $projectThEnc, $projectEnEnc, $projectEnc,
        $listingDate, $marketingStatus, $marketingDate, $propEnc,
        $phoneEnc, $lineEnc, $zoneEnc, $gradeEnc, $btsEnc,
        $bedEnc, $bathEnc, $unitEnc, $raiEnc, $nganEnc, $sqwaEnc, $sqmEnc,
        $floorEnc, $parkEnc, $dirEnc, $askEnc, $rentEnc, $ownerAskEnc,
        $mapEnc, $photosEnc, $incEnc, $contactEnc, $lastContact,
        $timelineEnc, $consultEnc, $reasonEnc, $soldPriceEnc,
        $avail, $salesStatus, $urgency, $sellCond, $ownerLat, $ownerLng, $coverUrl
    );

    if (!$ins->execute()) {
        $fail++;
        echo "FAIL $code: " . $ins->error . "\n";
        continue;
    }

    if ($corner === null) {
        $cu = $conn->prepare('UPDATE owners SET is_corner_unit = NULL WHERE user_id = ? AND code_list = ?');
        $cu->bind_param('is', $userId, $code);
    } else {
        $cu = $conn->prepare('UPDATE owners SET is_corner_unit = ? WHERE user_id = ? AND code_list = ?');
        $cu->bind_param('iis', $corner, $userId, $code);
    }
    $cu->execute();
    $cu->close();

    if ($ownerLat !== null && $ownerLng !== null) {
        owner_sync_lead_coords($conn, $userId, $code, $ownerLat, $ownerLng);
    }

    $existing[$code] = true;
    $inserted++;
    if ($coverUrl) {
        $coverOk++;
    }
    $cornerNote = $corner === null ? '-' : ($corner === 1 ? 'มุม' : 'ไม่มุม');
    $photoNote = $photosLink !== '' ? 'P' : '-';
    $cNote = $coverUrl ? 'C' : '-';
    echo sprintf("[%3d] + %-18s %-14s %s%s %s\n", $inserted, $code, $ownerName, $photoNote, $cNote, $cornerNote);
}

fclose($fh);
$ins->close();

$total = (int)$conn->query("SELECT COUNT(*) c FROM owners WHERE user_id = $userId")->fetch_assoc()['c'];
echo "\n=== Done ===\n";
echo "Inserted: $inserted\n";
echo "Skipped existing: $skippedExisting\n";
echo "Skipped invalid: $skippedInvalid\n";
echo "Failed: $fail\n";
echo "Covers resolved: $coverOk / $inserted\n";
echo "Owners now for user_id=$userId: $total\n";
echo "Preview: http://localhost/Ai%20agent%20Line%20OA/_dev_preview.php?user_id=$userId\n";
