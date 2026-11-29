<?php
declare(strict_types=1);
require __DIR__ . '/app/bootstrap.php';

$u = current_user();
if (!$u) {
    http_response_code(401);
    exit('Not authenticated.');
}

$type = get('type'); // 'template' or 'doc'
$id = (int)get('id');
$isDownload = get('download') === '1';

if ($type === 'template') {
    $t = q("SELECT * FROM consent_templates WHERE id = ?", [$id])->fetch();
    if (!$t) {
        http_response_code(404);
        exit('Template not found.');
    }
    // Staff see the forms of their own countries (plus General); students only their own country's form
    if ($u['role'] === 'student') {
        $sc = (string)q('SELECT country FROM students WHERE id = ?', [(int)($u['student_id'] ?? 0)])->fetchColumn();
        $tc = trim((string)$t['country']);
        if ($tc !== '' && strtolower($tc) !== 'general' && strcasecmp($tc, trim($sc)) !== 0) { http_response_code(403); exit('Access denied.'); }
    } elseif (!can_see_country($u, $t['country'] ?? '')) {
        http_response_code(403);
        exit('This form is for another country. Ask the Super Admin for access to that country.');
    }
    $filePath = (string)$t['file_path'];
    $fileName = (string)$t['original_name'];
    $mimeType = (string)$t['mime_type'];
} elseif ($type === 'doc') {
    $d = q("SELECT * FROM consent_documents WHERE id = ?", [$id])->fetch();
    if (!$d) {
        http_response_code(404);
        exit('Consent document not found.');
    }
    $sid = (int)$d['student_id'];
    // Permission check
    if ($u['role'] === 'student') {
        if ((int)($u['student_id'] ?? 0) !== $sid) {
            http_response_code(403);
            exit('Access denied.');
        }
    } else {
        // Staff role scope check
        find_student($u, $sid);
    }
    $filePath = (string)$d['file_path'];
    $fileName = (string)$d['original_name'];
    $mimeType = (string)$d['mime_type'];
} else {
    http_response_code(400);
    exit('Invalid download type.');
}

// Path containment (same guard as document.php / meeting_video.php): the stored path must resolve to a file
// inside an allowed consent storage folder, otherwise 404. Stops a tampered file_path reading any server file.
$realFile = realpath($filePath);
$allowedBases = array_filter(array_unique([
    realpath(secure_consents_storage_dir()),                     // current folder (/data/storage/consent on Railway)
    realpath(dirname(ROOT) . '/storage_secure/consent'),          // folder used when no /data volume exists
]));
$inside = false;
if ($realFile !== false) {
    foreach ($allowedBases as $base) {
        if (str_starts_with($realFile, rtrim($base, '/\\') . DIRECTORY_SEPARATOR)) { $inside = true; break; }
    }
}
if (!$inside || !is_file($realFile) || !is_readable($realFile)) {
    http_response_code(404);
    exit('Physical document file not found on server.');
}
$filePath = $realFile;

header('Content-Type: ' . ($mimeType ?: 'application/octet-stream'));
header('Content-Length: ' . filesize($filePath));
$disp = $isDownload ? 'attachment' : 'inline';
header('Content-Disposition: ' . $disp . '; filename="' . rawurlencode($fileName) . '"');
header('Cache-Control: private, max-age=3600');

readfile($filePath);
exit;
