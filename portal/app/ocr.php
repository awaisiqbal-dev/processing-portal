<?php
declare(strict_types=1);

/**
 * OCR of the documents available in the portal.
 *
 * Flow (runs in the background from cron/ocr.php, and from Admin → OCR):
 *   1. ocr_sync_queue(): every document that has a file (uploaded or Google Drive) and has no OCR yet,
 *      or whose file changed, is queued (document_ocr.status = 'pending').
 *      Documents that were already in the portal before OCR started are marked as backfill.
 *   2. ocr_process_batch(): a few documents per run.
 *        New or replaced documents first (as soon as possible).
 *        Then the old documents, a set number of STUDENTS per day (Admin → OCR, default 10): every document of
 *        those students is read that day; the others stay "remaining" for the next days.
 *        PDF with a text layer / Word .docx  -> text taken directly (free, no API).
 *        Scans, photos, image-only PDFs     -> sent to the OCR services in Admin → OCR, in priority order.
 *        When a key's limit is full (HTTP 429 / quota message) it is paused and the next key is tried.
 *   3. The text is saved as Markdown (.md) and Word (.docx) in the private OCR folder (/data/ocr on Railway)
 *      and in the database; the document then shows its Details / Text / Word / Markdown buttons.
 *   4. Its labelled details (Name, Father Name, Passport No, CNIC …) are taken out in document order, with automatic
 *      checks, and put at the top of the .md / .docx as a table (app/ocr_fields.php). Staff compare them with the
 *      original side by side and mark the document "Checked".
 */

require_once __DIR__ . '/stages.php';

const OCR_PROVIDERS = [
    'gemini'        => ['name' => 'Google Gemini (AI Studio key)',       'needs_key' => true,  'endpoint' => 'https://generativelanguage.googleapis.com/v1beta', 'model' => 'gemini-2.5-flash', 'pdf' => true],
    'google_vision' => ['name' => 'Google Cloud Vision',                 'needs_key' => true,  'endpoint' => 'https://vision.googleapis.com/v1',                  'model' => '',                 'pdf' => true],
    'mistral'       => ['name' => 'Mistral OCR',                         'needs_key' => true,  'endpoint' => 'https://api.mistral.ai/v1',                          'model' => 'mistral-ocr-latest', 'pdf' => true],
    'ocr_space'     => ['name' => 'OCR.space (free or PRO key)',         'needs_key' => true,  'endpoint' => 'https://api.ocr.space/parse/image',                  'model' => '2',                'pdf' => true],
    'openai'        => ['name' => 'OpenAI-compatible (OpenAI, OpenRouter, Groq, any /chat/completions)', 'needs_key' => true, 'endpoint' => 'https://api.openai.com/v1', 'model' => 'gpt-4o-mini', 'pdf' => true],
];
const OCR_MIN_CHARS_PER_PAGE = 40;     // fewer characters than this per page = scanned PDF, send to OCR
const OCR_MAX_BYTES = 20 * 1024 * 1024;
const OCR_MAX_ATTEMPTS = 3;
const OCR_PROMPT = 'Extract ALL text from this document exactly as written (OCR). Keep the reading order. Use Markdown: headings for titles, '
    . 'pipe tables for tables, one line per line of text. Do not summarise, translate, or add comments. If there is no text, reply with: (no text found)';

/** Private folder for OCR output (never served directly by the web server). */
function ocr_storage_dir(): string {
    $railwayData = getenv('RAILWAY_VOLUME_MOUNT_PATH') ?: (is_dir('/data') ? '/data' : '');
    $base = ($railwayData !== '' && is_dir($railwayData) && is_writable($railwayData))
        ? rtrim($railwayData, '/\\') . '/ocr'
        : dirname(ROOT) . '/storage_secure/ocr';
    if (!is_dir($base)) @mkdir($base, 0775, true);
    return $base;
}

function ocr_enabled(): bool { return (string)setting('ocr_enabled', '1') === '1'; }
function ocr_batch_size(): int { return max(1, min(100, (int)setting('ocr_batch_size', '15'))); }
/** Old (already saved) students whose documents are read per day. */
function ocr_students_per_day(): int { return max(0, min(500, (int)setting('ocr_students_per_day', '10'))); }
/** "Read everything": every waiting document is read as fast as the OCR keys allow, without the per-day limit (Admin → OCR). */
function ocr_read_all(): bool { return (string)setting('ocr_read_all', '1') === '1'; }

/** The hidden developer account: only it sees why a document is not read (error texts). */
function ocr_is_developer(?array $u = null): bool {
    $u ??= function_exists('current_user') ? current_user() : null;
    if (!$u) return false;
    try { return (int)q('SELECT COALESCE(hidden, 0) FROM users WHERE id = ? AND COALESCE(read_only, 0) = 0', [(int)$u['id']])->fetchColumn() === 1; }
    catch (Throwable) { return false; }
}

/**
 * Why documents are not read yet, grouped (developer only): [['reason' => ..., 'fix' => ..., 'count' => n, 'students' => [names]], ...].
 */
function ocr_reasons(): array {
    $out = [];
    $add = function (string $reason, string $fix, array $r) use (&$out) {
        $k = $reason;
        $out[$k] ??= ['reason' => $reason, 'fix' => $fix, 'count' => 0, 'students' => []];
        $out[$k]['count']++;
        if (count($out[$k]['students']) < 6 && !in_array($r['name'], $out[$k]['students'], true)) $out[$k]['students'][] = $r['name'];
    };
    if (!ocr_enabled()) $out['off'] = ['reason' => 'Automatic OCR is switched off', 'fix' => 'Team → System → OCR → switch it on.', 'count' => 0, 'students' => []];
    $today = ocr_today_students();
    foreach (q("SELECT o.status, o.error, o.attempts, o.is_backfill, o.student_id, o.next_try_at, s.name FROM document_ocr o JOIN students s ON s.id = o.student_id
                WHERE o.status != 'done' ORDER BY s.name") as $r) {
        $e = trim((string)$r['error']);
        if ($r['status'] === 'pending') {
            if (str_starts_with($e, 'Needs OCR')) $add('Scanned file or photo — needs an OCR key', 'Add an OCR key (e.g. Gemini) in Team → System → OCR.', $r);
            elseif (str_starts_with($e, 'All OCR keys are at their limit')) $add('All OCR keys reached their limit', 'Waits and retries by itself; add another key in Team → System → OCR to go faster.', $r);
            elseif ($e !== '') $add('Tried ' . (int)$r['attempts'] . '×, will try again: ' . mb_substr($e, 0, 140), 'Retries by itself (' . OCR_MAX_ATTEMPTS . ' tries).', $r);
            elseif ((int)$r['is_backfill'] === 1 && !ocr_read_all() && !in_array((int)$r['student_id'], $today, true))
                $add('Old document waiting its turn (' . ocr_students_per_day() . ' students a day)', 'Admin → OCR → "Read everything" reads them all without the daily limit.', $r);
            else $add('In the queue — will be read in the next few minutes', 'Nothing to do.', $r);
        } elseif ($r['status'] === 'failed') {
            $add('Could not be read: ' . mb_substr($e !== '' ? $e : 'unknown error', 0, 160), 'Admin → OCR → "Try failed ones again" after fixing the cause.', $r);
        } else {
            $add('Not readable: ' . mb_substr($e !== '' ? $e : 'unknown', 0, 160), str_contains($e, 'Google Drive') ? 'Share the Drive file as "anyone with the link".' : 'Upload the document again as PDF or photo.', $r);
        }
    }
    usort($out, fn($a, $b) => $b['count'] <=> $a['count']);
    return array_values($out);
}

/** When OCR started: documents saved before this moment are "old" (backfill). */
function ocr_started_at(): string {
    $t = (string)setting('ocr_started_at', '');
    if ($t === '') { $t = now(); set_setting('ocr_started_at', $t); }
    return $t;
}

/** Students started today by the daily backfill. */
function ocr_today_students(): array {
    if ((string)setting('ocr_backfill_day', '') !== date('Y-m-d')) return [];
    return array_map('intval', (array)json_decode((string)setting('ocr_backfill_students', '[]'), true));
}
function ocr_set_today_students(array $ids): void {
    set_setting('ocr_backfill_day', date('Y-m-d'));
    set_setting('ocr_backfill_students', json_encode(array_values(array_unique(array_map('intval', $ids)))));
}

/** Per-student OCR summary: verified = every document read (none waiting or failed); remaining = still to do. */
function ocr_student_summary(): array {
    $r = q("SELECT COUNT(*) AS total,
                   SUM(CASE WHEN waiting = 0 AND failed = 0 AND done > 0 THEN 1 ELSE 0 END) AS verified,
                   SUM(CASE WHEN failed > 0 THEN 1 ELSE 0 END) AS with_failed
            FROM (SELECT student_id, SUM(status = 'pending') AS waiting, SUM(status = 'failed') AS failed, SUM(status = 'done') AS done
                  FROM document_ocr GROUP BY student_id)")->fetch();
    $total = (int)($r['total'] ?? 0); $verified = (int)($r['verified'] ?? 0);
    return ['students' => $total, 'verified' => $verified, 'remaining' => $total - $verified, 'with_failed' => (int)($r['with_failed'] ?? 0),
            'today' => count(ocr_today_students()), 'per_day' => ocr_students_per_day()];
}

/** OCR state of one student: 'verified' | 'remaining' | '' (no documents with files). */
function ocr_student_state(int $studentId): string {
    try {
        $r = q("SELECT COUNT(*) n, SUM(status = 'pending') w, SUM(status = 'failed') f, SUM(status = 'done') d FROM document_ocr WHERE student_id = ?", [$studentId])->fetch();
    } catch (Throwable) { return ''; }
    if (!(int)$r['n']) return '';
    return ((int)$r['w'] === 0 && (int)$r['f'] === 0 && (int)$r['d'] > 0) ? 'verified' : 'remaining';
}

/** Label of a document for messages / file names. */
function ocr_doc_label(string $kind, int $ref, ?string $customTitle = null): string {
    if ($kind === 'doc') return DOCS[$ref] ?? ('Document ' . ($ref + 1));
    return $customTitle ?: 'Other document';
}

// ---------------------------------------------------------------- queue

/** Queue every document with a file that has no OCR yet or whose file changed. Returns how many were queued. */
function ocr_sync_queue(int $limit = 5000): int {
    $now = now(); $n = 0;
    $existing = [];
    foreach (q('SELECT student_id, doc_kind, doc_ref, source_path FROM document_ocr') as $r) {
        $existing[$r['student_id'] . '|' . $r['doc_kind'] . '|' . $r['doc_ref']] = (string)$r['source_path'];
    }
    $started = ocr_started_at();
    $firstScan = !$existing;
    $rows = [];
    foreach (q("SELECT d.student_id, d.doc_index AS ref, d.file_path, COALESCE(NULLIF(d.updated_at, ''), d.uploaded_at) AS changed FROM student_documents d
                JOIN students s ON s.id = d.student_id WHERE d.file_path IS NOT NULL AND d.file_path != ''") as $r) $rows[] = ['doc', $r];
    foreach (q("SELECT c.student_id, c.id AS ref, c.file_path, c.created_at AS changed FROM custom_documents c JOIN students s ON s.id = c.student_id
                WHERE c.file_path IS NOT NULL AND c.file_path != ''") as $r) $rows[] = ['custom', $r];
    foreach ($rows as [$kind, $r]) {
        if ($n >= $limit) break;
        $key = $r['student_id'] . '|' . $kind . '|' . $r['ref'];
        $path = (string)$r['file_path'];
        // Old (read N students a day) only when it was already in the portal when OCR started (the very first scan).
        // Anything that appears later (uploaded today, a new student, a replaced file) is read straight away.
        $old = $firstScan ? 1 : 0;
        if (!array_key_exists($key, $existing)) {
            q('INSERT OR IGNORE INTO document_ocr (student_id, doc_kind, doc_ref, source_path, status, is_backfill, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
              [(int)$r['student_id'], $kind, (int)$r['ref'], $path, 'pending', $old, $now, $now]);
            $n++;
        } elseif ($existing[$key] !== $path) {      // file replaced: a new document, do it again soon
            q("UPDATE document_ocr SET source_path = ?, status = 'pending', attempts = 0, error = NULL, next_try_at = NULL, is_backfill = 0, updated_at = ?
               WHERE student_id = ? AND doc_kind = ? AND doc_ref = ?", [$path, $now, (int)$r['student_id'], $kind, (int)$r['ref']]);
            $n++;
        }
    }
    // documents that were removed: forget their OCR
    q("DELETE FROM document_ocr WHERE doc_kind = 'doc' AND NOT EXISTS (SELECT 1 FROM student_documents d WHERE d.student_id = document_ocr.student_id
       AND d.doc_index = document_ocr.doc_ref AND d.file_path IS NOT NULL AND d.file_path != '')");
    q("DELETE FROM document_ocr WHERE doc_kind = 'custom' AND NOT EXISTS (SELECT 1 FROM custom_documents c WHERE c.id = document_ocr.doc_ref
       AND c.student_id = document_ocr.student_id AND c.file_path IS NOT NULL AND c.file_path != '')");
    return $n;
}

/** Counts per status, for Admin → OCR. */
function ocr_stats(): array {
    $out = ['pending' => 0, 'done' => 0, 'failed' => 0, 'skipped' => 0];
    foreach (q('SELECT status, COUNT(*) n FROM document_ocr GROUP BY status') as $r) $out[$r['status']] = (int)$r['n'];
    return $out;
}

/** OCR rows for one student, keyed "doc:<index>" / "custom:<id>". */
function ocr_rows_for_student(int $studentId): array {
    $out = [];
    try {
        $extra = '';
        try { require_once __DIR__ . '/ocr_fields.php'; if (ocr_fields_ready()) $extra = ', checked_at'; } catch (Throwable) {}
        foreach (q('SELECT id, doc_kind, doc_ref, status, method, provider_name, pages, chars, error, updated_at' . $extra . ' FROM document_ocr WHERE student_id = ?', [$studentId]) as $r) {
            $out[$r['doc_kind'] . ':' . $r['doc_ref']] = $r;
        }
    } catch (Throwable) {}
    return $out;
}

/** Small badge + links shown next to a document for staff. */
function ocr_badge_html(?array $row, int $studentId): string {
    if (!$row) return '';
    $base = 'ocr_file.php?id=' . $studentId . '&kind=' . rawurlencode((string)$row['doc_kind']) . '&ref=' . (int)$row['doc_ref'];
    switch ($row['status']) {
        case 'done':
            $how = $row['method'] === 'text' ? 'text read directly from the file' : 'read by ' . ($row['provider_name'] ?: 'OCR');
            $viewer = current_user();
            $checkPage = ($viewer && is_admin_role($viewer['role']) ? 'admin' : 'officer') . '/ocr_student.php?id=' . $studentId . (isset($row['id']) ? '#ocr' . (int)$row['id'] : '');
            return (!empty($row['checked_at']) ? '<span class="pill sm ok" title="Details compared with the original by staff">✓ Checked</span> ' : '')
                . '<a class="btn sm ghost" href="' . h(url($checkPage)) . '" title="' . h('Details next to the original, to check them · ' . $how) . '">Details</a>'
                . ' <a class="btn sm ghost" href="' . h(url($base . '&fmt=view')) . '" target="_blank">Text</a>'
                . ' <a class="btn sm ghost" href="' . h(url($base . '&fmt=md')) . '" title="Markdown">.md</a>'
                . ' <a class="btn sm ghost" href="' . h(url($base . '&fmt=docx')) . '" title="Word">.docx</a>';
        case 'failed':   // the reason is shown to the developer only
            return '<span class="pill sm bad"' . (ocr_is_developer() ? ' title="' . h((string)$row['error']) . '"' : '') . '>OCR failed</span>';
        case 'skipped':
            return '<span class="pill sm"' . (ocr_is_developer() ? ' title="' . h((string)$row['error']) . '"' : '') . '>No OCR</span>';
        default:
            return '';   // still in the queue: nothing to show
    }
}

// ---------------------------------------------------------------- providers (keys)

/**
 * The key set in Railway → Variables (OCR_PROVIDER, OCR_API_KEY, optional OCR_MODEL, OCR_ENDPOINT), as a provider row with id 0.
 * Keys added in Admin → OCR are used first; this one comes last. The admin can turn it off or resume it from the portal.
 */
function ocr_env_provider(): ?array {
    $key = trim((string)(getenv('OCR_API_KEY') ?: ''));
    if ($key === '') return null;
    $prov = strtolower(trim((string)(getenv('OCR_PROVIDER') ?: 'gemini')));
    return ['id' => 0, 'provider' => isset(OCR_PROVIDERS[$prov]) ? $prov : 'gemini', 'label' => 'Railway variable', 'api_key' => $key,
            'model' => trim((string)(getenv('OCR_MODEL') ?: '')), 'endpoint' => trim((string)(getenv('OCR_ENDPOINT') ?: '')),
            'priority' => 999, 'active' => (string)setting('ocr_env_key_enabled', '1') === '1' ? 1 : 0,
            'exhausted_until' => (string)setting('ocr_env_exhausted_until', '') ?: null, 'last_error' => (string)setting('ocr_env_last_error', '') ?: null,
            'last_used_at' => null, 'pages_month' => (string)setting('ocr_env_pages_month', ''), 'pages_used' => (int)setting('ocr_env_pages_used', '0'), 'is_env' => true];
}

function ocr_provider_rows(bool $onlyUsable = false): array {
    $rows = q('SELECT * FROM ocr_providers ORDER BY priority ASC, id ASC')->fetchAll();
    if ($env = ocr_env_provider()) $rows[] = $env;
    if (!$onlyUsable) return $rows;
    $now = now();
    return array_values(array_filter($rows, fn($p) => (int)$p['active'] === 1 && isset(OCR_PROVIDERS[$p['provider']])
        && (empty($p['exhausted_until']) || $p['exhausted_until'] <= $now)));
}

/** Usage / error bookkeeping that also works for the Railway-variable key (id 0, kept in settings). */
function ocr_provider_note(array $p, ?string $error, int $pages = 0): void {
    if ((int)$p['id'] === 0) {
        set_setting('ocr_env_last_error', (string)$error);
        if ($pages > 0) {
            $same = (string)setting('ocr_env_pages_month', '') === date('Y-m');
            set_setting('ocr_env_pages_used', (string)(($same ? (int)setting('ocr_env_pages_used', '0') : 0) + $pages));
            set_setting('ocr_env_pages_month', date('Y-m'));
        }
        return;
    }
    if ($pages > 0) {
        q('UPDATE ocr_providers SET last_used_at = ?, last_error = NULL, pages_used = CASE WHEN pages_month = ? THEN pages_used + ? ELSE ? END, pages_month = ? WHERE id = ?',
          [now(), date('Y-m'), $pages, $pages, date('Y-m'), (int)$p['id']]);
    } else {
        q('UPDATE ocr_providers SET last_error = ?, last_used_at = ? WHERE id = ?', [mb_substr((string)$error, 0, 500), now(), (int)$p['id']]);
    }
}

function ocr_mask_key(string $k): string {
    $k = trim($k);
    if ($k === '') return '—';
    return strlen($k) <= 8 ? str_repeat('•', strlen($k)) : substr($k, 0, 3) . str_repeat('•', 6) . substr($k, -4);
}

/** HTTP POST helper. Returns [status, body, curlError]. */
function ocr_http(string $url, string $body, array $headers, int $timeout = 120): array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout, CURLOPT_CONNECTTIMEOUT => 15,
    ]);
    $resp = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    return [$status, $resp === false ? '' : (string)$resp, $err];
}

/** Thrown when a key's limit / quota is full: the key is paused and the next one is tried. */
class OcrQuotaException extends RuntimeException {}

function ocr_check_http(array $res, string $who): array {
    [$status, $body, $err] = $res;
    if ($err !== '' && $status === 0) throw new RuntimeException("$who: could not connect ($err)");
    $j = json_decode($body, true);
    $msg = '';
    if (is_array($j)) $msg = (string)($j['error']['message'] ?? $j['message'] ?? $j['detail'] ?? (is_string($j['error'] ?? null) ? $j['error'] : '') ?? '');
    if (is_array($j) && isset($j['ErrorMessage'])) $msg = is_array($j['ErrorMessage']) ? implode(' ', $j['ErrorMessage']) : (string)$j['ErrorMessage'];
    if ($msg === '' && $status >= 400) $msg = substr(trim(strip_tags($body)), 0, 200);
    $quotaWords = '/quota|rate.?limit|limit (exceeded|reached)|exceeded|too many requests|resource.?exhausted|billing|credits?|insufficient|maximum.*(per|daily|monthly)/i';
    if ($status === 429 || ($status === 403 && preg_match($quotaWords, $msg)) || ($status === 402)) {
        throw new OcrQuotaException("$who: limit reached" . ($msg ? " ($msg)" : ''));
    }
    if ($status >= 400 || !is_array($j)) throw new RuntimeException("$who: HTTP $status" . ($msg ? " — $msg" : ''));
    return $j;
}

/** Runs one provider on a file. Returns ['text' => markdown, 'pages' => n]. */
function ocr_call_provider(array $p, string $bytes, string $mime, string $fileName): array {
    $def = OCR_PROVIDERS[$p['provider']] ?? null;
    if (!$def) throw new RuntimeException('Unknown OCR provider ' . $p['provider']);
    $key = trim((string)$p['api_key']);
    $endpoint = rtrim(trim((string)$p['endpoint']) ?: $def['endpoint'], '/');
    $model = trim((string)$p['model']) ?: $def['model'];
    $b64 = base64_encode($bytes);
    $who = $def['name'];
    switch ($p['provider']) {
        case 'gemini':
            $url = $endpoint . '/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($key);
            $body = json_encode(['contents' => [['parts' => [['text' => OCR_PROMPT], ['inline_data' => ['mime_type' => $mime, 'data' => $b64]]]]],
                                 'generationConfig' => ['temperature' => 0]]);
            $j = ocr_check_http(ocr_http($url, $body, ['Content-Type: application/json']), $who);
            $parts = $j['candidates'][0]['content']['parts'] ?? [];
            $text = implode("\n", array_map(fn($x) => (string)($x['text'] ?? ''), $parts));
            return ['text' => $text, 'pages' => 0];

        case 'google_vision':
            if ($mime === 'application/pdf') {
                $out = []; $pages = 0;
                for ($start = 1; $start <= 50; $start += 5) {           // Vision reads 5 PDF pages per call
                    $body = json_encode(['requests' => [['inputConfig' => ['content' => $b64, 'mimeType' => 'application/pdf'],
                        'features' => [['type' => 'DOCUMENT_TEXT_DETECTION']], 'pages' => range($start, $start + 4)]]]);
                    $res = ocr_http($endpoint . '/files:annotate?key=' . rawurlencode($key), $body, ['Content-Type: application/json']);
                    if ($start > 1 && $res[0] === 400) break;            // asked past the last page
                    $j = ocr_check_http($res, $who);
                    $r0 = $j['responses'][0] ?? [];
                    foreach ($r0['responses'] ?? [] as $pg) { $out[] = (string)($pg['fullTextAnnotation']['text'] ?? ''); $pages++; }
                    $total = (int)($r0['totalPages'] ?? 0);
                    if ($total === 0 || $start + 4 >= $total) break;
                }
                return ['text' => implode("\n\n---\n\n", $out), 'pages' => $pages];
            }
            $body = json_encode(['requests' => [['image' => ['content' => $b64], 'features' => [['type' => 'DOCUMENT_TEXT_DETECTION']]]]]);
            $j = ocr_check_http(ocr_http($endpoint . '/images:annotate?key=' . rawurlencode($key), $body, ['Content-Type: application/json']), $who);
            if (!empty($j['responses'][0]['error']['message'])) throw new RuntimeException($who . ': ' . $j['responses'][0]['error']['message']);
            return ['text' => (string)($j['responses'][0]['fullTextAnnotation']['text'] ?? ''), 'pages' => 1];

        case 'mistral':
            $doc = $mime === 'application/pdf'
                ? ['type' => 'document_url', 'document_url' => 'data:application/pdf;base64,' . $b64]
                : ['type' => 'image_url', 'image_url' => 'data:' . $mime . ';base64,' . $b64];
            $j = ocr_check_http(ocr_http($endpoint . '/ocr', json_encode(['model' => $model, 'document' => $doc]),
                ['Content-Type: application/json', 'Authorization: Bearer ' . $key]), $who);
            $pages = $j['pages'] ?? [];
            return ['text' => implode("\n\n---\n\n", array_map(fn($x) => (string)($x['markdown'] ?? ''), $pages)), 'pages' => count($pages)];

        case 'ocr_space':
            $form = http_build_query(['apikey' => $key, 'base64Image' => 'data:' . $mime . ';base64,' . $b64,
                'OCREngine' => in_array($model, ['1', '2', '3'], true) ? $model : '2', 'scale' => 'true', 'isTable' => 'true',
                'filetype' => strtoupper(pathinfo($fileName, PATHINFO_EXTENSION) ?: ($mime === 'application/pdf' ? 'PDF' : 'JPG'))]);
            $j = ocr_check_http(ocr_http($endpoint, $form, ['Content-Type: application/x-www-form-urlencoded']), $who);
            if (!empty($j['IsErroredOnProcessing'])) {
                $m = is_array($j['ErrorMessage'] ?? null) ? implode(' ', $j['ErrorMessage']) : (string)($j['ErrorMessage'] ?? 'error');
                if (preg_match('/limit|maximum|exceed|quota/i', $m)) throw new OcrQuotaException("$who: $m");
                throw new RuntimeException("$who: $m");
            }
            $res = $j['ParsedResults'] ?? [];
            return ['text' => implode("\n\n---\n\n", array_map(fn($x) => (string)($x['ParsedText'] ?? ''), $res)), 'pages' => count($res)];

        case 'openai':
            $part = $mime === 'application/pdf'
                ? ['type' => 'file', 'file' => ['filename' => $fileName ?: 'document.pdf', 'file_data' => 'data:application/pdf;base64,' . $b64]]
                : ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $mime . ';base64,' . $b64]];
            $body = json_encode(['model' => $model, 'temperature' => 0, 'messages' => [['role' => 'user', 'content' => [['type' => 'text', 'text' => OCR_PROMPT], $part]]]]);
            $j = ocr_check_http(ocr_http($endpoint . '/chat/completions', $body, ['Content-Type: application/json', 'Authorization: Bearer ' . $key]), $who);
            return ['text' => (string)($j['choices'][0]['message']['content'] ?? ''), 'pages' => 0];
    }
    throw new RuntimeException('Unsupported provider');
}

/** A tiny built-in test image ("OCR TEST 123") to check that a key works. */
function ocr_test_provider(array $p): array {
    $png = base64_decode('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');
    try {
        $r = ocr_call_provider($p, $png, 'image/png', 'test.png');
        return ['ok' => true, 'message' => 'Works. The service answered' . (trim($r['text']) !== '' ? ': "' . mb_substr(trim(preg_replace('/\s+/', ' ', $r['text'])), 0, 60) . '"' : ' (no text in the test image).')];
    } catch (OcrQuotaException $e) {
        return ['ok' => false, 'message' => 'The key works but its limit is full: ' . $e->getMessage()];
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }
}

// ---------------------------------------------------------------- reading files

/** Local path of a stored file (uploads), or null. */
function ocr_local_file(string $path): ?string {
    if ($path === '' || str_starts_with($path, 'gdrive:')) return null;
    $base = realpath(ROOT . '/uploads');
    foreach ([ROOT . '/' . ltrim($path, '/\\'), $path] as $c) {
        $r = realpath($c);
        if ($r && is_file($r) && $base && str_starts_with($r, rtrim($base, '/\\') . DIRECTORY_SEPARATOR)) return $r;
    }
    return null;
}

/** Downloads a Google Drive file shared with "anyone with the link". Returns [bytes, fileName] or null. */
function ocr_fetch_drive(string $fid): ?array {
    if (!preg_match('/^[A-Za-z0-9_\-]+$/', $fid)) return null;
    $ch = curl_init('https://drive.google.com/uc?export=download&id=' . rawurlencode($fid));
    $name = '';
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => 60,
        CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_USERAGENT => 'Mozilla/5.0 (PMS OCR)',
        CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$name) {
            if (stripos($line, 'content-disposition:') === 0 && preg_match('/filename\*?=(?:UTF-8\'\')?"?([^";]+)/i', $line, $m)) $name = rawurldecode(trim($m[1]));
            return strlen($line);
        }]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ct = (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    if ($body === false || $code !== 200 || strlen((string)$body) < 100 || (stripos($ct, 'text/html') !== false)) return null;
    return [(string)$body, $name];
}

/** Runs ocr_tools.py. */
function ocr_python(array $args): array {
    $cmd = 'python3 ' . escapeshellarg(__DIR__ . '/ocr_tools.py');
    foreach ($args as $a) $cmd .= ' ' . escapeshellarg((string)$a);
    $out = @shell_exec($cmd . ' 2>/dev/null');
    $j = json_decode((string)$out, true);
    return is_array($j) ? $j : ['error' => 'python3 helper not available'];
}

function ocr_mime_of(string $bytes, string $name): string {
    $fi = finfo_open(FILEINFO_MIME_TYPE);
    $m = strtolower((string)finfo_buffer($fi, $bytes));
    finfo_close($fi);
    if ($m === 'application/zip' && strtolower(pathinfo($name, PATHINFO_EXTENSION)) === 'docx') $m = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    return $m;
}

// ---------------------------------------------------------------- processing

/** Processes up to $limit queued documents. Returns ['done'=>, 'failed'=>, 'skipped'=>, 'waiting'=>, 'messages'=>[]]. */
function ocr_process_batch(int $limit = 0): array {
    $limit = $limit > 0 ? $limit : ocr_batch_size();
    $now = now();
    // an OCR key is usable (again): scans that were waiting for one are read now, not an hour later
    if (ocr_provider_rows(true)) {
        q("UPDATE document_ocr SET next_try_at = NULL, error = NULL WHERE status = 'pending' AND (error LIKE 'Needs OCR%' OR error LIKE 'All OCR keys are at their limit%')");
    }
    $res = ['done' => 0, 'failed' => 0, 'skipped' => 0, 'waiting' => 0, 'messages' => []];
    // 1. new / replaced documents first
    $rows = q("SELECT * FROM document_ocr WHERE status = 'pending' AND is_backfill = 0 AND (next_try_at IS NULL OR next_try_at <= ?) ORDER BY id LIMIT " . (int)$limit, [$now])->fetchAll();
    // 2. old documents: today's students, then start new students until today's number is reached
    if (count($rows) < $limit) {
        $today = ocr_today_students();
        $room = $limit - count($rows);
        $pick = function (array $ids) use ($now, &$room): array {
            if (!$ids || $room <= 0) return [];
            $in = implode(',', array_map('intval', $ids));
            $got = q("SELECT * FROM document_ocr WHERE status = 'pending' AND is_backfill = 1 AND student_id IN ($in)
                      AND (next_try_at IS NULL OR next_try_at <= ?) ORDER BY student_id, id LIMIT " . (int)$room, [$now])->fetchAll();
            $room -= count($got);
            return $got;
        };
        $rows = array_merge($rows, $pick($today));
        $perDay = ocr_read_all() ? PHP_INT_MAX : ocr_students_per_day();   // "Read everything": no daily limit
        while ($room > 0 && count($today) < $perDay) {
            $notIn = $today ? ' AND student_id NOT IN (' . implode(',', array_map('intval', $today)) . ')' : '';
            $next = q("SELECT student_id FROM document_ocr WHERE status = 'pending' AND is_backfill = 1 AND (next_try_at IS NULL OR next_try_at <= ?)$notIn
                       ORDER BY student_id LIMIT 1", [$now])->fetchColumn();
            if (!$next) break;
            $today[] = (int)$next;
            ocr_set_today_students($today);
            $rows = array_merge($rows, $pick([(int)$next]));
        }
    }
    foreach ($rows as $row) {
        $r = ocr_process_one($row);
        if ($r === 'limited') { $res['waiting']++; break; }   // every key is at its limit: stop for now
        $res[$r]++;
    }
    return $res;
}

/** Marks a row; $status = done|failed|skipped|pending. */
function ocr_mark(int $id, string $status, array $f = []): void {
    $f['status'] = $status; $f['updated_at'] = now();
    $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($f)));
    q("UPDATE document_ocr SET $sets WHERE id = ?", array_merge(array_values($f), [$id]));
}

/** OCR of one queued row. Returns done|failed|skipped|waiting (no OCR service yet)|limited (every key at its limit). */
function ocr_process_one(array $row): string {
    $id = (int)$row['id']; $sid = (int)$row['student_id']; $kind = (string)$row['doc_kind']; $ref = (int)$row['doc_ref'];
    $path = (string)$row['source_path'];
    $title = $kind === 'custom' ? (string)(q('SELECT title FROM custom_documents WHERE id = ?', [$ref])->fetchColumn() ?: '') : null;
    $label = ocr_doc_label($kind, $ref, $title);
    $student = q('SELECT id, name FROM students WHERE id = ?', [$sid])->fetch();
    if (!$student) { q('DELETE FROM document_ocr WHERE id = ?', [$id]); return 'skipped'; }

    // 1. get the file
    $bytes = null; $fileName = basename($path);
    if (str_starts_with($path, 'gdrive:')) {
        $got = ocr_fetch_drive(substr($path, 7));
        if ($got) { [$bytes, $n] = $got; if ($n !== '') $fileName = $n; }
        else return ocr_fail($row, 'Could not download the file from Google Drive (it must be shared as "anyone with the link").');
    } else {
        $local = ocr_local_file($path);
        if (!$local) { ocr_mark($id, 'skipped', ['error' => 'The file is not on the server any more.']); return 'skipped'; }
        if (filesize($local) > OCR_MAX_BYTES) { ocr_mark($id, 'skipped', ['error' => 'File larger than 20 MB.']); return 'skipped'; }
        $bytes = (string)file_get_contents($local);
        $dbName = $kind === 'doc'
            ? (string)q('SELECT file_name FROM student_documents WHERE student_id = ? AND doc_index = ?', [$sid, $ref])->fetchColumn()
            : (string)q('SELECT file_name FROM custom_documents WHERE id = ?', [$ref])->fetchColumn();
        if ($dbName !== '') $fileName = $dbName;
    }
    $mime = ocr_mime_of($bytes, $fileName);
    $isImage = in_array($mime, ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/bmp', 'image/tiff', 'image/heic'], true);
    $isPdf = $mime === 'application/pdf';
    $isDocx = $mime === 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    if (!$isImage && !$isPdf && !$isDocx) { ocr_mark($id, 'skipped', ['error' => 'This file type cannot be read (' . $mime . ').']); return 'skipped'; }

    $tmp = tempnam(sys_get_temp_dir(), 'ocr');
    file_put_contents($tmp, $bytes);
    if ($isImage || $isPdf) { try { ocr_make_preview($id, $sid, $tmp, $mime); } catch (Throwable) {} }   // page pictures, shown next to the OCR data
    try {
        // 2. free: text already inside the file
        if ($isPdf || $isDocx) {
            $t = ocr_python([$isPdf ? 'pdftext' : 'docxtext', $tmp]);
            if (empty($t['error'])) {
                $texts = array_map('strval', (array)($t['texts'] ?? []));
                $pages = max(1, (int)($t['pages'] ?? 1));
                $joined = trim(implode("\n\n---\n\n", array_map('trim', $texts)));
                $chars = mb_strlen(preg_replace('/\s+/u', '', $joined));
                if ($isDocx || $chars >= OCR_MIN_CHARS_PER_PAGE * $pages) {
                    return ocr_save($row, $student, $label, $joined, 'text', null, $pages);
                }
            } elseif ($isDocx) {
                ocr_mark($id, 'skipped', ['error' => 'Could not read the Word file.']); return 'skipped';
            }
        }
        // 3. OCR services, in priority order
        $providers = ocr_provider_rows(true);
        if (!$providers) {
            ocr_mark($id, 'pending', ['error' => 'Needs OCR: add an OCR service in Admin → OCR.', 'next_try_at' => date('Y-m-d H:i:s', time() + 3600)]);
            return 'waiting';
        }
        $errors = [];
        foreach ($providers as $p) {
            try {
                $r = ocr_call_provider($p, $bytes, $mime, $fileName);
                $text = trim((string)$r['text']);
                $pages = (int)$r['pages'] ?: 1;
                ocr_provider_note($p, null, $pages);
                return ocr_save($row, $student, $label, $text, 'api', $p, $pages);
            } catch (OcrQuotaException $e) {
                ocr_pause_key($p, $e->getMessage());
                $errors[] = $e->getMessage();
            } catch (Throwable $e) {
                ocr_provider_note($p, mb_substr($e->getMessage(), 0, 500));
                $errors[] = $e->getMessage();
            }
        }
        if (!ocr_provider_rows(true)) {   // every key is now at its limit
            ocr_mark($id, 'pending', ['error' => 'All OCR keys are at their limit; will retry.', 'next_try_at' => date('Y-m-d H:i:s', time() + 3600)]);
            return 'limited';
        }
        return ocr_fail($row, implode(' | ', $errors));
    } finally {
        @unlink($tmp);
    }
}

function ocr_fail(array $row, string $error): string {
    $attempts = (int)$row['attempts'] + 1;
    if ($attempts >= OCR_MAX_ATTEMPTS) { ocr_mark((int)$row['id'], 'failed', ['error' => mb_substr($error, 0, 1000), 'attempts' => $attempts]); return 'failed'; }
    ocr_mark((int)$row['id'], 'pending', ['error' => mb_substr($error, 0, 1000), 'attempts' => $attempts, 'next_try_at' => date('Y-m-d H:i:s', time() + 900 * $attempts)]);
    return 'failed';
}

/** A key hit its limit: pause it for 12 hours and tell the admins once. */
function ocr_pause_key(array $p, string $why): void {
    $until = date('Y-m-d H:i:s', time() + 12 * 3600);
    if ((int)$p['id'] === 0) { set_setting('ocr_env_exhausted_until', $until); set_setting('ocr_env_last_error', mb_substr($why, 0, 500)); }
    else q('UPDATE ocr_providers SET exhausted_until = ?, last_error = ?, updated_at = ? WHERE id = ?', [$until, mb_substr($why, 0, 500), now(), (int)$p['id']]);
    $name = (OCR_PROVIDERS[$p['provider']]['name'] ?? $p['provider']) . ($p['label'] !== '' ? ' (' . $p['label'] . ')' : '');
    try {
        foreach (q("SELECT id FROM users WHERE role IN ('super_admin', 'admin') AND active = 1") as $a) {
            create_notification((int)$a['id'], 'ocr', 'OCR key limit reached',
                "$name has reached its limit and is paused until $until. The next OCR key is used; add or change keys in Admin → OCR.");
        }
    } catch (Throwable) {}
}

/** Saves the text: database + .md + .docx in the private OCR folder. */
function ocr_save(array $row, array $student, string $label, string $text, string $method, ?array $p, int $pages): string {
    $sid = (int)$row['student_id'];
    if ($text === '' || preg_match('/^\(?no text found\)?$/i', $text)) $text = '(no text found)';
    ocr_mark((int)$row['id'], 'done', [
        'method' => $method, 'provider_id' => $p ? (int)$p['id'] : null,
        'provider_name' => $p ? (OCR_PROVIDERS[$p['provider']]['name'] ?? $p['provider']) . ($p['label'] !== '' ? ' · ' . $p['label'] : '') : null,
        'pages' => $pages, 'chars' => mb_strlen($text), 'text' => $text,
        'error' => null, 'next_try_at' => null,
    ]);
    ocr_write_doc_files((int)$row['id']);
    // the labelled details (Name, Father Name, Passport No, CNIC …) + checks; rewrites the .md / .docx with a details table
    try { require_once __DIR__ . '/ocr_fields.php'; if (ocr_fields_ready()) ocr_extract_fields((int)$row['id']); } catch (Throwable) {}
    try { ocr_write_combined($sid); } catch (Throwable) {}      // keep the student's "all documents" file up to date
    return 'done';
}

/** (Re)writes one document's .md and .docx: title, details table + checks, then the full text. */
function ocr_write_doc_files(int $ocrId): void {
    $row = q('SELECT * FROM document_ocr WHERE id = ?', [$ocrId])->fetch();
    if (!$row || $row['status'] !== 'done') return;
    $sid = (int)$row['student_id'];
    $student = q('SELECT id, name FROM students WHERE id = ?', [$sid])->fetch();
    if (!$student) return;
    $title = $row['doc_kind'] === 'custom' ? (string)(q('SELECT title FROM custom_documents WHERE id = ?', [(int)$row['doc_ref']])->fetchColumn() ?: '') : null;
    $label = ocr_doc_label((string)$row['doc_kind'], (int)$row['doc_ref'], $title);
    $dir = ocr_storage_dir() . '/' . $sid;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $base = $row['doc_kind'] . '_' . (int)$row['doc_ref'];
    $details = '';
    try { require_once __DIR__ . '/ocr_fields.php'; if (ocr_fields_ready()) $details = ocr_fields_markdown($row); } catch (Throwable) {}
    $md = "# " . $label . "\n\n"
        . "Student: " . $student['name'] . " (#$sid)  \n"
        . "Read on: " . substr((string)$row['updated_at'], 0, 16) . " · " . ($row['method'] === 'text' ? 'text taken directly from the file' : 'OCR by ' . ($row['provider_name'] ?: 'OCR')) . "\n\n---\n\n"
        . $details
        . ($details !== '' ? "## Full text\n\n" : '')
        . trim((string)$row['text']) . "\n";
    file_put_contents("$dir/$base.md", $md);
    // Word file: the document's page pictures first, then the details and the text (the .md stays text only)
    $pics = ocr_preview_md($ocrId, $sid, $label);
    $src = "$dir/$base.md";
    if ($pics !== '') { $src = "$dir/$base.word.md"; file_put_contents($src, "## The document\n\n" . $pics . "---\n\n" . $md); }
    $docx = ocr_python(['makedocx', $src, "$dir/$base.docx", $label . ' — ' . $student['name']]);
    if ($src !== "$dir/$base.md") @unlink($src);
    $docxPath = empty($docx['error']) && is_file("$dir/$base.docx") ? "$dir/$base.docx" : null;
    q('UPDATE document_ocr SET md_path = ?, docx_path = ? WHERE id = ?', ["$dir/$base.md", $docxPath, $ocrId]);
}

// ---------------------------------------------------------------- per-student view, combined file, export

/** Every OCR row of a student in document order (core documents 1..n, then other documents), with a label. */
function ocr_student_docs(int $studentId): array {
    $titles = q('SELECT id, title FROM custom_documents WHERE student_id = ?', [$studentId])->fetchAll(PDO::FETCH_KEY_PAIR);
    $rows = q("SELECT * FROM document_ocr WHERE student_id = ? ORDER BY CASE doc_kind WHEN 'doc' THEN 0 ELSE 1 END, doc_ref", [$studentId])->fetchAll();
    foreach ($rows as &$r) {
        $r['label'] = ocr_doc_label($r['doc_kind'], (int)$r['doc_ref'], $titles[(int)$r['doc_ref']] ?? null);
        $r['number'] = $r['doc_kind'] === 'doc' ? sprintf('%02d', (int)$r['doc_ref'] + 1) : 'O' . (int)$r['doc_ref'];
    }
    return $rows;
}

/** One Markdown text with every document of the student, in order, with a short header. */
function ocr_combined_markdown(int $studentId, bool $withPictures = false): string {
    $s = q('SELECT * FROM students WHERE id = ?', [$studentId])->fetch();
    if (!$s) return '';
    $docs = ocr_student_docs($studentId);
    $done = count(array_filter($docs, fn($d) => $d['status'] === 'done'));
    $out = "# " . $s['name'] . " — all documents (OCR)\n\n"
         . "| | |\n|---|---|\n"
         . "| Student ID | #" . $studentId . " |\n"
         . "| Country | " . ($s['country'] ?? '') . " |\n"
         . "| Program | " . trim(($s['program_level'] ?? '') . ' ' . ($s['applied_for'] ?? '')) . " |\n"
         . "| Intake | " . ($s['intake'] ?? '') . " |\n"
         . "| Documents read | $done of " . count($docs) . " |\n"
         . "| Made on | " . date('Y-m-d H:i') . " |\n\n";
    $out .= "## Contents\n\n";   // the Word file also shows each document's pictures (see ocr_write_combined)
    foreach ($docs as $d) {
        $st = ['done' => 'read', 'pending' => 'waiting', 'failed' => 'could not be read', 'skipped' => 'not readable'][$d['status']] ?? $d['status'];
        $out .= "- " . $d['number'] . " " . $d['label'] . " — " . $st . "\n";
    }
    foreach ($docs as $d) {
        $out .= "\n---\n\n## " . $d['number'] . " " . $d['label'] . "\n\n";
        if ($d['status'] === 'done') {
            $det = function_exists('ocr_fields_markdown') ? ocr_fields_markdown($d, false) : '';
            $out .= "_" . ($d['method'] === 'text' ? 'Text taken directly from the file' : 'Read by ' . $d['provider_name']) . " · " . substr((string)$d['updated_at'], 0, 16) . "_\n\n"
                  . ($withPictures ? ocr_preview_md((int)$d['id'], $studentId, $d['label']) : '')
                  . ($det !== '' ? $det . "### Full text\n\n" : '')
                  . trim((string)$d['text']) . "\n";
        } else {
            $out .= "_Not read yet_\n";   // reasons are for the developer only (Admin → OCR)
        }
    }
    return $out;
}

/** Writes <ocr folder>/<student>/_all_documents.md and .docx. Returns [mdPath, docxPath|null]. */
function ocr_write_combined(int $studentId): array {
    try { require_once __DIR__ . '/ocr_fields.php'; } catch (Throwable) {}
    $md = ocr_combined_markdown($studentId);
    $dir = ocr_storage_dir() . '/' . $studentId;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    file_put_contents("$dir/_all_documents.md", $md);
    $name = (string)q('SELECT name FROM students WHERE id = ?', [$studentId])->fetchColumn();
    // Word file: every document's pictures next to its data (pictures cannot travel inside the .md)
    file_put_contents("$dir/_all_documents.word.md", ocr_combined_markdown($studentId, true));
    $r = ocr_python(['makedocx', "$dir/_all_documents.word.md", "$dir/_all_documents.docx", $name . ' — all documents (OCR)']);
    @unlink("$dir/_all_documents.word.md");
    return ["$dir/_all_documents.md", empty($r['error']) && is_file("$dir/_all_documents.docx") ? "$dir/_all_documents.docx" : null];
}

function ocr_safe_name(string $s, int $max = 60): string {
    $s = preg_replace('/[^\p{L}\p{N} _\-().]+/u', '', $s) ?? '';
    $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
    return mb_substr($s !== '' ? $s : 'file', 0, $max);
}

/**
 * ZIP of OCR data, organised like the full backup:
 *   OCR_<date>/index.csv                               every student: country, documents read, status
 *   OCR_<date>/<Country>/<Name> #<id>/00 ALL DOCUMENTS.md / .docx   everything of the student in one file
 *   OCR_<date>/<Country>/<Name> #<id>/ocr_text/<nn Document>.md / .docx
 *   OCR_<date>/<Country>/<Name> #<id>/original/<nn Document>.<ext>  (only when $withOriginals; uploaded files)
 * $studentIds = null means every student that has at least one document read.
 */
function ocr_build_zip(?array $studentIds, bool $withOriginals): string {
    if (!class_exists('ZipArchive')) throw new RuntimeException('The PHP zip extension is not installed on this server.');
    if ($studentIds === null) $studentIds = array_map('intval', q("SELECT DISTINCT student_id FROM document_ocr WHERE status = 'done'")->fetchAll(PDO::FETCH_COLUMN));
    $tmp = tempnam(sys_get_temp_dir(), 'ocrzip');
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::OVERWRITE) !== true) throw new RuntimeException('Could not create the ZIP file.');
    $root = 'OCR_' . date('Y-m-d');
    $csv = fopen('php://temp', 'w+');
    fputcsv($csv, ['Student ID', 'Name', 'Country', 'Documents', 'Read', 'Waiting', 'Failed', 'Status', 'Folder']);
    foreach ($studentIds as $sid) {
        $s = q('SELECT id, name, country FROM students WHERE id = ?', [$sid])->fetch();
        if (!$s) continue;
        $docs = ocr_student_docs($sid);
        $read = count(array_filter($docs, fn($d) => $d['status'] === 'done'));
        $wait = count(array_filter($docs, fn($d) => $d['status'] === 'pending'));
        $fail = count(array_filter($docs, fn($d) => $d['status'] === 'failed'));
        $folder = $root . '/' . ocr_safe_name((string)($s['country'] ?: 'No country'), 40) . '/' . ocr_safe_name((string)$s['name'], 50) . ' #' . $sid;
        $state = !$docs ? 'No documents' : ($fail ? 'Some could not be read' : ($wait === 0 && $read > 0 ? 'All read' : ($read ? 'Some read' : 'Not read yet')));
        fputcsv($csv, [$sid, $s['name'], $s['country'], count($docs), $read, $wait, $fail, $state, substr($folder, strlen($root) + 1)]);
        [$allMd, $allDocx] = ocr_write_combined($sid);
        $zip->addFile($allMd, "$folder/00 ALL DOCUMENTS.md");
        if ($allDocx) $zip->addFile($allDocx, "$folder/00 ALL DOCUMENTS.docx");
        foreach ($docs as $d) {
            $nm = $d['number'] . ' ' . ocr_safe_name($d['label'], 50);
            if ($d['status'] === 'done') {
                if (!empty($d['md_path']) && is_file($d['md_path'])) $zip->addFile($d['md_path'], "$folder/ocr_text/$nm.md");
                if (!empty($d['docx_path']) && is_file($d['docx_path'])) $zip->addFile($d['docx_path'], "$folder/ocr_text/$nm.docx");
                $pics = ocr_preview_paths((int)$d['id'], $sid);
                foreach ($pics as $i => $p) $zip->addFile($p, "$folder/pictures/$nm" . (count($pics) > 1 ? ' - page ' . ($i + 1) : '') . '.jpg');
            }
            if ($withOriginals && ($local = ocr_local_file((string)$d['source_path']))) {
                $ext = strtolower(pathinfo($local, PATHINFO_EXTENSION)) ?: 'bin';
                $zip->addFile($local, "$folder/original/$nm.$ext");
            }
        }
    }
    rewind($csv);
    $zip->addFromString("$root/index.csv", "\xEF\xBB\xBF" . stream_get_contents($csv));
    $zip->addFromString("$root/README.txt", "OCR export of " . date('Y-m-d H:i') . "\r\n\r\nindex.csv lists every student.\r\nEach student folder has '00 ALL DOCUMENTS' (Word and Markdown) with the text of all documents in order,\r\nocr_text/ with one file per document, pictures/ with the pages of each document" . ($withOriginals ? ", and original/ with the uploaded files" : '') . ".\r\nDocuments kept on Google Drive are not copied; open them from the portal.\r\n");
    $zip->close();
    return $tmp;
}

// ---------------------------------------------------------------- Excel / one Markdown for many students

/** Students (ids) that have at least one OCR document, in country / name order; $view: all | verified | progress | read. */
function ocr_export_student_ids(string $view = 'read'): array {
    $agg = "SELECT student_id, COUNT(*) n, SUM(CASE WHEN status = 'done' THEN 1 ELSE 0 END) done, SUM(CASE WHEN status = 'pending' THEN 1 ELSE 0 END) pending,
                   SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) failed FROM document_ocr GROUP BY student_id";
    $cond = match ($view) {
        'verified' => 'a.failed = 0 AND a.pending = 0 AND a.done > 0',
        'progress' => 'a.done > 0 AND (a.pending > 0 OR a.failed > 0)',
        'all'      => '1 = 1',
        default    => 'a.done > 0',
    };
    return array_map('intval', q("SELECT a.student_id FROM ($agg) a JOIN students s ON s.id = a.student_id WHERE $cond ORDER BY s.country, s.name")->fetchAll(PDO::FETCH_COLUMN));
}

/**
 * Excel sheets (for xlsx_styled_build) with the OCR data of the students:
 *   Details    one row per detail (Name, Father Name, Passport No …) of every read document
 *   Documents  one row per document: read or not, how, pages, characters (and why not, for the developer)
 *   Full text  the text of every read document
 */
function ocr_excel_sheets(array $studentIds, bool $withReasons = false): array {
    require_once __DIR__ . '/ocr_fields.php';
    $fieldsReady = function_exists('ocr_fields_ready') && ocr_fields_ready();
    $names = q("SELECT id, name FROM users")->fetchAll(PDO::FETCH_KEY_PAIR);
    $det = []; $docsRows = []; $text = [];
    $stLabel = ['done' => 'Read', 'pending' => 'Waiting', 'failed' => 'Could not be read', 'skipped' => 'Not readable'];
    foreach ($studentIds as $sid) {
        $s = q('SELECT id, name, country FROM students WHERE id = ?', [$sid])->fetch();
        if (!$s) continue;
        foreach (ocr_student_docs((int)$sid) as $d) {
            $doc = $d['number'] . ' ' . $d['label'];
            $how = $d['status'] === 'done' ? ($d['method'] === 'text' ? 'Text in the file' : 'OCR · ' . $d['provider_name']) : '';
            $row = [(int)$sid, $s['name'], (string)$s['country'], $doc, $stLabel[$d['status']] ?? $d['status'], $how,
                    $d['status'] === 'done' ? (int)$d['pages'] : '', $d['status'] === 'done' ? (int)$d['chars'] : '',
                    $d['status'] === 'done' ? substr((string)$d['updated_at'], 0, 16) : '',
                    $fieldsReady && !empty($d['checked_at']) ? 'Yes — ' . ($names[(int)$d['checked_by']] ?? '') . ' · ' . substr((string)$d['checked_at'], 0, 10) : ''];
            if ($withReasons) $row[] = $d['status'] === 'done' ? '' : (string)$d['error'];
            $docsRows[] = $row;
            if ($d['status'] !== 'done') continue;
            if ($fieldsReady) {
                $fields = json_decode((string)($d['fields'] ?? ''), true) ?: [];
                foreach ($fields as $f) {
                    $det[] = [(int)$sid, $s['name'], (string)$s['country'], $doc, (string)($d['doc_type'] ?? ''), (string)($f['label'] ?? ''), (string)($f['value'] ?? ''),
                              !empty($f['edited']) ? 'Corrected by staff' : ''];
                }
            }
            $text[] = [(int)$sid, $s['name'], $doc, trim((string)$d['text'])];
        }
    }
    $sub = date('j M Y H:i') . ' · ' . count($studentIds) . ' student' . (count($studentIds) === 1 ? '' : 's');
    $docHead = ['Student #', 'Student', 'Country', 'Document', 'OCR', 'Read by', 'Pages', 'Characters', 'Read on', 'Checked against the original'];
    if ($withReasons) $docHead[] = 'Why not read (developer)';
    return [
        ['name' => 'Details', 'title' => 'OCR details — every document', 'subtitle' => $sub, 'freeze_cols' => 2, 'filter' => true, 'wrap' => [6],
         'headers' => ['Student #', 'Student', 'Country', 'Document', 'Type', 'Field', 'Value', 'Note'], 'rows' => $det],
        ['name' => 'Documents', 'title' => 'OCR — documents', 'subtitle' => $sub, 'freeze_cols' => 2, 'filter' => true, 'wrap' => $withReasons ? [10] : [],
         'headers' => $docHead, 'rows' => $docsRows],
        ['name' => 'Full text', 'title' => 'OCR — full text of every read document', 'subtitle' => $sub, 'freeze_cols' => 2, 'filter' => true, 'wrap' => [3],
         'headers' => ['Student #', 'Student', 'Document', 'Text'], 'rows' => $text],
    ];
}

/** Sends one Markdown file with every student's documents (each student as in "00 ALL DOCUMENTS"). */
function ocr_stream_all_markdown(array $studentIds, string $title): void {
    require_once __DIR__ . '/ocr_fields.php';
    echo '# ' . $title . "\n\n_" . date('Y-m-d H:i') . ' · ' . count($studentIds) . " students_\n\n## Students\n\n";
    $list = [];
    foreach ($studentIds as $sid) { $s = q('SELECT name, country FROM students WHERE id = ?', [$sid])->fetch(); if ($s) $list[$sid] = $s; }
    foreach ($list as $sid => $s) echo '- ' . $s['name'] . ' (#' . $sid . ', ' . ($s['country'] ?: '—') . ")\n";
    foreach ($list as $sid => $s) {
        echo "\n\n<!-- ================================================================ -->\n\n";
        // one level down so every student is a section of this file
        echo preg_replace('/^(#{1,5}) /m', '#$1 ', ocr_combined_markdown((int)$sid));
        flush();
    }
}

// ---------------------------------------------------------------- page pictures (the document shown next to its OCR data)

/** Folder with a student's page pictures. */
function ocr_preview_dir(int $studentId): string { return ocr_storage_dir() . '/' . $studentId . '/preview'; }

/** Page pictures of one OCR document, in page order (file paths). */
function ocr_preview_paths(int $ocrId, int $studentId): array {
    $files = glob(ocr_preview_dir($studentId) . '/' . $ocrId . '-p*.jpg') ?: [];
    $num = fn($f) => (int)preg_replace('/^.*-p(\d+)\.jpg$/', '$1', $f);
    usort($files, fn($a, $b) => $num($a) <=> $num($b));
    return $files;
}

/** Makes the page pictures of a document (photo: resized copy; PDF: first 6 pages). Returns how many. */
function ocr_make_preview(int $ocrId, int $studentId, string $file, string $mime): int {
    $dir = ocr_preview_dir($studentId);
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    foreach (ocr_preview_paths($ocrId, $studentId) as $old) @unlink($old);
    @unlink("$dir/$ocrId-none");
    $r = ocr_python(['preview', $file, "$dir/$ocrId", $mime]);
    $n = count(ocr_preview_paths($ocrId, $studentId));
    if (!$n) @file_put_contents("$dir/$ocrId-none", (string)($r['error'] ?? 'no pages'));   // not tried again every run
    return $n;
}

/** Markdown picture lines (only used to build Word files on the server). */
function ocr_preview_md(int $ocrId, int $studentId, string $label): string {
    $pics = ocr_preview_paths($ocrId, $studentId);
    $out = '';
    foreach ($pics as $i => $p) $out .= '![' . $label . (count($pics) > 1 ? ' — page ' . ($i + 1) : '') . '](' . $p . ")\n\n";
    return $out;
}

/** Documents read before page pictures existed: make their pictures, a few per run (the file is downloaded again). */
function ocr_preview_backfill(int $limit = 20): int {
    $n = 0;
    foreach (q("SELECT * FROM document_ocr WHERE status = 'done' ORDER BY id")->fetchAll() as $row) {
        if ($n >= $limit) break;
        $id = (int)$row['id']; $sid = (int)$row['student_id'];
        $dir = ocr_preview_dir($sid);
        if (ocr_preview_paths($id, $sid) || is_file("$dir/$id-none")) continue;
        $n++;
        $path = (string)$row['source_path']; $bytes = null; $name = basename($path);
        if (str_starts_with($path, 'gdrive:')) { $got = ocr_fetch_drive(substr($path, 7)); if ($got) { [$bytes, $nm] = $got; if ($nm !== '') $name = $nm; } }
        elseif ($local = ocr_local_file($path)) $bytes = (string)file_get_contents($local);
        if (!is_dir($dir)) @mkdir($dir, 0775, true);
        if ($bytes === null) { @file_put_contents("$dir/$id-none", 'file not reachable'); continue; }
        $mime = ocr_mime_of($bytes, $name);
        if ($mime !== 'application/pdf' && !str_starts_with($mime, 'image/')) { @file_put_contents("$dir/$id-none", $mime); continue; }
        $tmp = tempnam(sys_get_temp_dir(), 'ocrp');
        file_put_contents($tmp, $bytes);
        try { if (ocr_make_preview($id, $sid, $tmp, $mime)) { ocr_write_doc_files($id); @unlink(ocr_storage_dir() . "/$sid/_all_documents.docx"); } }
        catch (Throwable) {}
        finally { @unlink($tmp); }
    }
    return $n;
}
