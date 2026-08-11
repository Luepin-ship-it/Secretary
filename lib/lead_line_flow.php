<?php
/**
 * LINE — เพิ่ม/อัพเดต Lead
 * เพิ่ม: ชุดที่ 1 → ถามรายละเอียด → (ชุดที่ 2) → Confirm
 * อัพเดต: ค้นหาชื่อ/รหัส หรือเลือกจากโครงการ → เลือก Lead → วางชุดที่ 2 → Confirm
 */

require_once __DIR__ . '/listing_ai_parser.php';
require_once __DIR__ . '/markdown_field_parser.php';
require_once __DIR__ . '/contact_normalize.php';
require_once __DIR__ . '/lead_code.php';
require_once __DIR__ . '/line_messaging.php';
require_once __DIR__ . '/flex_theme.php';
require_once __DIR__ . '/../task_helpers.php';

function lead_line_ensure_schema(mysqli $conn): void
{
    $conn->query("CREATE TABLE IF NOT EXISTS lead_line_drafts (
        user_id INT NOT NULL PRIMARY KEY,
        step VARCHAR(32) NOT NULL DEFAULT 'await_paste',
        parsed_enc TEXT NULL,
        pending_field VARCHAR(32) NULL,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    foreach (['parsed_enc', 'pending_field'] as $col) {
        $chk = $conn->query("SHOW COLUMNS FROM lead_line_drafts LIKE '{$col}'");
        if ($chk && $chk->num_rows === 0) {
            if ($col === 'parsed_enc') {
                $conn->query('ALTER TABLE lead_line_drafts ADD COLUMN parsed_enc TEXT NULL AFTER step');
            } else {
                $conn->query('ALTER TABLE lead_line_drafts ADD COLUMN pending_field VARCHAR(32) NULL AFTER parsed_enc');
            }
        }
    }
}

function lead_line_has_draft(mysqli $conn, int $user_id): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM lead_line_drafts WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $ok = (bool)$stmt->get_result()->fetch_row();
    $stmt->close();
    return $ok;
}

function lead_line_get_draft(mysqli $conn, int $user_id, ?string $key = null): ?array
{
    $stmt = $conn->prepare('SELECT step, parsed_enc, pending_field FROM lead_line_drafts WHERE user_id = ? LIMIT 1');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if (!$row) {
        return null;
    }
    $parsed = [];
    if ($key && !empty($row['parsed_enc'])) {
        $dec = decrypt_data($row['parsed_enc'], $key);
        if (is_string($dec) && $dec !== '') {
            $parsed = json_decode($dec, true) ?: [];
        }
    }
    return [
        'step' => $row['step'] ?? 'await_paste',
        'parsed' => $parsed,
        'pending_field' => $row['pending_field'] ?? '',
    ];
}

function lead_line_store_draft(
    mysqli $conn,
    int $user_id,
    string $step,
    array $parsed,
    ?string $key,
    ?string $pendingField = null
): void {
    $parsedEnc = null;
    if ($key && $parsed) {
        $parsedEnc = encrypt_data(json_encode($parsed, JSON_UNESCAPED_UNICODE), $key);
    }
    $stmt = $conn->prepare(
        'INSERT INTO lead_line_drafts (user_id, step, parsed_enc, pending_field)
         VALUES (?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE step=VALUES(step), parsed_enc=VALUES(parsed_enc), pending_field=VALUES(pending_field)'
    );
    $stmt->bind_param('isss', $user_id, $step, $parsedEnc, $pendingField);
    $stmt->execute();
    $stmt->close();
}

function lead_line_clear_draft(mysqli $conn, int $user_id): void
{
    $stmt = $conn->prepare('DELETE FROM lead_line_drafts WHERE user_id = ?');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->close();
}

function lead_line_prompt_text(): string
{
    return lead_line_primary_prompt_text();
}

/** ชุดแรก — ข้อมูลสำคัญตอนรับ Lead */
function lead_line_primary_prompt_text(): string
{
    return "📋 เพิ่ม Lead — ชุดที่ 1 (จำเป็น)\nคัดลอกแล้วเติม ส่งกลับทั้งก้อน:\n\n"
        . "• ชื่อ:\n"
        . "• โครงการที่สนใจ:\n"
        . "• รหัสทรัพย์:\n"
        . "• Budget (ราคาทรัพย์):\n"
        . "• วันที่:\n"
        . "• เบอร์:\n"
        . "• LINE:\n\n"
        . "ต้องมี「ชื่อ」และอย่างน้อยเบอร์หรือ LINE\n"
        . "พิมพ์「ยกเลิก」เพื่อยกเลิก";
}

/** ชุดสอง — รายละเอียดลูกค้า (กรอกทีหลังได้) */
function lead_line_secondary_prompt_text(): string
{
    return "📝 รายละเอียดลูกค้า — ชุดที่ 2\nคัดลอกแล้วเติม ส่งกลับทั้งก้อน:\n\n"
        . "• Potential:\n"
        . "• สถานะ Lead:\n"
        . "• Background:\n"
        . "• Pain Point:\n"
        . "• Requirement:\n"
        . "• Financial:\n"
        . "• Timeline:\n\n"
        . "สถานะ Lead เช่น Agent / ดูให้เพื่อน / ดูให้เจ้านาย / ประเมิน / ดูให้ญาติ\n"
        . "พิมพ์「ยกเลิก」เพื่อยกเลิก";
}

function lead_line_update_prompt_text(): string
{
    return "✏️ อัพเดต Lead\n\n"
        . "พิมพ์ชื่อลูกค้า หรือรหัสทรัพย์เพื่อค้นหา\n"
        . "หรือกด「เลือกจากโครงการ」ด้านล่าง\n\n"
        . "พิมพ์「ยกเลิก」เพื่อยกเลิก";
}

function lead_line_send_prompt(string $replyToken, string $text = '', string $qrKind = 'lead_sub'): void
{
    if (!function_exists('quick_reply_send')) {
        return;
    }
    quick_reply_send($replyToken, [[
        'type' => 'text',
        'text' => $text !== '' ? $text : lead_line_primary_prompt_text(),
    ]], $qrKind);
}

function lead_line_send_details_ask(string $replyToken): void
{
    if (!function_exists('quick_reply_send')) {
        return;
    }
    quick_reply_send($replyToken, [[
        'type' => 'text',
        'text' => "มีรายละเอียดของลูกค้าหรือยัง?\n(Potential / Background / Pain Point ฯลฯ)",
        'quickReply' => [
            'items' => [
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'มี',
                        'data' => 'action=lead_line&op=details_yes',
                        'displayText' => 'มีรายละเอียด',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'ยังไม่มี',
                        'data' => 'action=lead_line&op=details_no',
                        'displayText' => 'ยังไม่มี — ข้าม',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'ยกเลิก',
                        'data' => 'action=lead_line&op=cancel',
                        'displayText' => 'ยกเลิก',
                    ],
                ],
            ],
        ],
    ]], 'none');
}

function lead_line_missing_prompt(string $field): string
{
    return $field === 'lead_name'
        ? "👤 พิมพ์เฉพาะชื่อลูกค้า เช่น น้อง\n(อย่าวางข้อความทั้งก้อน)"
        : 'กรุณาระบุ: ' . $field;
}

/** ทำความสะอาดคำตอบชื่อจากรอบถามซ้ำ — คืน '' ถ้ายังใช้ไม่ได้ */
function lead_line_clean_name_answer(string $answer): string
{
    $answer = trim($answer);
    if ($answer === '') {
        return '';
    }
    $lines = preg_split('/\R/u', $answer) ?: [];
    $first = trim((string)($lines[0] ?? ''));
    $first = preg_replace('/^(ชื่อลูกค้า|ชื่อ)\s*(คือ|:)?\s*/ui', '', $first) ?? $first;
    $first = trim($first);
    if (preg_match('/^(.*?)(?:\s*(?:[A-Za-z]{2,6}\s*[-_]?\s*\d{1,4}|budget|Detail|เข้ารหัส|รหัสทรัพย์|โครงการ))/ui', $first, $m)) {
        $cand = trim($m[1], " \t-–—·.");
        if ($cand !== '') {
            $first = $cand;
        }
    }
    if ($first === '') {
        return '';
    }
    if (mb_strlen($first, 'UTF-8') > 40) {
        return '';
    }
    if (preg_match('/[A-Za-z]{2,6}\s*[-_]?\s*\d{1,4}|budget\s*[\d,]|Detail\s*:|เข้ารหัสทรัพย์/ui', $first)) {
        return '';
    }
    return $first;
}

function lead_line_apply_missing(array $data, string $field, string $answer): array
{
    if ($field === 'lead_name') {
        $data['lead_name'] = lead_line_clean_name_answer($answer);
    }
    return $data;
}

function lead_line_confirm_flex(array $data): array
{
    $c = flex_theme_colors();
    $name = trim($data['lead_name'] ?? '') ?: '-';
    $phone = trim($data['phone'] ?? '') ?: '-';
    $budget = trim($data['budget'] ?? '') ?: '-';
    $project = trim($data['project'] ?? '') ?: '-';
    $owner = trim($data['owner_code'] ?? '') ?: '-';
    $detail = trim($data['requirement'] ?? '') ?: '';
    if ($detail === '') {
        $detail = trim($data['current_update'] ?? '');
    }
    if (mb_strlen($detail, 'UTF-8') > 80) {
        $detail = mb_substr($detail, 0, 80, 'UTF-8') . '…';
    }
    $contactRaw = trim((string)($data['contact_date'] ?? ''));
    $contactIso = $contactRaw !== '' ? (mdf_normalize_date($contactRaw) ?: '') : '';
    if ($contactIso === '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $contactRaw)) {
        $contactIso = $contactRaw;
    }
    $contactDate = $contactIso !== '' ? lead_line_format_contact_date($contactIso) : '—';
    $potential = lead_line_potential_value($data['potential'] ?? '');
    $rawStatus = trim((string)($data['status'] ?? ''));
    $status = $rawStatus !== '' ? lead_line_normalize_status($rawStatus) : '';

    $bg = trim($data['background'] ?? '');
    $pain = trim($data['pain_point'] ?? '');
    $fin = trim($data['financials'] ?? '');
    $timeline = trim($data['target_date'] ?? '');
    $units = trim((string)($data['units_sent'] ?? ''));
    $offered = trim($data['offered_listings'] ?? '');
    $snip = static function (string $s, int $n = 60): string {
        if ($s === '') {
            return '';
        }
        return mb_strlen($s, 'UTF-8') > $n ? (mb_substr($s, 0, $n, 'UTF-8') . '…') : $s;
    };

    $body = [
        flex_theme_text('ตรวจสอบก่อนบันทึก Lead', 'md', 'green_dark', 'none', true),
        ['type' => 'separator', 'margin' => 'md', 'color' => $c['border']],
        flex_theme_text($name, 'lg', 'dark', 'none', true),
        flex_theme_text('เบอร์: ' . $phone, 'sm', 'muted'),
        flex_theme_text('งบ: ' . $budget, 'sm', 'text'),
        flex_theme_text('สนใจ: ' . $project, 'sm', 'text'),
        flex_theme_text('รหัสทรัพย์: ' . $owner, 'sm', 'text'),
    ];
    if ($detail !== '') {
        $body[] = flex_theme_text('Requirement: ' . $snip($detail), 'sm', 'text');
    }
    if ($bg !== '') {
        $body[] = flex_theme_text('Background: ' . $snip($bg), 'sm', 'text');
    }
    if ($pain !== '') {
        $body[] = flex_theme_text('Pain: ' . $snip($pain), 'sm', 'text');
    }
    if ($fin !== '') {
        $body[] = flex_theme_text('Financial: ' . $snip($fin), 'sm', 'text');
    }
    if ($timeline !== '') {
        $body[] = flex_theme_text('Timeline: ' . $snip($timeline), 'sm', 'text');
    }
    if ($units !== '') {
        $body[] = flex_theme_text('เสนอไปแล้ว: ' . $units . ' หลัง', 'sm', 'text');
    }
    if ($offered !== '') {
        $body[] = flex_theme_text('เสนอที่: ' . $snip($offered), 'sm', 'text');
    }
    $body[] = flex_theme_text('วันที่: ' . $contactDate, 'sm', 'text');
    $metaBits = [];
    if ($potential !== '') {
        $metaBits[] = 'Potential ' . $potential;
    }
    if ($status !== '') {
        $metaBits[] = 'Stage ' . $status;
    }
    if ($metaBits) {
        $body[] = flex_theme_text(implode(' · ', $metaBits), 'sm', 'text');
    }
    $body[] = flex_theme_text('กด ✅ บันทึก หรือยกเลิก', 'xs', 'disabled', 'md');

    return [
        'type' => 'flex',
        'altText' => 'ยืนยันเพิ่ม Lead: ' . $name,
        'contents' => [
            'type' => 'bubble',
            'size' => 'mega',
            'styles' => flex_theme_bubble_styles(),
            'body' => ['type' => 'box', 'layout' => 'vertical', 'contents' => $body, 'paddingAll' => '16px'],
            'footer' => [
                'type' => 'box',
                'layout' => 'horizontal',
                'spacing' => 'sm',
                'contents' => [
                    [
                        'type' => 'button',
                        'style' => 'primary',
                        'color' => $c['green'],
                        'action' => [
                            'type' => 'postback',
                            'label' => '✅ บันทึก',
                            'data' => 'action=lead_line&op=confirm',
                            'displayText' => 'บันทึก Lead',
                        ],
                    ],
                    [
                        'type' => 'button',
                        'style' => 'secondary',
                        'action' => [
                            'type' => 'postback',
                            'label' => 'ยกเลิก',
                            'data' => 'action=lead_line&op=cancel',
                            'displayText' => 'ยกเลิก',
                        ],
                    ],
                ],
            ],
        ],
    ];
}

function lead_line_send_confirm(string $replyToken, array $data): void
{
    if (!function_exists('quick_reply_send')) {
        return;
    }
    quick_reply_send($replyToken, [lead_line_confirm_flex($data)], 'lead_sub');
}

/** @return array{ok:bool,errors:list<string>,data:array<string,string>} */
function lead_line_parse_markdown(string $text): array
{
    $fields = mdf_parse_labeled_text($text);
    $data = [
        'lead_name' => mdf_pick($fields, ['ชื่อ', 'ชื่อลูกค้า', 'name']),
        'phone' => mdf_pick($fields, ['เบอร์', 'โทร', 'phone']),
        'line_id' => mdf_pick($fields, ['line id', 'line', 'lineid']),
        'background' => mdf_pick($fields, ['background']),
        'pain_point' => mdf_pick($fields, ['pain point', 'painpoint', 'pain']),
        'budget' => mdf_pick($fields, ['budget (ราคาทรัพย์)', 'budget', 'งบ', 'ราคาทรัพย์']),
        'financials' => mdf_pick($fields, ['financial', 'finance', 'financials']),
        'target_date' => mdf_pick($fields, ['timeline', 'ไทม์ไลน์']),
        'contact_date' => mdf_pick($fields, ['วันที่', 'วันที่เข้ามา', 'contact date']),
        'potential' => mdf_pick($fields, ['potential']),
        'lead_aux_tag' => mdf_pick($fields, ['สถานะ lead', 'สถานะลูกค้า', 'aux', 'lead status']),
        'project' => mdf_pick($fields, ['โครงการที่สนใจ', 'โครงการ', 'project']),
        'owner_code' => mdf_pick($fields, ['รหัสทรัพย์', 'รหัสทรัพย์ที่สนใจ', 'listing code', 'listing']),
        'units_sent' => mdf_pick($fields, ['เสนอไปกี่หลัง', 'เสนอไปกี่หลังแล้ว', 'units sent', 'unit sent']),
        'offered_listings' => mdf_pick($fields, ['เสนอที่ไหนบ้าง', 'รายการที่เสนอ', 'offered listings']),
        'current_update' => mdf_pick($fields, ['แผนอัปเดต']),
        'next_plan_date' => mdf_pick($fields, ['วันที่แผนต่อไป']),
        'next_plan_action' => mdf_pick($fields, ['แผนถัดไป']),
        'status' => mdf_pick($fields, ['call/follow/show', 'stage', 'สถานะ']),
        'photos_link' => mdf_pick($fields, ['ลิงก์รูป']),
        'requirement' => mdf_pick($fields, ['requirement', 'detail', 'details']),
    ];
    if ($data['status'] !== '' && preg_match('/^(yes|y|no|n|ผ่าน|1|0)$/ui', $data['status'])) {
        $data['status'] = '';
    }
    if ($data['status'] !== '' && preg_match('/\b(call|follow|appointment|app\.?|show|nego|win)\b/ui', $data['status'], $sm)) {
        $data['status'] = $sm[1];
    }
    if ($data['owner_code'] !== '') {
        require_once __DIR__ . '/tan_workbook_import.php';
        $data['owner_code'] = TanWorkbookImport::normalizeListingCode($data['owner_code']);
    }
    if ($data['potential'] !== '') {
        $data['potential'] = lead_line_potential_value($data['potential']);
    }
    if ($data['lead_aux_tag'] !== '') {
        $data['lead_aux_tag'] = lead_line_normalize_aux_label($data['lead_aux_tag']);
    }
    if ($data['contact_date'] !== '') {
        $norm = mdf_normalize_date($data['contact_date']);
        $data['contact_date'] = $norm ?: $data['contact_date'];
    }
    $errors = ($data['lead_name'] ?? '') === '' ? ['ชื่อลูกค้า'] : [];
    return ['ok' => $errors === [], 'errors' => $errors, 'data' => $data];
}

function lead_line_normalize_aux_label(string $raw): string
{
    $t = mb_strtolower(trim($raw), 'UTF-8');
    if ($t === '') {
        return '';
    }
    if (preg_match('/agent|เอเจนต์|เอเจนท์/u', $t)) {
        return 'agent';
    }
    if (preg_match('/เจ้านาย|boss/u', $t)) {
        return 'boss';
    }
    if (preg_match('/ประเมิน|eval/u', $t)) {
        return 'eval';
    }
    if (preg_match('/เพื่อน|ญาติ|friend|relative/u', $t)) {
        return 'friend';
    }
    return function_exists('lead_normalize_aux_tag') ? lead_normalize_aux_tag($raw) : '';
}

/** วางทั้งก้อนตาม bullet template — อ่านจากป้าย ไม่เรียก AI */
function lead_line_parse_paste(string $text): array
{
    require_once __DIR__ . '/listing_ai_parser.php';
    $md = lead_line_parse_markdown($text);
    $data = listing_ai_lead_enrich_from_text($text, $md['data'] ?? []);
    if (!empty($data['lead_aux_tag'])) {
        $data['lead_aux_tag'] = lead_line_normalize_aux_label((string)$data['lead_aux_tag']);
    }
    $ok = trim((string)($data['lead_name'] ?? '')) !== '';
    return [
        'ok' => $ok,
        'errors' => $ok ? [] : ['ยังไม่มีชื่อ — เติมช่อง「ชื่อ:」แล้วส่งทั้งก้อนอีกครั้ง'],
        'data' => $data,
        'source' => 'template',
    ];
}

/** ตรวจชุดแรก: ชื่อ + (เบอร์หรือ LINE) */
function lead_line_primary_errors(array $data): array
{
    $errors = [];
    if (trim((string)($data['lead_name'] ?? '')) === '') {
        $errors[] = 'ชื่อ';
    }
    $phone = trim((string)($data['phone'] ?? ''));
    $line = trim((string)($data['line_id'] ?? ''));
    if ($phone === '' && $line === '') {
        $errors[] = 'เบอร์หรือ LINE (อย่างน้อยหนึ่งอย่าง)';
    }
    return $errors;
}

/** รวมฟิลด์ใหม่ทับของเดิมเฉพาะค่าไม่ว่าง */
function lead_line_merge_data(array $base, array $incoming): array
{
    foreach ($incoming as $k => $v) {
        if (str_starts_with((string)$k, '_')) {
            continue;
        }
        $v = is_string($v) ? trim($v) : $v;
        if ($v === '' || $v === null) {
            continue;
        }
        $base[$k] = $v;
    }
    return $base;
}

function lead_line_enc(?string $key, string $plain): ?string
{
    $plain = trim($plain);
    if ($plain === '' || !$key) {
        return null;
    }
    return encrypt_data($plain, $key);
}

function lead_line_normalize_status(string $raw): string
{
    $s = trim($raw);
    if ($s === '') {
        return 'Call';
    }
    foreach (lead_funnel_statuses() as $st) {
        if (strcasecmp($s, $st) === 0) {
            return $st;
        }
    }
    foreach (['Rejected', 'Hold_Reject', 'Lose'] as $st) {
        if (strcasecmp($s, $st) === 0) {
            return $st;
        }
    }
    return 'Call';
}

/** Potential A/B/C — ว่างถ้ายังไม่ระบุ (ไม่บังคับ B) */
function lead_line_potential_value(mixed $raw): string
{
    if (function_exists('lead_normalize_potential')) {
        return lead_normalize_potential($raw);
    }
    $g = strtoupper(trim((string)$raw));
    return in_array($g, ['A', 'B', 'C'], true) ? $g : '';
}

/** Stage จาก draft — ว่างได้ถ้ายังไม่ได้ Call */
function lead_line_status_value(mixed $raw): string
{
    $s = trim((string)$raw);
    if ($s === '') {
        return '';
    }
    return lead_line_normalize_status($s);
}

/** @param array<string,string> $data @return array{ok:bool,message:string,lead_code?:string,id?:int} */
function lead_line_insert(mysqli $conn, array $user, array $data): array
{
    $userId = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';

    $leadName = trim($data['lead_name'] ?? '');
    $phone = normalize_phone_string($data['phone'] ?? '');
    $lineId = normalize_line_id_string($data['line_id'] ?? '');
    $ownerCode = trim($data['owner_code'] ?? '');
    $leadCode = lead_import_make_code($ownerCode, $phone);

    $chk = $conn->prepare('SELECT id FROM leads WHERE user_id = ? AND lead_code = ? LIMIT 1');
    $chk->bind_param('is', $userId, $leadCode);
    $chk->execute();
    if ($chk->get_result()->fetch_assoc()) {
        $chk->close();
        $leadCode .= '-' . strtoupper(bin2hex(random_bytes(2)));
    } else {
        $chk->close();
    }

    $status = lead_line_status_value($data['status'] ?? '');
    $potential = lead_line_potential_value($data['potential'] ?? '');
    $contactRaw = trim((string)($data['contact_date'] ?? ''));
    $contactDate = '';
    if ($contactRaw !== '') {
        $contactDate = mdf_normalize_date($contactRaw) ?: '';
        if ($contactDate === '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $contactRaw)) {
            $contactDate = $contactRaw;
        }
    }
    if ($contactDate === '') {
        $contactDate = date('Y-m-d');
    }
    $nextPlanDate = mdf_normalize_date($data['next_plan_date'] ?? '');
    $auxTag = lead_line_normalize_aux_label((string)($data['lead_aux_tag'] ?? ''));
    $auxTagSave = $auxTag !== '' ? $auxTag : null;
    $isAgent = $auxTag === 'agent' ? 1 : 0;

    $pLeadName = lead_line_enc($key, $leadName);
    $pProject = lead_line_enc($key, $data['project'] ?? '');
    $pPhone = lead_line_enc($key, $phone);
    $pLine = lead_line_enc($key, $lineId);
    $pBudget = lead_line_enc($key, $data['budget'] ?? '');
    $pTarget = lead_line_enc($key, $data['target_date'] ?? '');
    $pPain = lead_line_enc($key, $data['pain_point'] ?? '');
    $pFin = lead_line_enc($key, $data['financials'] ?? '');
    $pBg = lead_line_enc($key, $data['background'] ?? '');
    $pUpdate = lead_line_enc($key, $data['current_update'] ?? '');
    $pNextAction = lead_line_enc($key, $data['next_plan_action'] ?? '');
    $pPhotos = lead_line_enc($key, $data['photos_link'] ?? '');
    $pReq = lead_line_enc($key, $data['requirement'] ?? '');
    $unitsSent = null;
    if (function_exists('lead_normalize_units_sent')) {
        $unitsSent = lead_normalize_units_sent($data['units_sent'] ?? '');
    }
    $offeredListings = '';
    if (function_exists('lead_normalize_offered_listings')) {
        $offeredListings = lead_normalize_offered_listings($data['offered_listings'] ?? '');
    }
    $pOffered = $offeredListings !== '' ? lead_line_enc($key, $offeredListings) : null;

    $sql = 'INSERT INTO leads (
        user_id, lead_code, lead_name_enc, project_enc, phone_enc, line_id_enc, budget_enc, potential,
        contact_date, target_date_enc, pain_point_enc, requirement_enc, financials_enc, background_enc,
        current_update_enc, status, next_plan_action_enc, next_plan_date, owner_code, chat_photos_link_enc,
        units_sent, offered_listings_enc, lead_aux_tag, is_agent
    ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';

    $st = $conn->prepare($sql);
    if (!$st) {
        // schema เก่ายังไม่มี units/offered/aux — fallback
        $sql = 'INSERT INTO leads (
            user_id, lead_code, lead_name_enc, project_enc, phone_enc, line_id_enc, budget_enc, potential,
            contact_date, target_date_enc, pain_point_enc, requirement_enc, financials_enc, background_enc,
            current_update_enc, status, next_plan_action_enc, next_plan_date, owner_code, chat_photos_link_enc
        ) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)';
        $st = $conn->prepare($sql);
        $st->bind_param(
            'isssssssssssssssssss',
            $userId, $leadCode, $pLeadName, $pProject, $pPhone, $pLine, $pBudget, $potential,
            $contactDate, $pTarget, $pPain, $pReq, $pFin, $pBg, $pUpdate, $status,
            $pNextAction, $nextPlanDate, $ownerCode, $pPhotos
        );
    } else {
        $unitsBind = $unitsSent !== null ? (string)(int)$unitsSent : null;
        $st->bind_param(
            'issssssssssssssssssssssi',
            $userId, $leadCode, $pLeadName, $pProject, $pPhone, $pLine, $pBudget, $potential,
            $contactDate, $pTarget, $pPain, $pReq, $pFin, $pBg, $pUpdate, $status,
            $pNextAction, $nextPlanDate, $ownerCode, $pPhotos, $unitsBind, $pOffered,
            $auxTagSave, $isAgent
        );
    }

    if (!$st->execute()) {
        $st->close();
        return ['ok' => false, 'message' => 'บันทึกไม่สำเร็จ กรุณาลองใหม่'];
    }
    $leadId = (int)$conn->insert_id;
    $st->close();

    if ($leadId > 0) {
        log_lead_status($conn, $userId, $leadId, $status, encrypt_data('เพิ่ม Lead ผ่าน LINE', $key), $contactDate);
        $nextAction = trim($data['next_plan_action'] ?? '');
        if ($nextAction !== '' && $nextPlanDate) {
            sync_lead_plan_task($conn, $userId, $key, $leadCode, $leadName, $nextAction, $nextPlanDate, $ownerCode);
        }
    }

    return ['ok' => true, 'message' => 'เพิ่ม Lead เรียบร้อย', 'lead_code' => $leadCode, 'id' => $leadId];
}

function lead_line_start_add(mysqli $conn, array $user, string $replyToken): void
{
    if (function_exists('owner_line_clear_draft')) {
        owner_line_clear_draft($conn, (int)$user['id']);
    }
    lead_line_store_draft($conn, (int)$user['id'], 'await_primary', ['_mode' => 'add'], $user['encryption_key'] ?? null);
    lead_line_send_prompt($replyToken, lead_line_primary_prompt_text());
}

function lead_line_cancel(mysqli $conn, int $user_id, string $replyToken): void
{
    lead_line_clear_draft($conn, $user_id);
    if (function_exists('quick_reply_send')) {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'ยกเลิกแล้ว']], 'lead_sub');
    }
}

/** หลังชุดแรกครบ → ถามรายละเอียด หรือยืนยัน */
function lead_line_after_primary(mysqli $conn, array $user, string $replyToken, array $data): void
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $errors = lead_line_primary_errors($data);
    if ($errors) {
        lead_line_store_draft($conn, $uid, 'await_primary', $data, $key);
        lead_line_send_prompt(
            $replyToken,
            "ยังขาด: " . implode(', ', $errors) . "\n\n" . lead_line_primary_prompt_text()
        );
        return;
    }
    $data['_mode'] = $data['_mode'] ?? 'add';
    lead_line_store_draft($conn, $uid, 'await_details_ask', $data, $key);
    lead_line_send_details_ask($replyToken);
}

function lead_line_go_confirm(mysqli $conn, array $user, string $replyToken, array $data): void
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    // ทำให้วันที่เป็น ISO ก่อนโชว์/บันทึก — กัน "4 Aug 2026" แปลงไม่ได้แล้วกลายเป็นวันนี้
    $rawDate = trim((string)($data['contact_date'] ?? ''));
    if ($rawDate !== '') {
        $iso = mdf_normalize_date($rawDate);
        if ($iso) {
            $data['contact_date'] = $iso;
        }
    }
    if (trim($data['lead_name'] ?? '') === '') {
        lead_line_store_draft($conn, $uid, 'await_missing', $data, $key, 'lead_name');
        lead_line_send_prompt($replyToken, lead_line_missing_prompt('lead_name') . "\n\nพิมพ์「ยกเลิก」เพื่อยกเลิก");
        return;
    }
    lead_line_store_draft($conn, $uid, 'await_confirm', $data, $key, null);
    lead_line_send_confirm($replyToken, $data);
}

/** @deprecated use lead_line_after_primary / lead_line_go_confirm */
function lead_line_process_parsed(mysqli $conn, array $user, string $replyToken, array $data): void
{
    lead_line_after_primary($conn, $user, $replyToken, $data);
}

/** @return bool */
function lead_line_handle_text(mysqli $conn, array $user, string $text, string $replyToken): bool
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $draft = lead_line_get_draft($conn, $uid, $key);
    $lower = mb_strtolower(trim($text), 'UTF-8');

    if (in_array($lower, ['ยกเลิก', 'cancel'], true)) {
        if ($draft) {
            lead_line_cancel($conn, $uid, $replyToken);
            return true;
        }
        return false;
    }

    if (!$draft) {
        return false;
    }

    $step = $draft['step'] ?? 'await_primary';
    $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
    $mode = (string)($parsed['_mode'] ?? 'add');

    // อัพเดต Lead — ค้นหา
    if ($step === 'await_update_search') {
        if (trim($text) === 'เลือกจากโครงการ' || $lower === 'เลือกจากโครงการ') {
            lead_line_send_project_picker($conn, $user, $replyToken, 0);
            return true;
        }
        lead_line_search_and_list($conn, $user, $replyToken, $text);
        return true;
    }

    if ($step === 'await_update_menu') {
        if (in_array($lower, ['บันทึกการติดต่อ', 'ติดต่อ'], true)) {
            lead_line_store_draft($conn, $uid, 'await_contact_pick', $parsed, $key);
            lead_line_send_contact_outcomes($replyToken, $parsed);
            return true;
        }
        if (in_array($lower, ['กรอกรายละเอียด', 'รายละเอียด'], true)) {
            lead_line_start_details_edit($conn, $user, $replyToken, $parsed);
            return true;
        }
        if (in_array($lower, ['แก้ข้อมูลหลัก', 'ข้อมูลหลัก'], true)) {
            lead_line_start_primary_edit($conn, $user, $replyToken, $parsed);
            return true;
        }
        if (in_array($lower, ['ทรัพย์ที่เสนอ', 'เสนอทรัพย์', 'การเสนอ'], true)) {
            lead_line_start_offer_edit($conn, $user, $replyToken, $parsed);
            return true;
        }
        lead_line_send_update_menu($conn, $user, $replyToken, $parsed);
        return true;
    }

    if ($step === 'await_contact_pick') {
        // เผื่อพิมพ์แทน QR
        $map = [
            'ติดต่อได้' => 'reached',
            'โทรไม่ติด' => 'no_answer',
            'ไม่รับสาย' => 'busy',
            'นัดแล้ว' => 'appointment',
            'reject' => 'reject',
            'hold' => 'hold',
            'lose' => 'lose',
        ];
        if (isset($map[$lower]) || isset($map[trim($text)])) {
            $code = $map[$lower] ?? $map[trim($text)];
            $parsed['_contact_result'] = $code;
            lead_line_store_draft($conn, $uid, 'await_contact_note', $parsed, $key);
            lead_line_ask_contact_note($replyToken, $parsed);
            return true;
        }
        lead_line_send_contact_outcomes($replyToken, $parsed);
        return true;
    }

    if ($step === 'await_contact_note') {
        if (in_array($lower, ['ข้าม', 'skip', '-'], true)) {
            $text = '';
        }
        $result = lead_line_save_contact_update($conn, $user, $parsed, $text);
        lead_line_finish_contact_then_offer_ask($conn, $user, $replyToken, $parsed, $result);
        return true;
    }

    if ($step === 'await_offer_ask') {
        if (in_array($lower, ['มี', 'มีทรัพย์', 'yes', 'y'], true)) {
            lead_line_start_offer_edit($conn, $user, $replyToken, $parsed);
            return true;
        }
        if (in_array($lower, ['ไม่มี', 'ยังไม่มี', 'ข้าม', 'no', 'n'], true)) {
            lead_line_clear_draft($conn, $uid);
            quick_reply_send($replyToken, [[
                'type' => 'text',
                'text' => '✅ เรียบร้อย — ไม่มีทรัพย์เสนอเพิ่ม',
            ]], 'lead_sub');
            return true;
        }
        lead_line_ask_offer_followup($replyToken, $parsed, '');
        return true;
    }

    if ($step === 'await_offer_paste') {
        $result = lead_line_save_offer_update($conn, $user, $parsed, $text);
        lead_line_clear_draft($conn, $uid);
        quick_reply_send($replyToken, [[
            'type' => 'text',
            'text' => !empty($result['ok']) ? ('✅ ' . $result['message']) : ('❌ ' . ($result['message'] ?? 'ไม่สำเร็จ')),
        ]], 'lead_sub');
        return true;
    }

    if ($step === 'await_details_ask') {
        if (in_array($lower, ['มี', 'มีรายละเอียด', 'yes', 'y'], true)) {
            lead_line_store_draft($conn, $uid, 'await_secondary', $parsed, $key);
            lead_line_send_prompt($replyToken, lead_line_secondary_prompt_text());
            return true;
        }
        if (in_array($lower, ['ยังไม่มี', 'ไม่มี', 'ข้าม', 'no', 'n'], true)) {
            lead_line_go_confirm($conn, $user, $replyToken, $parsed);
            return true;
        }
        lead_line_send_details_ask($replyToken);
        return true;
    }

    if ($step === 'await_confirm') {
        if (preg_match('/ชื่อ\s*[:：]|potential\s*[:：]|background\s*[:：]/ui', $text)
            || substr_count($text, ':') + substr_count($text, '：') >= 3
        ) {
            $parsedPaste = lead_line_parse_paste($text);
            if (!empty($parsedPaste['data'])) {
                $merged = lead_line_merge_data($parsed, $parsedPaste['data']);
                lead_line_go_confirm($conn, $user, $replyToken, $merged);
                return true;
            }
        }
        quick_reply_send($replyToken, [[
            'type' => 'text',
            'text' => "อยู่ขั้นยืนยัน — กด ✅ บันทึก ในการ์ดด้านบน",
        ]], 'lead_sub');
        return true;
    }

    if ($step === 'await_missing') {
        $field = (string)($draft['pending_field'] ?? 'lead_name');
        $parsed = lead_line_apply_missing($parsed, $field, $text);
        if ($field === 'lead_name' && trim((string)($parsed['lead_name'] ?? '')) === '') {
            lead_line_store_draft($conn, $uid, 'await_missing', $parsed, $key, 'lead_name');
            lead_line_send_prompt(
                $replyToken,
                "อ่านชื่อไม่ชัด — พิมพ์เฉพาะชื่อลูกค้า เช่น น้อง\n\nพิมพ์「ยกเลิก」เพื่อยกเลิก"
            );
            return true;
        }
        if ($mode === 'update') {
            lead_line_go_confirm($conn, $user, $replyToken, $parsed);
        } else {
            lead_line_after_primary($conn, $user, $replyToken, $parsed);
        }
        return true;
    }

    if ($step === 'await_secondary') {
        $parsedPaste = lead_line_parse_paste($text);
        $incoming = $parsedPaste['data'] ?? [];
        $merged = lead_line_merge_data($parsed, $incoming);
        lead_line_go_confirm($conn, $user, $replyToken, $merged);
        return true;
    }

    if ($step === 'await_update_paste' || $step === 'await_update_primary') {
        $parsedPaste = lead_line_parse_paste($text);
        $incoming = $parsedPaste['data'] ?? [];
        $merged = lead_line_merge_data($parsed, $incoming);
        $merged['_mode'] = 'update';
        $merged['_lead_id'] = (int)($parsed['_lead_id'] ?? 0);
        if (trim((string)($merged['lead_name'] ?? '')) === '') {
            $prompt = $step === 'await_update_primary'
                ? lead_line_primary_prompt_text()
                : lead_line_secondary_prompt_text();
            lead_line_send_prompt($replyToken, "ยังไม่มีชื่อ — เติม「ชื่อ:」ด้วย\n\n" . $prompt);
            return true;
        }
        if ($step === 'await_update_primary') {
            $errors = lead_line_primary_errors($merged);
            if ($errors) {
                lead_line_store_draft($conn, $uid, 'await_update_primary', $merged, $key);
                lead_line_send_prompt($replyToken, "ยังขาด: " . implode(', ', $errors) . "\n\n" . lead_line_primary_prompt_text());
                return true;
            }
        }
        lead_line_go_confirm($conn, $user, $replyToken, $merged);
        return true;
    }

    // await_primary / await_paste (legacy)
    if (mb_strlen(trim($text), 'UTF-8') < 4) {
        lead_line_send_prompt($replyToken, "ข้อความสั้นเกินไป\n\n" . lead_line_primary_prompt_text());
        return true;
    }

    $parsedPaste = lead_line_parse_paste($text);
    $data = lead_line_merge_data($parsed, $parsedPaste['data'] ?? []);
    $data['_mode'] = $mode;
    $errors = lead_line_primary_errors($data);
    if ($errors) {
        lead_line_store_draft($conn, $uid, 'await_primary', $data, $key);
        lead_line_send_prompt(
            $replyToken,
            "ยังขาด: " . implode(', ', $errors) . "\n\n" . lead_line_primary_prompt_text()
        );
        return true;
    }
    lead_line_after_primary($conn, $user, $replyToken, $data);
    return true;
}

/** @return bool */
function lead_line_handle_postback(mysqli $conn, array $user, array $params, string $replyToken): bool
{
    if (($params['action'] ?? '') !== 'lead_line') {
        return false;
    }
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $op = $params['op'] ?? '';

    if ($op === 'cancel') {
        lead_line_cancel($conn, $uid, $replyToken);
        return true;
    }

    if ($op === 'details_yes') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        lead_line_store_draft($conn, $uid, 'await_secondary', $parsed, $key);
        lead_line_send_prompt($replyToken, lead_line_secondary_prompt_text());
        return true;
    }
    if ($op === 'details_no') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        lead_line_go_confirm($conn, $user, $replyToken, $parsed);
        return true;
    }

    if ($op === 'pick_project') {
        $code = trim((string)($params['code'] ?? ''));
        lead_line_list_leads_for_code($conn, $user, $replyToken, $code);
        return true;
    }
    if ($op === 'pick_lead') {
        $leadId = (int)($params['id'] ?? 0);
        lead_line_begin_update_lead($conn, $user, $replyToken, $leadId);
        return true;
    }
    if ($op === 'browse_projects') {
        lead_line_send_project_picker($conn, $user, $replyToken, 0);
        return true;
    }
    if ($op === 'more_leads') {
        lead_line_send_more_leads($conn, $user, $replyToken);
        return true;
    }
    if ($op === 'more_projects') {
        $offset = max(0, (int)($params['offset'] ?? 0));
        lead_line_send_project_picker($conn, $user, $replyToken, $offset);
        return true;
    }

    if ($op === 'upd_contact') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        lead_line_store_draft($conn, $uid, 'await_contact_pick', $parsed, $key);
        lead_line_send_contact_outcomes($replyToken, $parsed);
        return true;
    }
    if ($op === 'upd_details') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        lead_line_start_details_edit($conn, $user, $replyToken, $parsed);
        return true;
    }
    if ($op === 'upd_primary') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        lead_line_start_primary_edit($conn, $user, $replyToken, $parsed);
        return true;
    }
    if ($op === 'upd_offers') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        lead_line_start_offer_edit($conn, $user, $replyToken, $parsed);
        return true;
    }
    if ($op === 'contact_result') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        $parsed['_contact_result'] = trim((string)($params['r'] ?? ''));
        lead_line_store_draft($conn, $uid, 'await_contact_note', $parsed, $key);
        lead_line_ask_contact_note($replyToken, $parsed);
        return true;
    }
    if ($op === 'contact_note_skip') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        $result = lead_line_save_contact_update($conn, $user, $parsed, '');
        lead_line_finish_contact_then_offer_ask($conn, $user, $replyToken, $parsed, $result);
        return true;
    }
    if ($op === 'offer_yes') {
        $draft = lead_line_get_draft($conn, $uid, $key);
        $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
        lead_line_start_offer_edit($conn, $user, $replyToken, $parsed);
        return true;
    }
    if ($op === 'offer_no') {
        lead_line_clear_draft($conn, $uid);
        quick_reply_send($replyToken, [[
            'type' => 'text',
            'text' => '✅ เรียบร้อย — ไม่มีทรัพย์เสนอเพิ่ม',
        ]], 'lead_sub');
        return true;
    }

    if ($op !== 'confirm') {
        return false;
    }

    $draft = lead_line_get_draft($conn, $uid, $key);
    if (!$draft || ($draft['step'] ?? '') !== 'await_confirm') {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'ไม่พบข้อมูลรอบันทึก — เปิดเมนู Lead ใหม่']], 'lead_sub');
        return true;
    }

    $data = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
    $mode = (string)($data['_mode'] ?? 'add');
    if ($mode === 'update') {
        $result = lead_line_update_existing($conn, $user, $data);
    } else {
        $result = lead_line_insert($conn, $user, $data);
    }
    lead_line_clear_draft($conn, $uid);

    $text = !empty($result['ok'])
        ? ('✅ ' . ($result['message'] ?? 'เรียบร้อย') . (!empty($result['lead_code']) ? "\nรหัส: " . $result['lead_code'] : '') . "\nแก้ไขเพิ่มเติมได้ที่ Dashboard")
        : ('❌ ' . ($result['message'] ?? 'ไม่สำเร็จ'));
    quick_reply_send($replyToken, [['type' => 'text', 'text' => $text]], 'lead_sub');
    return true;
}

// ─── อัพเดต Lead ───────────────────────────────────────────

function lead_line_start_update(mysqli $conn, array $user, string $replyToken): void
{
    if (function_exists('owner_line_clear_draft')) {
        owner_line_clear_draft($conn, (int)$user['id']);
    }
    lead_line_store_draft($conn, (int)$user['id'], 'await_update_search', ['_mode' => 'update'], $user['encryption_key'] ?? null);
    quick_reply_send($replyToken, [[
        'type' => 'text',
        'text' => lead_line_update_prompt_text(),
        'quickReply' => [
            'items' => [
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ เลือกจากโครงการ') : '▸ เลือกจากโครงการ',
                        'data' => 'action=lead_line&op=browse_projects',
                        'displayText' => 'เลือกจากโครงการ',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'ยกเลิก',
                        'data' => 'action=lead_line&op=cancel',
                        'displayText' => 'ยกเลิก',
                    ],
                ],
            ],
        ],
    ]], 'none');
}

/** @return list<array{id:int,lead_code:string,name:string,project:string,owner_code:string,phone:string,status:string}> */
function lead_line_load_user_leads(mysqli $conn, array $user, int $limit = 80): array
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $st = $conn->prepare(
        'SELECT id, lead_code, lead_name_enc, project_enc, owner_code, phone_enc, line_id_enc, status, budget_enc,
                potential, background_enc, pain_point_enc, requirement_enc, financials_enc, target_date_enc,
                contact_date, lead_aux_tag, units_sent, offered_listings_enc
         FROM leads WHERE user_id = ? ORDER BY updated_at DESC, id DESC LIMIT ?'
    );
    if (!$st) {
        $st = $conn->prepare(
            'SELECT id, lead_code, lead_name_enc, project_enc, owner_code, phone_enc, line_id_enc, status, budget_enc,
                    potential, background_enc, pain_point_enc, requirement_enc, financials_enc, target_date_enc,
                    contact_date, lead_aux_tag
             FROM leads WHERE user_id = ? ORDER BY updated_at DESC, id DESC LIMIT ?'
        );
    }
    if (!$st) {
        return [];
    }
    $st->bind_param('ii', $uid, $limit);
    $st->execute();
    $res = $st->get_result();
    $out = [];
    while ($row = $res->fetch_assoc()) {
        $offered = '';
        if (!empty($row['offered_listings_enc'])) {
            $offered = (string)(decrypt_data($row['offered_listings_enc'], $key) ?: '');
        }
        $units = $row['units_sent'] ?? null;
        $out[] = [
            'id' => (int)$row['id'],
            'lead_code' => (string)($row['lead_code'] ?? ''),
            'name' => (string)(decrypt_data($row['lead_name_enc'] ?? '', $key) ?: ''),
            'project' => (string)(decrypt_data($row['project_enc'] ?? '', $key) ?: ''),
            'owner_code' => (string)($row['owner_code'] ?? ''),
            'phone' => (string)(decrypt_data($row['phone_enc'] ?? '', $key) ?: ''),
            'line_id' => (string)(decrypt_data($row['line_id_enc'] ?? '', $key) ?: ''),
            'status' => (string)($row['status'] ?? ''),
            'budget' => (string)(decrypt_data($row['budget_enc'] ?? '', $key) ?: ''),
            'potential' => (string)($row['potential'] ?? ''),
            'background' => (string)(decrypt_data($row['background_enc'] ?? '', $key) ?: ''),
            'pain_point' => (string)(decrypt_data($row['pain_point_enc'] ?? '', $key) ?: ''),
            'requirement' => (string)(decrypt_data($row['requirement_enc'] ?? '', $key) ?: ''),
            'financials' => (string)(decrypt_data($row['financials_enc'] ?? '', $key) ?: ''),
            'target_date' => (string)(decrypt_data($row['target_date_enc'] ?? '', $key) ?: ''),
            'contact_date' => (string)($row['contact_date'] ?? ''),
            'lead_aux_tag' => (string)($row['lead_aux_tag'] ?? ''),
            'units_sent' => $units !== null && $units !== '' ? (int)$units : null,
            'offered_listings' => $offered,
        ];
    }
    $st->close();
    return $out;
}

function lead_line_search_and_list(mysqli $conn, array $user, string $replyToken, string $q): void
{
    $q = trim($q);
    $codeQ = '';
    if (class_exists('TanWorkbookImport') || true) {
        require_once __DIR__ . '/tan_workbook_import.php';
        $codeQ = TanWorkbookImport::normalizeListingCode($q);
    }
    $ql = mb_strtolower($q, 'UTF-8');
    $hits = [];
    foreach (lead_line_load_user_leads($conn, $user, 100) as $L) {
        $hay = mb_strtolower($L['name'] . ' ' . $L['project'] . ' ' . $L['owner_code'] . ' ' . $L['lead_code'], 'UTF-8');
        if ($codeQ !== '' && strcasecmp($L['owner_code'], $codeQ) === 0) {
            $hits[] = $L;
            continue;
        }
        if ($ql !== '' && mb_strpos($hay, $ql, 0, 'UTF-8') !== false) {
            $hits[] = $L;
        }
    }
    if (!$hits) {
        quick_reply_send($replyToken, [[
            'type' => 'text',
            'text' => "ไม่พบ Lead ที่ตรงกับ \"{$q}\"\nลองชื่ออื่น / รหัสทรัพย์ หรือกดเลือกจากโครงการ",
            'quickReply' => [
                'items' => [
                    [
                        'type' => 'action',
                        'action' => [
                            'type' => 'postback',
                            'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ เลือกจากโครงการ') : '▸ เลือกจากโครงการ',
                            'data' => 'action=lead_line&op=browse_projects',
                            'displayText' => 'เลือกจากโครงการ',
                        ],
                    ],
                ],
            ],
        ]], 'none');
        return;
    }
    lead_line_send_lead_picker($conn, $user, $replyToken, $hits, 'เลือก Lead ที่จะอัพเดต');
}

function lead_line_send_more_leads(mysqli $conn, array $user, string $replyToken): void
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $draft = lead_line_get_draft($conn, $uid, $key);
    $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : [];
    $ids = $parsed['_picker_ids'] ?? [];
    $offset = (int)($parsed['_picker_offset'] ?? 0);
    $alt = (string)($parsed['_picker_alt'] ?? 'เลือก Lead ที่จะอัพเดต');
    if (!is_array($ids) || $ids === []) {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'หมดรายการแล้ว — ค้นหาใหม่หรือเลือกจากโครงการ']], 'lead_sub');
        return;
    }
    $byId = [];
    foreach (lead_line_load_user_leads($conn, $user, 150) as $L) {
        $byId[(int)$L['id']] = $L;
    }
    $ordered = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if (isset($byId[$id])) {
            $ordered[] = $byId[$id];
        }
    }
    if ($offset >= count($ordered)) {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'หมดรายการแล้ว']], 'lead_sub');
        return;
    }
    lead_line_send_lead_picker($conn, $user, $replyToken, $ordered, $alt, $offset);
}

function lead_line_send_project_picker(mysqli $conn, array $user, string $replyToken, int $offset = 0): void
{
    $pageSize = 12;
    $groups = [];
    foreach (lead_line_load_user_leads($conn, $user, 150) as $L) {
        $code = trim($L['owner_code']) !== '' ? $L['owner_code'] : '(ไม่มีรหัส)';
        if (!isset($groups[$code])) {
            $groups[$code] = [
                'code' => $code,
                'project' => $L['project'] !== '' ? $L['project'] : $code,
                'count' => 0,
            ];
        }
        if ($groups[$code]['project'] === $code && $L['project'] !== '') {
            $groups[$code]['project'] = $L['project'];
        }
        $groups[$code]['count']++;
    }
    if (!$groups) {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'ยังไม่มี Lead ในระบบ']], 'lead_sub');
        return;
    }
    uasort($groups, static fn($a, $b) => $b['count'] <=> $a['count']);
    $all = array_values($groups);
    $total = count($all);
    $offset = max(0, $offset);
    $page = array_slice($all, $offset, $pageSize);
    $nextOffset = $offset + count($page);
    $remaining = max(0, $total - $nextOffset);

    if ($page === []) {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'หมดรายการโครงการแล้ว']], 'lead_sub');
        return;
    }

    $c = flex_theme_colors();
    $bubbles = [];
    foreach ($page as $g) {
        $code = (string)$g['code'];
        $pbCode = $code === '(ไม่มีรหัส)' ? '' : $code;
        $bubbles[] = [
            'type' => 'bubble',
            'size' => 'kilo',
            'styles' => flex_theme_bubble_styles(),
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'spacing' => 'sm',
                'contents' => [
                    flex_theme_text($g['project'], 'md', 'dark', 'none', true),
                    flex_theme_text('รหัส: ' . $code, 'sm', 'muted'),
                    flex_theme_text('Lead ' . $g['count'] . ' คน', 'sm', 'text'),
                ],
            ],
            'footer' => [
                'type' => 'box',
                'layout' => 'vertical',
                'contents' => [[
                    'type' => 'button',
                    'style' => 'primary',
                    'color' => $c['green'],
                    'action' => [
                        'type' => 'postback',
                        'label' => 'ดู Lead',
                        'data' => 'action=lead_line&op=pick_project&code=' . rawurlencode($pbCode),
                        'displayText' => 'ดู Lead: ' . $code,
                    ],
                ]],
            ],
        ];
    }
    $msg = count($bubbles) === 1
        ? ['type' => 'flex', 'altText' => 'เลือกโครงการ', 'contents' => $bubbles[0]]
        : ['type' => 'flex', 'altText' => 'เลือกโครงการ', 'contents' => ['type' => 'carousel', 'contents' => $bubbles]];

    $messages = [$msg];
    $from = $offset + 1;
    $to = $nextOffset;
    if ($remaining > 0) {
        $messages[] = [
            'type' => 'text',
            'text' => "แสดงโครงการ {$from}–{$to} จาก {$total} — กดดูเพิ่ม",
            'quickReply' => [
                'items' => [[
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label')
                            ? qr_fit_label('▸ ดูเพิ่ม (' . $remaining . ')')
                            : ('ดูเพิ่ม (' . $remaining . ')'),
                        'data' => 'action=lead_line&op=more_projects&offset=' . $nextOffset,
                        'displayText' => 'ดูโครงการเพิ่ม',
                    ],
                ]],
            ],
        ];
        quick_reply_send($replyToken, $messages, 'none');
        return;
    }
    if ($total > $pageSize) {
        $messages[] = [
            'type' => 'text',
            'text' => "แสดงโครงการ {$from}–{$to} จาก {$total}",
        ];
    }
    quick_reply_send($replyToken, $messages, 'lead_sub');
}

function lead_line_list_leads_for_code(mysqli $conn, array $user, string $replyToken, string $code): void
{
    $hits = [];
    foreach (lead_line_load_user_leads($conn, $user, 150) as $L) {
        if ($code === '') {
            if (trim($L['owner_code']) === '') {
                $hits[] = $L;
            }
        } elseif (strcasecmp($L['owner_code'], $code) === 0) {
            $hits[] = $L;
        }
    }
    if (!$hits) {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'ไม่พบ Lead ในรหัสนี้']], 'lead_sub');
        return;
    }
    lead_line_send_lead_picker(
        $conn,
        $user,
        $replyToken,
        $hits,
        'เลือก Lead ที่จะอัพเดต · ' . ($code !== '' ? $code : 'ไม่มีรหัส')
    );
}

/** แยก Stage funnel กับ outcome Yes/Reject/Lose/Hold สำหรับแสดงบนการ์ด */
function lead_line_card_status_labels(string $status): array
{
    $status = trim($status);
    if ($status === '') {
        return ['stage' => '-', 'outcome' => 'Yes'];
    }
    if ($status === 'Rejected') {
        return ['stage' => 'Rejected', 'outcome' => 'Reject'];
    }
    if ($status === 'Hold_Reject') {
        return ['stage' => 'Hold', 'outcome' => 'Hold'];
    }
    if ($status === 'Lose') {
        return ['stage' => 'Lose', 'outcome' => 'Lose'];
    }
    if ($status === 'Win') {
        return ['stage' => 'Win', 'outcome' => 'Yes'];
    }
    // funnel ปกติ = ยังเดินเคส (Yes)
    return ['stage' => $status, 'outcome' => 'Yes'];
}

function lead_line_format_contact_date(string $iso): string
{
    $iso = trim($iso);
    if ($iso === '' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m)) {
        return '-';
    }
    return ((int)$m[3]) . '/' . ((int)$m[2]) . '/' . $m[1];
}

/** เบอร์สำหรับ tel: — เฉพาะตัวเลข */
function lead_line_tel_uri(string $phone): string
{
    $d = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($d) < 9) {
        return '';
    }
    return 'tel:' . $d;
}

/** @param list<array> $leads */
function lead_line_send_lead_picker(
    mysqli $conn,
    array $user,
    string $replyToken,
    array $leads,
    string $alt,
    int $offset = 0
): void {
    $pageSize = 12;
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $total = count($leads);
    $offset = max(0, $offset);
    $page = array_slice($leads, $offset, $pageSize);
    $nextOffset = $offset + count($page);
    $remaining = max(0, $total - $nextOffset);

    if ($page === []) {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'หมดรายการแล้ว']], 'lead_sub');
        return;
    }

    // เก็บคิวสำหรับ「ดูเพิ่ม」
    $draft = lead_line_get_draft($conn, $uid, $key);
    $parsed = is_array($draft['parsed'] ?? null) ? $draft['parsed'] : ['_mode' => 'update'];
    $parsed['_mode'] = 'update';
    $parsed['_picker_ids'] = array_values(array_map(static fn($L) => (int)$L['id'], $leads));
    $parsed['_picker_alt'] = $alt;
    $parsed['_picker_offset'] = $nextOffset;
    lead_line_store_draft($conn, $uid, 'await_update_search', $parsed, $key);

    $c = flex_theme_colors();
    $bubbles = [];
    foreach ($page as $L) {
        $name = $L['name'] !== '' ? $L['name'] : '(ไม่ระบุชื่อ)';
        $labels = lead_line_card_status_labels((string)($L['status'] ?? ''));
        $dateLabel = lead_line_format_contact_date((string)($L['contact_date'] ?? ''));
        $phone = trim((string)($L['phone'] ?? ''));
        $lineId = trim((string)($L['line_id'] ?? ''));
        $contactBits = [];
        if ($phone !== '') {
            $contactBits[] = 'โทร ' . $phone;
        }
        if ($lineId !== '') {
            $contactBits[] = 'LINE ' . $lineId;
        }
        $contactLine = $contactBits !== [] ? implode(' · ', $contactBits) : 'ยังไม่มีเบอร์/LINE';

        $body = [
            flex_theme_text($name, 'md', 'dark', 'none', true),
            flex_theme_text(
                ($L['project'] !== '' ? $L['project'] : '-') . ' · ' . ($L['owner_code'] !== '' ? $L['owner_code'] : '-'),
                'sm',
                'muted'
            ),
            flex_theme_text('เข้ามา: ' . $dateLabel, 'sm', 'text'),
            flex_theme_text('Stage ' . $labels['stage'] . ' · ' . $labels['outcome'], 'sm', 'text'),
            flex_theme_text($contactLine, 'sm', 'muted'),
        ];

        $footerBtns = [];
        $tel = lead_line_tel_uri($phone);
        if ($tel !== '') {
            $footerBtns[] = [
                'type' => 'button',
                'style' => 'secondary',
                'action' => [
                    'type' => 'uri',
                    'label' => 'โทร',
                    'uri' => $tel,
                ],
            ];
        }
        $footerBtns[] = [
            'type' => 'button',
            'style' => 'primary',
            'color' => $c['green'],
            'action' => [
                'type' => 'postback',
                'label' => 'อัพเดตคนนี้',
                'data' => 'action=lead_line&op=pick_lead&id=' . (int)$L['id'],
                'displayText' => 'อัพเดต: ' . $name,
            ],
        ];

        $bubbles[] = [
            'type' => 'bubble',
            'size' => 'kilo',
            'styles' => flex_theme_bubble_styles(),
            'body' => [
                'type' => 'box',
                'layout' => 'vertical',
                'spacing' => 'sm',
                'contents' => $body,
            ],
            'footer' => [
                'type' => 'box',
                'layout' => count($footerBtns) > 1 ? 'horizontal' : 'vertical',
                'spacing' => 'sm',
                'contents' => $footerBtns,
            ],
        ];
    }

    $from = $offset + 1;
    $to = $nextOffset;
    $flexAlt = $alt . " ({$from}-{$to}/{$total})";
    $msg = count($bubbles) === 1
        ? ['type' => 'flex', 'altText' => $flexAlt, 'contents' => $bubbles[0]]
        : ['type' => 'flex', 'altText' => $flexAlt, 'contents' => ['type' => 'carousel', 'contents' => $bubbles]];

    $messages = [$msg];
    if ($remaining > 0) {
        $messages[] = [
            'type' => 'text',
            'text' => "แสดง {$from}–{$to} จาก {$total} คน — กดดูเพิ่ม",
            'quickReply' => [
                'items' => [[
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label')
                            ? qr_fit_label('▸ ดูเพิ่ม (' . $remaining . ')')
                            : ('ดูเพิ่ม (' . $remaining . ')'),
                        'data' => 'action=lead_line&op=more_leads',
                        'displayText' => 'ดู Lead เพิ่ม',
                    ],
                ]],
            ],
        ];
        quick_reply_send($replyToken, $messages, 'none');
        return;
    }
    if ($total > $pageSize) {
        $messages[] = [
            'type' => 'text',
            'text' => "แสดง {$from}–{$to} จาก {$total} คน",
        ];
    }
    quick_reply_send($replyToken, $messages, 'lead_sub');
}

function lead_line_begin_update_lead(mysqli $conn, array $user, string $replyToken, int $leadId): void
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $found = null;
    foreach (lead_line_load_user_leads($conn, $user, 150) as $L) {
        if ((int)$L['id'] === $leadId) {
            $found = $L;
            break;
        }
    }
    if (!$found) {
        quick_reply_send($replyToken, [['type' => 'text', 'text' => 'ไม่พบ Lead นี้']], 'lead_sub');
        return;
    }
    $data = [
        '_mode' => 'update',
        '_lead_id' => $leadId,
        'lead_name' => $found['name'],
        'project' => $found['project'],
        'owner_code' => $found['owner_code'],
        'phone' => $found['phone'],
        'line_id' => $found['line_id'],
        'budget' => $found['budget'],
        'status' => $found['status'],
        'potential' => $found['potential'],
        'background' => $found['background'],
        'pain_point' => $found['pain_point'],
        'requirement' => $found['requirement'],
        'financials' => $found['financials'],
        'target_date' => $found['target_date'],
        'contact_date' => $found['contact_date'],
        'lead_aux_tag' => $found['lead_aux_tag'],
        'units_sent' => $found['units_sent'] ?? null,
        'offered_listings' => $found['offered_listings'] ?? '',
    ];
    lead_line_store_draft($conn, $uid, 'await_update_menu', $data, $key);
    lead_line_send_update_menu($conn, $user, $replyToken, $data);
}

function lead_line_has_customer_details(array $data): bool
{
    foreach (['background', 'pain_point', 'requirement', 'financials', 'target_date'] as $k) {
        if (trim((string)($data[$k] ?? '')) !== '') {
            return true;
        }
    }
    $pot = trim((string)($data['potential'] ?? ''));
    if ($pot !== '' && strtoupper($pot) !== 'B') {
        // B เป็นค่าเริ่มต้นบ่อย — ไม่นับว่ามีรายละเอียด
        return true;
    }
    if (trim((string)($data['lead_aux_tag'] ?? '')) !== '') {
        return true;
    }
    return false;
}

/** @return list<string> */
function lead_line_recent_log_lines(mysqli $conn, int $userId, int $leadId, string $key, int $limit = 3): array
{
    $st = $conn->prepare(
        'SELECT status, note_enc, log_date FROM lead_status_logs
         WHERE user_id = ? AND lead_id = ? ORDER BY log_date DESC, id DESC LIMIT ?'
    );
    if (!$st) {
        return [];
    }
    $st->bind_param('iii', $userId, $leadId, $limit);
    $st->execute();
    $res = $st->get_result();
    $lines = [];
    while ($row = $res->fetch_assoc()) {
        $note = '';
        if (!empty($row['note_enc'])) {
            $note = (string)(decrypt_data($row['note_enc'], $key) ?: '');
        }
        $date = lead_line_format_contact_date((string)($row['log_date'] ?? ''));
        $stLabel = (string)($row['status'] ?? '');
        $bit = $date . ' · ' . $stLabel;
        if ($note !== '') {
            $snip = mb_strlen($note, 'UTF-8') > 40 ? mb_substr($note, 0, 40, 'UTF-8') . '…' : $note;
            $bit .= ' — ' . $snip;
        }
        $lines[] = $bit;
    }
    $st->close();
    return $lines;
}

function lead_line_send_update_menu(mysqli $conn, array $user, string $replyToken, array $data): void
{
    $name = trim((string)($data['lead_name'] ?? '')) ?: '(ไม่ระบุชื่อ)';
    $labels = lead_line_card_status_labels((string)($data['status'] ?? ''));
    $hasDet = lead_line_has_customer_details($data);
    $leadId = (int)($data['_lead_id'] ?? 0);
    $hist = lead_line_recent_log_lines($conn, (int)$user['id'], $leadId, (string)($user['encryption_key'] ?? ''), 3);

    $text = "✏️ อัพเดต: {$name}\n";
    $text .= ($data['owner_code'] !== '' ? "รหัส {$data['owner_code']} · " : '');
    $text .= ($data['project'] !== '' ? $data['project'] : '-') . "\n";
    $text .= 'Stage ' . $labels['stage'] . ' · ' . $labels['outcome'] . "\n";
    $text .= $hasDet ? "รายละเอียดลูกค้า: มีบางส่วนแล้ว\n" : "⚠️ ยังไม่มีรายละเอียดคนนี้\n";
    if ($hist) {
        $text .= "\nประวัติล่าสุด:\n· " . implode("\n· ", $hist) . "\n";
    } else {
        $text .= "\nยังไม่มีประวัติการคุย\n";
    }
    $text .= "\nเลือกสิ่งที่ต้องการทำ";

    quick_reply_send($replyToken, [[
        'type' => 'text',
        'text' => $text,
        'quickReply' => [
            'items' => [
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ บันทึกการติดต่อ') : '▸ บันทึกการติดต่อ',
                        'data' => 'action=lead_line&op=upd_contact',
                        'displayText' => 'บันทึกการติดต่อ',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ กรอกรายละเอียด') : '▸ กรอกรายละเอียด',
                        'data' => 'action=lead_line&op=upd_details',
                        'displayText' => 'กรอกรายละเอียด',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ แก้ข้อมูลหลัก') : '▸ แก้ข้อมูลหลัก',
                        'data' => 'action=lead_line&op=upd_primary',
                        'displayText' => 'แก้ข้อมูลหลัก',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ ทรัพย์ที่เสนอ') : '▸ ทรัพย์ที่เสนอ',
                        'data' => 'action=lead_line&op=upd_offers',
                        'displayText' => 'ทรัพย์ที่เสนอ',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'ยกเลิก',
                        'data' => 'action=lead_line&op=cancel',
                        'displayText' => 'ยกเลิก',
                    ],
                ],
            ],
        ],
    ]], 'none');
}

/** @return array{label:string,status:?string,note_prefix:string} */
function lead_line_contact_result_meta(string $code): array
{
    return match ($code) {
        'reached' => ['label' => 'ติดต่อได้', 'status' => null, 'note_prefix' => 'ติดต่อได้'],
        'no_answer' => ['label' => 'โทรไม่ติด', 'status' => null, 'note_prefix' => 'โทรไม่ติด'],
        'busy' => ['label' => 'ไม่รับสาย', 'status' => null, 'note_prefix' => 'ไม่รับสาย'],
        'appointment' => ['label' => 'นัดแล้ว', 'status' => 'Appointment', 'note_prefix' => 'นัดแล้ว'],
        'reject' => ['label' => 'Reject', 'status' => 'Rejected', 'note_prefix' => 'Reject'],
        'hold' => ['label' => 'Hold', 'status' => 'Hold_Reject', 'note_prefix' => 'Hold'],
        'lose' => ['label' => 'Lose', 'status' => 'Lose', 'note_prefix' => 'Lose'],
        default => ['label' => 'อัพเดต', 'status' => null, 'note_prefix' => 'อัพเดต'],
    };
}

function lead_line_send_contact_outcomes(string $replyToken, array $data): void
{
    $name = trim((string)($data['lead_name'] ?? '')) ?: 'Lead';
    $items = [];
    foreach (
        [
            'reached' => 'ติดต่อได้',
            'no_answer' => 'โทรไม่ติด',
            'busy' => 'ไม่รับสาย',
            'appointment' => 'นัดแล้ว',
            'reject' => 'Reject',
            'hold' => 'Hold',
            'lose' => 'Lose',
        ] as $code => $label
    ) {
        $items[] = [
            'type' => 'action',
            'action' => [
                'type' => 'postback',
                'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ ' . $label) : ('▸ ' . $label),
                'data' => 'action=lead_line&op=contact_result&r=' . rawurlencode($code),
                'displayText' => $label,
            ],
        ];
    }
    $items[] = [
        'type' => 'action',
        'action' => [
            'type' => 'postback',
            'label' => 'ยกเลิก',
            'data' => 'action=lead_line&op=cancel',
            'displayText' => 'ยกเลิก',
        ],
    ];
    quick_reply_send($replyToken, [[
        'type' => 'text',
        'text' => "📞 ผลติดต่อของ {$name}\nเลือกรายการด้านล่าง\n(Reject / Hold / Lose ทำได้เลยโดยไม่ต้องมีรายละเอียดลูกค้า)",
        'quickReply' => ['items' => $items],
    ]], 'none');
}

function lead_line_ask_contact_note(string $replyToken, array $data): void
{
    $meta = lead_line_contact_result_meta((string)($data['_contact_result'] ?? ''));
    quick_reply_send($replyToken, [[
        'type' => 'text',
        'text' => "✅ เลือก: {$meta['label']}\n\nพิมพ์โน้ตสั้นๆ ที่คุยวันนี้ได้เลย\nหรือกด「ข้าม」ถ้าไม่มีรายละเอียดเพิ่ม",
        'quickReply' => [
            'items' => [
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'ข้าม',
                        'data' => 'action=lead_line&op=contact_note_skip',
                        'displayText' => 'ข้ามโน้ต',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'ยกเลิก',
                        'data' => 'action=lead_line&op=cancel',
                        'displayText' => 'ยกเลิก',
                    ],
                ],
            ],
        ],
    ]], 'none');
}

function lead_line_save_contact_update(mysqli $conn, array $user, array $data, string $note): array
{
    $userId = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $leadId = (int)($data['_lead_id'] ?? 0);
    if ($leadId <= 0) {
        return ['ok' => false, 'message' => 'ไม่พบ Lead'];
    }
    $code = (string)($data['_contact_result'] ?? '');
    $meta = lead_line_contact_result_meta($code);
    $today = date('Y-m-d');
    $note = trim($note);
    $fullNote = $meta['note_prefix'] . ($note !== '' ? (': ' . $note) : '');
    $noteEnc = encrypt_data($fullNote, $key);
    $oldStatus = (string)($data['status'] ?? 'Call');
    $newStatus = $meta['status'] !== null ? $meta['status'] : $oldStatus;

    if ($meta['status'] !== null) {
        $st = $conn->prepare('UPDATE leads SET status = ?, updated_at = NOW() WHERE id = ? AND user_id = ?');
        if ($st) {
            $st->bind_param('sii', $newStatus, $leadId, $userId);
            $st->execute();
            $st->close();
        }
    } else {
        $st = $conn->prepare('UPDATE leads SET updated_at = NOW() WHERE id = ? AND user_id = ?');
        if ($st) {
            $st->bind_param('ii', $leadId, $userId);
            $st->execute();
            $st->close();
        }
    }

    log_lead_status($conn, $userId, $leadId, $newStatus, $noteEnc, $today);

    if ($meta['status'] !== null && function_exists('handle_lead_status_side_effects')) {
        handle_lead_status_side_effects(
            $conn,
            $userId,
            $key,
            '',
            (string)($data['lead_name'] ?? ''),
            $newStatus,
            (string)($data['owner_code'] ?? ''),
            null,
            $oldStatus,
            $fullNote
        );
    }

    return [
        'ok' => true,
        'message' => "บันทึกการติดต่อแล้ว\n{$meta['label']}" . ($note !== '' ? "\nโน้ต: {$note}" : '') . "\nวันที่: " . lead_line_format_contact_date($today),
    ];
}

/** หลังบันทึกการติดต่อ — ถามว่ามีทรัพย์เสนอเพิ่มไหม */
function lead_line_finish_contact_then_offer_ask(
    mysqli $conn,
    array $user,
    string $replyToken,
    array $data,
    array $result
): void {
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    if (empty($result['ok'])) {
        lead_line_clear_draft($conn, $uid);
        quick_reply_send($replyToken, [[
            'type' => 'text',
            'text' => '❌ ' . ($result['message'] ?? 'ไม่สำเร็จ'),
        ]], 'lead_sub');
        return;
    }
    unset($data['_contact_result']);
    lead_line_store_draft($conn, $uid, 'await_offer_ask', $data, $key);
    lead_line_ask_offer_followup($replyToken, $data, (string)($result['message'] ?? ''));
}

function lead_line_ask_offer_followup(string $replyToken, array $data, string $prefixMsg = ''): void
{
    $name = trim((string)($data['lead_name'] ?? '')) ?: 'Lead';
    $text = $prefixMsg !== '' ? ("✅ {$prefixMsg}\n\n") : '';
    $text .= "🏠 มีทรัพย์เสนอเพิ่มให้ {$name} ไหม?";
    quick_reply_send($replyToken, [[
        'type' => 'text',
        'text' => $text,
        'quickReply' => [
            'items' => [
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ มี') : '▸ มี',
                        'data' => 'action=lead_line&op=offer_yes',
                        'displayText' => 'มีทรัพย์เสนอเพิ่ม',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => function_exists('qr_fit_label') ? qr_fit_label('▸ ไม่มี') : '▸ ไม่มี',
                        'data' => 'action=lead_line&op=offer_no',
                        'displayText' => 'ไม่มีทรัพย์เสนอเพิ่ม',
                    ],
                ],
                [
                    'type' => 'action',
                    'action' => [
                        'type' => 'postback',
                        'label' => 'ยกเลิก',
                        'data' => 'action=lead_line&op=cancel',
                        'displayText' => 'ยกเลิก',
                    ],
                ],
            ],
        ],
    ]], 'none');
}

/** @return list<string> */
function lead_line_extract_listing_codes(string $text): array
{
    require_once __DIR__ . '/tan_workbook_import.php';
    $found = [];
    if (preg_match_all(TanWorkbookImport::LISTING_CODE_IN_TEXT_RE, $text, $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $norm = TanWorkbookImport::normalizeListingCode(($hit[1] ?? '') . ($hit[2] ?? ''));
            if ($norm !== '' && !in_array($norm, $found, true)) {
                $found[] = $norm;
            }
        }
    }
    return $found;
}

/**
 * @return array{codes:list<string>,primary:string,units:?int,note:string,raw_extra:string}
 */
function lead_line_parse_offer_text(string $text): array
{
    require_once __DIR__ . '/markdown_field_parser.php';
    require_once __DIR__ . '/tan_workbook_import.php';
    $fields = mdf_parse_labeled_text($text);
    $addRaw = trim((string)mdf_pick($fields, [
        'เสนอเพิ่ม', 'เสนอที่', 'เสนอที่ไหนบ้าง', 'รายการที่เสนอ', 'offered listings', 'เพิ่มรหัส',
    ]));
    $primaryRaw = trim((string)mdf_pick($fields, ['รหัสหลัก', 'รหัสทรัพย์ที่สนใจ', 'รหัสทรัพย์', 'listing code']));
    $unitsRaw = trim((string)mdf_pick($fields, ['เสนอไปกี่หลัง', 'เสนอไปกี่หลังแล้ว', 'units sent', 'unit sent']));
    $note = trim((string)mdf_pick($fields, ['โน้ต', 'note', 'หมายเหตุ']));

    $codes = [];
    $rawExtra = '';
    if ($addRaw !== '') {
        $codes = lead_line_extract_listing_codes($addRaw);
        $rawExtra = trim(preg_replace(TanWorkbookImport::LISTING_CODE_IN_TEXT_RE, ' ', $addRaw) ?? $addRaw);
        $rawExtra = trim(preg_replace('/[,\s]+/u', ' ', $rawExtra) ?? $rawExtra);
    } else {
        $codes = lead_line_extract_listing_codes($text);
        // ข้อความอิสระไม่มี label และไม่มีรหัส — เก็บเป็นชื่อโครงการ
        if ($codes === [] && trim($text) !== '' && !preg_match('/[:：]/u', $text)) {
            $rawExtra = trim($text);
            if (preg_match('/^(ยกเลิก|cancel)$/ui', $rawExtra)) {
                $rawExtra = '';
            }
        }
    }

    $primary = '';
    if ($primaryRaw !== '') {
        $primary = TanWorkbookImport::normalizeListingCode($primaryRaw);
        if ($primary === '') {
            $picked = lead_line_extract_listing_codes($primaryRaw);
            $primary = $picked[0] ?? '';
        }
    }

    $units = null;
    if ($unitsRaw !== '' && function_exists('lead_normalize_units_sent')) {
        $units = lead_normalize_units_sent($unitsRaw);
    }

    return [
        'codes' => $codes,
        'primary' => $primary,
        'units' => $units,
        'note' => $note,
        'raw_extra' => $rawExtra,
    ];
}

/**
 * รวมรายการเสนอเดิม + รหัสใหม่ / ข้อความเพิ่ม
 * @param list<string> $newCodes
 */
function lead_line_merge_offered_listings(string $existing, array $newCodes, string $rawExtra = ''): string
{
    require_once __DIR__ . '/tan_workbook_import.php';
    $parts = [];
    $seenCodes = [];

    $chunks = preg_split('/[\n,;|]+/u', $existing) ?: [];
    foreach ($chunks as $chunk) {
        $chunk = trim($chunk);
        if ($chunk === '') {
            continue;
        }
        $code = TanWorkbookImport::normalizeListingCode($chunk);
        if ($code !== '') {
            if (!isset($seenCodes[$code])) {
                $seenCodes[$code] = true;
                $parts[] = $code;
            }
            continue;
        }
        // free text
        if (!in_array($chunk, $parts, true)) {
            $parts[] = $chunk;
        }
    }

    foreach ($newCodes as $code) {
        $code = TanWorkbookImport::normalizeListingCode($code);
        if ($code === '' || isset($seenCodes[$code])) {
            continue;
        }
        $seenCodes[$code] = true;
        $parts[] = $code;
    }

    $rawExtra = trim($rawExtra);
    if ($rawExtra !== '') {
        foreach (preg_split('/[\n,;|]+/u', $rawExtra) ?: [] as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            $code = TanWorkbookImport::normalizeListingCode($chunk);
            if ($code !== '') {
                if (!isset($seenCodes[$code])) {
                    $seenCodes[$code] = true;
                    $parts[] = $code;
                }
                continue;
            }
            if (!in_array($chunk, $parts, true)) {
                $parts[] = $chunk;
            }
        }
    }

    $joined = implode(', ', $parts);
    return function_exists('lead_normalize_offered_listings')
        ? lead_normalize_offered_listings($joined)
        : $joined;
}

function lead_line_offer_prompt_text(array $data): string
{
    $owner = trim((string)($data['owner_code'] ?? '')) ?: '—';
    $units = $data['units_sent'] ?? null;
    $unitsLabel = ($units !== null && $units !== '') ? (string)(int)$units : 'ยังไม่ระบุ';
    $offered = trim((string)($data['offered_listings'] ?? ''));
    $offeredLabel = $offered !== '' ? $offered : 'ยังไม่ระบุ';
    if (mb_strlen($offeredLabel, 'UTF-8') > 80) {
        $offeredLabel = mb_substr($offeredLabel, 0, 80, 'UTF-8') . '…';
    }

    return "🏠 ทรัพย์ที่เสนอ\n"
        . "รหัสที่สนใจตอนนี้: {$owner}\n"
        . "เสนอไปแล้ว: {$unitsLabel} หลัง\n"
        . "รายการ: {$offeredLabel}\n\n"
        . "ส่งรหัสที่เสนอเพิ่มได้เลย เช่น\n"
        . "• เสนอเพิ่ม: TAN842, BEAM505\n"
        . "• รหัสหลัก: TAN842\n"
        . "• เสนอไปกี่หลัง: 3\n"
        . "• โน้ต: สนใจแปลงมุม\n\n"
        . "(รหัสหลัก / จำนวนหลัง / โน้ต ไม่บังคับ)\n"
        . "พิมพ์「ยกเลิก」เพื่อยกเลิก";
}

function lead_line_start_offer_edit(mysqli $conn, array $user, string $replyToken, array $data): void
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    lead_line_store_draft($conn, $uid, 'await_offer_paste', $data, $key);
    lead_line_send_prompt($replyToken, lead_line_offer_prompt_text($data));
}

/** @return array{ok:bool,message:string} */
function lead_line_save_offer_update(mysqli $conn, array $user, array $data, string $text): array
{
    $userId = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $leadId = (int)($data['_lead_id'] ?? 0);
    if ($leadId <= 0) {
        return ['ok' => false, 'message' => 'ไม่พบ Lead'];
    }

    $parsed = lead_line_parse_offer_text($text);
    if ($parsed['codes'] === [] && $parsed['raw_extra'] === '' && $parsed['primary'] === '' && $parsed['units'] === null) {
        return ['ok' => false, 'message' => "ยังไม่พบรหัสทรัพย์หรือรายการเสนอ\nลองพิมพ์ เช่น TAN842, BEAM505"];
    }

    $existingOffered = trim((string)($data['offered_listings'] ?? ''));
    $merged = lead_line_merge_offered_listings($existingOffered, $parsed['codes'], $parsed['raw_extra']);
    $codeCount = count(lead_line_extract_listing_codes($merged));
    $oldUnits = $data['units_sent'] ?? null;
    $oldUnitsN = ($oldUnits !== null && $oldUnits !== '') ? (int)$oldUnits : 0;
    $units = $parsed['units'] !== null
        ? (int)$parsed['units']
        : max($oldUnitsN, $codeCount);

    $ownerCode = trim((string)($data['owner_code'] ?? ''));
    if ($parsed['primary'] !== '') {
        $ownerCode = $parsed['primary'];
    }

    $offeredEnc = $merged !== '' ? encrypt_data($merged, $key) : null;
    $unitsBind = $units > 0 ? $units : null;

    $st = $conn->prepare(
        'UPDATE leads SET owner_code = ?, units_sent = ?, offered_listings_enc = ?, updated_at = NOW()
         WHERE id = ? AND user_id = ?'
    );
    if (!$st) {
        // schema เก่ายังไม่มี units/offered
        $st = $conn->prepare(
            'UPDATE leads SET owner_code = ?, updated_at = NOW() WHERE id = ? AND user_id = ?'
        );
        if (!$st) {
            return ['ok' => false, 'message' => 'บันทึกไม่สำเร็จ'];
        }
        $st->bind_param('sii', $ownerCode, $leadId, $userId);
        $ok = $st->execute();
        $st->close();
        if (!$ok) {
            return ['ok' => false, 'message' => 'บันทึกไม่สำเร็จ'];
        }
        return [
            'ok' => true,
            'message' => "อัพเดตรหัสที่สนใจแล้ว: {$ownerCode}\n(ฐานข้อมูลเก่ายังไม่มีช่องรายการเสนอ)",
        ];
    }

    $unitsStr = $unitsBind !== null ? (string)(int)$unitsBind : null;
    $st->bind_param('sssii', $ownerCode, $unitsStr, $offeredEnc, $leadId, $userId);
    $ok = $st->execute();
    $st->close();
    if (!$ok) {
        return ['ok' => false, 'message' => 'บันทึกไม่สำเร็จ'];
    }

    $added = $parsed['codes'];
    $logBits = [];
    if ($added) {
        $logBits[] = 'เสนอเพิ่ม: ' . implode(', ', $added);
    } elseif ($parsed['raw_extra'] !== '') {
        $logBits[] = 'เสนอเพิ่ม: ' . $parsed['raw_extra'];
    }
    if ($parsed['primary'] !== '') {
        $logBits[] = 'รหัสหลัก: ' . $parsed['primary'];
    }
    if ($parsed['note'] !== '') {
        $logBits[] = $parsed['note'];
    }
    if ($logBits) {
        $today = date('Y-m-d');
        $status = (string)($data['status'] ?? '');
        log_lead_status($conn, $userId, $leadId, $status !== '' ? $status : 'Call', encrypt_data(implode(' · ', $logBits), $key), $today);
    }

    $msg = "บันทึกการเสนอแล้ว\n";
    $msg .= 'รหัสที่สนใจ: ' . ($ownerCode !== '' ? $ownerCode : '—') . "\n";
    $msg .= 'เสนอไปแล้ว: ' . ($unitsStr !== null ? $unitsStr : '—') . " หลัง\n";
    $msg .= 'รายการ: ' . ($merged !== '' ? $merged : '—');
    if ($parsed['note'] !== '') {
        $msg .= "\nโน้ต: " . $parsed['note'];
    }
    return ['ok' => true, 'message' => $msg];
}

function lead_line_start_details_edit(mysqli $conn, array $user, string $replyToken, array $data): void
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $name = trim((string)($data['lead_name'] ?? '')) ?: 'Lead';
    $hasDet = lead_line_has_customer_details($data);
    lead_line_store_draft($conn, $uid, 'await_update_paste', $data, $key);

    $text = "📝 กรอกรายละเอียด: {$name}\n";
    if (!$hasDet) {
        $text .= "⚠️ ยังไม่มีรายละเอียดคนนี้ — กรอกชุดด้านล่างได้เลย\n\n";
    } else {
        $text .= "มีข้อมูลบางส่วนแล้ว — ส่งเฉพาะช่องที่ต้องการแก้\n\n";
        $preview = [];
        foreach (
            [
                'Potential' => $data['potential'] ?? '',
                'Background' => $data['background'] ?? '',
                'Pain Point' => $data['pain_point'] ?? '',
                'Requirement' => $data['requirement'] ?? '',
            ] as $lab => $val
        ) {
            $val = trim((string)$val);
            if ($val === '') {
                continue;
            }
            $snip = mb_strlen($val, 'UTF-8') > 30 ? mb_substr($val, 0, 30, 'UTF-8') . '…' : $val;
            $preview[] = "· {$lab}: {$snip}";
        }
        if ($preview) {
            $text .= "ค่าปัจจุบัน:\n" . implode("\n", $preview) . "\n\n";
        }
    }
    $text .= lead_line_secondary_prompt_text();
    lead_line_send_prompt($replyToken, $text);
}

function lead_line_start_primary_edit(mysqli $conn, array $user, string $replyToken, array $data): void
{
    $uid = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $name = trim((string)($data['lead_name'] ?? '')) ?: 'Lead';
    lead_line_store_draft($conn, $uid, 'await_update_primary', $data, $key);
    $text = "📋 แก้ข้อมูลหลัก: {$name}\nส่งเฉพาะช่องที่ต้องการแก้:\n\n"
        . "• ชื่อ: " . ($data['lead_name'] ?? '') . "\n"
        . "• โครงการที่สนใจ: " . ($data['project'] ?? '') . "\n"
        . "• รหัสทรัพย์: " . ($data['owner_code'] ?? '') . "\n"
        . "• Budget (ราคาทรัพย์): " . ($data['budget'] ?? '') . "\n"
        . "• วันที่: " . ($data['contact_date'] ?? '') . "\n"
        . "• เบอร์: " . ($data['phone'] ?? '') . "\n"
        . "• LINE: " . ($data['line_id'] ?? '') . "\n\n"
        . "คัดลอกโครง แก้แล้วส่งกลับทั้งก้อน\nพิมพ์「ยกเลิก」เพื่อยกเลิก";
    lead_line_send_prompt($replyToken, $text);
}

/** @param array<string,mixed> $data */
function lead_line_update_existing(mysqli $conn, array $user, array $data): array
{
    $userId = (int)$user['id'];
    $key = $user['encryption_key'] ?? '';
    $leadId = (int)($data['_lead_id'] ?? 0);
    if ($leadId <= 0) {
        return ['ok' => false, 'message' => 'ไม่พบรหัส Lead ที่จะอัพเดต'];
    }

    $leadName = trim((string)($data['lead_name'] ?? ''));
    $phone = normalize_phone_string($data['phone'] ?? '');
    $lineId = normalize_line_id_string($data['line_id'] ?? '');
    $ownerCode = trim((string)($data['owner_code'] ?? ''));
    $status = lead_line_status_value($data['status'] ?? '');
    $potential = lead_line_potential_value($data['potential'] ?? '');
    $contactRaw = trim((string)($data['contact_date'] ?? ''));
    $contactDate = '';
    if ($contactRaw !== '') {
        $contactDate = mdf_normalize_date($contactRaw) ?: '';
        if ($contactDate === '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $contactRaw)) {
            $contactDate = $contactRaw;
        }
    }
    $auxTag = lead_line_normalize_aux_label((string)($data['lead_aux_tag'] ?? ''));
    $auxTagSave = $auxTag !== '' ? $auxTag : null;
    $isAgent = $auxTag === 'agent' ? 1 : 0;

    $pLeadName = lead_line_enc($key, $leadName);
    $pProject = lead_line_enc($key, $data['project'] ?? '');
    $pPhone = lead_line_enc($key, $phone);
    $pLine = lead_line_enc($key, $lineId);
    $pBudget = lead_line_enc($key, $data['budget'] ?? '');
    $pTarget = lead_line_enc($key, $data['target_date'] ?? '');
    $pPain = lead_line_enc($key, $data['pain_point'] ?? '');
    $pFin = lead_line_enc($key, $data['financials'] ?? '');
    $pBg = lead_line_enc($key, $data['background'] ?? '');
    $pReq = lead_line_enc($key, $data['requirement'] ?? '');

    $ok = false;
    if ($contactDate !== '') {
        $st = $conn->prepare(
            'UPDATE leads SET
                lead_name_enc=?, project_enc=?, phone_enc=?, line_id_enc=?, budget_enc=?, potential=?,
                target_date_enc=?, pain_point_enc=?, requirement_enc=?, financials_enc=?, background_enc=?,
                status=?, owner_code=?, lead_aux_tag=?, is_agent=?, contact_date=?, updated_at=NOW()
             WHERE id=? AND user_id=?'
        );
        if ($st) {
            $st->bind_param(
                'ssssssssssssssisii',
                $pLeadName, $pProject, $pPhone, $pLine, $pBudget, $potential,
                $pTarget, $pPain, $pReq, $pFin, $pBg, $status, $ownerCode, $auxTagSave, $isAgent,
                $contactDate, $leadId, $userId
            );
            $ok = $st->execute();
            $st->close();
        }
    }
    if (!$ok) {
        $st = $conn->prepare(
            'UPDATE leads SET
                lead_name_enc=?, project_enc=?, phone_enc=?, line_id_enc=?, budget_enc=?, potential=?,
                target_date_enc=?, pain_point_enc=?, requirement_enc=?, financials_enc=?, background_enc=?,
                status=?, owner_code=?, lead_aux_tag=?, is_agent=?, updated_at=NOW()
             WHERE id=? AND user_id=?'
        );
        if ($st) {
            $st->bind_param(
                'ssssssssssssssiii',
                $pLeadName, $pProject, $pPhone, $pLine, $pBudget, $potential,
                $pTarget, $pPain, $pReq, $pFin, $pBg, $status, $ownerCode, $auxTagSave, $isAgent,
                $leadId, $userId
            );
            $ok = $st->execute();
            $st->close();
        }
    }
    if (!$ok) {
        $st = $conn->prepare(
            'UPDATE leads SET
                lead_name_enc=?, project_enc=?, phone_enc=?, line_id_enc=?, budget_enc=?, potential=?,
                target_date_enc=?, pain_point_enc=?, requirement_enc=?, financials_enc=?, background_enc=?,
                status=?, owner_code=?, updated_at=NOW()
             WHERE id=? AND user_id=?'
        );
        if (!$st) {
            return ['ok' => false, 'message' => 'อัพเดตไม่สำเร็จ'];
        }
        $st->bind_param(
            'sssssssssssssii',
            $pLeadName, $pProject, $pPhone, $pLine, $pBudget, $potential,
            $pTarget, $pPain, $pReq, $pFin, $pBg, $status, $ownerCode, $leadId, $userId
        );
        if (!$st->execute()) {
            $st->close();
            return ['ok' => false, 'message' => 'อัพเดตไม่สำเร็จ'];
        }
        $st->close();
    }

    $codeRow = $conn->prepare('SELECT lead_code FROM leads WHERE id=? AND user_id=? LIMIT 1');
    $leadCode = '';
    if ($codeRow) {
        $codeRow->bind_param('ii', $leadId, $userId);
        $codeRow->execute();
        $leadCode = (string)($codeRow->get_result()->fetch_assoc()['lead_code'] ?? '');
        $codeRow->close();
    }

    return ['ok' => true, 'message' => 'อัพเดต Lead เรียบร้อย', 'lead_code' => $leadCode, 'id' => $leadId];
}
