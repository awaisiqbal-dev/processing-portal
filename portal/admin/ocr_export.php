<?php
declare(strict_types=1);
// Admin → OCR → download the OCR data as a ZIP, organised like the full backup (one folder per student).
//   ?student=<id>          one student          ?view=verified|progress|all   a group of students
//   &originals=1           also copy the uploaded original files
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/ocr.php';
$u = require_role('admin');
@set_time_limit(600);

$withOriginals = ($_GET['originals'] ?? '') === '1';
$one = (int)($_GET['student'] ?? 0);
$view = (string)($_GET['view'] ?? 'all');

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
    $label = ['verified' => 'OCR verified students', 'progress' => 'OCR in progress'][$view] ?? 'all OCR data';
}
if (!$ids) { flash('No student with read documents yet.', 'warn'); redirect('admin/ocr.php'); }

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
