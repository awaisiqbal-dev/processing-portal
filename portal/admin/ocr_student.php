<?php
declare(strict_types=1);
// Admin → OCR → one student: every document with its read text, and the original / Word / Markdown files.
require __DIR__ . '/../app/bootstrap.php';
require APP . '/layout.php';
require_once APP . '/ocr.php';
$u = require_role('admin');

$id = (int)($_GET['id'] ?? 0);
$s = q('SELECT * FROM students WHERE id = ?', [$id])->fetch();
if (!$s) { http_response_code(404); exit('Student not found.'); }

if (is_post()) {
    csrf_check();
    if (post('action') === 'reread') {
        $kind = (string)post('kind'); $ref = (int)post('ref');
        q("UPDATE document_ocr SET status = 'pending', attempts = 0, next_try_at = NULL, is_backfill = 0, updated_at = ? WHERE student_id = ? AND doc_kind = ? AND doc_ref = ?",
          [now(), $id, $kind, $ref]);
        $r = q("SELECT * FROM document_ocr WHERE student_id = ? AND doc_kind = ? AND doc_ref = ?", [$id, $kind, $ref])->fetch();
        $res = $r ? ocr_process_one($r) : 'skipped';
        flash($res === 'done' ? 'The document was read again.' : 'It could not be read now; it stays in the queue and is tried again automatically.', $res === 'done' ? 'ok' : 'warn');
    } elseif (post('action') === 'read_all') {
        q("UPDATE document_ocr SET next_try_at = NULL, is_backfill = 0 WHERE student_id = ? AND status IN ('pending', 'failed')", [$id]);
        q("UPDATE document_ocr SET status = 'pending', attempts = 0 WHERE student_id = ? AND status = 'failed'", [$id]);
        $n = 0;
        foreach (q("SELECT * FROM document_ocr WHERE student_id = ? AND status = 'pending'", [$id])->fetchAll() as $r) {
            $res = ocr_process_one($r);
            if ($res === 'done') $n++;
            if ($res === 'limited') break;
        }
        flash("$n documents read now.", 'ok');
    }
    redirect('admin/ocr_student.php?id=' . $id);
}

ocr_sync_queue();
$docs = ocr_student_docs($id);
$state = ocr_student_state($id);
$read = count(array_filter($docs, fn($d) => $d['status'] === 'done'));
$waiting = count(array_filter($docs, fn($d) => $d['status'] === 'pending'));
$all = 'ocr_file.php?id=' . $id . '&kind=all&fmt=';
page_start('OCR — ' . $s['name'], $u, PORTALS[$u['role']]['label']);
?>
<p><a href="<?= h(url('admin/ocr.php')) ?>">← OCR overview</a></p>
<section class="panel">
  <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between">
    <div>
      <h1 style="margin:0"><?= h($s['name']) ?> <span class="muted" style="font-size:.6em">#<?= $id ?></span></h1>
      <div class="muted small" style="margin-top:4px"><?= h(trim(($s['country'] ?? '') . ' · ' . ($s['program_level'] ?? '') . ' ' . ($s['applied_for'] ?? ''), ' ·')) ?><?= !empty($s['intake']) ? ' · Intake ' . h($s['intake']) : '' ?></div>
      <div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <?php if ($state === 'verified'): ?><span class="pill ok">✓ OCR verified</span><?php elseif ($state === 'remaining'): ?><span class="pill warn">OCR remaining</span><?php else: ?><span class="pill">No documents</span><?php endif; ?>
        <span class="small muted"><?= $read ?> of <?= count($docs) ?> documents read<?= $waiting ? " · $waiting waiting" : '' ?></span>
      </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <?php if ($read): ?>
        <a class="btn sm primary" target="_blank" href="<?= h(url($all . 'view')) ?>">👁 All documents — text</a>
        <a class="btn sm" href="<?= h(url($all . 'docx')) ?>">W All in one Word file</a>
        <a class="btn sm" href="<?= h(url($all . 'md')) ?>">M↓ All in one Markdown file</a>
        <a class="btn sm" href="<?= h(url('admin/ocr_export.php?student=' . $id . '&originals=1')) ?>">⬇ ZIP (text + originals)</a>
      <?php endif; ?>
      <?php if ($waiting || array_filter($docs, fn($d) => $d['status'] === 'failed')): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="read_all"><button class="btn sm">Read the remaining now</button></form>
      <?php endif; ?>
      <a class="btn sm ghost" href="<?= h(url('admin/student.php?id=' . $id . '#documents')) ?>">Student file →</a>
    </div>
  </div>
</section>

<?php if (!$docs): ?><section class="panel"><p class="muted">This student has no document with a file yet. As soon as one is uploaded it is read automatically.</p></section><?php endif; ?>

<?php foreach ($docs as $d):
    $orig = 'document.php?id=' . $id . ($d['doc_kind'] === 'custom' ? '&cid=' . (int)$d['doc_ref'] : '&doc=' . (int)$d['doc_ref']);
    $o = 'ocr_file.php?id=' . $id . '&kind=' . $d['doc_kind'] . '&ref=' . (int)$d['doc_ref'] . '&fmt='; ?>
<section class="panel" style="padding-top:14px">
  <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between">
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <b><?= h($d['number'] . '  ' . $d['label']) ?></b><?= $d['doc_kind'] === 'custom' ? ' <span class="muted small">(other document)</span>' : '' ?>
      <?php if ($d['status'] === 'done'): ?><span class="pill sm ok">✓ OCR verified</span>
      <?php elseif ($d['status'] === 'failed'): ?><span class="pill sm bad">Could not be read</span>
      <?php elseif ($d['status'] === 'skipped'): ?><span class="pill sm">Not readable</span>
      <?php else: ?><span class="pill sm warn">Waiting</span><?php endif; ?>
      <span class="small muted"><?= $d['status'] === 'done' ? h($d['method'] === 'text' ? 'Text taken from the file (free)' : 'Read by ' . $d['provider_name']) . ' · ' . (int)$d['chars'] . ' characters · ' . h(substr((string)$d['updated_at'], 0, 16)) : h(mb_substr((string)$d['error'], 0, 160)) ?></span>
    </div>
    <div class="nowrap" style="display:flex;gap:6px;flex-wrap:wrap">
      <a class="btn sm ghost" target="_blank" href="<?= h(url($orig)) ?>">📄 Original</a>
      <?php if ($d['status'] === 'done'): ?>
        <a class="btn sm ghost" href="<?= h(url($o . 'docx')) ?>">W Word</a>
        <a class="btn sm ghost" href="<?= h(url($o . 'md')) ?>">M↓ Markdown</a>
      <?php endif; ?>
      <form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="reread"><input type="hidden" name="kind" value="<?= h($d['doc_kind']) ?>"><input type="hidden" name="ref" value="<?= (int)$d['doc_ref'] ?>"><button class="btn sm ghost" title="Read this document again"><?= $d['status'] === 'done' ? '↻ Read again' : '▶ Read now' ?></button></form>
    </div>
  </div>
  <?php if ($d['status'] === 'done'):
      $txt = trim((string)$d['text']); $short = mb_strlen($txt) > 700; ?>
    <pre style="white-space:pre-wrap;background:var(--surface-2, #f6f8fa);border:1px solid var(--line, #dde3ea);border-radius:8px;padding:12px;margin:10px 0 0;font-size:13px;line-height:1.5;max-height:<?= $short ? '220px' : 'none' ?>;overflow:auto"><?= h($short ? mb_substr($txt, 0, 700) . ' …' : $txt) ?></pre>
    <?php if ($short): ?><details style="margin-top:6px"><summary class="small">Show the full text (<?= mb_strlen($txt) ?> characters)</summary>
      <pre style="white-space:pre-wrap;background:var(--surface-2, #f6f8fa);border:1px solid var(--line, #dde3ea);border-radius:8px;padding:12px;margin:6px 0 0;font-size:13px;line-height:1.5"><?= h($txt) ?></pre></details><?php endif; ?>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<?php page_end();
