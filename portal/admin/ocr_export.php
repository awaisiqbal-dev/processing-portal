<?php
declare(strict_types=1);
// Admin → OCR → download the OCR data as a ZIP, organised like the full backup (one folder per student).
//   ?student=<id>          one student          ?view=verified|progress|all   a group of students
//   &originals=1           also copy the uploaded original files
//   &fmt=xlsx              one Excel file instead (Details, Documents, Full text)     &fmt=md   one Markdown file with everything
//   &fmt=match_xlsx | match_json   Matchmaker profiles (one per student, text + numbers) — every student, or ?student=<id>
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/ocr.php';
$u = require_role('admin');
@set_time_limit(600);

$withOriginals = ($_GET['originals'] ?? '') === '1';
$one = (int)($_GET['student'] ?? 0);
$view = (string)($_GET['view'] ?? 'all');

// Matchmaker profiles: every student (or one), not only those with read documents
if (in_array($_GET['fmt'] ?? '', ['match_xlsx', 'match_json'], true)) {
    require_once APP . '/match_profile.php';
    if (!mp_ready()) { flash('The Matchmaker profiles are not set up yet (migration 031).', 'bad'); redirect('admin/ocr.php'); }
    @ini_set('memory_limit', '1024M');
    if ($one > 0 && !mp_get($one)) mp_build($one, false);
    $ids = $one > 0 ? [$one] : array_map('intval', q('SELECT student_id FROM student_match_profiles ORDER BY student_id')->fetchAll(PDO::FETCH_COLUMN));
    if (!$ids) { flash('No Matchmaker profile yet — they are built in the background, or press "Build profiles now".', 'warn'); redirect('admin/ocr.php#matchmaker'); }
    $label = $one > 0 ? (preg_replace('/[^A-Za-z0-9 _\-]+/', '', (string)q('SELECT name FROM students WHERE id = ?', [$one])->fetchColumn()) ?: 'student') : 'all students';
    log_action('Downloaded Matchmaker profiles (' . count($ids) . ' students, ' . ($_GET['fmt'] === 'match_json' ? 'JSON' : 'Excel') . ')', $one ?: null);
    while (ob_get_level() > 0) ob_end_clean();
    if ($_GET['fmt'] === 'match_xlsx') {
        require_once APP . '/xlsx_styled.php';
        if (!xlsx_styled_download('Matchmaker profiles ' . $label . ' ' . date('Y-m-d') . '.xlsx', mp_excel_sheets($ids))) { flash('Excel could not be made on this server.', 'bad'); redirect('admin/ocr.php'); }
        exit;
    }
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="Matchmaker profiles ' . $label . ' ' . date('Y-m-d') . '.json"');
    header('X-Content-Type-Options: nosniff');
    echo '{"made_at":' . json_encode(date('c')) . ',"students":[';   // written student by student, so a big export does not run out of memory
    $first = true;
    foreach (array_chunk($ids, 200) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        foreach (q("SELECT p.*, s.name FROM student_match_profiles p JOIN students s ON s.id = p.student_id WHERE p.student_id IN ($ph) ORDER BY p.student_id", $chunk) as $p) {
            echo ($first ? '' : ','), "\n", json_encode(mp_export_one($p, ['name' => $p['name']]), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $first = false;
        }
    }
    echo "\n]}\n";
    exit;
}

if ($one > 0) {
    $ids = [$one];
    $label = preg_replace('/[^A-Za-z0-9 _\-]+/', '', (string)q('SELECT name FROM students WHERE id = ?', [$one])->fetchColumn()) ?: 'student';
} else {
    $agg = "SELECT student_id, COUNT(*) n, SUM(status = 'done') done, SUM(status = 'pending') pending, SUM(status = 'failed') failed FROM document_ocr GROUP BY student_id";
    $cond = match ($view) {
        'verified' => 'a.failed = 0 AND a.pending = 0 AND a.done > 0',
        'progress' => 'a.done > 0 AND (a.pending > 0 OR a.failed > 0)',
        default    => 'a.done > 0',
    };
    $ids = array_map('intval', q("SELECT a.student_id FROM ($agg) a JOIN students s ON s.id = a.student_id WHERE $cond ORDER BY s.country, s.name")->fetchAll(PDO::FETCH_COLUMN));
    $label = ['verified' => 'students with every document read', 'progress' => 'students with some documents read'][$view] ?? 'all OCR data';
}
if (!$ids) { flash('No student with read documents yet.', 'warn'); redirect('admin/ocr.php'); }

$fmt = (string)($_GET['fmt'] ?? 'zip');
if ($fmt === 'xlsx') {
    require_once APP . '/xlsx_styled.php';
    @ini_set('memory_limit', '1024M');
    log_action('Downloaded OCR Excel (' . count($ids) . ' students)', $one ?: null);
    while (ob_get_level() > 0) ob_end_clean();
    if (!xlsx_styled_download('OCR ' . $label . ' ' . date('Y-m-d') . '.xlsx', ocr_excel_sheets($ids, ocr_is_developer($u)))) {
        flash('Excel could not be made on this server.', 'bad'); redirect('admin/ocr.php');
    }
    exit;
}
if ($fmt === 'md') {
    log_action('Downloaded OCR Markdown (' . count($ids) . ' students)', $one ?: null);
    while (ob_get_level() > 0) ob_end_clean();
    header('Content-Type: text/markdown; charset=utf-8');
    header('Content-Disposition: attachment; filename="OCR ' . $label . ' ' . date('Y-m-d') . '.md"');
    header('X-Content-Type-Options: nosniff');
    ocr_stream_all_markdown($ids, 'OCR — ' . $label);
    exit;
}

try {
    $zip = ocr_build_zip($ids, $withOriginals);
} catch (Throwable $e) {
    flash('The ZIP could not be made: ' . $e->getMessage(), 'bad');
    redirect('admin/ocr.php');
}
log_action('Downloaded OCR export (' . count($ids) . ' students' . ($withOriginals ? ', with originals' : '') . ')', $one ?: null);
while (ob_get_level() > 0) ob_end_clean();
header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="OCR ' . $label . ' ' . date('Y-m-d') . '.zip"');
header('Content-Length: ' . filesize($zip));
readfile($zip);
@unlink($zip);
