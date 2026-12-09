<?php
declare(strict_types=1);
// OCR text of one document: view in the browser, or download as Markdown (.md) / Word (.docx). Staff only.
// fmt=img&page=N serves the picture of page N of a document (made when it was read), shown next to its OCR data.
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/ocr.php';

$u = current_user();
if (!$u) redirect('officer/login.php');
$studentId = (int)($_GET['id'] ?? 0);
$kind = (string)($_GET['kind'] ?? '');
$ref = (int)($_GET['ref'] ?? -1);
$fmt = (string)($_GET['fmt'] ?? 'view');
if ($kind === 'all') $ref = 0;   // every document of the student in one file
if ($studentId <= 0 || !in_array($kind, ['doc', 'custom', 'all'], true) || $ref < 0 || !in_array($fmt, ['view', 'md', 'docx', 'xlsx', 'img'], true) || ($fmt === 'xlsx' && $kind !== 'all') || ($fmt === 'img' && $kind === 'all')) { http_response_code(400); exit('Invalid request.'); }

// Same access rule as document.php, for staff: officers only within their scope, admins everywhere.
if (is_officer_role($u['role'])) {
    [$w, $p] = scope_sql($u, 's');
    $s = q("SELECT s.id, s.name FROM students s WHERE s.id = ? AND $w", array_merge([$studentId], $p))->fetch();
} elseif (is_admin_role($u['role'])) {
    $s = q('SELECT id, name FROM students WHERE id = ?', [$studentId])->fetch();
} else {
    $s = null;
}
if (!$s) { http_response_code(404); exit('Student record not found or access denied.'); }

if ($kind === 'all') {
    if (!(int)q("SELECT COUNT(*) FROM document_ocr WHERE student_id = ? AND status = 'done'", [$studentId])->fetchColumn()) { http_response_code(404); exit('No document of this student has been read yet.'); }
    $name = preg_replace('/[^A-Za-z0-9 _\-().]+/', '', $s['name'] . ' - all documents (OCR)') ?: 'all documents';
    if ($fmt === 'xlsx') {   // Excel: details, documents and full text of this student
        require_once __DIR__ . '/app/xlsx_styled.php';
        if (!xlsx_styled_download($name . '.xlsx', ocr_excel_sheets([$studentId], ocr_is_developer($u)))) { http_response_code(500); exit('Excel could not be made on this server.'); }
        exit;
    }
    if ($fmt === 'view') {   // every document: its pictures next to the details and the text read from it
        header('Content-Type: text/html; charset=utf-8');
        $docs = ocr_student_docs($studentId);
        $dl = fn($f) => h(url('ocr_file.php?id=' . $studentId . '&kind=all&fmt=' . $f));
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($s['name']) . ' — all documents (OCR)</title>'
           . '<style>body{margin:0;background:#f3f5f8}.w{font-family:system-ui,sans-serif;max-width:1280px;margin:0 auto;padding:20px 16px;color:#1d2b3a}'
           . '.d{background:#fff;border:1px solid #dde3ea;border-radius:12px;padding:16px;margin:14px 0}.g{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:16px;margin-top:10px}'
           . '.p img{display:block;width:100%;border:1px solid #dde3ea;border-radius:8px;margin-bottom:8px;background:#f6f8fa}.np{padding:30px;text-align:center;color:#5b6b7b;border:1px dashed #c9d2dc;border-radius:8px}'
           . 'table{width:100%;border-collapse:collapse;font-size:14px}td{border-bottom:1px solid #edf0f3;padding:5px 6px;vertical-align:top}td:first-child{font-weight:600;width:38%}'
           . 'pre{white-space:pre-wrap;background:#f6f8fa;border:1px solid #dde3ea;border-radius:8px;padding:12px;font-size:13px;line-height:1.5;max-height:420px;overflow:auto}'
           . '.m{color:#5b6b7b;font-size:13px}a{color:#1f5fa8}@media(max-width:900px){.g{grid-template-columns:1fr}}@media print{.d{break-inside:avoid-page}pre{max-height:none}}</style>'
           . '<div class="w"><h1 style="margin:0">' . h($s['name']) . ' <span class="m">#' . $studentId . ' · all documents (OCR)</span></h1>'
           . '<p><a href="' . $dl('docx') . '">Download Word (with pictures)</a> · <a href="' . $dl('md') . '">Download Markdown</a> · <a href="' . $dl('xlsx') . '">Download Excel</a></p>';
        foreach ($docs as $d) {
            echo '<div class="d"><b>' . h($d['number'] . '  ' . $d['label']) . '</b>';
            if ($d['status'] !== 'done') { echo ' <span class="m">— not read yet</span></div>'; continue; }
            echo ' <span class="m">· ' . h($d['method'] === 'text' ? 'text taken directly from the file' : 'read by ' . $d['provider_name']) . ' · ' . h(substr((string)$d['updated_at'], 0, 16)) . '</span><div class="g"><div class="p">';
            $pics = ocr_preview_paths((int)$d['id'], $studentId);
            foreach ($pics as $i => $p)
                echo '<img loading="lazy" alt="' . h($d['label'] . ' page ' . ($i + 1)) . '" src="' . h(url('ocr_file.php?id=' . $studentId . '&kind=' . $d['doc_kind'] . '&ref=' . (int)$d['doc_ref'] . '&fmt=img&page=' . ($i + 1))) . '">';
            if (!$pics) echo '<div class="np">The picture of this document is being made — it appears here shortly.</div>';
            echo '</div><div>';
            $fields = json_decode((string)($d['fields'] ?? ''), true) ?: [];
            if ($fields) {
                echo '<table>';
                foreach ($fields as $f) echo '<tr><td>' . h((string)$f['label']) . '</td><td>' . h((string)$f['value']) . '</td></tr>';
                echo '</table>';
            }
            echo '<p class="m" style="margin:10px 0 4px">Full text</p><pre>' . h(trim((string)$d['text'])) . '</pre></div></div></div>';
        }
        echo '</div>';
        exit;
    }
    [$allMd, $allDocx] = ocr_write_combined($studentId);
    $file = $fmt === 'docx' ? $allDocx : $allMd;
    if (!$file || !is_file($file)) { http_response_code(404); exit('The file could not be made.'); }
    header('Content-Type: ' . ($fmt === 'docx' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'text/markdown; charset=utf-8'));
    header('Content-Disposition: attachment; filename="' . $name . ($fmt === 'docx' ? '.docx' : '.md') . '"');
    header('Content-Length: ' . filesize($file));
    header('X-Content-Type-Options: nosniff');
    readfile($file);
    exit;
}

$row = q("SELECT * FROM document_ocr WHERE student_id = ? AND doc_kind = ? AND doc_ref = ? AND status = 'done'", [$studentId, $kind, $ref])->fetch();
if (!$row) { http_response_code(404); exit('No OCR text for this document yet.'); }

if ($fmt === 'img') {   // picture of one page of the document
    $pics = ocr_preview_paths((int)$row['id'], $studentId);
    $pic = $pics[max(1, (int)($_GET['page'] ?? 1)) - 1] ?? null;
    if (!$pic || !is_file($pic)) { http_response_code(404); exit('No picture of this page.'); }
    header('Content-Type: image/jpeg');
    header('Content-Length: ' . filesize($pic));
    header('Cache-Control: private, max-age=3600');
    header('X-Content-Type-Options: nosniff');
    readfile($pic);
    exit;
}

$base = realpath(ocr_storage_dir());
$file = $fmt === 'docx' ? (string)$row['docx_path'] : (string)$row['md_path'];
$real = $file !== '' ? realpath($file) : false;
$inside = $real && $base && str_starts_with($real, rtrim($base, '/\\') . DIRECTORY_SEPARATOR) && is_file($real);
$title = ocr_doc_label($kind, $ref, $kind === 'custom' ? (string)q('SELECT title FROM custom_documents WHERE id = ?', [$ref])->fetchColumn() : null);
$name = preg_replace('/[^A-Za-z0-9 _\-().]+/', '', $s['name'] . ' - ' . $title) ?: 'document';

if ($fmt === 'view') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($title) . ' — OCR text</title>'
       . '<div style="font-family:system-ui,sans-serif;max-width:860px;margin:24px auto;padding:0 16px;color:#1d2b3a">'
       . '<h2 style="margin:0">' . h($title) . '</h2><p style="color:#5b6b7b;margin:4px 0 12px">' . h($s['name']) . ' · ' . (int)$row['chars'] . ' characters · '
       . h($row['method'] === 'text' ? 'text taken directly from the file' : 'OCR by ' . $row['provider_name']) . '</p>'
       . '<p><a href="' . h(url('ocr_file.php?id=' . $studentId . '&kind=' . $kind . '&ref=' . $ref . '&fmt=md')) . '">Download .md</a> · '
       . '<a href="' . h(url('ocr_file.php?id=' . $studentId . '&kind=' . $kind . '&ref=' . $ref . '&fmt=docx')) . '">Download Word</a></p>'
       . '<pre style="white-space:pre-wrap;background:#f6f8fa;border:1px solid #dde3ea;border-radius:8px;padding:14px;font-size:14px;line-height:1.5">' . h((string)$row['text']) . '</pre>';
    foreach (ocr_preview_paths((int)$row['id'], $studentId) as $i => $p)   // the document itself, under its text
        echo '<img loading="lazy" style="display:block;width:100%;border:1px solid #dde3ea;border-radius:8px;margin:10px 0" alt="Page ' . ($i + 1) . '" src="' . h(url('ocr_file.php?id=' . $studentId . '&kind=' . $kind . '&ref=' . $ref . '&fmt=img&page=' . ($i + 1))) . '">';
    echo '</div>';
    exit;
}
if (!$inside) { http_response_code(404); exit('The OCR file is not on the server.'); }
header('Content-Type: ' . ($fmt === 'docx' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'text/markdown; charset=utf-8'));
header('Content-Disposition: attachment; filename="' . $name . ($fmt === 'docx' ? '.docx' : '.md') . '"');
header('Content-Length: ' . filesize($real));
header('X-Content-Type-Options: nosniff');
readfile($real);
