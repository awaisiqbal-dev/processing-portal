<?php
declare(strict_types=1);
// OCR → one student: every document with its details (Name, Father Name, Passport No, CNIC …) next to the original,
// to check that what was read is real; plus the read text and the Word / Markdown files.
// Shared by admin/ocr_student.php and officer/ocr_student.php ($u is set by the wrapper).
require_once APP . '/ocr.php';
require_once APP . '/ocr_fields.php';
require_once APP . '/match_profile.php';
$isAdminView = is_admin_role($u['role']);
$selfPath = ($isAdminView ? 'admin' : 'officer') . '/ocr_student.php';

$id = (int)($_GET['id'] ?? 0);
if ($isAdminView) {
    $s = q('SELECT * FROM students WHERE id = ?', [$id])->fetch();
} else {
    [$w, $p] = scope_sql($u, 's');
    $s = q("SELECT s.* FROM students s WHERE s.id = ? AND $w", array_merge([$id], $p))->fetch();
}
if (!$s) { http_response_code(404); exit('Student not found or access denied.'); }

if (is_post()) {
    csrf_check();
    if (post('action') === 'check_fields') {
        // staff compared the details with the original: save corrections and/or mark as checked
        $oid = (int)post('ocr');
        if (q('SELECT 1 FROM document_ocr WHERE id = ? AND student_id = ?', [$oid, $id])->fetchColumn()) {
            ocr_save_checked($u, $oid, (array)($_POST['label'] ?? []), (array)($_POST['value'] ?? []), post('confirm') === '1', trim((string)post('note')));
            log_activity('student', $id, post('confirm') === '1' ? 'ocr_details_checked' : 'ocr_details_corrected', null, ['document_ocr' => $oid], (int)$u['id']);
            flash(post('confirm') === '1' ? 'Marked as checked against the original.' : 'Corrections saved.', 'ok');
        }
        redirect($selfPath . '?id=' . $id . '#ocr' . $oid);
    } elseif (post('action') === 'extract') {
        $oid = (int)post('ocr');
        if (q('SELECT 1 FROM document_ocr WHERE id = ? AND student_id = ?', [$oid, $id])->fetchColumn()) {
            $r = ocr_extract_fields($oid);
            flash($r === 'done' ? 'Details taken out again.' : 'No labelled details found in this document\'s text.', $r === 'done' ? 'ok' : 'warn');
        }
        redirect($selfPath . '?id=' . $id . '#ocr' . $oid);
    } elseif (post('action') === 'mp_rebuild' && mp_ready()) {   // Matchmaker profile: read the documents again
        $p = mp_build($id, true);
        log_activity('student', $id, 'match_profile_rebuilt', null, ['method' => $p['method'] ?? ''], (int)$u['id']);
        flash($p ? 'Matchmaker profile built again from ' . ($p['method'] ?? 'the documents') . '.' : 'The profile could not be built.', $p ? 'ok' : 'bad');
        redirect($selfPath . '?id=' . $id . '#matchmaker');
    } elseif (post('action') === 'mp_save' && mp_ready() && !user_is_read_only($u)) {   // staff corrected values / confirmed
        mp_save_staff($u, $id, (array)($_POST['mp'] ?? []), post('confirm') === '1');
        flash(post('confirm') === '1' ? 'Matchmaker profile marked as checked.' : 'Corrections saved — they are kept on every rebuild.', 'ok');
        redirect($selfPath . '?id=' . $id . '#matchmaker');
    } elseif (!$isAdminView) {
        redirect($selfPath . '?id=' . $id);
    } elseif (post('action') === 'reread') {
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
    redirect($selfPath . '?id=' . $id);
}

ocr_sync_queue();
$docs = ocr_student_docs($id);
$state = ocr_student_state($id);
$read = count(array_filter($docs, fn($d) => $d['status'] === 'done'));
$waiting = count(array_filter($docs, fn($d) => $d['status'] === 'pending'));
$all = 'ocr_file.php?id=' . $id . '&kind=all&fmt=';
page_start('OCR — ' . $s['name'], $u, PORTALS[$u['role']]['label']);
?>
<?php if ($isAdminView): ?><p><a href="<?= h(url('admin/ocr.php')) ?>">← OCR overview</a></p><?php endif; ?>
<section class="panel">
  <div style="display:flex;gap:12px;flex-wrap:wrap;align-items:center;justify-content:space-between">
    <div>
      <h1 style="margin:0"><?= h($s['name']) ?> <span class="muted" style="font-size:.6em">#<?= $id ?></span></h1>
      <div class="muted small" style="margin-top:4px"><?= h(trim(($s['country'] ?? '') . ' · ' . ($s['program_level'] ?? '') . ' ' . ($s['applied_for'] ?? ''), ' ·')) ?><?= !empty($s['intake']) ? ' · Intake ' . h($s['intake']) : '' ?></div>
      <div style="margin-top:8px;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
        <span class="small muted"><?= $docs ? $read . ' of ' . count($docs) . ' documents read' : 'No documents yet' ?></span>
      </div>
    </div>
    <div style="display:flex;gap:8px;flex-wrap:wrap">
      <?php if ($read): ?>
        <a class="btn sm primary" target="_blank" href="<?= h(url($all . 'view')) ?>">👁 All documents — pictures + data</a>
        <a class="btn sm" href="<?= h(url($all . 'docx')) ?>">W All in one Word file</a>
        <a class="btn sm" href="<?= h(url($all . 'md')) ?>">M↓ All in one Markdown file</a>
        <a class="btn sm" href="<?= h(url($all . 'xlsx')) ?>">📊 Excel</a>
        <?php if ($isAdminView): ?><a class="btn sm" href="<?= h(url('admin/ocr_export.php?student=' . $id . '&originals=1')) ?>">⬇ ZIP (text + originals)</a><?php endif; ?>
      <?php endif; ?>
      <?php if ($isAdminView && ($waiting || array_filter($docs, fn($d) => $d['status'] === 'failed'))): ?>
        <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="read_all"><button class="btn sm">Read the unread documents now</button></form>
      <?php endif; ?>
      <a class="btn sm ghost" href="<?= h(url(($isAdminView ? 'admin' : 'officer') . '/student.php?id=' . $id . '#documents')) ?>">Student file →</a>
    </div>
  </div>
</section>

<?php if (mp_ready()):
    $mp = mp_get($id) ?? mp_build($id, false);   // first visit: a quick profile from the documents' details; the worker adds the AI reading
    $mpSrc = $mp ? (json_decode((string)$mp['sources'], true) ?: []) : [];
    $mpStaff = $mp ? (json_decode((string)$mp['staff_fields'], true) ?: []) : [];
    $mpMissing = $mp ? (json_decode((string)$mp['missing'], true) ?: []) : [];
    $mpGroups = [];
    foreach (MP_FIELDS as $k => [$lbl, $type, $grp]) $mpGroups[$grp][$k] = [$lbl, $type];
    $mpShow = function ($k, $v) { if ($v === null || $v === '') return '<span class="muted">—</span>'; if ($k === 'moi') return (int)$v ? 'Yes' : 'No'; if (is_numeric($v) && str_contains((string)$v, '.')) return h(rtrim(rtrim(number_format((float)$v, 2, '.', ''), '0'), '.')); return h((string)$v); }; ?>
<section class="panel" id="matchmaker">
  <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:flex-start;justify-content:space-between">
    <div>
      <h2 style="margin:0">🎯 Matchmaker profile</h2>
      <p class="small muted" style="margin:4px 0 0">What the Matchmaker compares with the universities' requirements — taken from this student's documents (text), the sheet only where a document does not have it.</p>
      <div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
        <?php if ($mp && !$mpMissing): ?><span class="pill sm ok">✓ Ready for matching</span><?php elseif ($mp): ?><span class="pill sm warn">Missing: <?= h(implode(', ', $mpMissing)) ?></span><?php endif; ?>
        <?php if ($mp && $mp['checked_at']): ?><span class="pill sm ok">✓ Checked by <?= h(staff_name_map()[(int)$mp['checked_by']] ?? '') ?> · <?= h(substr((string)$mp['checked_at'], 0, 10)) ?></span><?php endif; ?>
        <?php if ($mp): ?><span class="small muted">Built <?= h(substr((string)$mp['built_at'], 0, 16)) ?> from <?= h((string)$mp['method']) ?> · <?= (int)$mp['documents_read'] ?> documents</span><?php endif; ?>
      </div>
    </div>
    <div style="display:flex;gap:6px;flex-wrap:wrap">
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="mp_rebuild"><button class="btn sm" title="Read all documents again (AI) and fill the profile; your corrections are kept">↻ Rebuild from documents</button></form>
      <?php if ($isAdminView): ?><a class="btn sm ghost" href="<?= h(url('admin/ocr_export.php?student=' . $id . '&fmt=match_json')) ?>">{ } JSON</a><?php endif; ?>
    </div>
  </div>
  <?php if ($mp): ?>
  <form method="post" class="mp-grid"><?= csrf_field() ?><input type="hidden" name="action" value="mp_save">
    <?php foreach ($mpGroups as $grp => $fields): ?>
      <div class="mp-card"><div class="mp-h"><?= h($grp) ?></div>
        <table class="mp-t"><tbody>
        <?php foreach ($fields as $k => [$lbl, $type]): $derived = in_array($k, MP_DERIVED, true); $from = (string)($mpSrc[$k]['from'] ?? ($derived ? 'worked out' : '')); ?>
          <tr title="<?= h($from !== '' ? 'From: ' . $from . (isset($mpSrc[$k]['value']) && (string)$mpSrc[$k]['value'] !== (string)$mp[$k] ? ' · written: ' . $mpSrc[$k]['value'] : '') : 'Not found on the documents') ?>">
            <td><?= h($lbl) ?></td>
            <td>
              <span class="mp-v"><?= $mpShow($k, $mp[$k]) ?><?= in_array($k, $mpStaff, true) ? ' <small class="pill sm">corrected</small>' : '' ?></span>
              <?php if (!$derived): ?><input class="mp-in" name="mp[<?= h($k) ?>]" value="<?= h((string)($mp[$k] ?? '')) ?>" <?= $type === 'date' ? 'placeholder="YYYY-MM-DD"' : '' ?> aria-label="<?= h($lbl) ?>"><?php endif; ?>
              <?php if ($from !== ''): ?><div class="mp-src"><?= h($from) ?></div><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody></table>
      </div>
    <?php endforeach; ?>
    <?php if (!user_is_read_only($u)): ?>
    <div class="mp-actions">
      <button type="button" class="btn sm" data-mp-edit>✏️ Correct values</button>
      <button class="btn sm primary mp-in" type="submit" name="confirm" value="0">Save corrections</button>
      <button class="btn sm primary" type="submit" name="confirm" value="1" title="Saves any corrections and marks the profile as checked against the documents">✓ Checked — profile is correct</button>
      <span class="small muted">Hover a value to see which document it came from. Corrections are kept when the profile is rebuilt.</span>
    </div>
    <?php endif; ?>
  </form>
  <?php endif; ?>
</section>
<script>
  document.querySelectorAll('[data-mp-edit]').forEach(function (b) { b.addEventListener('click', function () { var f = b.closest('form'); f.classList.toggle('editing'); b.textContent = f.classList.contains('editing') ? 'Cancel' : '✏️ Correct values'; }); });
</script>
<?php endif; ?>

<?php if (!$docs): ?><section class="panel"><p class="muted">This student has no document with a file yet. As soon as one is uploaded it is read automatically.</p></section><?php endif; ?>

<?php foreach ($docs as $d):
    $orig = 'document.php?id=' . $id . ($d['doc_kind'] === 'custom' ? '&cid=' . (int)$d['doc_ref'] : '&doc=' . (int)$d['doc_ref']);
    $o = 'ocr_file.php?id=' . $id . '&kind=' . $d['doc_kind'] . '&ref=' . (int)$d['doc_ref'] . '&fmt='; ?>
<section class="panel" style="padding-top:14px" id="ocr<?= (int)$d['id'] ?>">
  <div style="display:flex;gap:10px;flex-wrap:wrap;align-items:center;justify-content:space-between">
    <div style="display:flex;gap:10px;align-items:center;flex-wrap:wrap">
      <b><?= h($d['number'] . '  ' . $d['label']) ?></b><?= $d['doc_kind'] === 'custom' ? ' <span class="muted small">(other document)</span>' : '' ?>
      <?php if ($d['status'] === 'failed'): ?><span class="pill sm bad">Could not be read</span>
      <?php elseif ($d['status'] === 'skipped'): ?><span class="pill sm">Not readable</span><?php endif; ?>
      <span class="small muted"><?= $d['status'] === 'done' ? h($d['method'] === 'text' ? 'Text taken from the file (free)' : 'Read by ' . $d['provider_name']) . ' · ' . (int)$d['chars'] . ' characters · ' . h(substr((string)$d['updated_at'], 0, 16)) : (ocr_is_developer($u) ? h(mb_substr((string)$d['error'], 0, 160)) : '') ?></span>
    </div>
    <div class="nowrap" style="display:flex;gap:6px;flex-wrap:wrap">
      <a class="btn sm ghost" target="_blank" href="<?= h(url($orig)) ?>">📄 Original</a>
      <?php if ($d['status'] === 'done'): ?>
        <a class="btn sm ghost" href="<?= h(url($o . 'docx')) ?>">W Word</a>
        <a class="btn sm ghost" href="<?= h(url($o . 'md')) ?>">M↓ Markdown</a>
      <?php endif; ?>
      <?php if ($isAdminView): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="reread"><input type="hidden" name="kind" value="<?= h($d['doc_kind']) ?>"><input type="hidden" name="ref" value="<?= (int)$d['doc_ref'] ?>"><button class="btn sm ghost" title="Read this document again"><?= $d['status'] === 'done' ? '↻ Read again' : '▶ Read now' ?></button></form><?php endif; ?>
    </div>
  </div>
  <?php if ($d['status'] === 'done'):
      $fields = json_decode((string)($d['fields'] ?? ''), true) ?: [];
      $checks = json_decode((string)($d['checks'] ?? ''), true) ?: [];
      $src = (string)$d['source_path'];
      $ext = strtolower(pathinfo($src, PATHINFO_EXTENSION));
      $isImg = in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp'], true);
      $pics = ocr_preview_paths((int)$d['id'], $id);   // pictures of the pages, made when the document was read
      $checkedBy = $d['checked_by'] ? (string)(q('SELECT name FROM users WHERE id = ?', [(int)$d['checked_by']])->fetchColumn() ?: '') : ''; ?>
    <div class="ocr-check">
      <div class="ocr-orig">
        <?php if ($pics): ?><div class="ocr-pages"><?php foreach ($pics as $pi => $pp): ?><img src="<?= h(url($o . 'img&page=' . ($pi + 1))) ?>" alt="<?= h($d['label']) ?> — page <?= $pi + 1 ?>" loading="lazy"><?php endforeach; ?></div>
        <?php elseif ($isImg): ?><img src="<?= h(url($orig)) ?>" alt="Original <?= h($d['label']) ?>" loading="lazy">
        <?php else: ?><iframe src="<?= h(url($orig . '&embed=1')) ?>" title="Original <?= h($d['label']) ?>" loading="lazy"></iframe><?php endif; ?>
        <a class="small" target="_blank" href="<?= h(url($orig)) ?>">Open the original in a new tab ↗</a>
      </div>
      <form method="post" class="ocr-fields"><?= csrf_field() ?><input type="hidden" name="action" value="check_fields"><input type="hidden" name="ocr" value="<?= (int)$d['id'] ?>">
        <div style="display:flex;gap:8px;align-items:center;flex-wrap:wrap;margin-bottom:8px">
          <b>Details read from the document</b>
          <?php if (!empty($d['doc_type'])): ?><span class="pill sm"><?= h($d['doc_type']) ?></span><?php endif; ?>
          <?php if ($d['checked_at']): ?><span class="pill sm ok" title="<?= h((string)$d['checked_note']) ?>">✓ Checked by <?= h($checkedBy) ?> · <?= h(substr((string)$d['checked_at'], 0, 16)) ?></span>
          <?php elseif ($fields): ?><span class="pill sm warn">Not checked yet</span><?php endif; ?>
          <span class="small muted"><?= ($d['fields_method'] ?? '') === 'text' ? 'taken from "Label: value" lines' : (str_starts_with((string)($d['fields_method'] ?? ''), 'ai:') ? 'arranged by ' . h(substr((string)$d['fields_method'], 3)) : '') ?></span>
        </div>
        <?php if ($checks): ?><ul class="ocr-checks"><?php foreach ($checks as $c): ?><li class="<?= $c['ok'] === true ? 'ok' : ($c['ok'] === false ? 'bad' : 'warn') ?>"><?= $c['ok'] === true ? '✓' : ($c['ok'] === false ? '✗' : '!') ?> <?= h($c['text']) ?></li><?php endforeach; ?></ul><?php endif; ?>
        <?php if (($d['fields_status'] ?? '') === '' ): ?><p class="small muted">Details not taken out yet — they will be shortly, or press “Take out details”.</p><?php endif; ?>
        <table class="ocr-ftable"><thead><tr><th>Field</th><th>Value (as on the document)</th></tr></thead><tbody>
          <?php foreach ($fields as $i => $f): ?>
            <tr><td><input name="label[]" value="<?= h((string)$f['label']) ?>" aria-label="Field"></td>
                <td><input name="value[]" value="<?= h((string)$f['value']) ?>" aria-label="Value"><?= !empty($f['edited']) ? '<small class="muted">corrected by ' . h((string)$f['edited']) . '</small>' : '' ?></td></tr>
          <?php endforeach; ?>
          <tr><td><input name="label[]" placeholder="+ add a field" aria-label="New field"></td><td><input name="value[]" placeholder="value" aria-label="New value"></td></tr>
        </tbody></table>
        <input name="note" placeholder="Note (optional), e.g. “matches the original”" style="width:100%;margin-top:8px" value="">
        <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:10px">
          <button class="btn sm primary" type="submit" name="confirm" value="1">✓ Checked — matches the original</button>
          <button class="btn sm" type="submit" name="confirm" value="0">Save corrections</button>
          <button class="btn sm ghost" type="submit" form="ocr-ex-<?= (int)$d['id'] ?>" title="Take the details out of the text again">↻ Take out details</button>
        </div>
      </form>
      <form method="post" id="ocr-ex-<?= (int)$d['id'] ?>" style="display:none"><?= csrf_field() ?><input type="hidden" name="action" value="extract"><input type="hidden" name="ocr" value="<?= (int)$d['id'] ?>"></form>
    </div>
  <?php endif; ?>
  <?php if ($d['status'] === 'done'):
      $txt = trim((string)$d['text']); $short = mb_strlen($txt) > 700; ?>
    <pre style="white-space:pre-wrap;background:var(--surface-2, #f6f8fa);border:1px solid var(--line, #dde3ea);border-radius:8px;padding:12px;margin:10px 0 0;font-size:13px;line-height:1.5;max-height:<?= $short ? '220px' : 'none' ?>;overflow:auto"><?= h($short ? mb_substr($txt, 0, 700) . ' …' : $txt) ?></pre>
    <?php if ($short): ?><details style="margin-top:6px"><summary class="small">Show the full text (<?= mb_strlen($txt) ?> characters)</summary>
      <pre style="white-space:pre-wrap;background:var(--surface-2, #f6f8fa);border:1px solid var(--line, #dde3ea);border-radius:8px;padding:12px;margin:6px 0 0;font-size:13px;line-height:1.5"><?= h($txt) ?></pre></details><?php endif; ?>
  <?php endif; ?>
</section>
<?php endforeach; ?>
<style>
  .ocr-check { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1fr); gap: 16px; margin-top: 12px; }
  .ocr-orig { display: flex; flex-direction: column; gap: 6px; }
  .ocr-orig img, .ocr-orig iframe { width: 100%; height: 560px; object-fit: contain; border: 1px solid var(--line, #dde3ea); border-radius: 10px; background: #f6f8fa; }
  .mp-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap: 12px; margin-top: 12px; }
  .mp-card { border: 1px solid var(--line, #dde3ea); border-radius: 10px; overflow: hidden; }
  .mp-h { padding: 7px 12px; font-weight: 700; font-size: 13px; background: var(--surface-2, #f6f8fa); border-bottom: 1px solid var(--line, #dde3ea); }
  .mp-t { width: 100%; border-collapse: collapse; font-size: 13px; }
  .mp-t td { padding: 6px 12px; border-bottom: 1px solid var(--line, #eef1f4); vertical-align: top; white-space: normal; }
  .mp-t tr:last-child td { border-bottom: 0; }
  .mp-t td:first-child { color: var(--muted); width: 44%; }
  .mp-t .mp-v { font-weight: 600; }
  .mp-src { font-size: 11px; color: var(--muted); margin-top: 2px; }
  .mp-grid .mp-in { display: none; width: 100%; }
  .mp-grid.editing .mp-in { display: block; }
  .mp-grid.editing .mp-v { display: none; }
  .mp-grid.editing button.mp-in { display: inline-flex; width: auto; }
  .mp-actions { grid-column: 1 / -1; display: flex; gap: 8px; flex-wrap: wrap; align-items: center; }
  .ocr-pages { height: 560px; overflow: auto; border: 1px solid var(--line, #dde3ea); border-radius: 10px; background: #f6f8fa; padding: 6px; }
  .ocr-orig .ocr-pages img { height: auto; border: 0; border-radius: 6px; margin-bottom: 6px; background: #fff; display: block; }
  .ocr-ftable { width: 100%; border-collapse: collapse; }
  .ocr-ftable th { text-align: left; font-size: 12px; color: var(--muted); padding: 4px 6px; }
  .ocr-ftable td { padding: 3px 4px; vertical-align: top; }
  .ocr-ftable td:first-child { width: 38%; }
  .ocr-ftable input { width: 100%; }
  .ocr-ftable td:first-child input { font-weight: 600; }
  .ocr-checks { list-style: none; padding: 0; margin: 0 0 10px; display: grid; gap: 4px; font-size: 13px; }
  .ocr-checks li { padding: 6px 10px; border-radius: 8px; background: #f3f6f9; }
  .ocr-checks li.ok { background: #e9f7ef; color: #14632f; }
  .ocr-checks li.bad { background: #fdecec; color: #9b1c1c; }
  .ocr-checks li.warn { background: #fff6e0; color: #7a5300; }
  @media (max-width: 900px) { .ocr-check { grid-template-columns: 1fr; } .ocr-orig img, .ocr-orig iframe, .ocr-pages { height: 420px; } .ocr-orig .ocr-pages img { height: auto; } }
</style>
<?php page_end();
