<?php
/**
 * Import listing CSV เฉพาะรหัสที่ระบุ → owners
 * Usage: php tools/import_listing_csv_selected.php [user_id]
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/lib/listing_csv_import.php';
require_once dirname(__DIR__) . '/lib/contact_normalize.php';
require_once dirname(__DIR__) . '/lib/map_coords.php';
require_once dirname(__DIR__) . '/lib/gdrive_cover.php';
require_once dirname(__DIR__) . '/lib/gdrive_cover_resolver.php';

$userId = (int)($argv[1] ?? 8);
$codes = [
    'TAN900',
    'TAN901',
    'TAN902',
    'TAN903',
    'TAN904',
    'TAN905(AMPK033)',
    'TAN906',
];
$codeSet = [];
foreach ($codes as $c) {
    $codeSet[ListingCsvImport::normalizeCodeList($c)] = true;
}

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
    fwrite(STDERR, "CSV not readable. Tried:\n- " . implode("\n- ", $candidates) . "\n");
    exit(1);
}
echo "Using CSV: $path (mtime " . date('Y-m-d H:i:s', filemtime($path)) . ")\n";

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

$byCode = [];
$line = 1;
while (($cells = fgetcsv($fh)) !== false) {
    $line++;
    $code = ListingCsvImport::normalizeCodeList($get($cells, $idx, 'code_list'));
    if ($code === '' || !isset($codeSet[$code])) {
        continue;
    }
    $ownerName = $get($cells, $idx, 'owner_name');
    if ($ownerName === '') {
        fwrite(STDERR, "Skip $code line $line: owner name empty\n");
        continue;
    }

    $phone = ListingCsvImport::cleanPhone($get($cells, $idx, 'phone'));
    $contacts = repair_owner_contacts([
        'phone' => $phone,
        'line_id' => $get($cells, $idx, 'line_id'),
        'zone' => $get($cells, $idx, 'zone'),
    ]);
    $projectTh = $get($cells, $idx, 'project_name_th');
    $projectEn = $get($cells, $idx, 'project_name_en');
    $sellCond = $get($cells, $idx, 'selling_condition');
    if ($sellCond === '') {
        $sellCond = '50/50 Transfer Fee';
    }

    $byCode[$code] = [
        'source_line' => $line,
        'code_list' => $code,
        'sales_status' => $get($cells, $idx, 'sales_status') ?: 'Sale',
        'listing_date' => ListingCsvImport::parseDate($get($cells, $idx, 'listing_date_raw')) ?? date('Y-m-d'),
        'marketing_status' => $get($cells, $idx, 'marketing_status'),
        'marketing_date' => ListingCsvImport::parseDate($get($cells, $idx, 'marketing_date_raw')),
        'property_type' => $get($cells, $idx, 'property_type'),
        'project_name_th' => $projectTh,
        'project_name_en' => $projectEn,
        'owner_name' => $ownerName,
        'phone' => $contacts['phone'] !== '' ? $contacts['phone'] : $phone,
        'line_id' => $contacts['line_id'],
        'zone' => $contacts['zone'] !== '' ? $contacts['zone'] : $get($cells, $idx, 'zone'),
        'bts_mrt_srt' => $get($cells, $idx, 'bts_mrt_srt'),
        'bed' => $get($cells, $idx, 'bed'),
        'bath' => $get($cells, $idx, 'bath'),
        'unit_no' => $get($cells, $idx, 'unit_no'),
        'area_rai' => $get($cells, $idx, 'area_rai'),
        'area_ngan' => $get($cells, $idx, 'area_ngan'),
        'area_sqwa' => ListingCsvImport::cleanPrice($get($cells, $idx, 'area_sqwa')),
        'area_sqm' => ListingCsvImport::cleanPrice($get($cells, $idx, 'area_sqm')),
        'floor' => $get($cells, $idx, 'floor'),
        'parking' => $get($cells, $idx, 'parking'),
        'corner_unit' => $get($cells, $idx, 'corner_unit'),
        'is_corner_unit' => ListingCsvImport::normalizeCornerUnit($get($cells, $idx, 'corner_unit')),
        'direction' => $get($cells, $idx, 'direction'),
        'asking_price' => ListingCsvImport::cleanPrice($get($cells, $idx, 'asking_price')),
        'rental_price' => ListingCsvImport::cleanPrice($get($cells, $idx, 'rental_price')),
        'net_price' => ListingCsvImport::cleanPrice($get($cells, $idx, 'net_price')),
        'selling_condition' => $sellCond,
        'photos_link' => $get($cells, $idx, 'photos_link'),
        'map_url' => $get($cells, $idx, 'map_url'),
        'last_contact_date' => ListingCsvImport::parseDate($get($cells, $idx, 'last_contact_date_raw')),
        'contact_summary' => $get($cells, $idx, 'contact_summary'),
        'incomplete_details' => $get($cells, $idx, 'incomplete_details'),
        'availability_status' => 'ยังขายอยู่',
    ];
}
fclose($fh);

echo "=== Import selected → {$user['user_name']} (user_id=$userId) ===\n";
foreach (array_keys($codeSet) as $c) {
    if (!isset($byCode[$c])) {
        echo "MISSING in CSV: $c\n";
    }
}

$conn->begin_transaction();
$ok = 0;
try {
    foreach (array_keys($codeSet) as $code) {
        if (!isset($byCode[$code])) {
            continue;
        }
        $o = $byCode[$code];

        $ownerNameEnc = enc_or_null($o['owner_name'], $key);
        $projectThEnc = enc_or_null($o['project_name_th'], $key);
        $projectEnEnc = enc_or_null($o['project_name_en'], $key);
        $projectLegacy = $o['project_name_en'] !== '' ? $o['project_name_en'] : $o['project_name_th'];
        $projectEnc = enc_or_null($projectLegacy, $key);
        $phoneEnc = enc_or_null($o['phone'], $key);
        $lineEnc = enc_or_null($o['line_id'], $key);
        $propEnc = enc_or_null($o['property_type'], $key);
        $zoneEnc = enc_or_null($o['zone'], $key);
        $btsEnc = enc_or_null($o['bts_mrt_srt'], $key);
        $bedEnc = enc_or_null($o['bed'], $key);
        $bathEnc = enc_or_null($o['bath'], $key);
        $unitEnc = enc_or_null($o['unit_no'], $key);
        $raiEnc = enc_or_null($o['area_rai'], $key);
        $nganEnc = enc_or_null($o['area_ngan'], $key);
        $sqwaEnc = enc_or_null($o['area_sqwa'], $key);
        $sqmEnc = enc_or_null($o['area_sqm'], $key);
        $floorEnc = enc_or_null($o['floor'], $key);
        $parkEnc = enc_or_null($o['parking'], $key);
        $dirEnc = enc_or_null($o['direction'], $key);
        $askEnc = enc_or_null($o['asking_price'], $key);
        $rentEnc = enc_or_null($o['rental_price'], $key);
        $ownerAskEnc = enc_or_null($o['net_price'], $key);
        $mapEnc = enc_or_null($o['map_url'], $key);
        $photosEnc = enc_or_null($o['photos_link'], $key);
        $incEnc = enc_or_null($o['incomplete_details'], $key);
        $contactEnc = enc_or_null($o['contact_summary'], $key);
        $gradeEnc = null;
        $timelineEnc = null;
        $consultEnc = null;
        $reasonEnc = null;
        $soldPriceEnc = null;
        $driveRoot = trim((string)($user['google_drive_id'] ?? ''));
        $driveApiKey = defined('GOOGLE_DRIVE_API_KEY') ? trim((string)GOOGLE_DRIVE_API_KEY) : '';
        $coverResolved = gdrive_resolve_cover_file_url(
            (string)($o['photos_link'] ?? ''),
            $code,
            $driveRoot !== '' ? $driveRoot : null,
            $driveApiKey !== '' ? $driveApiKey : null
        );
        $coverUrl = $coverResolved !== '' ? $coverResolved : null;
        [$ownerLat, $ownerLng] = map_coords_for_import(trim($o['map_url'] ?? ''));

        $listingDate = $o['listing_date'] ?? date('Y-m-d');
        $marketingStatus = $o['marketing_status'] !== '' ? $o['marketing_status'] : null;
        $marketingDate = $o['marketing_date'];
        $lastContact = $o['last_contact_date'];
        $salesStatus = $o['sales_status'] ?: 'Sale';
        $avail = $o['availability_status'] ?: 'ยังขายอยู่';
        $urgency = null;
        $sellCond = $o['selling_condition'] ?: '50/50 Transfer Fee';

        $chk = $conn->prepare('SELECT id FROM owners WHERE user_id = ? AND code_list = ? LIMIT 1');
        $chk->bind_param('is', $userId, $code);
        $chk->execute();
        $exists = $chk->get_result()->fetch_assoc();
        $chk->close();

        if ($exists) {
            $sql = 'UPDATE owners SET
                owner_name_enc=?, project_name_th_enc=?, project_name_en_enc=?, project_enc=?,
                listing_date=?, marketing_status=?, marketing_date=?, property_type_enc=?,
                phone_enc=?, line_id_enc=?, zone_enc=?, location_grade_enc=?, bts_mrt_srt_enc=?,
                bed_enc=?, bath_enc=?, unit_no_enc=?, area_rai_enc=?, area_ngan_enc=?, area_sqwa_enc=?, area_sqm_enc=?,
                floor_enc=?, parking_enc=?, direction_enc=?, asking_price_enc=?, rental_price_enc=?, owner_asking_price_enc=?,
                map_url_enc=?, photos_link_enc=?, incomplete_details_enc=?, contact_summary_enc=?, last_contact_date=?,
                selling_timeline_enc=?, price_consult_enc=?, selling_reason_enc=?, sold_price_enc=?,
                availability_status=?, sales_status=?, owner_urgency=?, selling_condition=?,
                lat=?, lng=?, cover_image_url=COALESCE(?, cover_image_url)
                WHERE id=?';
            $st = $conn->prepare($sql);
            $oid = (int)$exists['id'];
            $st->bind_param(
                'sssssssssssssssssssssssssssssssssssssssddsi',
                $ownerNameEnc, $projectThEnc, $projectEnEnc, $projectEnc,
                $listingDate, $marketingStatus, $marketingDate, $propEnc,
                $phoneEnc, $lineEnc, $zoneEnc, $gradeEnc, $btsEnc,
                $bedEnc, $bathEnc, $unitEnc, $raiEnc, $nganEnc, $sqwaEnc, $sqmEnc,
                $floorEnc, $parkEnc, $dirEnc, $askEnc, $rentEnc, $ownerAskEnc,
                $mapEnc, $photosEnc, $incEnc, $contactEnc, $lastContact,
                $timelineEnc, $consultEnc, $reasonEnc, $soldPriceEnc,
                $avail, $salesStatus, $urgency, $sellCond,
                $ownerLat, $ownerLng, $coverUrl,
                $oid
            );
        } else {
            $sql = 'INSERT INTO owners (
                user_id, code_list, owner_name_enc, project_name_th_enc, project_name_en_enc, project_enc,
                listing_date, marketing_status, marketing_date, property_type_enc,
                phone_enc, line_id_enc, zone_enc, location_grade_enc, bts_mrt_srt_enc,
                bed_enc, bath_enc, unit_no_enc, area_rai_enc, area_ngan_enc, area_sqwa_enc, area_sqm_enc,
                floor_enc, parking_enc, direction_enc, asking_price_enc, rental_price_enc, owner_asking_price_enc,
                map_url_enc, photos_link_enc, incomplete_details_enc, contact_summary_enc, last_contact_date,
                selling_timeline_enc, price_consult_enc, selling_reason_enc, sold_price_enc,
                availability_status, sales_status, owner_urgency, selling_condition, lat, lng, cover_image_url
            ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
            $st = $conn->prepare($sql);
            $st->bind_param(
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
        }

        if (!$st->execute()) {
            throw new RuntimeException("$code: " . $st->error);
        }
        $st->close();

        $corner = $o['is_corner_unit'];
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
        $ok++;
        $phoneNote = $o['phone'] !== '' ? $o['phone'] : '(ไม่มีเบอร์)';
        $cornerNote = $corner === null ? '-' : ($corner === 1 ? 'หลังมุม' : 'ไม่ใช่หลังมุม');
        $photoNote = trim((string)($o['photos_link'] ?? '')) !== '' ? 'photos=Y' : 'photos=N';
        $coverNote = $coverUrl ? 'cover=Y' : 'cover=N';
        echo "OK  $code | {$o['owner_name']} | $phoneNote | ask={$o['asking_price']} | $cornerNote | $photoNote | $coverNote\n";
    }
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    fwrite(STDERR, 'ROLLBACK: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "\nImported $ok / " . count($codeSet) . " → user_id=$userId\n";
echo "Preview: http://localhost/Ai%20agent%20Line%20OA/_dev_preview.php?user_id=$userId\n";
