<?php
/**
 * Import listing CSV แบบเลือก — ค่าเริ่มต้นข้าม Sold/Cancel
 *
 * Usage:
 *   php tools/import_listing_csv_filtered.php --user=8 --file="C:/path/file.csv"
 *   php tools/import_listing_csv_filtered.php --user=8 --prefixes=DIT,BEAM
 *   php tools/import_listing_csv_filtered.php --user=8 --codes=DIT009,BEAM505
 *   php tools/import_listing_csv_filtered.php --user=8 --from-leads
 *   php tools/import_listing_csv_filtered.php --user=8 --include-closed
 *   php tools/import_listing_csv_filtered.php --user=8 --dry-run
 */
require_once dirname(__DIR__) . '/config.php';
require_once dirname(__DIR__) . '/lib/listing_csv_import.php';
require_once dirname(__DIR__) . '/lib/contact_normalize.php';
require_once dirname(__DIR__) . '/lib/map_coords.php';
require_once dirname(__DIR__) . '/lib/gdrive_cover.php';
require_once dirname(__DIR__) . '/lib/gdrive_cover_resolver.php';

@set_time_limit(0);

$opts = [
    'user' => 8,
    'file' => '',
    'prefixes' => '',
    'codes' => '',
    'from_leads' => false,
    'include_closed' => false,
    'dry_run' => false,
];

foreach (array_slice($argv, 1) as $arg) {
    if ($arg === '--from-leads') {
        $opts['from_leads'] = true;
        continue;
    }
    if ($arg === '--include-closed') {
        $opts['include_closed'] = true;
        continue;
    }
    if ($arg === '--dry-run') {
        $opts['dry_run'] = true;
        continue;
    }
    if (str_starts_with($arg, '--user=')) {
        $opts['user'] = (int)substr($arg, 7);
        continue;
    }
    if (str_starts_with($arg, '--file=')) {
        $opts['file'] = substr($arg, 7);
        continue;
    }
    if (str_starts_with($arg, '--prefixes=')) {
        $opts['prefixes'] = substr($arg, 11);
        continue;
    }
    if (str_starts_with($arg, '--codes=')) {
        $opts['codes'] = substr($arg, 8);
        continue;
    }
    if (ctype_digit($arg)) {
        $opts['user'] = (int)$arg;
    }
}

$userId = (int)$opts['user'];
$path = trim((string)$opts['file']);
if ($path === '') {
    $candidates = [
        'c:/Users/ningp/Downloads/Listing Tan - ชีต1 (1).csv',
        'c:/Users/ningp/Downloads/Listing Tan - ชีต1.csv',
    ];
    foreach ($candidates as $cand) {
        if (is_readable($cand) && ($path === '' || filemtime($cand) > filemtime($path))) {
            $path = $cand;
        }
    }
}
if ($path === '' || !is_readable($path)) {
    fwrite(STDERR, "CSV not readable. Pass --file=...\n");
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

$parseOpts = [
    'skip_closed' => !$opts['include_closed'],
];
if ($opts['prefixes'] !== '') {
    $parseOpts['prefixes'] = $opts['prefixes'];
}
if ($opts['codes'] !== '') {
    $parseOpts['codes'] = $opts['codes'];
}
if ($opts['from_leads']) {
    $missing = ListingCsvImport::leadCodesMissingFromOwners($conn, $userId);
    if ($missing === []) {
        echo "ไม่มีรหัสจาก Lead ที่ยังขาดในคลัง owners (user_id=$userId)\n";
        exit(0);
    }
    echo 'From leads (missing): ' . implode(', ', array_keys($missing)) . "\n";
    $parseOpts['codes'] = $missing;
}

try {
    $parsed = ListingCsvImport::parse($path, $parseOpts);
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}

$existing = [];
$ex = $conn->prepare('SELECT code_list FROM owners WHERE user_id = ?');
$ex->bind_param('i', $userId);
$ex->execute();
$res = $ex->get_result();
while ($row = $res->fetch_assoc()) {
    $existing[ListingCsvImport::normalizeCodeList($row['code_list'])] = true;
}
$ex->close();

function enc_or_null($val, $key) {
    return ($val === null || $val === '') ? null : encrypt_data($val, $key);
}

echo "=== Selective listing import → {$user['user_name']} (user_id=$userId) ===\n";
echo "CSV: $path\n";
echo 'Filter: skip_closed=' . (!empty($parsed['filter']['skip_closed']) ? 'yes' : 'no');
$pf = $parsed['filter']['prefixes'] ?? [];
if ($pf) {
    echo ' prefixes=' . implode(',', $pf);
}
echo ' codes_filter=' . (int)($parsed['filter']['codes_count'] ?? 0);
echo $opts['dry_run'] ? " dry-run\n" : "\n";
echo 'Ready rows: ' . count($parsed['rows']) . ' / data rows ' . (int)$parsed['total_data_rows'] . "\n";
echo 'Skipped parse: ' . count($parsed['skipped']) . "\n\n";

if ($opts['dry_run']) {
    foreach (array_slice($parsed['rows'], 0, 30) as $r) {
        echo sprintf(
            "DRY  %-18s %-16s %s\n",
            $r['code_list'],
            $r['sales_status'],
            $r['owner_name']
        );
    }
    if (count($parsed['rows']) > 30) {
        echo '... +' . (count($parsed['rows']) - 30) . " more\n";
    }
    exit(0);
}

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

$inserted = 0;
$skippedExisting = 0;
$fail = 0;
$coverOk = 0;

foreach ($parsed['rows'] as $r) {
    $code = (string)$r['code_list'];
    if (isset($existing[$code])) {
        $skippedExisting++;
        continue;
    }

    $contacts = repair_owner_contacts([
        'phone' => $r['phone'],
        'line_id' => $r['line_id'],
        'zone' => $r['zone'],
    ]);
    $phoneFinal = $contacts['phone'] !== '' ? $contacts['phone'] : $r['phone'];
    $projectLegacy = $r['project_name_en'] !== '' ? $r['project_name_en'] : $r['project_name_th'];
    $photosLink = (string)$r['photos_link'];
    $mapUrl = (string)$r['map_url'];
    $corner = $r['is_corner_unit'];

    $coverResolved = gdrive_resolve_cover_file_url(
        $photosLink,
        $code,
        $driveRoot !== '' ? $driveRoot : null,
        $driveApiKey !== '' ? $driveApiKey : null
    );
    $coverUrl = $coverResolved !== '' ? $coverResolved : null;
    [$ownerLat, $ownerLng] = map_coords_for_import($mapUrl);

    $ownerNameEnc = enc_or_null($r['owner_name'], $key);
    $projectThEnc = enc_or_null($r['project_name_th'], $key);
    $projectEnEnc = enc_or_null($r['project_name_en'], $key);
    $projectEnc = enc_or_null($projectLegacy, $key);
    $phoneEnc = enc_or_null($phoneFinal, $key);
    $lineEnc = enc_or_null($contacts['line_id'], $key);
    $propEnc = enc_or_null($r['property_type'], $key);
    $zoneEnc = enc_or_null($contacts['zone'] !== '' ? $contacts['zone'] : $r['zone'], $key);
    $gradeEnc = null;
    $btsEnc = enc_or_null($r['bts_mrt_srt'], $key);
    $bedEnc = enc_or_null($r['bed'], $key);
    $bathEnc = enc_or_null($r['bath'], $key);
    $unitEnc = enc_or_null($r['unit_no'], $key);
    $raiEnc = enc_or_null($r['area_rai'], $key);
    $nganEnc = enc_or_null($r['area_ngan'], $key);
    $sqwaEnc = enc_or_null($r['area_sqwa'], $key);
    $sqmEnc = enc_or_null($r['area_sqm'], $key);
    $floorEnc = enc_or_null($r['floor'], $key);
    $parkEnc = enc_or_null($r['parking'], $key);
    $dirEnc = enc_or_null($r['direction'], $key);
    $askEnc = enc_or_null($r['asking_price'], $key);
    $rentEnc = enc_or_null($r['rental_price'], $key);
    $ownerAskEnc = enc_or_null($r['net_price'], $key);
    $mapEnc = enc_or_null($mapUrl, $key);
    $photosEnc = enc_or_null($photosLink, $key);
    $incEnc = enc_or_null($r['incomplete_details'], $key);
    $contactEnc = enc_or_null($r['contact_summary'], $key);
    $timelineEnc = null;
    $consultEnc = null;
    $reasonEnc = null;
    $soldPriceEnc = null;

    $listingDate = $r['listing_date'] ?: date('Y-m-d');
    $marketingStatus = $r['marketing_status'] !== '' ? $r['marketing_status'] : null;
    $marketingDate = $r['marketing_date'] ?: null;
    $lastContact = $r['last_contact_date'] ?: null;
    $salesStatus = $r['sales_status'] ?: 'Sale';
    $avail = $r['availability_status'] ?: ListingCsvImport::availabilityFromSalesStatus($salesStatus);
    $urgency = null;
    $sellCond = $r['selling_condition'] ?: '50/50 Transfer Fee';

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
    echo sprintf("[%3d] + %-18s %s\n", $inserted, $code, $r['owner_name']);
}

$ins->close();
$total = (int)$conn->query("SELECT COUNT(*) c FROM owners WHERE user_id = $userId")->fetch_assoc()['c'];
echo "\n=== Done ===\n";
echo "Inserted: $inserted\n";
echo "Skipped existing: $skippedExisting\n";
echo "Failed: $fail\n";
echo "Covers: $coverOk / $inserted\n";
echo "Owners now: $total\n";
