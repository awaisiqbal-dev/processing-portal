<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
$u = require_role('admin');
log_action(get('format') === 'xlsx' ? 'Downloaded student Excel' : 'Downloaded student CSV');

$cols = ['id', 'name', 'counselor', 'frontend_officer_name', 'officer_name'];
foreach (FIELD_GROUPS as $fields) foreach ($fields as $k => $f) if (!in_array($k, ['name', 'officer_id', 'frontend_officer_id'], true)) $cols[] = $k;
$officerFilter = get('officer');
$officerName = '';

if ($officerFilter !== '') {
    if ($officerFilter === 'none') {
        $rows = q('SELECT s.*, o.name AS officer_name, COALESCE(fo.name, s.frontend_officer_name) AS frontend_officer_name FROM students s LEFT JOIN users o ON o.id = s.officer_id LEFT JOIN users fo ON fo.id = s.frontend_officer_id WHERE (s.officer_id IS NULL OR s.officer_id = 0) AND (s.frontend_officer_id IS NULL OR s.frontend_officer_id = 0) ORDER BY s.id')->fetchAll();
        $officerName = 'unassigned-';
    } else {
        $oid = (int)$officerFilter;
        $officerRow = q('SELECT name FROM users WHERE id = ?', [$oid])->fetch();
        if ($officerRow) {
            $officerName = preg_replace('/[^a-zA-Z0-9_-]/', '', strtolower($officerRow['name'])) . '-';
        }
        $rows = q('SELECT s.*, o.name AS officer_name, COALESCE(fo.name, s.frontend_officer_name) AS frontend_officer_name FROM students s LEFT JOIN users o ON o.id = s.officer_id LEFT JOIN users fo ON fo.id = s.frontend_officer_id WHERE s.officer_id = ? OR s.frontend_officer_id = ? ORDER BY s.id', [$oid, $oid])->fetchAll();
    }
} else {
    $rows = q('SELECT s.*, o.name AS officer_name, COALESCE(fo.name, s.frontend_officer_name) AS frontend_officer_name FROM students s LEFT JOIN users o ON o.id = s.officer_id LEFT JOIN users fo ON fo.id = s.frontend_officer_id ORDER BY s.id')->fetchAll();
}

// ---------- Excel (.xlsx): the same data, organised — named columns in groups, header, filters, frozen panes, summary sheet
if (get('format') === 'xlsx') {
    require_once APP . '/xlsx_styled.php';
    $label = ['id' => 'Portal ID', 'name' => 'Student name', 'counselor' => 'Counselor', 'frontend_officer_name' => 'Front-End Officer', 'officer_name' => 'Back-End Officer'];
    $xCols = ['id', 'name', 'counselor', 'frontend_officer_name', 'officer_name'];
    $groups = [['Student', 2], ['Team', 3]];
    foreach (FIELD_GROUPS as $gName => $fields) {
        $n = 0;
        foreach ($fields as $k => $f) {
            if (in_array($k, ['name', 'officer_id', 'frontend_officer_id', 'counselor'], true)) continue;
            $xCols[] = $k; $label[$k] = (string)($f[0] ?? $k); $n++;
        }
        if ($n) $groups[] = [$gName, $n];
    }
    $xRows = [];
    foreach ($rows as $r) $xRows[] = array_map(fn($c) => isset($r[$c]) && $r[$c] !== null ? (string)$r[$c] : '', $xCols);
    $wrap = []; $textCols = [];
    foreach ($xCols as $i => $c) {
        foreach ($xRows as $xr) if (mb_strlen($xr[$i]) > 50) { $wrap[] = $i; break; }
        if (preg_match('/contact|phone|number|whatsapp|cnic|passport|password/i', $c)) $textCols[$i] = true;
    }
    // Summary sheet
    $count = function (string $col) use ($rows): array {
        $m = [];
        foreach ($rows as $r) { $v = trim((string)($r[$col] ?? '')); $m[$v !== '' ? $v : '(not set)'] = ($m[$v !== '' ? $v : '(not set)'] ?? 0) + 1; }
        arsort($m); return $m;
    };
    $sumRows = [['Total students', count($rows)]];
    foreach (['country' => 'Country', 'student_status' => 'Status', 'program_level' => 'Program level', 'intake' => 'Intake'] as $col => $title) {
        if (!$rows || !array_key_exists($col, $rows[0])) continue;
        $sumRows[] = ['', ''];
        $sumRows[] = [$title, 'Students'];
        foreach ($count($col) as $k => $n) $sumRows[] = ['   ' . $k, $n];
    }
    $who = $officerFilter === 'none' ? 'Unassigned students' : ($officerFilter !== '' && !empty($officerRow['name']) ? 'Students — ' . $officerRow['name'] : 'All students');
    $sub = 'ScholarshipHive Edutancy · exported ' . date('j M Y, H:i') . ' by ' . $u['name'] . ' · ' . count($rows) . ' student' . (count($rows) === 1 ? '' : 's');
    $file = 'students-' . $officerName . date('Y-m-d') . '.xlsx';
    if (xlsx_styled_download($file, [
        ['name' => 'Students', 'title' => $who, 'subtitle' => $sub, 'groups' => $groups, 'headers' => array_map(fn($c) => $label[$c] ?? $c, $xCols),
         'rows' => $xRows, 'freeze_cols' => 2, 'wrap' => $wrap, 'text_cols' => $textCols],
        ['name' => 'Summary', 'title' => $who . ' — summary', 'subtitle' => $sub, 'headers' => ['Item', 'Count'], 'rows' => $sumRows, 'filter' => false],
    ])) exit;
    // Excel could not be built on this server: fall through to CSV
}

header('Content-Type: text/csv; charset=utf-8');
header('Content-Disposition: attachment; filename="students-' . $officerName . date('Y-m-d') . '.csv"');
$out = fopen('php://output', 'w');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, $cols);
foreach ($rows as $r) {
    // Prefix cells that start with = + - @ so spreadsheet apps do not run them as formulas.
    fputcsv($out, array_map(fn($c) => preg_match('/^[=+\-@]/', (string)($r[$c] ?? '')) ? "'" . $r[$c] : ($r[$c] ?? ''), $cols));
}
fclose($out);
