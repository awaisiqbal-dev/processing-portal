<?php
declare(strict_types=1);

/**
 * OCR → structured details.
 *
 * After a document's text is read (app/ocr.php), its details are taken out as "label: value" pairs in the same order
 * as on the document — Name, Father Name, Passport No, CNIC, Date of Birth, … — and saved in document_ocr.fields.
 *
 *   1. AI (the Gemini / OpenAI keys in Admin → OCR, else the assistant's Gemini keys) reads the text and lists
 *      every labelled field exactly as printed. It is told never to invent a value.
 *   2. Without AI, "Label: value" lines are taken from the text as they are.
 *   3. Passports: the machine-readable lines (MRZ, the two lines with <<<) are decoded and their check digits
 *      tested; CNIC numbers are checked for the 12345-1234567-1 pattern. These automatic checks, plus a comparison
 *      with the student's name in the portal, help staff judge whether the data read is real.
 *   4. Staff then compare the details with the original side by side (OCR → student), correct a value if needed and
 *      mark the document "Checked".
 */

require_once __DIR__ . '/ocr.php';

const OCR_FIELDS_PROMPT = "You get the text of one student document (read by OCR). List EVERY labelled detail on it, in the same order as on the document, "
    . "with the label exactly as printed (e.g. Name, Father Name, Passport No, CNIC No, Date of Birth, Place of Birth, Date of Issue, Date of Expiry, "
    . "Roll No, Registration No, Board / University, Degree, CGPA, Marks, Total Marks, Grade, Account No, Balance, Test Date, Overall Band …) and the value exactly as written. "
    . "For tables of subjects/marks, give one field per row (label = subject, value = marks / grade). "
    . "Never invent, guess, correct or translate a value; if a label has no readable value, skip it. "
    . "Return ONLY JSON: {\"document_type\": \"Passport | CNIC | Degree | Transcript | Matric certificate | Intermediate certificate | IELTS result | Bank statement | CV | Offer letter | Other\", "
    . "\"fields\": [{\"label\": \"...\", \"value\": \"...\"}]}";

function ocr_fields_ready(): bool {
    static $ok = null;
    if ($ok === null) {
        try { $ok = in_array('fields', array_column(q('PRAGMA table_info(document_ocr)')->fetchAll(), 'name'), true); }
        catch (Throwable) { $ok = false; }
    }
    return $ok;
}

// ---------------------------------------------------------------- AI
/** Ask an AI for JSON about some text: OCR keys (Gemini / OpenAI-compatible) first, then the assistant's Gemini keys. */
function ocr_ai_json(string $prompt, string $text): ?array {
    $full = $prompt . "\n\nDOCUMENT TEXT:\n" . mb_substr($text, 0, 14000);
    $parse = function (string $raw): ?array {
        $raw = trim(preg_replace('/^```[a-z]*|```$/m', '', trim($raw)) ?? '');
        $j = json_decode($raw, true);
        if (!is_array($j) && preg_match('/\{.*\}/s', $raw, $m)) $j = json_decode($m[0], true);
        return is_array($j) ? $j : null;
    };
    foreach (ocr_provider_rows(true) as $p) {
        if (!in_array($p['provider'], ['gemini', 'openai'], true)) continue;
        $def = OCR_PROVIDERS[$p['provider']];
        $endpoint = rtrim(trim((string)$p['endpoint']) ?: $def['endpoint'], '/');
        $model = trim((string)$p['model']) ?: $def['model'];
        try {
            if ($p['provider'] === 'gemini') {
                $body = json_encode(['contents' => [['parts' => [['text' => $full]]]], 'generationConfig' => ['temperature' => 0, 'responseMimeType' => 'application/json']]);
                $j = ocr_check_http(ocr_http($endpoint . '/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode(trim((string)$p['api_key'])), $body, ['Content-Type: application/json'], 90), $def['name']);
                $raw = implode('', array_map(fn($x) => (string)($x['text'] ?? ''), $j['candidates'][0]['content']['parts'] ?? []));
            } else {
                $body = json_encode(['model' => $model, 'temperature' => 0, 'messages' => [['role' => 'user', 'content' => $full]]]);
                $j = ocr_check_http(ocr_http($endpoint . '/chat/completions', $body, ['Content-Type: application/json', 'Authorization: Bearer ' . trim((string)$p['api_key'])], 90), $def['name']);
                $raw = (string)($j['choices'][0]['message']['content'] ?? '');
            }
            if (($out = $parse($raw)) !== null) return $out + ['_by' => $def['name']];
        } catch (OcrQuotaException $e) { ocr_pause_key($p, $e->getMessage()); }
        catch (Throwable) {}
    }
    // the assistant's Gemini keys (free-model ladder)
    try {
        if (!function_exists('assistant_keys')) require_once __DIR__ . '/assistant.php';
        if (assistant_keys()) {
            $res = gemini_request(['contents' => [['role' => 'user', 'parts' => [['text' => $full]]]],
                                   'generationConfig' => assistant_gen_config(['temperature' => 0, 'maxOutputTokens' => 4000, 'responseMimeType' => 'application/json'], 0)], 40);
            if ($res[0]) {
                $raw = '';
                foreach ($res[1]['candidates'][0]['content']['parts'] ?? [] as $part) if (isset($part['text']) && empty($part['thought'])) $raw .= $part['text'];
                if (($out = $parse($raw)) !== null) return $out + ['_by' => 'Google Gemini'];
            }
        }
    } catch (Throwable) {}
    return null;
}

// ---------------------------------------------------------------- without AI
/** "Label: value" lines and two-column table rows, in document order. */
function ocr_fields_from_text(string $text): array {
    $out = []; $seen = [];
    foreach (preg_split('/\R/u', $text) ?: [] as $line) {
        $line = trim(preg_replace('/[*_`#>]+/u', '', $line) ?? '');
        if ($line === '' || mb_strlen($line) > 220) continue;
        $label = $value = null;
        if (preg_match('/^\|\s*([^|]{2,60}?)\s*\|\s*([^|]{1,160}?)\s*\|?\s*$/u', $line, $m) && !preg_match('/^-+$/', trim($m[1]))) { [$label, $value] = [$m[1], $m[2]]; }
        elseif (preg_match('/^([\p{L}][\p{L}\p{N} .\'\/()&\-]{1,48}?)\s*[:：]\s*(.{1,160})$/u', $line, $m)) { [$label, $value] = [$m[1], $m[2]]; }
        if ($label === null) continue;
        $label = trim($label, " \t.-"); $value = trim($value, " \t|");
        if ($value === '' || preg_match('/^-{2,}$/', $value) || mb_strlen($label) < 2) continue;
        $k = mb_strtolower($label . '|' . $value);
        if (isset($seen[$k])) continue;
        $seen[$k] = 1;
        $out[] = ['label' => $label, 'value' => $value];
    }
    // well-known numbers even when they have no label
    if (preg_match('/\b(\d{5}-\d{7}-\d)\b/', $text, $m) && !array_filter($out, fn($f) => str_contains($f['value'], $m[1]))) array_unshift($out, ['label' => 'CNIC No (found in text)', 'value' => $m[1]]);
    return array_slice($out, 0, 120);
}

// ---------------------------------------------------------------- passport MRZ
function ocr_mrz_check_digit(string $s): int {
    $w = [7, 3, 1]; $sum = 0;
    foreach (str_split($s) as $i => $c) {
        $v = ctype_digit($c) ? (int)$c : (ctype_upper($c) ? ord($c) - 55 : 0);   // '<' = 0
        $sum += $v * $w[$i % 3];
    }
    return $sum % 10;
}
/** Finds and decodes a passport MRZ (TD3: 2 × 44). Returns fields + check results, or null. */
function ocr_parse_mrz(string $text): ?array {
    $lines = [];
    foreach (preg_split('/\R/u', strtoupper($text)) ?: [] as $l) {
        $l = preg_replace('/[\s|`]/', '', $l) ?? '';
        $l = str_replace(['«', '‹'], '<', $l);
        if (strlen($l) >= 40 && strlen($l) <= 46 && preg_match('/^[A-Z0-9<]+$/', $l)) $lines[] = $l;
    }
    for ($i = 0; $i + 1 < count($lines); $i++) {
        $a = $lines[$i]; $b = $lines[$i + 1];
        if ($a[0] !== 'P' || !str_contains($a, '<<')) continue;
        $a = str_pad(substr($a, 0, 44), 44, '<'); $b = str_pad(substr($b, 0, 44), 44, '<');
        [$sur, $given] = array_pad(explode('<<', substr($a, 5), 2), 2, '');
        $num = substr($b, 0, 9); $dob = substr($b, 13, 6); $exp = substr($b, 21, 6); $pers = substr($b, 28, 14);
        $digit = fn(string $part, string $cd) => ctype_digit($cd) && ocr_mrz_check_digit($part) === (int)$cd;
        $checks = [
            'number' => $digit($num, $b[9]), 'birth' => $digit($dob, $b[19]), 'expiry' => $digit($exp, $b[27]),
            'personal' => $b[42] === '<' || $digit($pers, $b[42]),
            'overall' => ctype_digit($b[43]) && ocr_mrz_check_digit(substr($b, 0, 10) . substr($b, 13, 7) . substr($b, 21, 22)) === (int)$b[43],
        ];
        $date = function (string $yymmdd, bool $future) {
            if (!ctype_digit($yymmdd)) return $yymmdd;
            $yy = (int)substr($yymmdd, 0, 2); $cur = (int)date('y');
            $y = $future ? 2000 + $yy : ($yy > $cur ? 1900 + $yy : 2000 + $yy);
            return sprintf('%02d/%02d/%04d', (int)substr($yymmdd, 4, 2), (int)substr($yymmdd, 2, 2), $y);
        };
        $clean = fn(string $s) => trim(preg_replace('/<+/', ' ', $s) ?? '');
        return [
            'fields' => [
                ['label' => 'Surname (MRZ)', 'value' => $clean($sur)],
                ['label' => 'Given names (MRZ)', 'value' => $clean($given)],
                ['label' => 'Passport No (MRZ)', 'value' => $clean($num)],
                ['label' => 'Nationality (MRZ)', 'value' => $clean(substr($b, 10, 3))],
                ['label' => 'Date of birth (MRZ)', 'value' => $date($dob, false)],
                ['label' => 'Sex (MRZ)', 'value' => $clean(substr($b, 20, 1))],
                ['label' => 'Date of expiry (MRZ)', 'value' => $date($exp, true)],
                ['label' => 'Personal No / CNIC (MRZ)', 'value' => $clean($pers)],
            ],
            'checks' => $checks, 'number' => $clean($num), 'name' => trim($clean($given) . ' ' . $clean($sur)), 'expiry_raw' => $exp,
        ];
    }
    return null;
}

// ---------------------------------------------------------------- automatic checks
function ocr_name_tokens(string $s): array {
    $s = mb_strtolower(preg_replace('/[^\p{L} ]+/u', ' ', $s) ?? '');
    return array_values(array_filter(explode(' ', $s), fn($t) => mb_strlen($t) >= 3 && !in_array($t, ['muhammad', 'mohammad', 'muhammed', 'syed', 'bin', 'binte', 'the'], true)));
}
/** Checks that help judge whether what was read is real. Each: ['ok' => true|false|null, 'text' => '...']. */
function ocr_fields_checks(array $fields, ?array $mrz, array $student, string $text): array {
    $checks = [];
    if ($mrz) {
        $c = $mrz['checks'];
        $all = $c['number'] && $c['birth'] && $c['expiry'] && $c['overall'];
        $checks[] = ['ok' => $all, 'text' => $all ? 'Passport machine lines (MRZ) found and their check digits are correct — the number, birth date and expiry were read correctly.'
            : 'Passport machine lines (MRZ) found but some check digits do not match (' . implode(', ', array_keys(array_filter($c, fn($v) => !$v))) . ') — compare with the original.'];
        if (ctype_digit($mrz['expiry_raw'])) {
            $exp = strtotime(sprintf('20%s-%s-%s', substr($mrz['expiry_raw'], 0, 2), substr($mrz['expiry_raw'], 2, 2), substr($mrz['expiry_raw'], 4, 2)));
            if ($exp) $checks[] = ['ok' => $exp > time() + 180 * 86400 ? true : ($exp > time() ? null : false),
                'text' => $exp > time() ? 'Passport valid until ' . date('j M Y', $exp) . ($exp < time() + 180 * 86400 ? ' — less than 6 months left.' : '.') : 'Passport expired on ' . date('j M Y', $exp) . '.'];
        }
        foreach ($fields as $f) {
            if (preg_match('/passport\s*(no|number|#)/i', $f['label']) && !str_contains($f['label'], 'MRZ')) {
                $v = strtoupper(preg_replace('/\s+/', '', $f['value']) ?? '');
                $checks[] = ['ok' => $v === $mrz['number'], 'text' => $v === $mrz['number'] ? 'Printed passport number matches the machine lines.' : 'Printed passport number (' . $f['value'] . ') differs from the machine lines (' . $mrz['number'] . ').'];
                break;
            }
        }
    }
    foreach ($fields as $f) {
        if (preg_match('/\b(cnic|nic|nicop|identity\s*(card|number|no)|b-?form|citizen(ship)?\s*(no|number|#))/i', $f['label']) && !str_contains($f['label'], 'MRZ')) {
            $digits = preg_replace('/\D/', '', $f['value']) ?? '';
            $checks[] = ['ok' => strlen($digits) === 13, 'text' => strlen($digits) === 13 ? 'CNIC number has the correct 13-digit format (' . substr($digits, 0, 5) . '-' . substr($digits, 5, 7) . '-' . substr($digits, 12) . ').'
                : 'CNIC "' . $f['value'] . '" does not have 13 digits — compare with the original.'];
            break;
        }
    }
    // the student's name in the portal vs the name on the document
    $portal = ocr_name_tokens((string)($student['name'] ?? ''));
    if ($portal) {
        $docName = '';
        foreach ($fields as $f) if (preg_match('/^(full\s*)?name\b|^name of (the )?(student|candidate|applicant)|^student.?s? name|^candidate.?s? name|given names|surname/i', $f['label'])) $docName .= ' ' . $f['value'];
        if ($mrz) $docName .= ' ' . $mrz['name'];
        $hay = $docName !== '' ? ocr_name_tokens($docName) : ocr_name_tokens(mb_substr($text, 0, 4000));
        $hit = count(array_intersect($portal, $hay));
        $checks[] = ['ok' => $hit >= min(2, count($portal)) ? true : ($hit ? null : false),
            'text' => $hit >= min(2, count($portal)) ? 'The student\'s name in the portal (' . $student['name'] . ') appears on this document.'
                : ($hit ? 'Only part of the student\'s name (' . $student['name'] . ') was found on this document — check it.' : 'The student\'s name in the portal (' . $student['name'] . ') was not found on this document — is it the right student\'s document?')];
    }
    if (!$fields) $checks[] = ['ok' => null, 'text' => 'No labelled details were found; only the full text is available.'];
    return $checks;
}

// ---------------------------------------------------------------- run for one document
/** Takes the details out of a read document and saves them. Returns 'done' | 'none' | 'failed'. */
function ocr_extract_fields(int $ocrId, bool $useAi = true): string {
    if (!ocr_fields_ready()) return 'failed';
    $row = q('SELECT * FROM document_ocr WHERE id = ?', [$ocrId])->fetch();
    if (!$row || $row['status'] !== 'done') return 'failed';
    $text = trim((string)$row['text']);
    $student = q('SELECT id, name FROM students WHERE id = ?', [(int)$row['student_id']])->fetch() ?: ['name' => ''];
    if ($text === '' || $text === '(no text found)') {
        q("UPDATE document_ocr SET fields = '[]', fields_status = 'none', fields_method = NULL, checks = '[]' WHERE id = ?", [$ocrId]);
        return 'none';
    }
    $type = null; $fields = []; $method = 'text';
    $ai = $useAi ? ocr_ai_json(OCR_FIELDS_PROMPT, $text) : null;
    if ($ai && is_array($ai['fields'] ?? null)) {
        foreach ($ai['fields'] as $f) {
            if (!is_array($f)) continue;
            $l = trim((string)($f['label'] ?? '')); $v = trim(is_scalar($f['value'] ?? null) ? (string)$f['value'] : json_encode($f['value'] ?? ''));
            if ($l !== '' && $v !== '') $fields[] = ['label' => mb_substr($l, 0, 80), 'value' => mb_substr($v, 0, 500)];
        }
        $type = trim((string)($ai['document_type'] ?? '')) ?: null;
        $method = 'ai:' . ($ai['_by'] ?? 'AI');
    }
    if (!$fields) { $fields = ocr_fields_from_text($text); $method = 'text'; }
    $mrz = ocr_parse_mrz($text);
    if ($mrz) {
        foreach ($mrz['fields'] as $mf) $fields[] = $mf;
        $type = $type ?: 'Passport';
    }
    $checks = ocr_fields_checks($fields, $mrz, $student, $text);
    q("UPDATE document_ocr SET doc_type = ?, fields = ?, fields_status = ?, fields_method = ?, checks = ?, checked_by = NULL, checked_at = NULL WHERE id = ?",
      [$type, json_encode(array_values($fields), JSON_UNESCAPED_UNICODE), $fields ? 'done' : 'none', $method, json_encode($checks, JSON_UNESCAPED_UNICODE), $ocrId]);
    try { ocr_write_doc_files($ocrId); } catch (Throwable) {}
    return $fields ? 'done' : 'none';
}

/** Documents read before this feature: take their details out, a few per run (cron). */
function ocr_fields_backfill(int $limit = 8): int {
    if (!ocr_fields_ready()) return 0;
    $n = 0;
    foreach (q("SELECT id FROM document_ocr WHERE status = 'done' AND COALESCE(fields_status, '') = '' ORDER BY id DESC LIMIT " . (int)$limit)->fetchAll() as $r) {
        ocr_extract_fields((int)$r['id']);
        $n++;
    }
    return $n;
}

/** Staff corrected values and/or confirmed them against the original. */
function ocr_save_checked(array $actor, int $ocrId, array $labels, array $values, bool $confirm, string $note = ''): void {
    $row = q('SELECT * FROM document_ocr WHERE id = ?', [$ocrId])->fetch();
    if (!$row) return;
    $old = json_decode((string)$row['fields'], true) ?: [];
    $new = [];
    foreach ($labels as $i => $l) {
        $l = trim((string)$l); $v = trim((string)($values[$i] ?? ''));
        if ($l === '' && $v === '') continue;
        $f = ['label' => mb_substr($l, 0, 80), 'value' => mb_substr($v, 0, 500)];
        $before = $old[$i] ?? null;
        if (!$before || $before['label'] !== $f['label'] || $before['value'] !== $f['value']) $f['edited'] = $actor['name'];
        elseif (!empty($before['edited'])) $f['edited'] = $before['edited'];
        $new[] = $f;
    }
    q('UPDATE document_ocr SET fields = ?, fields_status = ?, checked_by = ?, checked_at = ?, checked_note = ? WHERE id = ?',
      [json_encode($new, JSON_UNESCAPED_UNICODE), $new ? 'done' : 'none', $confirm ? (int)$actor['id'] : $row['checked_by'], $confirm ? now() : $row['checked_at'],
       $note !== '' ? mb_substr($note, 0, 500) : $row['checked_note'], $ocrId]);
    try { ocr_write_doc_files($ocrId); ocr_write_combined((int)$row['student_id']); } catch (Throwable) {}
}

/** Markdown block with the details table + checks (used in the per-document and the "all documents" files). */
function ocr_fields_markdown(array $row, bool $withHeading = true): string {
    $fields = json_decode((string)($row['fields'] ?? ''), true) ?: [];
    $checks = json_decode((string)($row['checks'] ?? ''), true) ?: [];
    if (!$fields && !$checks) return '';
    $cell = fn(string $s) => str_replace(['|', "\r", "\n"], ['/', ' ', ' '], $s);
    $md = $withHeading ? "## Details\n\n" : '';
    if (!empty($row['doc_type'])) $md .= "Document type: **" . $row['doc_type'] . "**\n\n";
    if ($fields) {
        $md .= "| Field | Value |\n|---|---|\n";
        foreach ($fields as $f) $md .= '| ' . $cell((string)$f['label']) . ' | ' . $cell((string)$f['value']) . (!empty($f['edited']) ? ' *(corrected)*' : '') . " |\n";
        $md .= "\n";
    }
    if ($checks) {
        $md .= "### Checks\n\n";
        foreach ($checks as $c) $md .= '- ' . ($c['ok'] === true ? '✓' : ($c['ok'] === false ? '✗' : '!')) . ' ' . $c['text'] . "\n";
        $md .= "\n";
    }
    if (!empty($row['checked_at'])) {
        $by = (string)(q('SELECT name FROM users WHERE id = ?', [(int)$row['checked_by']])->fetchColumn() ?: '');
        $md .= "_Checked against the original by " . $by . ' on ' . substr((string)$row['checked_at'], 0, 16) . (!empty($row['checked_note']) ? ' — ' . $row['checked_note'] : '') . "_\n\n";
    } else {
        $md .= "_Not yet checked against the original by staff._\n\n";
    }
    return $md;
}
