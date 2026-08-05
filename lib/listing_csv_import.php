<?php
/**
 * อ่าน CSV listing (รูปแบบ Listing Tan) → แถว owners ที่พร้อม preview/import
 */
require_once __DIR__ . '/tan_workbook_import.php';
require_once __DIR__ . '/contact_normalize.php';

class ListingCsvImport
{
    /** @var array<string,string> header ปกติ → ฟิลด์ภายใน */
    private const HEADER_MAP = [
        'code_listing' => 'code_list',
        'code listing' => 'code_list',
        'status' => 'sales_status',
        'วันที่รับลิส' => 'listing_date_raw',
        'สถานะลงการตลาด' => 'marketing_status',
        'วันที่ลงการตลาด' => 'marketing_date_raw',
        'property type' => 'property_type',
        'property name (th)' => 'project_name_th',
        'property name (en)' => 'project_name_en',
        "owner's name" => 'owner_name',
        'owner name' => 'owner_name',
        "owner's tel" => 'phone',
        'owner phone' => 'phone',
        'owner tel' => 'phone',
        "owner's line" => 'line_id',
        'owner line' => 'line_id',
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
        'view' => 'view',
        'direction' => 'direction',
        'original price' => 'original_price',
        'asking price' => 'asking_price',
        'selling price' => 'asking_price',
        'rental price' => 'rental_price',
        'net' => 'net_price',
        'price remark' => 'selling_condition',
        'photos' => 'photos_link',
        'map' => 'map_url',
        'date update' => 'last_contact_date_raw',
        'detail update' => 'contact_summary',
        // Remark จาก Sheet = หมายเหตุเพิ่มเติม (เก็บในคอลัมน์ incomplete_details_enc)
        'remark' => 'incomplete_details',
    ];

    public static function normalizeHeader(string $h): string
    {
        $h = preg_replace("/\s+/u", ' ', trim($h));
        $h = mb_strtolower($h, 'UTF-8');
        return $h;
    }

    /** ลบ BOM + อ่านเป็น UTF-8 */
    public static function openCsv(string $path)
    {
        if (!is_readable($path)) {
            throw new RuntimeException('อ่านไฟล์ไม่ได้: ' . $path);
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new RuntimeException('อ่านไฟล์ไม่ได้: ' . $path);
        }
        if (strncmp($raw, "\xEF\xBB\xBF", 3) === 0) {
            $raw = substr($raw, 3);
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $converted = @mb_convert_encoding($raw, 'UTF-8', 'Windows-874,TIS-620,ISO-8859-1');
            if (is_string($converted) && $converted !== '') {
                $raw = $converted;
            }
        }
        $tmp = fopen('php://temp', 'r+');
        fwrite($tmp, $raw);
        rewind($tmp);
        return $tmp;
    }

    public static function cleanCell($v): string
    {
        if ($v === null) {
            return '';
        }
        $v = (string)$v;
        $v = str_replace("\0", '', $v);
        $v = trim($v);
        // ห้ามแปลงเบอร์เป็น int — คืนเป็น string เสมอ
        return $v;
    }

    /**
     * Code_listing = รหัสทรัพย์ทุกแบบ (TAN / DIT / BEAM / อื่นๆ)
     * ไม่กรองตาม prefix — มีค่าในช่องก็ถือว่าเป็นรหัส
     */
    public static function normalizeCodeList(string $raw): string
    {
        $raw = self::cleanCell($raw);
        if ($raw === '') {
            return '';
        }
        // เก็บวงเล็บต่อท้ายเช่น DIT064(TPM024) — ตัดแค่ช่องว่างกลาง
        $raw = preg_replace('/\s+/u', '', $raw);
        return strtoupper($raw);
    }

    /** Sold / Cancel (และภาษาไทยที่พบบ่อย) — ไม่นับเป็นพอร์ตใช้งาน */
    public static function isClosedSalesStatus(string $raw): bool
    {
        $s = strtolower(str_replace([' ', '_'], '', trim($raw)));
        if ($s === '') {
            return false;
        }
        if (in_array($s, ['sold', 'cancel', 'cancelled', 'canceled'], true)) {
            return true;
        }
        if (preg_match('/ขายได้แล้ว|ขายแล้ว|ยกเลิก/u', $raw)) {
            return true;
        }
        return false;
    }

    public static function availabilityFromSalesStatus(string $sales): string
    {
        $s = strtolower(str_replace([' ', '_'], '', trim($sales)));
        if ($s === 'sold' || preg_match('/ขายได้แล้ว|ขายแล้ว/u', $sales)) {
            return 'ขายได้แล้ว';
        }
        if (in_array($s, ['cancel', 'cancelled', 'canceled'], true) || preg_match('/ยกเลิก/u', $sales)) {
            return 'ยกเลิกการขาย';
        }
        return 'ยังขายอยู่';
    }

    /**
     * @param list<string>|string $raw คั่นด้วย comma/ช่องว่าง
     * @return list<string> PREFIX ตัวพิมพ์ใหญ่
     */
    public static function parsePrefixList($raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $parts = preg_split('/[\s,;|]+/u', trim((string)$raw)) ?: [];
        }
        $out = [];
        foreach ($parts as $p) {
            $p = strtoupper(preg_replace('/[^A-Za-z]/', '', (string)$p) ?? '');
            if ($p !== '' && !in_array($p, $out, true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    /**
     * @param list<string>|string $raw
     * @return array<string,true> map รหัส normalize → true
     */
    public static function parseCodeAllowlist($raw): array
    {
        if (is_array($raw)) {
            $parts = $raw;
        } else {
            $parts = preg_split('/[\s,;|]+/u', trim((string)$raw)) ?: [];
        }
        $out = [];
        foreach ($parts as $c) {
            $norm = self::normalizeCodeList((string)$c);
            if ($norm === '') {
                $norm = TanWorkbookImport::normalizeListingCode((string)$c);
            }
            if ($norm !== '') {
                $out[$norm] = true;
                // ถ้ามีวงเล็บ เก็บทั้งแบบเต็มและแบบตัด
                $base = TanWorkbookImport::normalizeListingCode($norm);
                if ($base !== '' && $base !== $norm) {
                    $out[$base] = true;
                }
            }
        }
        return $out;
    }

    /**
     * รหัสจาก Lead ของ user ที่ยังไม่มีใน owners
     * @return array<string,true>
     */
    public static function leadCodesMissingFromOwners(mysqli $conn, int $userId): array
    {
        $have = [];
        $st = $conn->prepare('SELECT code_list FROM owners WHERE user_id = ?');
        if ($st) {
            $st->bind_param('i', $userId);
            $st->execute();
            $res = $st->get_result();
            while ($row = $res->fetch_assoc()) {
                $c = self::normalizeCodeList((string)($row['code_list'] ?? ''));
                if ($c !== '') {
                    $have[$c] = true;
                    $base = TanWorkbookImport::normalizeListingCode($c);
                    if ($base !== '') {
                        $have[$base] = true;
                    }
                }
            }
            $st->close();
        }

        $want = [];
        $st = $conn->prepare('SELECT owner_code FROM leads WHERE user_id = ? AND owner_code IS NOT NULL AND owner_code <> \'\'');
        if ($st) {
            $st->bind_param('i', $userId);
            $st->execute();
            $res = $st->get_result();
            while ($row = $res->fetch_assoc()) {
                $c = self::normalizeCodeList((string)($row['owner_code'] ?? ''));
                if ($c === '') {
                    $c = TanWorkbookImport::normalizeListingCode((string)($row['owner_code'] ?? ''));
                }
                if ($c === '') {
                    continue;
                }
                $base = TanWorkbookImport::normalizeListingCode($c) ?: $c;
                if (!isset($have[$c]) && !isset($have[$base])) {
                    $want[$c] = true;
                    if ($base !== $c) {
                        $want[$base] = true;
                    }
                }
            }
            $st->close();
        }
        return $want;
    }

    /** ลบจุลภาคในตัวเลขราคา แต่คงเป็น string */
    public static function cleanPrice(string $v): string
    {
        $v = self::cleanCell($v);
        if ($v === '') {
            return '';
        }
        $v = str_replace([',', ' '], '', $v);
        return $v;
    }

    /**
     * Corner Unit จาก CSV → 1=หลังมุม, 0=ไม่ใช่หลังมุม, null=ไม่ระบุ
     * @return int|null
     */
    public static function normalizeCornerUnit(string $v): ?int
    {
        $v = strtolower(self::cleanCell($v));
        if ($v === '') {
            return null;
        }
        if (in_array($v, ['true', '1', 'yes', 'y', 'ใช่', 'หลังมุม'], true)) {
            return 1;
        }
        if (in_array($v, ['false', '0', 'no', 'n', 'ไม่', 'ไม่ใช่', 'ไม่ใช่หลังมุม'], true)) {
            return 0;
        }
        return null;
    }

    /** เบอร์เป็น string — คงเลข 0 นำหน้า (ตัดเครื่องหมายได้ แต่ไม่ cast เป็น int) */
    public static function cleanPhone(string $v): string
    {
        $v = self::cleanCell($v);
        if ($v === '') {
            return '';
        }
        // คงรูปแบบเดิมถ้ามี 0 นำหน้าอยู่แล้ว แค่ trim
        // ถ้าเป็นตัวเลขล้วนยาวๆ ยังเก็บเป็น string
        return $v;
    }

    public static function parseDate(string $raw): ?string
    {
        $raw = self::cleanCell($raw);
        if ($raw === '') {
            return null;
        }
        if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})$#', $raw, $m)) {
            return sprintf('%04d-%02d-%02d', (int)$m[3], (int)$m[2], (int)$m[1]);
        }
        if (preg_match('#^\d{4}-\d{2}-\d{2}$#', $raw)) {
            return $raw;
        }
        $excel = TanWorkbookImport::excelDate($raw);
        return $excel;
    }

    /**
     * @param array{
     *   skip_closed?: bool,
     *   prefixes?: list<string>|string,
     *   codes?: list<string>|string|array<string,true>
     * } $opts
     * @return array{
     *   headers: string[],
     *   field_index: array<string,int>,
     *   rows: list<array<string,mixed>>,
     *   skipped: list<array{line:int,reason:string,raw:array}>,
     *   total_data_rows: int,
     *   empty_rows: int,
     *   filter: array{skip_closed:bool,prefixes:list<string>,codes_count:int}
     * }
     */
    public static function parse(string $path, array $opts = []): array
    {
        $skipClosed = array_key_exists('skip_closed', $opts) ? (bool)$opts['skip_closed'] : true;
        $prefixes = self::parsePrefixList($opts['prefixes'] ?? []);
        $codeAllow = [];
        if (isset($opts['codes'])) {
            $rawCodes = $opts['codes'];
            $isMap = is_array($rawCodes) && $rawCodes !== []
                && array_keys($rawCodes) !== range(0, count($rawCodes) - 1);
            if ($isMap) {
                foreach ($rawCodes as $k => $v) {
                    if (!$v) {
                        continue;
                    }
                    $norm = self::normalizeCodeList((string)$k);
                    if ($norm !== '') {
                        $codeAllow[$norm] = true;
                    }
                }
            } else {
                $codeAllow = self::parseCodeAllowlist($rawCodes);
            }
        }

        $fh = self::openCsv($path);
        $headerRow = fgetcsv($fh);
        if ($headerRow === false) {
            fclose($fh);
            throw new RuntimeException('ไฟล์ CSV ว่างหรือหัวตารางอ่านไม่ได้');
        }

        $headers = [];
        $fieldIndex = [];
        foreach ($headerRow as $i => $h) {
            $norm = self::normalizeHeader((string)$h);
            $headers[$i] = preg_replace("/\s+/u", ' ', trim((string)$h));
            if (isset(self::HEADER_MAP[$norm])) {
                $fieldIndex[self::HEADER_MAP[$norm]] = $i;
            }
        }

        $required = ['code_list', 'owner_name', 'phone'];
        foreach ($required as $need) {
            if (!isset($fieldIndex[$need])) {
                fclose($fh);
                throw new RuntimeException("ไม่พบคอลัมน์ที่ต้องมีสำหรับฟิลด์: {$need}");
            }
        }

        $rows = [];
        $skipped = [];
        $line = 1; // header
        $totalData = 0;
        $emptyRows = 0;

        while (($cells = fgetcsv($fh)) !== false) {
            $line++;
            if (!is_array($cells)) {
                continue;
            }
            // แถวว่างทั้งแถว
            $joined = '';
            foreach ($cells as $c) {
                $joined .= trim((string)$c);
            }
            if ($joined === '') {
                $emptyRows++;
                continue;
            }

            $get = static function (string $field) use ($cells, $fieldIndex): string {
                if (!isset($fieldIndex[$field])) {
                    return '';
                }
                $i = $fieldIndex[$field];
                return ListingCsvImport::cleanCell($cells[$i] ?? '');
            };

            $codeRaw = $get('code_list');
            $code = self::normalizeCodeList($codeRaw);

            // แถวขยะท้ายไฟล์ / ไม่มีรหัส — ไม่นับเป็น validation error
            if ($code === '') {
                $emptyRows++;
                continue;
            }

            $totalData++;
            $salesStatus = $get('sales_status') ?: 'Sale';
            $codeBase = TanWorkbookImport::normalizeListingCode($code) ?: $code;
            $prefix = TanWorkbookImport::listingCodePrefix($codeBase);

            if ($codeAllow !== []) {
                $allowed = isset($codeAllow[$code]) || isset($codeAllow[$codeBase]);
                if (!$allowed) {
                    $skipped[] = [
                        'line' => $line,
                        'reason' => 'ไม่อยู่ในรายการรหัสที่เลือก',
                        'raw' => ['code' => $codeRaw, 'sales_status' => $salesStatus],
                    ];
                    continue;
                }
            }

            if ($prefixes !== [] && ($prefix === '' || !in_array($prefix, $prefixes, true))) {
                $skipped[] = [
                    'line' => $line,
                    'reason' => 'ข้าม prefix นอกรายการ (' . ($prefix !== '' ? $prefix : '?') . ')',
                    'raw' => ['code' => $codeRaw, 'sales_status' => $salesStatus],
                ];
                continue;
            }

            if ($skipClosed && self::isClosedSalesStatus($salesStatus)) {
                $skipped[] = [
                    'line' => $line,
                    'reason' => 'Sold/Cancel (ข้ามโดยค่าเริ่มต้น)',
                    'raw' => ['code' => $codeRaw, 'sales_status' => $salesStatus],
                ];
                continue;
            }

            $ownerName = $get('owner_name');
            $phone = self::cleanPhone($get('phone'));

            if ($ownerName === '' || $phone === '') {
                $skipped[] = [
                    'line' => $line,
                    'reason' => $ownerName === '' && $phone === ''
                        ? 'ชื่อ Owner และเบอร์ว่าง'
                        : ($ownerName === '' ? 'ชื่อ Owner ว่าง' : 'เบอร์โทรว่าง'),
                    'raw' => [
                        'code' => $codeRaw,
                        'owner_name' => $ownerName,
                        'phone' => $phone,
                    ],
                ];
                continue;
            }

            $asking = self::cleanPrice($get('asking_price'));
            $rental = self::cleanPrice($get('rental_price'));
            $net = self::cleanPrice($get('net_price'));
            $original = self::cleanPrice($get('original_price'));

            $projectTh = $get('project_name_th');
            $projectEn = $get('project_name_en');
            $projectName = $projectEn !== '' ? $projectEn : $projectTh;

            $listingDate = self::parseDate($get('listing_date_raw')) ?? date('Y-m-d');
            $marketingDate = self::parseDate($get('marketing_date_raw'));
            $lastContact = self::parseDate($get('last_contact_date_raw'));

            $sellCond = $get('selling_condition');
            if ($sellCond === '') {
                $sellCond = '50/50 Transfer Fee';
            }

            $row = [
                'source_line' => $line,
                'code_list' => $code,
                'sales_status' => $salesStatus,
                'listing_date' => $listingDate,
                'marketing_status' => $get('marketing_status'),
                'marketing_date' => $marketingDate,
                'property_type' => $get('property_type'),
                'project_name_th' => $projectTh,
                'project_name_en' => $projectEn,
                'project_name' => $projectName,
                'owner_name' => $ownerName,
                'phone' => $phone, // string — ไม่แปลงเป็น int
                'line_id' => $get('line_id'),
                'zone' => $get('zone'),
                'bts_mrt_srt' => $get('bts_mrt_srt'),
                'bed' => $get('bed'),
                'bath' => $get('bath'),
                'unit_no' => $get('unit_no'),
                'area_rai' => $get('area_rai'),
                'area_ngan' => $get('area_ngan'),
                'area_sqwa' => self::cleanPrice($get('area_sqwa')),
                'area_sqm' => self::cleanPrice($get('area_sqm')),
                'floor' => $get('floor'),
                'parking' => $get('parking'),
                'corner_unit' => $get('corner_unit'),
                'is_corner_unit' => self::normalizeCornerUnit($get('corner_unit')),
                'view' => $get('view'),
                'direction' => $get('direction'),
                'original_price' => $original,
                'asking_price' => $asking,
                'rental_price' => $rental,
                'net_price' => $net,
                'selling_condition' => $sellCond,
                'photos_link' => $get('photos_link'),
                'map_url' => $get('map_url'),
                'last_contact_date' => $lastContact,
                'contact_summary' => $get('contact_summary'),
                'incomplete_details' => $get('incomplete_details'),
                'availability_status' => self::availabilityFromSalesStatus($salesStatus),
            ];

            // ซ่อมเบอร์/LINE ที่คลาดคอลัมน์ — ยังเก็บ phone เป็น string
            $contacts = repair_owner_contacts([
                'phone' => $row['phone'],
                'line_id' => $row['line_id'],
                'zone' => $row['zone'],
            ]);
            if ($contacts['phone'] !== '') {
                $row['phone'] = $contacts['phone']; // ยังเป็น string มี 0 นำหน้า
            }
            $row['line_id'] = $contacts['line_id'];
            if (($contacts['zone'] ?? '') !== '') {
                $row['zone'] = $contacts['zone'];
            }

            $rows[] = $row;
        }

        fclose($fh);

        return [
            'headers' => $headers,
            'field_index' => $fieldIndex,
            'rows' => $rows,
            'skipped' => $skipped,
            'total_data_rows' => $totalData,
            'empty_rows' => $emptyRows,
            'filter' => [
                'skip_closed' => $skipClosed,
                'prefixes' => $prefixes,
                'codes_count' => count($codeAllow),
            ],
        ];
    }
}
