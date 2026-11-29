<?php
declare(strict_types=1);
// Admin → OCR: overview of the OCR of every student. Click a tile or a student to open the data; download everything as a ZIP.
// The setup (API keys, students per day) is in Team → System → OCR.
require __DIR__ . '/../app/bootstrap.php';
require APP . '/layout.php';
require_once APP . '/ocr.php';
$u = require_role('admin');
$isSuper = $u['role'] === 'super_admin';

if (is_post()) {
    csrf_check();
    $a = post('action');
    if ($a === 'run') {
        $q = ocr_sync_queue();
        $r = ocr_process_batch(min(10, ocr_batch_size()));
        flash("Read {$r['done']} documents" . ($r['failed'] ? " · {$r['failed']} could not be read" : '') . ($r['waiting'] ? ' · scans and photos are waiting for an OCR key' : '') . ($q ? " · $q new documents found" : '') . '.', 'ok');
    } elseif ($a === 'retry') {
        $n = q("UPDATE document_ocr SET status = 'pending', attempts = 0, next_try_at = NULL, updated_at = ? WHERE status = 'failed'", [now()])->rowCount();
        flash("$n documents will be tried again.", 'ok');
    }
    redirect('admin/ocr.php' . (($qs = (string)($_SERVER['QUERY_STRING'] ?? '')) !== '' ? '?' . $qs : ''));
}

// ---------- numbers ----------
$agg = "SELECT student_id, COUNT(*) AS n, SUM(status = 'done') AS done, SUM(status = 'pending') AS pending,
               SUM(status = 'failed') AS failed, SUM(status = 'skipped') AS skipped FROM document_ocr GROUP BY student_id";
$stateSql = "CASE WHEN COALESCE(a.n, 0) = 0 THEN 'nodocs'
                  WHEN a.failed > 0 THEN 'problem'
                  WHEN a.pending = 0 AND a.done > 0 THEN 'verified'
                  WHEN a.done > 0 THEN 'progress'
                  WHEN a.pending > 0 THEN 'remaining'
                  ELSE 'nodocs' END";
$counts = ['all' => 0, 'verified' => 0, 'progress' => 0, 'remaining' => 0, 'problem' => 0, 'nodocs' => 0];
foreach (q("SELECT $stateSql AS st, COUNT(*) AS c FROM students s LEFT JOIN ($agg) a ON a.student_id = s.id GROUP BY st") as $r) {
    $counts[$r['st']] = (int)$r['c']; $counts['all'] += (int)$r['c'];
}
$docs = ocr_stats();
$docsTotal = $docs['done'] + $docs['pending'] + $docs['failed'] + $docs['skipped'];
$docsPct = $docsTotal ? (int)round($docs['done'] / $docsTotal * 100) : 0;
$withDocs = $counts['all'] - $counts['nodocs'];
$stuPct = $withDocs ? (int)round($counts['verified'] / $withDocs * 100) : 0;
$sum = ocr_student_summary();
$hasKey = (bool)ocr_provider_rows(true);
$needKey = (int)q("SELECT COUNT(*) FROM document_ocr WHERE status = 'pending' AND error LIKE 'Needs OCR%'")->fetchColumn();

// ---------- list ----------
$view = (string)($_GET['view'] ?? 'all');
if (!isset($counts[$view])) $view = 'all';
$search = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['p'] ?? 1));
$per = 30;
$where = []; $params = [];
if ($view !== 'all') { $where[] = "$stateSql = ?"; $params[] = $view; }
if ($search !== '') { $where[] = '(s.name LIKE ? OR CAST(s.id AS TEXT) = ?)'; $params[] = '%' . $search . '%'; $params[] = $search; }
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$found = (int)q("SELECT COUNT(*) FROM students s LEFT JOIN ($agg) a ON a.student_id = s.id $w", $params)->fetchColumn();
$pages = max(1, (int)ceil($found / $per));
$page = min($page, $pages);
$list = q("SELECT s.id, s.name, s.country, COALESCE(a.n, 0) AS n, COALESCE(a.done, 0) AS done, COALESCE(a.pending, 0) AS pending,
                  COALESCE(a.failed, 0) AS failed, COALESCE(a.skipped, 0) AS skipped, $stateSql AS st
           FROM students s LEFT JOIN ($agg) a ON a.student_id = s.id $w
           ORDER BY CASE $stateSql WHEN 'verified' THEN 0 WHEN 'progress' THEN 1 WHEN 'problem' THEN 2 WHEN 'remaining' THEN 3 ELSE 4 END, s.name
           LIMIT $per OFFSET " . (($page - 1) * $per), $params)->fetchAll();
$stateLabel = ['verified' => ['✓ OCR verified', 'ok'], 'progress' => ['In progress', 'warn'], 'remaining' => ['Remaining', 'warn'],
               'problem' => ['Needs attention', 'bad'], 'nodocs' => ['No documents', '']];
$qs = fn(array $over, bool $jump = false) => 'admin/ocr.php?' . http_build_query(array_filter(array_merge(['view' => $view, 'q' => $search, 'p' => $page], $over), fn($v) => $v !== '' && $v !== null && $v !== 'all' && $v !== 1)) . ($jump ? '#list' : '');

page_start('OCR', $u, PORTALS[$u['role']]['label']);
?>
<div class="kpis kpi-glow">
  <a class="kpi kg kg-blue" href="<?= h(url($qs(['view' => 'all', 'p' => 1], true))) ?>">
    <span class="kg-ic">🎓</span><div class="l">Total students</div><div class="v"><?= $counts['all'] ?></div><div class="s"><?= $withDocs ?> with documents · <?= $counts['nodocs'] ?> without</div></a>
  <a class="kpi kg kg-green" href="<?= h(url($qs(['view' => 'verified', 'p' => 1], true))) ?>">
    <span class="kg-ic">✅</span><div class="l">OCR verified</div><div class="v"><?= $counts['verified'] ?></div><div class="s"><b><?= $stuPct ?>%</b> of students with documents</div></a>
  <a class="kpi kg kg-violet" href="<?= h(url($qs(['view' => 'progress', 'p' => 1], true))) ?>">
    <span class="kg-ic">🔄</span><div class="l">In progress</div><div class="v"><?= $counts['progress'] ?></div><div class="s">some documents read</div></a>
  <a class="kpi kg kg-amber" href="<?= h(url($qs(['view' => 'remaining', 'p' => 1], true))) ?>">
    <span class="kg-ic">⏳</span><div class="l">Remaining</div><div class="v"><?= $counts['remaining'] ?></div><div class="s">not started yet · <?= (int)$sum['today'] ?> of <?= (int)$sum['per_day'] ?> started today</div></a>
  <a class="kpi kg kg-teal" href="<?= h(url($qs(['view' => $docs['failed'] ? 'problem' : 'progress', 'p' => 1], true))) ?>">
    <span class="kg-ic">📄</span><div class="l">Documents read</div><div class="v"><?= $docs['done'] ?> <small style="font-size:.5em;opacity:.7">of <?= $docsTotal ?></small></div>
    <div class="kg-chips"><span>⏳ <?= $docs['pending'] ?> waiting</span><span>⚠ <?= $docs['failed'] ?> failed</span><span>— <?= $docs['skipped'] ?> unreadable</span></div></a>
</div>

<section class="panel">
  <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
    <div style="flex:1;min-width:240px">
      <div class="small muted">All documents: <b><?= $docsPct ?>%</b> read (<?= $docs['done'] ?> of <?= $docsTotal ?>)</div>
      <div class="doc-summary-bar" style="margin-top:6px"><i style="width:<?= $docsPct ?>%"></i></div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="run"><button class="btn sm">Read 10 documents now</button></form>
      <?php if ($docs['failed']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><button class="btn sm">Try failed ones again</button></form><?php endif; ?>
      <details class="dropdown" style="position:relative"><summary class="btn sm">⬇ Download OCR data</summary>
        <div class="panel" style="position:absolute;right:0;z-index:20;min-width:300px;padding:10px;margin-top:4px;display:flex;flex-direction:column;gap:6px">
          <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?view=all')) ?>">All students with read documents (text)</a>
          <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?view=verified')) ?>">Only OCR verified students (text)</a>
          <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?view=all&originals=1')) ?>">All, with the original files (bigger)</a>
          <span class="small muted">One folder per student (Country / Name), like the full backup: "00 ALL DOCUMENTS" in Word and Markdown, every document's text, and index.csv.</span>
        </div></details>
      <?php if ($isSuper): ?><a class="btn sm ghost" href="<?= h(url('admin/staff.php#ocr-setup')) ?>">⚙ OCR setup</a><?php endif; ?>
    </div>
  </div>
  <?php if (!ocr_enabled()): ?>
    <div class="flash warn" style="margin:10px 0 0">Automatic OCR is turned off<?= $isSuper ? ' — switch it on in <a href="' . h(url('admin/staff.php#ocr-setup')) . '">Team → System → OCR</a>' : '' ?>.</div>
  <?php elseif (!$hasKey && $needKey): ?>
    <div class="flash warn" style="margin:10px 0 0"><?= $needKey ?> scanned documents / photos are waiting for an OCR key. <?= $isSuper ? 'Add one in <a href="' . h(url('admin/staff.php#ocr-setup')) . '">Team → System → OCR</a>.' : 'Ask the Super Admin to add one.' ?> PDFs with text and Word files are read without a key.</div>
  <?php endif; ?>
</section>

<section class="panel" id="list">
  <div class="panel-h" style="flex-wrap:wrap;gap:8px">
    <div class="chip-row" style="display:flex;gap:6px;flex-wrap:wrap">
      <?php foreach (['all' => 'All', 'verified' => 'OCR verified', 'progress' => 'In progress', 'remaining' => 'Remaining', 'problem' => 'Needs attention', 'nodocs' => 'No documents'] as $k => $lbl): ?>
        <a class="btn sm <?= $view === $k ? 'primary' : 'ghost' ?>" href="<?= h(url($qs(['view' => $k, 'p' => 1], true))) ?>"><?= h($lbl) ?> <span<?= $view === $k ? '' : ' class="muted"' ?>>(<?= $counts[$k] ?>)</span></a>
      <?php endforeach; ?>
    </div>
    <form method="get" action="<?= h(url('admin/ocr.php')) ?>#list" style="display:flex;gap:6px">
      <input type="hidden" name="view" value="<?= h($view) ?>">
      <input name="q" value="<?= h($search) ?>" placeholder="Search student name or #ID" style="min-width:220px">
      <button class="btn sm">Search</button>
    </form>
  </div>
  <?php if (!$list): ?><p class="muted">No students here.</p><?php else: ?>
  <div class="tbl"><table>
    <thead><tr><th>Student</th><th>Country</th><th>Documents read</th><th>OCR</th><th style="text-align:right"></th></tr></thead>
    <tbody>
    <?php foreach ($list as $s): $st = $stateLabel[$s['st']]; $read = (int)$s['done']; $all = (int)$s['n']; $pct = $all ? (int)round($read / $all * 100) : 0; $go = url('admin/ocr_student.php?id=' . (int)$s['id']); ?>
      <tr style="cursor:pointer" onclick="location.href='<?= h($go) ?>'">
        <td><a href="<?= h($go) ?>"><b><?= h($s['name']) ?></b></a> <span class="muted small">#<?= (int)$s['id'] ?></span></td>
        <td><?= h((string)$s['country']) ?></td>
        <td><?php if ($all): ?><div style="display:flex;gap:8px;align-items:center"><span class="small"><?= $read ?> of <?= $all ?></span><span class="doc-summary-bar" style="width:110px;display:inline-block"><i style="width:<?= $pct ?>%"></i></span></div><?php else: ?><span class="muted small">no documents</span><?php endif; ?></td>
        <td><span class="pill sm <?= $st[1] ?>"><?= h($st[0]) ?></span><?= (int)$s['failed'] ? ' <span class="small muted">' . (int)$s['failed'] . ' failed</span>' : '' ?></td>
        <td style="text-align:right" class="nowrap">
          <?php if ($read): ?><a class="btn sm ghost" href="<?= h(url('ocr_file.php?id=' . (int)$s['id'] . '&kind=all&fmt=docx')) ?>" onclick="event.stopPropagation()" title="All documents in one Word file">W</a>
          <a class="btn sm ghost" href="<?= h(url('ocr_file.php?id=' . (int)$s['id'] . '&kind=all&fmt=md')) ?>" onclick="event.stopPropagation()" title="All documents in one Markdown file">M↓</a><?php endif; ?>
          <a class="btn sm primary" href="<?= h($go) ?>">Open OCR data →</a>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
  <?php if ($pages > 1): ?>
    <div style="display:flex;gap:6px;justify-content:center;margin-top:10px;flex-wrap:wrap">
      <?php if ($page > 1): ?><a class="btn sm ghost" href="<?= h(url($qs(['p' => $page - 1]))) ?>">← Previous</a><?php endif; ?>
      <span class="small muted" style="align-self:center">Page <?= $page ?> of <?= $pages ?> · <?= $found ?> students</span>
      <?php if ($page < $pages): ?><a class="btn sm ghost" href="<?= h(url($qs(['p' => $page + 1]))) ?>">Next →</a><?php endif; ?>
    </div>
  <?php endif; ?>
</section>
<?php page_end();
