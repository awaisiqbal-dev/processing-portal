<?php
declare(strict_types=1);
// Admin → OCR. Three things only:
//   1. Downloads of the OCR data (Excel / Markdown / Word / ZIP / Matchmaker)
//   2. Documents that could not be read (failed) or were stopped (not readable): preview, open, read again — the reason
//      is shown to the developer account only
//   3. Matchmaker data (one profile per student)
// Reading itself runs in the background (cron/ocr.php). The setup (API keys) is in Team → System → OCR.
require __DIR__ . '/../app/bootstrap.php';
require APP . '/layout.php';
require_once APP . '/ocr.php';
require_once APP . '/match_profile.php';
$u = require_role('admin');
$isSuper = $u['role'] === 'super_admin';
$isDev = ocr_is_developer($u);

if (is_post()) {
    csrf_check();
    $a = post('action');
    if ($a === 'reread') {   // one document: read it again now
        $r = q('SELECT * FROM document_ocr WHERE id = ?', [(int)post('ocr')])->fetch();
        if ($r) {
            q("UPDATE document_ocr SET status = 'pending', attempts = 0, next_try_at = NULL, is_backfill = 0, updated_at = ? WHERE id = ?", [now(), (int)$r['id']]);
            $r = q('SELECT * FROM document_ocr WHERE id = ?', [(int)$r['id']])->fetch();
            $res = ocr_process_one($r);
            $now = (string)q('SELECT status FROM document_ocr WHERE id = ?', [(int)$r['id']])->fetchColumn();
            log_activity('student', (int)$r['student_id'], 'ocr_read_again', null, ['document_ocr' => (int)$r['id'], 'result' => $now], (int)$u['id']);
            flash(match ($now) {
                'done'    => 'The document was read.',
                'pending' => 'It could not be read just now; it is tried again in the background a few times, and comes back here if it still fails.',
                default   => 'It still cannot be read — check the original with Preview; a clearer file can be uploaded on the student\'s profile.',
            }, $now === 'done' ? 'ok' : 'warn');
        }
    } elseif ($a === 'retry') {   // every failed document: back into the queue
        $n = q("UPDATE document_ocr SET status = 'pending', attempts = 0, next_try_at = NULL, updated_at = ? WHERE status = 'failed'", [now()])->rowCount();
        flash("$n documents will be read again in the background.", 'ok');
    } elseif ($a === 'mp_build' && mp_ready()) {   // Matchmaker profiles: build / refresh a batch now
        @set_time_limit(300);
        $n = mp_backfill(mp_ai_available() ? 15 : 60);
        flash($n ? "$n Matchmaker profiles built or refreshed." : 'All Matchmaker profiles are up to date.', 'ok');
        redirect('admin/ocr.php#matchmaker');
    }
    redirect('admin/ocr.php' . (($qs = (string)($_SERVER['QUERY_STRING'] ?? '')) !== '' ? '?' . $qs : '') . '#problems');
}

// ---------- documents that failed / were stopped ----------
$docs = ocr_stats();
$show = in_array($_GET['show'] ?? '', ['failed', 'skipped'], true) ? (string)$_GET['show'] : 'all';
$search = trim((string)($_GET['q'] ?? ''));
$page = max(1, (int)($_GET['p'] ?? 1));
$per = 30;
$where = [$show === 'all' ? "o.status IN ('failed', 'skipped')" : 'o.status = ?'];
$params = $show === 'all' ? [] : [$show];
if ($search !== '') { $where[] = '(s.name LIKE ? OR CAST(s.id AS TEXT) = ?)'; $params[] = '%' . $search . '%'; $params[] = $search; }
$w = 'WHERE ' . implode(' AND ', $where);
$found = (int)q("SELECT COUNT(*) FROM document_ocr o JOIN students s ON s.id = o.student_id $w", $params)->fetchColumn();
$pages = max(1, (int)ceil($found / $per));
$page = min($page, $pages);
$rows = q("SELECT o.id, o.student_id, o.doc_kind, o.doc_ref, o.status, o.error, o.attempts, o.updated_at, o.source_path, s.name, s.country, c.title AS custom_title
           FROM document_ocr o JOIN students s ON s.id = o.student_id LEFT JOIN custom_documents c ON o.doc_kind = 'custom' AND c.id = o.doc_ref
           $w ORDER BY o.updated_at DESC, o.id DESC LIMIT $per OFFSET " . (($page - 1) * $per), $params)->fetchAll();
$qs = fn(array $over) => 'admin/ocr.php?' . http_build_query(array_filter(array_merge(['show' => $show, 'q' => $search, 'p' => $page], $over), fn($v) => $v !== '' && $v !== null && $v !== 'all' && $v !== 1)) . '#problems';

page_start('OCR', $u, PORTALS[$u['role']]['label']);
?>
<div class="panel-h" style="margin-bottom:1rem;">
  <div>
    <h1>OCR</h1>
    <p>Documents are read in the background. Here: downloads, the documents that could not be read, and the Matchmaker data.</p>
  </div>
  <div class="row-actions">
    <details class="dropdown" style="position:relative"><summary class="btn sm primary">⬇ Download OCR data</summary>
      <div class="panel" style="position:absolute;right:0;z-index:20;min-width:320px;padding:10px;margin-top:4px;display:flex;flex-direction:column;gap:6px">
        <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?view=all&fmt=xlsx')) ?>">📊 All students — one Excel file</a>
        <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?view=all&fmt=md')) ?>">M↓ All students — one Markdown file</a>
        <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?view=all')) ?>">🗂 All students — ZIP (Word + Markdown + pictures per student)</a>
        <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?view=all&originals=1')) ?>">🗂 ZIP with the original files (bigger)</a>
        <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?fmt=match_xlsx')) ?>">🎯 Matchmaker profiles — Excel</a>
        <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?fmt=match_json')) ?>">🎯 Matchmaker profiles — JSON</a>
        <span class="small muted">One student's files: open the student → OCR.</span>
      </div></details>
    <?php if ($isSuper): ?><a class="btn sm ghost" href="<?= h(url('admin/staff.php#ocr-setup')) ?>">⚙ OCR setup</a><?php endif; ?>
  </div>
</div>
<?php if (!ocr_enabled()): ?>
  <div class="flash warn">Automatic OCR is turned off<?= $isSuper ? ' — switch it on in <a href="' . h(url('admin/staff.php#ocr-setup')) . '">Team → System → OCR</a>' : '' ?>.</div>
<?php endif; ?>

<section class="panel" id="problems">
  <div class="panel-h" style="flex-wrap:wrap;gap:8px">
    <div>
      <h2>Documents that could not be read</h2>
      <p class="muted small">Check the original with <b>Preview</b>; if it is fine, press <b>Read again</b>. A wrong or unclear file is best replaced on the student's profile — it is then read automatically.<?= $isDev ? ' The reason is shown to you (developer) only.' : '' ?></p>
    </div>
    <?php if ($docs['failed']): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="retry"><button class="btn sm">↻ Try all failed again (<?= $docs['failed'] ?>)</button></form><?php endif; ?>
  </div>
  <div style="display:flex;gap:8px;flex-wrap:wrap;justify-content:space-between;margin-bottom:10px">
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <?php foreach (['all' => ['All', $docs['failed'] + $docs['skipped']], 'failed' => ['Could not be read', $docs['failed']], 'skipped' => ['Stopped (not readable)', $docs['skipped']]] as $k => [$lbl, $n]): ?>
        <a class="btn sm <?= $show === $k ? 'primary' : 'ghost' ?>" href="<?= h(url($qs(['show' => $k, 'p' => 1]))) ?>"><?= h($lbl) ?> <span<?= $show === $k ? '' : ' class="muted"' ?>>(<?= (int)$n ?>)</span></a>
      <?php endforeach; ?>
    </div>
    <form method="get" action="<?= h(url('admin/ocr.php')) ?>#problems" style="display:flex;gap:6px">
      <?php if ($show !== 'all'): ?><input type="hidden" name="show" value="<?= h($show) ?>"><?php endif; ?>
      <input name="q" value="<?= h($search) ?>" placeholder="Search student name or #ID" style="min-width:220px">
      <button class="btn sm">Search</button>
    </form>
  </div>
  <?php if (!$rows): ?><p class="muted"><?= $search !== '' ? 'No document of this student is here.' : 'Every document with a file has been read — nothing to fix.' ?></p><?php else: ?>
  <div class="tbl"><table>
    <thead><tr><th>Student</th><th>Document</th><th>State</th><th>Last tried</th><?php if ($isDev): ?><th>Reason <span class="pill sm">developer only</span></th><?php endif; ?><th style="text-align:right"></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r):
        $label = ocr_doc_label((string)$r['doc_kind'], (int)$r['doc_ref'], $r['custom_title'] ?? null);
        $orig = 'document.php?id=' . (int)$r['student_id'] . ($r['doc_kind'] === 'custom' ? '&cid=' . (int)$r['doc_ref'] : '&doc=' . (int)$r['doc_ref']);
        $go = 'admin/ocr_student.php?id=' . (int)$r['student_id'] . '#ocr' . (int)$r['id']; ?>
      <tr>
        <td><a href="<?= h(url($go)) ?>"><b><?= h($r['name']) ?></b></a> <span class="muted small">#<?= (int)$r['student_id'] ?><?= $r['country'] ? ' · ' . h($r['country']) : '' ?></span></td>
        <td><?= h($label) ?><?= str_starts_with((string)$r['source_path'], 'gdrive:') ? ' <span class="small muted">(Drive)</span>' : '' ?></td>
        <td><?= $r['status'] === 'failed' ? '<span class="pill sm bad">Could not be read</span>' : '<span class="pill sm">Stopped</span>' ?><?= (int)$r['attempts'] > 1 ? ' <span class="small muted">' . (int)$r['attempts'] . ' tries</span>' : '' ?></td>
        <td class="small"><?= h(substr((string)$r['updated_at'], 0, 16)) ?></td>
        <?php if ($isDev): ?><td class="wrap small" style="max-width:340px"><?= h(mb_substr((string)$r['error'], 0, 220)) ?></td><?php endif; ?>
        <td style="text-align:right" class="nowrap">
          <button type="button" class="btn sm" data-ocr-preview="<?= h(url($orig . '&embed=1')) ?>" data-ocr-open="<?= h(url($orig)) ?>" data-ocr-title="<?= h($r['name'] . ' — ' . $label) ?>">👁 Preview</button>
          <a class="btn sm ghost" href="<?= h(url($go)) ?>">Open</a>
          <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="reread"><input type="hidden" name="ocr" value="<?= (int)$r['id'] ?>"><button class="btn sm primary" title="Read this document again now">↻ Read again</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php if ($pages > 1): ?>
    <div style="display:flex;gap:6px;justify-content:center;margin-top:10px;flex-wrap:wrap">
      <?php if ($page > 1): ?><a class="btn sm ghost" href="<?= h(url($qs(['p' => $page - 1]))) ?>">← Previous</a><?php endif; ?>
      <span class="small muted" style="align-self:center">Page <?= $page ?> of <?= $pages ?> · <?= $found ?> documents</span>
      <?php if ($page < $pages): ?><a class="btn sm ghost" href="<?= h(url($qs(['p' => $page + 1]))) ?>">Next →</a><?php endif; ?>
    </div>
  <?php endif; ?>
  <?php endif; ?>
</section>

<?php if (mp_ready()): $mps = mp_stats(); ?>
<section class="panel" id="matchmaker">
  <div style="display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;align-items:center">
    <div style="flex:1;min-width:260px">
      <h2 style="margin:0">🎯 Matchmaker data</h2>
      <p class="small muted" style="margin:4px 0 0">One profile per student, in text and numbers, kept in the database for matching with the universities: target country / level / intake, last degree and its subject area (in the catalogue's words), CGPA on 4.0 and %, Inter / Matric %, English test and CEFR, date of birth, nationality, passport expiry, work experience — plus the text of all documents. Built from the OCR'd documents; the sheet fills only what a document does not show. Updated automatically when documents change.</p>
      <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap">
        <span class="pill sm acc"><?= $mps['profiles'] ?> of <?= $mps['students'] ?> students have a profile</span>
        <span class="pill sm ok"><?= $mps['complete'] ?> ready for matching</span>
        <span class="pill sm warn"><?= max(0, $mps['profiles'] - $mps['complete']) ?> missing something</span>
        <span class="pill sm"><?= $mps['checked'] ?> checked by staff</span>
      </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <a class="btn sm primary" href="<?= h(url('admin/matchmaker.php')) ?>">🎯 Open the Match Maker</a>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mp_build"><button class="btn sm">↻ Build profiles now</button></form>
      <a class="btn sm primary" href="<?= h(url('admin/ocr_export.php?fmt=match_xlsx')) ?>">📊 Excel — all profiles</a>
      <a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?fmt=match_json')) ?>">{ } JSON — for the Matchmaker</a>
    </div>
  </div>
</section>
<?php endif; ?>

<dialog id="ocr-preview" class="ocr-preview">
  <div class="ocr-preview-h"><b data-title></b><span style="flex:1"></span><a class="btn sm ghost" data-open target="_blank" href="#">Open in a new tab ↗</a><button type="button" class="btn sm" data-close>✕ Close</button></div>
  <iframe title="Document preview" data-frame></iframe>
  <p class="small muted" style="margin:6px 0 0">Google Drive files may not show here — use "Open in a new tab".</p>
</dialog>
<style>
  .ocr-preview { width: min(1000px, 94vw); height: min(860px, 90vh); border: 1px solid var(--line); border-radius: 14px; padding: 12px; background: var(--surface); }
  .ocr-preview[open] { display: flex; flex-direction: column; }
  .ocr-preview::backdrop { background: rgba(15, 23, 42, .45); }
  .ocr-preview-h { display: flex; gap: 8px; align-items: center; margin-bottom: 8px; }
  .ocr-preview iframe { flex: 1; width: 100%; border: 1px solid var(--line); border-radius: 10px; background: #f6f8fa; }
</style>
<script>
  (function () {
    var dlg = document.getElementById('ocr-preview'); if (!dlg || !dlg.showModal) return;
    var frame = dlg.querySelector('[data-frame]');
    document.querySelectorAll('[data-ocr-preview]').forEach(function (b) {
      b.addEventListener('click', function () {
        frame.src = b.getAttribute('data-ocr-preview');
        dlg.querySelector('[data-open]').href = b.getAttribute('data-ocr-open');
        dlg.querySelector('[data-title]').textContent = b.getAttribute('data-ocr-title');
        dlg.showModal();
      });
    });
    dlg.querySelector('[data-close]').addEventListener('click', function () { dlg.close(); });
    dlg.addEventListener('close', function () { frame.src = 'about:blank'; });
  })();
</script>
<?php page_end();
