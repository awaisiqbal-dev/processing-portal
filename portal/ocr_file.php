<?php
declare(strict_types=1);
// OCR text of one document: view in the browser, or download as Markdown (.md) / Word (.docx). Staff only.
require_once __DIR__ . '/app/bootstrap.php';
require_once __DIR__ . '/app/ocr.php';

$u = current_user();
if (!$u) redirect('officer/login.php');
$studentId = (int)($_GET['id'] ?? 0);
$kind = (string)($_GET['kind'] ?? '');
$ref = (int)($_GET['ref'] ?? -1);
$fmt = (string)($_GET['fmt'] ?? 'view');
if ($kind === 'all') $ref = 0;   // every document of the student in one file
if ($studentId <= 0 || !in_array($kind, ['doc', 'custom', 'all'], true) || $ref < 0 || !in_array($fmt, ['view', 'md', 'docx'], true)) { http_response_code(400); exit('Invalid request.'); }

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
    [$allMd, $allDocx] = ocr_write_combined($studentId);
    $name = preg_replace('/[^A-Za-z0-9 _\-().]+/', '', $s['name'] . ' - all documents (OCR)') ?: 'all documents';
    if ($fmt === 'view') {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>' . h($s['name']) . ' — all documents (OCR)</title>'
           . '<div style="font-family:system-ui,sans-serif;max-width:900px;margin:24px auto;padding:0 16px;color:#1d2b3a">'
           . '<p><a href="' . h(url('ocr_file.php?id=' . $studentId . '&kind=all&fmt=docx')) . '">Download Word</a> · <a href="' . h(url('ocr_file.php?id=' . $studentId . '&kind=all&fmt=md')) . '">Download Markdown</a></p>'
           . '<pre style="white-space:pre-wrap;background:#f6f8fa;border:1px solid #dde3ea;border-radius:8px;padding:14px;font-size:14px;line-height:1.5">' . h((string)file_get_contents($allMd)) . '</pre></div>';
        exit;
    }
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
       . '<pre style="white-space:pre-wrap;background:#f6f8fa;border:1px solid #dde3ea;border-radius:8px;padding:14px;font-size:14px;line-height:1.5">' . h((string)$row['text']) . '</pre></div>';
    exit;
}
if (!$inside) { http_response_code(404); exit('The OCR file is not on the server.'); }
header('Content-Type: ' . ($fmt === 'docx' ? 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' : 'text/markdown; charset=utf-8'));
header('Content-Disposition: attachment; filename="' . $name . ($fmt === 'docx' ? '.docx' : '.md') . '"');
header('Content-Length: ' . filesize($real));
header('X-Content-Type-Options: nosniff');
readfile($real);
