<?php
declare(strict_types=1);
// Admissions Reader — shared page for admin/ and officer/. Expects $u. Country-scoped (see app/reader.php).
require_once APP . '/reader.php';

$base = is_admin_role($u['role']) ? 'admin' : 'officer';
$self = $base . '/reader.php';
if (!reader_has_access($u)) { http_response_code(403); flash('The Admissions Reader has not been opened for you. Ask the Admin.', 'warn'); redirect($base . '/index.php'); }
$countries = array_intersect_key(reader_countries(), array_flip(reader_access($u)['view']));
$canEditAny = reader_can_manage_any($u);
$isAdmin = reader_is_admin($u);
$back = fn(array $q = []) => $self . ($q ? '?' . http_build_query($q) : '');

// ------------------------------------------------------------------ actions
if (is_post()) {
    csrf_check();
    $a = (string)post('action');
    $ret = (string)post('return') ?: $back();
    if (!str_starts_with($ret, $base . '/reader.php')) $ret = $back();
    if ($a === 'read_program') {
        $pid = (int)post('pid');
        $p = q('SELECT country_code FROM ur_programs WHERE id = ?', [$pid])->fetch();
        if (!$p || !reader_can_manage($u, $p['country_code'])) flash('You cannot edit this country.', 'bad');
        else {
            @set_time_limit(90);
            $r = reader_read_program($pid);
            $foundTxt = !empty($r['found']) ? ' A new apply link was found automatically.' : '';
            if (!empty($r['blocked'])) flash($r['note'], 'warn');
            elseif ($r['alive'] === false) flash('The page did not open: ' . $r['note'] . $foundTxt, 'warn');
            elseif ($r['alive'] === null) flash($r['note'], 'warn');
            else flash('Read ' . ($r['ai'] ? 'with AI' : 'without AI (patterns)') . ': ' . ($r['changes']
                ? $r['changes'] . ' change' . ($r['changes'] === 1 ? '' : 's') . (reader_auto_apply() ? ' saved — see the history below.' : ' waiting for approval.')
                : 'nothing new — the saved details match the page.') . $foundTxt);
        }
    } elseif ($a === 'read_uni') {
        $ids = array_column(q('SELECT id FROM ur_programs WHERE university_id = ?', [(int)post('uni')])->fetchAll(), 'id');
        $r = reader_start_run($u, [], $ids, 'University #' . (int)post('uni'));
        if ($r['ok']) { @set_time_limit(90); reader_process(3, 45); flash('Reading ' . $r['total'] . ' programme' . ($r['total'] === 1 ? '' : 's') . ' — the first ones are done, the rest continue in the background. ' . (reader_auto_apply() ? 'Changes appear under History.' : 'Changes wait for you under Review changes.')); $ret = $back(['view' => 'runs']); }
        else flash($r['error'], 'bad');
    } elseif ($a === 'start_run') {
        $r = reader_start_run($u, (array)($_POST['countries'] ?? []), [], 'Started by ' . $u['name'], post('discover') === '1');
        if ($r['ok']) { @set_time_limit(90); reader_process(2, 40); flash('Reader started for ' . $r['total'] . ' programmes. It continues in the background, gently (a few seconds between pages of the same university); ' . (reader_auto_apply() ? 'changes appear under History.' : 'changes wait for you under Review changes.')); }
        else flash($r['error'], 'bad');
        $ret = $back(['view' => 'runs']);
    } elseif ($a === 'start_run_unis') {
        // read only the chosen universities (one or more)
        $uniIds = array_values(array_filter(array_map('intval', (array)($_POST['unis'] ?? []))));
        $ids = $uniIds ? array_column(q('SELECT id FROM ur_programs WHERE university_id IN (' . implode(',', array_fill(0, count($uniIds), '?')) . ')', $uniIds)->fetchAll(), 'id') : [];
        if (!$uniIds) flash('Tick at least one university.', 'bad');
        elseif (!$ids) flash('The chosen universities have no programmes yet — add programmes first.', 'bad');
        else {
            $r = reader_start_run($u, [], $ids, count($uniIds) . ' universit' . (count($uniIds) === 1 ? 'y' : 'ies') . ' · ' . $u['name'], post('discover') === '1');
            if ($r['ok']) { @set_time_limit(90); reader_process(3, 40); flash('Reading ' . $r['total'] . ' programme' . ($r['total'] === 1 ? '' : 's') . ' of ' . count($uniIds) . ' universit' . (count($uniIds) === 1 ? 'y' : 'ies') . '. It continues in the background; ' . (reader_auto_apply() ? 'changes appear under History.' : 'changes wait for you under Review changes.')); }
            else flash($r['error'], 'bad');
        }
        $ret = $back(['view' => 'runs']);
    } elseif ($a === 'find_links') {
        // programmes that have no apply link yet (in the countries this person can edit)
        [$nw, $np] = reader_scope($u, 'pr.country_code', 'manage');
        $ids = array_column(q("SELECT pr.id FROM ur_programs pr WHERE $nw AND TRIM(COALESCE(pr.apply_link, '')) = '' AND NOT EXISTS (SELECT 1 FROM ur_links l WHERE l.program_id = pr.id)", $np)->fetchAll(), 'id');
        if (!$ids) flash('Every programme already has a link.');
        else {
            $r = reader_start_run($u, [], $ids, 'Find missing links · ' . $u['name'], true);
            if ($r['ok']) { @set_time_limit(90); reader_process(2, 40); flash('Looking for the apply page of ' . $r['total'] . ' programme' . ($r['total'] === 1 ? '' : 's') . ' without a link. It continues in the background; found links appear under ' . (reader_auto_apply() ? 'History.' : 'Review changes.')); }
            else flash($r['error'], 'bad');
        }
        $ret = $back(['view' => 'runs']);
    } elseif ($a === 'review_bulk') {
        $ok = 0;
        foreach (reader_pending_ids($u, strtoupper((string)post('country')), (int)post('uni')) as $cid) $ok += (int)reader_review_change($u, $cid, post('decision') === 'approve')['ok'];
        flash($ok . ' change' . ($ok === 1 ? '' : 's') . (post('decision') === 'approve' ? ' approved and saved.' : ' rejected.'));
    } elseif ($a === 'set_mode' && $isAdmin) {
        set_setting('reader_auto_apply', post('auto_apply') === '1' ? '1' : '0');
        flash(post('auto_apply') === '1' ? 'The reader now saves what it finds straight away (you can still undo from History).' : 'New changes now wait for your approval under Review changes.');
    } elseif ($a === 'ai_keys' && $isAdmin) {
        $raw = trim((string)post('reader_keys'));
        if (post('remove') === '1') { set_setting('READER_GEMINI_KEYS', ''); flash('Reader keys removed — it now uses the assistant (Hivo) keys, if any.'); }
        elseif ($raw !== '') {
            $list = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: []), fn($k) => preg_match('/^[A-Za-z0-9_\-]{20,120}$/', $k))));
            if (!$list) flash('That does not look like a Gemini API key (it usually starts with "AIza").', 'bad');
            else { set_setting('READER_GEMINI_KEYS', implode("\n", array_slice(array_unique(array_merge(reader_keys(), $list)), 0, 10))); flash(count($list) . ' key' . (count($list) === 1 ? '' : 's') . ' saved for the Reader.'); }
        }
        if (post('test') === '1' || $raw !== '') { @set_time_limit(60); [$tok, $tmsg] = reader_ai_test(); flash($tmsg, $tok ? 'ok' : 'bad'); }
        $ret = $back(['view' => 'runs']) . '#ai-key';
    } elseif ($a === 'stop_run') {
        reader_stop_run($u, (int)post('run')); flash('Run stopped.'); $ret = $back(['view' => 'runs']);
    } elseif ($a === 'review') {
        $r = reader_review_change($u, (int)post('cid'), post('decision') === 'approve', post('value') !== null ? (string)post('value') : null);
        if (!$r['ok']) flash($r['error'], 'bad');
    } elseif ($a === 'undo') {
        $r = reader_undo_change($u, (int)post('cid'));
        flash($r['ok'] ? 'Change undone — the old value is back.' : $r['error'], $r['ok'] ? 'ok' : 'bad');
    } elseif ($a === 'backup_now' && $isAdmin) {
        @set_time_limit(120);
        $r = reader_backup_make($u);
        flash($r['ok'] ? 'Backup made: ' . $r['programs'] . ' programmes and ' . $r['links'] . ' links.' : $r['error'], $r['ok'] ? 'ok' : 'bad');
        $ret = $back(['view' => 'runs']);
    } elseif ($a === 'review_all') {
        $ok = 0;
        foreach (q("SELECT id FROM ur_changes WHERE program_id = ? AND status = 'PENDING' ORDER BY id DESC", [(int)post('pid')])->fetchAll() as $c) $ok += (int)reader_review_change($u, (int)$c['id'], post('decision') === 'approve')['ok'];
        flash($ok . ' change' . ($ok === 1 ? '' : 's') . (post('decision') === 'approve' ? ' approved and saved.' : ' rejected.'));
    } elseif ($a === 'save_program') {
        $r = reader_save_program($u, (int)post('pid') ?: null, $_POST);
        if ($r['ok']) { flash('Programme saved.'); $ret = $back(['view' => 'program', 'id' => $r['id']]); } else flash($r['error'], 'bad');
    } elseif ($a === 'delete_program') {
        $uni = (int)q('SELECT university_id FROM ur_programs WHERE id = ?', [(int)post('pid')])->fetchColumn();
        $r = reader_delete_program($u, (int)post('pid'));
        if ($r['ok']) { flash('Programme deleted.'); $ret = $back(['view' => 'uni', 'id' => $uni]); } else flash($r['error'], 'bad');
    } elseif ($a === 'save_university') {
        $r = reader_save_university($u, (int)post('uid') ?: null, $_POST);
        if ($r['ok']) { flash('University saved.'); $ret = $back(['view' => 'uni', 'id' => $r['id']]); } else flash($r['error'], 'bad');
    } elseif ($a === 'save_schedule' && $isAdmin) {
        $s = reader_schedule();
        $s['enabled'] = post('enabled') === '1';
        $s['frequency'] = post('frequency') === 'daily' ? 'daily' : 'weekly';
        $s['at'] = preg_match('/^\d{2}:\d{2}$/', (string)post('at')) ? (string)post('at') : '02:00';
        $s['dow'] = max(0, min(6, (int)post('dow')));
        $s['countries'] = array_values(array_intersect((array)($_POST['countries'] ?? []), array_keys(reader_countries())));
        reader_save_schedule($s);
        set_setting('reader_auto_apply', post('auto_apply') === '1' ? '1' : '0');
        flash($s['enabled'] ? 'Automatic reading is on.' : 'Automatic reading is off.');
        $ret = $back(['view' => 'runs']);
    }
    redirect($ret);
}

// ------------------------------------------------------------------ backup download (Admin)
if ($isAdmin && (int)get('backup')) {
    $b = q('SELECT * FROM ur_backups WHERE id = ?', [(int)get('backup')])->fetch();
    $file = $b ? reader_backup_dir() . '/' . basename((string)$b['file']) : '';
    if ($b && is_file($file)) {
        log_action('Admissions Reader: downloaded backup ' . $b['file']);
        header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
        header('Content-Disposition: attachment; filename="' . basename((string)$b['file']) . '"');
        header('Content-Length: ' . filesize($file));
        readfile($file); exit;
    }
    flash('That backup file is no longer on the server.', 'bad'); redirect($back(['view' => 'runs']));
}

// ------------------------------------------------------------------ filters + Excel
$view = (string)(get('view') ?: 'programs');
$f = ['country' => strtoupper((string)get('country')), 'degree' => (string)get('degree'), 'status' => (string)get('status'), 'q' => trim((string)get('q')),
      'field' => (string)get('field'), 'english' => (string)get('english'), 'broken' => get('broken') === '1', 'uni' => (int)get('uni'), 'sort' => (string)get('sort')];
if ($f['country'] !== '' && !isset($countries[$f['country']])) $f['country'] = '';
$qs = fn(array $over = []) => url($self . '?' . http_build_query(array_filter(array_merge($_GET, $over), fn($v) => $v !== null && $v !== '' && $v !== false)));

if ($view === 'programs' && get('export') === 'xlsx') {
    require_once APP . '/xlsx_styled.php';
    $rows = reader_search($u, $f, 5000);
    $out = [];
    foreach ($rows as $r) $out[] = [$r['country'], $r['university'], $r['city'], $r['name'], $r['degree_level'] === 'BACHELOR' ? "Bachelor's" : "Master's", $r['field'], $r['language'],
        $r['status'] ?: 'Not known', $r['application_opening_date'], $r['deadline'], $r['apply_fee'], $r['cgpa_required'], $r['english_required'], $r['apply_link'], $r['requirements_text'], $r['notes'],
        $r['last_read_at'] ? substr($r['last_read_at'], 0, 16) : ''];
    $title = 'Admissions Reader — ' . ($f['country'] ? $countries[$f['country']] : 'all your countries');
    log_action('Admissions Reader: downloaded Excel (' . count($rows) . ' programmes)');
    if (xlsx_styled_download('admissions-reader-' . strtolower($f['country'] ?: 'all') . '-' . date('Y-m-d') . '.xlsx', [[
        'name' => 'Programmes', 'title' => $title, 'subtitle' => 'ScholarshipHive Edutancy · ' . count($rows) . ' programmes · exported ' . date('j M Y, H:i') . ' by ' . $u['name'],
        'groups' => [['University', 3], ['Programme', 4], ['Admission criteria', 6], ['Links & notes', 4]],
        'headers' => ['Country', 'University', 'City', 'Programme', 'Level', 'Field', 'Language', 'Status', 'Applications open', 'Deadline', 'Application fee', 'CGPA required', 'English', 'Apply link', 'Requirements', 'Notes', 'Last read'],
        'rows' => $out, 'freeze_cols' => 4, 'wrap' => [3, 14, 15], 'text_cols' => array_fill(0, 17, true)]])) exit;
    flash('Excel could not be created on this server.', 'bad');
}

$pendingTotal = (function () use ($u) { [$w, $p] = reader_scope($u, 'country_code', 'manage'); return (int)q("SELECT COUNT(*) FROM ur_changes WHERE status = 'PENDING' AND $w", $p)->fetchColumn(); })();
$statusPill = function (?string $s): string {
    $s = strtoupper((string)$s);
    return $s === 'OPEN' ? '<span class="pill sm ok">Open</span>' : ($s === 'CLOSE' ? '<span class="pill sm bad">Closed</span>' : '<span class="pill sm">Not known</span>');
};
$levelLbl = fn(string $l) => $l === 'BACHELOR' ? "Bachelor's" : "Master's";
$linkDot = fn($alive) => $alive === null ? '' : ((int)$alive === 1 ? '<span title="Link opens" style="color:var(--ok)">●</span>' : '<span title="Link is broken" style="color:var(--bad, #d14343)">●</span>');
$extUrl = fn(?string $url) => $url && preg_match('#^https?://#i', $url) ? $url : '';
/** One history line: when · what · before → after · how · result (+ Undo). */
$histRow = function (array $c, bool $withProgram) use ($u, $self, $extUrl): string {
    $val = fn($v) => $v !== null && $v !== '' ? h(mb_strimwidth((string)$v, 0, 160, '…')) : '<i class="muted">empty</i>';
    $isLink = $c['field'] === 'apply_link' || $c['field'] === 'link';
    $fmt = fn($v) => $isLink && ($x = $extUrl((string)$v)) ? '<a href="' . h($x) . '" target="_blank" rel="noopener noreferrer">' . h(mb_strimwidth($x, 0, 70, '…')) . '</a>' : $val($v);
    $how = $c['kind'] === 'MANUAL' ? 'By hand · ' . h((string)($c['by_name'] ?? '')) : 'Reader' . ($c['note'] ? ' · ' . h((string)$c['note']) : '');
    $tone = match ($c['status']) { 'APPLIED', 'APPROVED', 'SAVED' => 'ok', 'PENDING' => 'acc', 'UNDONE', 'REJECTED', 'SUPERSEDED' => '', default => '' };
    $kindTone = in_array($c['kind'], ['LINK_DOWN', 'LINK_NEEDED'], true) ? 'bad' : ($c['kind'] === 'LINK_RESTORED' || $c['kind'] === 'LINK_FOUND' ? 'ok' : $tone);
    $res = '<span class="pill sm ' . $kindTone . '">' . h(in_array($c['kind'], ['LINK_DOWN', 'LINK_RESTORED', 'LINK_NEEDED'], true) ? 'Link check' : reader_status_label($c['status'])) . '</span>';
    if (in_array($c['status'], ['UNDONE', 'REJECTED'], true) && !empty($c['by_name'])) $res .= ' <small class="muted">' . h($c['by_name']) . '</small>';
    $undo = '';
    if (in_array($c['status'], ['APPLIED', 'APPROVED', 'SAVED'], true) && (isset(UR_CRITERIA[$c['field']]) || $c['field'] === 'apply_link') && reader_can_manage($u, $c['country_code'])) {
        $undo = '<form method="post" style="display:inline" onsubmit="return confirm(\'Put back the old value?\')">' . csrf_field() . '<input type="hidden" name="action" value="undo"><input type="hidden" name="cid" value="' . (int)$c['id'] . '"><input type="hidden" name="return" value="' . h($self . '?' . http_build_query($_GET)) . '"><button class="btn sm ghost" type="submit">↶ Undo</button></form>';
    }
    $prog = $withProgram ? '<td><a href="' . h(url($self . '?view=program&id=' . (int)$c['program_id'])) . '"><b>' . h((string)$c['program']) . '</b></a><small style="display:block">' . h((string)$c['university']) . ' · ' . h((string)$c['country']) . '</small></td>' : '';
    $src = ($x = $extUrl((string)$c['source_url'])) && !$isLink ? ' <a class="small" href="' . h($x) . '" target="_blank" rel="noopener noreferrer" title="Page the reader used">page ↗</a>' : '';
    return '<tr><td>' . h(substr((string)$c['detected_at'], 0, 10)) . '<small style="display:block" class="muted">' . h(substr((string)$c['detected_at'], 11, 5)) . '</small></td>' . $prog . '<td><b>' . h(reader_field_label($c['field'], $c['kind'])) . '</b></td>'
        . '<td class="old">' . $fmt($c['old_value']) . '</td><td class="new">' . $fmt($c['new_value']) . $src . '</td><td>' . $res . ' ' . $undo . '<small style="display:block; margin-top:3px" class="muted">' . $how . '</small></td></tr>';
};

page_start('Admissions Reader', $u, PORTALS[$u['role']]['label']);
?>
<style>
  .ur-tabs { display:flex; gap:6px; flex-wrap:wrap; margin: 0 0 16px; }
  .ur-cards { display:grid; grid-template-columns: repeat(auto-fill, minmax(220px, 1fr)); gap:12px; margin-bottom: 16px; }
  .ur-card { display:block; border:1px solid var(--line); border-radius:16px; padding:14px 16px; background:var(--surface); color:inherit; text-decoration:none; transition: border-color .15s, transform .15s; }
  .ur-card:hover, .ur-card.on { border-color: var(--accent); transform: translateY(-1px); }
  .ur-card h3 { margin:0 0 6px; font-size:16px; }
  .ur-card .n { display:flex; gap:12px; flex-wrap:wrap; font-size:12.5px; color:var(--muted); }
  .ur-card .n b { color: var(--fg); }
  .ur-tbl td { vertical-align: top; font-size: 13px; }
  .ur-tbl .ur-prog b { display:block; }
  .ur-tbl small { color: var(--muted); }
  .ur-crit { display:grid; grid-template-columns: repeat(auto-fill, minmax(200px, 1fr)); gap:10px; }
  .ur-crit > div { border:1px solid var(--line); border-radius:12px; padding:10px 12px; background: var(--bg); }
  .ur-crit .l { font-size:11.5px; text-transform: uppercase; letter-spacing:.04em; color: var(--muted); font-weight:700; }
  .ur-change { border:1px solid var(--line); border-radius:14px; padding:12px 14px; margin-bottom:10px; background: var(--surface); }
  .ur-diff { display:grid; grid-template-columns: 150px 1fr 1fr auto; gap:8px 12px; align-items:start; font-size:13px; padding:8px 0; border-top:1px dashed var(--line); }
  .ur-diff .old { color: var(--muted); text-decoration: line-through; }
  .ur-diff .new { font-weight: 600; }
  @media (max-width: 760px) { .ur-diff { grid-template-columns: 1fr; } .ur-diff-h { display: none; } }
  .ur-unipick { display: grid; grid-template-columns: repeat(auto-fill, minmax(280px, 1fr)); gap: 6px 14px; max-height: 340px; overflow: auto; padding: 10px; border: 1px solid var(--line); border-radius: 12px; }
  .ur-unipick label { display: flex; gap: 8px; align-items: flex-start; font-size: 13px; }
  .ur-unipick label small { display: block; }
  .ur-diff-h span { font-size: 11px; font-weight: 700; letter-spacing: .04em; text-transform: uppercase; color: var(--muted); }
  .ur-hist td { white-space: normal; overflow-wrap: anywhere; }
  .ur-hist td.old { color: var(--muted); text-decoration: line-through; text-decoration-color: rgba(127,127,127,.5); min-width: 140px; max-width: 240px; }
  .ur-hist td.new { font-weight: 600; min-width: 160px; max-width: 280px; }
  .ur-hist td:first-child { white-space: nowrap; width: 96px; }
  .ur-hist td:last-child { min-width: 170px; }
</style>

<section class="page-head">
  <div>
    <div class="eyebrow">Universities · programmes · admission criteria</div>
    <h1>Admissions Reader</h1>
    <p class="muted">Requirements for <?= h(implode(', ', $countries)) ?>: status, opening dates, deadlines, fees, CGPA and English. The reader checks each programme's page, keeps the details up to date and records every change in the history.</p>
  </div>
</section>

<nav class="ur-tabs">
  <?php foreach (['programs' => 'Programmes', 'unis' => 'Universities'] + ($canEditAny ? ['review' => 'Review changes' . ($pendingTotal ? ' (' . $pendingTotal . ')' : ''), 'changes' => 'History', 'runs' => 'Reader'] : []) as $k => $lbl): ?>
    <a class="btn sm <?= $view === $k || ($k === 'unis' && $view === 'uni') || ($k === 'programs' && $view === 'program') ? 'primary' : 'ghost' ?>" href="<?= h(url($self . '?view=' . $k)) ?>"><?= h($lbl) ?></a>
  <?php endforeach; ?>
  <?php if ($canEditAny): ?><a class="btn sm" style="margin-left:auto" href="<?= h(url($self . '?view=unis&add=1#add-uni')) ?>">＋ Add university</a><?php endif; ?>
</nav>

<?php if ($view === 'programs'):
    $stats = reader_country_stats($u);
    $page = max(1, (int)get('page')); $per = 40;
    $total = reader_search($u, $f, 0, 0, true);
    $rows = reader_search($u, $f, $per, ($page - 1) * $per);
    $pages = max(1, (int)ceil($total / $per));
    [$sw, $sp] = reader_scope($u, 'country_code');
    $fields = array_column(q("SELECT DISTINCT field FROM ur_programs WHERE $sw AND field IS NOT NULL AND field != '' " . ($f['country'] ? 'AND country_code = ?' : '') . ' ORDER BY field', array_merge($sp, $f['country'] ? [$f['country']] : []))->fetchAll(), 'field'); ?>
  <div class="ur-cards">
    <?php foreach ($stats as $c): ?>
      <a class="ur-card <?= $f['country'] === $c['code'] ? 'on' : '' ?>" href="<?= h($qs(['country' => $f['country'] === $c['code'] ? null : $c['code'], 'page' => null, 'field' => null])) ?>">
        <h3><?= h($c['name']) ?></h3>
        <div class="n"><span><b><?= (int)$c['universities'] ?></b> universities</span><span><b><?= (int)$c['masters'] ?></b> Master's</span><span><b><?= (int)$c['bachelors'] ?></b> Bachelor's</span></div>
        <div class="n" style="margin-top:6px"><span style="color:var(--ok)"><b><?= (int)$c['open'] ?></b> open</span><span><b><?= (int)$c['closed'] ?></b> closed</span>
          <?php if ($c['broken']): ?><span style="color:#d14343"><b><?= (int)$c['broken'] ?></b> broken links</span><?php endif; ?>
          <?php if ($c['updated_week']): ?><span style="color:var(--accent)"><b><?= (int)$c['updated_week'] ?></b> updated this week</span><?php endif; ?>
          <?php if ($c['pending'] && reader_can_manage($u, $c['code'])): ?><span><b><?= (int)$c['pending'] ?></b> to review</span><?php endif; ?></div>
      </a>
    <?php endforeach; ?>
  </div>

  <section class="panel">
    <form method="get" class="toolbar" style="gap:.5rem; flex-wrap:wrap; align-items:center; margin-bottom:1rem">
      <input type="hidden" name="view" value="programs">
      <input type="search" name="q" value="<?= h($f['q']) ?>" placeholder="Search programme, university, city, field…" style="min-width:240px; flex:1">
      <select name="country"><option value="">All countries</option><?php foreach ($countries as $code => $name): ?><option value="<?= h($code) ?>" <?= $f['country'] === $code ? 'selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?></select>
      <select name="degree"><option value="">Master's &amp; Bachelor's</option><option value="MASTER" <?= $f['degree'] === 'MASTER' ? 'selected' : '' ?>>Master's</option><option value="BACHELOR" <?= $f['degree'] === 'BACHELOR' ? 'selected' : '' ?>>Bachelor's</option></select>
      <select name="status"><option value="">Any status</option><option value="OPEN" <?= $f['status'] === 'OPEN' ? 'selected' : '' ?>>Open</option><option value="CLOSE" <?= $f['status'] === 'CLOSE' ? 'selected' : '' ?>>Closed</option><option value="UNKNOWN" <?= $f['status'] === 'UNKNOWN' ? 'selected' : '' ?>>Not known</option></select>
      <?php if ($fields): ?><select name="field"><option value="">Any field</option><?php foreach ($fields as $fl): ?><option <?= $f['field'] === $fl ? 'selected' : '' ?>><?= h($fl) ?></option><?php endforeach; ?></select><?php endif; ?>
      <select name="english"><option value="">Any English</option><option value="without" <?= $f['english'] === 'without' ? 'selected' : '' ?>>Without IELTS / MOI</option></select>
      <select name="sort"><option value="">Open first</option><option value="deadline" <?= $f['sort'] === 'deadline' ? 'selected' : '' ?>>Nearest deadline</option><option value="name" <?= $f['sort'] === 'name' ? 'selected' : '' ?>>Programme A–Z</option></select>
      <label class="check small"><input type="checkbox" name="broken" value="1" <?= $f['broken'] ? 'checked' : '' ?>> Broken links</label>
      <button class="btn sm primary" type="submit">Filter</button>
      <?php if (array_filter($f)): ?><a class="btn sm ghost" href="<?= h(url($self)) ?>">Clear</a><?php endif; ?>
      <a class="btn sm" href="<?= h($qs(['export' => 'xlsx', 'page' => null])) ?>">⬇ Excel</a>
    </form>
    <p class="small muted" style="margin:-4px 0 10px"><?= number_format($total) ?> programme<?= $total === 1 ? '' : 's' ?></p>
    <div class="tbl"><table class="ur-tbl">
      <thead><tr><th>Programme</th><th>University</th><th>Status</th><th>Opens</th><th>Deadline</th><th>Fee</th><th>CGPA</th><th>English</th><th>Apply</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="ur-prog"><a href="<?= h(url($self . '?view=program&id=' . (int)$r['id'])) ?>"><b><?= h($r['name']) ?></b></a><small><?= h($levelLbl($r['degree_level'])) ?><?= $r['field'] ? ' · ' . h($r['field']) : '' ?><?= $r['language'] ? ' · ' . h($r['language']) : '' ?></small>
            <?php if ((int)$r['pending'] && reader_can_manage($u, $r['country_code'])): ?><a class="pill sm acc" href="<?= h(url($self . '?view=changes&program=' . (int)$r['id'])) ?>"><?= (int)$r['pending'] ?> to review</a><?php endif; ?></td>
          <td><a href="<?= h(url($self . '?view=uni&id=' . (int)$r['university_id'])) ?>"><?= h($r['university']) ?></a><small style="display:block"><?= h(trim(($r['city'] ?? '') . ' · ' . $r['country'], ' ·')) ?></small></td>
          <td><?= $statusPill($r['status']) ?></td>
          <td><?= h((string)$r['application_opening_date']) ?></td>
          <td><?= h((string)$r['deadline']) ?></td>
          <td><?= h((string)$r['apply_fee']) ?></td>
          <td><?= h(mb_strimwidth((string)$r['cgpa_required'], 0, 60, '…')) ?></td>
          <td><?= h(mb_strimwidth((string)$r['english_required'], 0, 60, '…')) ?></td>
          <td style="white-space:nowrap"><?php if ($x = $extUrl($r['apply_link'])): ?><a href="<?= h($x) ?>" target="_blank" rel="noopener noreferrer">Open ↗</a> <?= $linkDot($r['link_alive']) ?><?php endif; ?></td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="9" class="muted">No programmes match these filters.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
    <?php if ($pages > 1): ?>
    <nav class="pager">
      <?php if ($page > 1): ?><a class="btn sm" href="<?= h($qs(['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
      <span class="num">Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page < $pages): ?><a class="btn sm" href="<?= h($qs(['page' => $page + 1])) ?>">Next</a><?php endif; ?>
    </nav>
    <?php endif; ?>
  </section>

<?php elseif ($view === 'unis'):
    [$w, $p] = reader_scope($u, 'u.country_code');
    $uq = trim((string)get('q'));
    if ($uq !== '') { $w .= ' AND (LOWER(u.name) LIKE ? OR LOWER(COALESCE(u.city,\'\')) LIKE ?)'; $p[] = '%' . mb_strtolower($uq) . '%'; $p[] = '%' . mb_strtolower($uq) . '%'; }
    if ($f['country']) { $w .= ' AND u.country_code = ?'; $p[] = $f['country']; }
    $unis = q("SELECT u.*, c.name AS country, (SELECT COUNT(*) FROM ur_programs x WHERE x.university_id = u.id) AS programs,
                      (SELECT COUNT(*) FROM ur_programs x WHERE x.university_id = u.id AND x.status = 'OPEN') AS open
               FROM ur_universities u LEFT JOIN ur_countries c ON c.code = u.country_code WHERE $w ORDER BY c.name, u.name COLLATE NOCASE", $p)->fetchAll(); ?>
  <section class="panel">
    <form method="get" class="toolbar" style="gap:.5rem; flex-wrap:wrap; margin-bottom:1rem">
      <input type="hidden" name="view" value="unis">
      <input type="search" name="q" value="<?= h($uq) ?>" placeholder="Search university or city…" style="min-width:240px">
      <select name="country"><option value="">All countries</option><?php foreach ($countries as $code => $name): ?><option value="<?= h($code) ?>" <?= $f['country'] === $code ? 'selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?></select>
      <button class="btn sm primary" type="submit">Filter</button>
    </form>
    <div class="tbl"><table class="ur-tbl">
      <thead><tr><th>University</th><th>Country</th><th>City</th><th>Type</th><th>Programmes</th><th>Open</th><th>Website</th></tr></thead>
      <tbody><?php foreach ($unis as $r): ?>
        <tr><td><a href="<?= h(url($self . '?view=uni&id=' . (int)$r['id'])) ?>"><b><?= h($r['name']) ?></b></a></td><td><?= h((string)$r['country']) ?></td><td><?= h((string)$r['city']) ?></td><td><?= h((string)$r['type']) ?></td>
          <td><?= (int)$r['programs'] ?></td><td><?= (int)$r['open'] ?></td><td><?php if ($x = $extUrl($r['website'])): ?><a href="<?= h($x) ?>" target="_blank" rel="noopener noreferrer">Website ↗</a><?php endif; ?></td></tr>
      <?php endforeach; ?><?php if (!$unis): ?><tr><td colspan="7" class="muted">No universities found.</td></tr><?php endif; ?></tbody>
    </table></div>
  </section>
  <?php if ($canEditAny): ?>
  <section class="panel" id="add-uni">
    <details <?= get('add') ? 'open' : '' ?>><summary><b>＋ Add a university</b> <span class="muted small">— then open it to add its programmes and their apply links</span></summary>
      <form method="post" class="fields" style="margin-top:10px">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_university">
        <label class="f"><span>Country</span><select name="country_code" required><?php foreach (reader_access($u)['manage'] as $code): ?><option value="<?= h($code) ?>"><?= h($countries[$code] ?? $code) ?></option><?php endforeach; ?></select></label>
        <label class="f"><span>Name</span><input name="name" required maxlength="500"></label>
        <label class="f"><span>City</span><input name="city" maxlength="200"></label>
        <label class="f"><span>Type</span><input name="type" maxlength="100" placeholder="Public / Private"></label>
        <label class="f"><span>Website</span><input name="website" type="url" placeholder="https://"></label>
        <label class="f"><span>Contact</span><input name="contact" maxlength="500"></label>
        <div class="f"><span>&nbsp;</span><button class="btn primary" type="submit">Add university</button></div>
      </form>
    </details>
  </section>
  <?php endif; ?>

<?php elseif ($view === 'uni'):
    $uni = q('SELECT u.*, c.name AS country FROM ur_universities u LEFT JOIN ur_countries c ON c.code = u.country_code WHERE u.id = ?', [(int)get('id')])->fetch();
    if (!$uni || !reader_can_view($u, $uni['country_code'])): ?>
  <section class="panel"><p>University not found.</p></section>
<?php else:
    $canEdit = reader_can_manage($u, $uni['country_code']);
    $progs = reader_search($u, ['uni' => (int)$uni['id'], 'sort' => 'name'], 1000);
    $links = q("SELECT * FROM ur_links WHERE university_id = ? AND program_id IS NULL ORDER BY link_type, id", [(int)$uni['id']])->fetchAll(); ?>
  <section class="panel">
    <div class="panel-h"><div><div class="eyebrow"><?= h((string)$uni['country']) ?><?= $uni['city'] ? ' · ' . h($uni['city']) : '' ?><?= $uni['type'] ? ' · ' . h($uni['type']) : '' ?></div><h2><?= h($uni['name']) ?></h2>
      <p class="small"><?php if ($x = $extUrl($uni['website'])): ?><a href="<?= h($x) ?>" target="_blank" rel="noopener noreferrer">Website ↗</a><?php endif; ?><?= $uni['contact'] ? ' · ' . h($uni['contact']) : '' ?></p></div>
      <?php if ($canEdit): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="read_uni"><input type="hidden" name="uni" value="<?= (int)$uni['id'] ?>"><button class="btn sm primary" type="submit">↻ Read this university now</button></form><?php endif; ?>
    </div>
    <?php foreach (['MASTER' => "Master's", 'BACHELOR' => "Bachelor's"] as $lvl => $lbl): $list = array_values(array_filter($progs, fn($r) => $r['degree_level'] === $lvl)); if (!$list) continue; ?>
      <h3 style="margin:16px 0 8px"><?= $lbl ?> · <?= count($list) ?></h3>
      <div class="tbl"><table class="ur-tbl"><thead><tr><th>Programme</th><th>Status</th><th>Opens</th><th>Deadline</th><th>Fee</th><th>CGPA</th><th>English</th><th>Apply</th></tr></thead><tbody>
      <?php foreach ($list as $r): ?>
        <tr><td class="ur-prog"><a href="<?= h(url($self . '?view=program&id=' . (int)$r['id'])) ?>"><b><?= h($r['name']) ?></b></a><small><?= h(trim(($r['field'] ?? '') . ' · ' . ($r['language'] ?? ''), ' ·')) ?></small></td>
          <td><?= $statusPill($r['status']) ?></td><td><?= h((string)$r['application_opening_date']) ?></td><td><?= h((string)$r['deadline']) ?></td><td><?= h((string)$r['apply_fee']) ?></td>
          <td><?= h(mb_strimwidth((string)$r['cgpa_required'], 0, 60, '…')) ?></td><td><?= h(mb_strimwidth((string)$r['english_required'], 0, 60, '…')) ?></td>
          <td style="white-space:nowrap"><?php if ($x = $extUrl($r['apply_link'])): ?><a href="<?= h($x) ?>" target="_blank" rel="noopener noreferrer">Open ↗</a> <?= $linkDot($r['link_alive']) ?><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
    <?php endforeach; ?>
    <?php if (!$progs): ?><p class="muted">No programmes yet.</p><?php endif; ?>
    <?php if ($links): ?><h3 style="margin:16px 0 8px">Other links</h3><ul><?php foreach ($links as $l): if (!($x = $extUrl($l['url']))) continue; ?><li><a href="<?= h($x) ?>" target="_blank" rel="noopener noreferrer"><?= h($l['label'] ?: $l['url']) ?></a> <?= $linkDot($l['is_alive']) ?> <small class="muted"><?= h($l['link_type']) ?></small></li><?php endforeach; ?></ul><?php endif; ?>
  </section>
  <?php if ($canEdit): ?>
  <section class="panel">
    <details><summary><b>＋ Add a programme</b></summary><?php $pr = ['university_id' => $uni['id']]; $isNew = true; include __DIR__ . '/_reader_program_form.php'; ?></details>
    <details style="margin-top:10px"><summary><b>✎ Edit university</b></summary>
      <form method="post" class="fields" style="margin-top:10px">
        <?= csrf_field() ?><input type="hidden" name="action" value="save_university"><input type="hidden" name="uid" value="<?= (int)$uni['id'] ?>">
        <label class="f"><span>Name</span><input name="name" value="<?= h($uni['name']) ?>" required></label>
        <label class="f"><span>City</span><input name="city" value="<?= h((string)$uni['city']) ?>"></label>
        <label class="f"><span>Type</span><input name="type" value="<?= h((string)$uni['type']) ?>"></label>
        <label class="f"><span>Website</span><input name="website" value="<?= h((string)$uni['website']) ?>"></label>
        <label class="f"><span>Contact</span><input name="contact" value="<?= h((string)$uni['contact']) ?>"></label>
        <div class="f"><span>&nbsp;</span><button class="btn primary" type="submit">Save</button></div>
      </form>
    </details>
  </section>
  <?php endif; ?>
<?php endif; ?>

<?php elseif ($view === 'program'):
    $pr = q('SELECT p.*, u.name AS university, u.city, c.name AS country FROM ur_programs p JOIN ur_universities u ON u.id = p.university_id LEFT JOIN ur_countries c ON c.code = p.country_code WHERE p.id = ?', [(int)get('id')])->fetch();
    if (!$pr || !reader_can_view($u, $pr['country_code'])): ?>
  <section class="panel"><p>Programme not found.</p></section>
<?php else:
    $canEdit = reader_can_manage($u, $pr['country_code']);
    $links = q('SELECT * FROM ur_links WHERE program_id = ? ORDER BY id', [(int)$pr['id']])->fetchAll();
    $hist = q("SELECT ch.*, us.name AS by_name FROM ur_changes ch LEFT JOIN users us ON us.id = ch.reviewed_by WHERE ch.program_id = ? ORDER BY ch.id DESC LIMIT 60", [(int)$pr['id']])->fetchAll(); ?>
  <section class="panel">
    <div class="panel-h"><div><div class="eyebrow"><a href="<?= h(url($self . '?view=uni&id=' . (int)$pr['university_id'])) ?>"><?= h($pr['university']) ?></a> · <?= h((string)$pr['country']) ?><?= $pr['city'] ? ' · ' . h($pr['city']) : '' ?></div>
      <h2><?= h($pr['name']) ?></h2><p class="small muted"><?= h($levelLbl($pr['degree_level'])) ?><?= $pr['field'] ? ' · ' . h($pr['field']) : '' ?><?= $pr['language'] ? ' · ' . h($pr['language']) : '' ?> · Last read: <?= $pr['last_read_at'] ? h(substr($pr['last_read_at'], 0, 16)) : 'never' ?></p></div>
      <div class="row-actions">
        <?php if ($x = $extUrl($pr['apply_link'])): ?><a class="btn sm" href="<?= h($x) ?>" target="_blank" rel="noopener noreferrer">Apply page ↗</a><?php endif; ?>
        <?php if ($canEdit): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="read_program"><input type="hidden" name="pid" value="<?= (int)$pr['id'] ?>"><input type="hidden" name="return" value="<?= h($self . '?view=program&id=' . (int)$pr['id']) ?>"><button class="btn sm primary" type="submit" data-busy-label="Reading…">↻ Read now</button></form><?php endif; ?>
      </div>
    </div>
    <div class="ur-crit">
      <div><div class="l">Status</div><?= $statusPill($pr['status']) ?></div>
      <?php foreach (['application_opening_date' => 'Applications open', 'deadline' => 'Deadline', 'apply_fee' => 'Application fee', 'cgpa_required' => 'CGPA required', 'english_required' => 'English', 'portal_name' => 'Portal'] as $k => $lbl): ?>
        <div><div class="l"><?= $lbl ?></div><?= $pr[$k] !== null && $pr[$k] !== '' ? h((string)$pr[$k]) : '<span class="muted">—</span>' ?></div>
      <?php endforeach; ?>
    </div>
    <?php if ($pr['requirements_text']): ?><h3 style="margin:16px 0 6px">Requirements</h3><p style="white-space:pre-wrap"><?= h($pr['requirements_text']) ?></p><?php endif; ?>
    <?php if ($pr['notes']): ?><h3 style="margin:16px 0 6px">Notes</h3><p style="white-space:pre-wrap"><?= h($pr['notes']) ?></p><?php endif; ?>
    <?php if ($links): ?><h3 style="margin:16px 0 6px">Links</h3><ul><?php foreach ($links as $l): if (!($x = $extUrl($l['url']))) continue; ?><li><?= $linkDot($l['is_alive']) ?> <a href="<?= h($x) ?>" target="_blank" rel="noopener noreferrer"><?= h($l['label'] ?: $l['url']) ?></a> <small class="muted"><?= h($l['link_type']) ?><?= $l['last_checked_at'] ? ' · checked ' . h(substr($l['last_checked_at'], 0, 16)) : '' ?><?= $l['http_status'] ? ' · HTTP ' . (int)$l['http_status'] : '' ?></small></li><?php endforeach; ?></ul><?php endif; ?>
  </section>
  <?php if ($hist): ?>
  <section class="panel"><div class="panel-h"><div><h2>History</h2><p>Every change to this programme: what it was before, what it became, and whether the reader or a person changed it.</p></div></div>
    <div class="tbl"><table class="ur-tbl ur-hist"><thead><tr><th>When</th><th>What</th><th>Before</th><th>After</th><th>Result</th></tr></thead><tbody>
    <?php foreach ($hist as $c) echo $histRow($c, false); ?>
    </tbody></table></div></section>
  <?php endif; ?>
  <?php if ($canEdit): ?>
  <section class="panel"><details><summary><b>✎ Edit this programme</b></summary><?php $isNew = false; include __DIR__ . '/_reader_program_form.php'; ?>
    <form method="post" onsubmit="return confirm('Delete this programme from the reader?');" style="margin-top:10px"><?= csrf_field() ?><input type="hidden" name="action" value="delete_program"><input type="hidden" name="pid" value="<?= (int)$pr['id'] ?>"><button class="btn sm danger-ghost" type="submit">🗑 Delete programme</button></form>
  </details></section>
  <?php endif; ?>
<?php endif; ?>

<?php elseif ($view === 'changes' && $canEditAny): ?>
  <?php
    // ---- history of everything the reader (or a person) changed
    [$hw, $hp] = reader_scope($u, 'ch.country_code', 'manage');
    if ($f['country']) { $hw .= ' AND ch.country_code = ?'; $hp[] = $f['country']; }
    if ((int)get('program')) { $hw .= ' AND ch.program_id = ?'; $hp[] = (int)get('program'); }
    $kindF = (string)get('kind');
    if ($kindF === 'criteria') $hw .= " AND ch.kind = 'CRITERIA'";
    elseif ($kindF === 'links') $hw .= " AND ch.kind IN ('LINK_DOWN','LINK_RESTORED','LINK_FOUND','LINK_NEEDED')";
    elseif ($kindF === 'manual') $hw .= " AND ch.kind = 'MANUAL'";
    $hw .= " AND ch.status != 'PENDING'";
    $hpage = max(1, (int)get('page')); $hper = 50;
    $htotal = (int)q("SELECT COUNT(*) FROM ur_changes ch WHERE $hw", $hp)->fetchColumn();
    $hrows = q("SELECT ch.*, pr.name AS program, un.name AS university, co.name AS country, us.name AS by_name
               FROM ur_changes ch JOIN ur_programs pr ON pr.id = ch.program_id JOIN ur_universities un ON un.id = pr.university_id
               LEFT JOIN ur_countries co ON co.code = ch.country_code LEFT JOIN users us ON us.id = ch.reviewed_by
               WHERE $hw ORDER BY ch.id DESC LIMIT $hper OFFSET " . (($hpage - 1) * $hper), $hp)->fetchAll(); ?>
  <section class="panel">
    <div class="panel-h"><div><h2>History</h2><p>Everything the reader changed — and every edit by hand — with what it was before and what it is now. <?= reader_auto_apply() ? 'The reader saves changes automatically; use ↶ Undo to put an old value back.' : 'New changes wait for approval under <a href="' . h(url($self . '?view=review')) . '">Review changes</a>; what you approve shows here.' ?></p></div></div>
    <form method="get" class="toolbar" style="gap:.5rem; margin-bottom:12px"><input type="hidden" name="view" value="changes">
      <select name="country" onchange="this.form.submit()"><option value="">All countries</option><?php foreach (reader_access($u)['manage'] as $code): ?><option value="<?= h($code) ?>" <?= $f['country'] === $code ? 'selected' : '' ?>><?= h($countries[$code] ?? $code) ?></option><?php endforeach; ?></select>
      <select name="kind" onchange="this.form.submit()"><option value="">Everything</option><option value="criteria" <?= $kindF === 'criteria' ? 'selected' : '' ?>>Admission details</option><option value="links" <?= $kindF === 'links' ? 'selected' : '' ?>>Links</option><option value="manual" <?= $kindF === 'manual' ? 'selected' : '' ?>>Edits by hand</option></select>
      <?php if ((int)get('program')): ?><a class="btn sm ghost" href="<?= h(url($self . '?view=changes')) ?>">Show all programmes</a><?php endif; ?>
      <span class="small muted"><?= number_format($htotal) ?> change<?= $htotal === 1 ? '' : 's' ?></span>
    </form>
    <div class="tbl"><table class="ur-tbl ur-hist"><thead><tr><th>When</th><th>Programme</th><th>What</th><th>Before</th><th>After</th><th>Result</th></tr></thead><tbody>
      <?php foreach ($hrows as $c) echo $histRow($c, true); ?>
      <?php if (!$hrows): ?><tr><td colspan="6" class="muted">No changes yet. Run the reader from the Reader tab, or open a programme and press “Read now”.</td></tr><?php endif; ?>
    </tbody></table></div>
    <?php $hpages = max(1, (int)ceil($htotal / $hper)); if ($hpages > 1): ?>
    <nav class="pager"><?php if ($hpage > 1): ?><a class="btn sm" href="<?= h($qs(['page' => $hpage - 1])) ?>">Previous</a><?php endif; ?><span class="num">Page <?= $hpage ?> of <?= $hpages ?></span><?php if ($hpage < $hpages): ?><a class="btn sm" href="<?= h($qs(['page' => $hpage + 1])) ?>">Next</a><?php endif; ?></nav>
    <?php endif; ?>
  </section>

<?php elseif ($view === 'review' && $canEditAny):
    [$w, $p] = reader_scope($u, 'ch.country_code', 'manage');
    if ($f['country']) { $w .= ' AND ch.country_code = ?'; $p[] = $f['country']; }
    $runi = (int)get('uni');
    if ($runi) { $w .= ' AND pr.university_id = ?'; $p[] = $runi; }
    if ((int)get('program')) { $w .= ' AND ch.program_id = ?'; $p[] = (int)get('program'); }
    $rows = q("SELECT ch.*, pr.name AS program, pr.degree_level, un.name AS university, un.id AS uni_id, co.name AS country
               FROM ur_changes ch JOIN ur_programs pr ON pr.id = ch.program_id JOIN ur_universities un ON un.id = pr.university_id LEFT JOIN ur_countries co ON co.code = ch.country_code
               WHERE ch.status = 'PENDING' AND $w ORDER BY co.name, un.name, pr.name, ch.id LIMIT 300", $p)->fetchAll();
    $byProg = [];
    foreach ($rows as $r) $byProg[(int)$r['program_id']][] = $r;
    [$uw, $up] = reader_scope($u, 'ch.country_code', 'manage');
    $uniOpts = q("SELECT un.id, un.name, COUNT(*) AS n FROM ur_changes ch JOIN ur_programs pr ON pr.id = ch.program_id JOIN ur_universities un ON un.id = pr.university_id
                  WHERE ch.status = 'PENDING' AND $uw GROUP BY un.id ORDER BY un.name", $up)->fetchAll();
    $here = $self . '?' . http_build_query($_GET); ?>
  <section class="panel">
    <div class="panel-h"><div><h2>Review changes</h2>
      <p>What the reader found on the universities' pages that is different from what is saved. <b>Before</b> is what the portal has now, <b>After</b> is what the page says. Nothing changes until you approve it — you can correct the new value first. Approved and rejected changes stay in <a href="<?= h(url($self . '?view=changes')) ?>">History</a>.</p></div>
      <?php if ($isAdmin): ?>
      <form method="post" class="row-actions" style="gap:8px"><?= csrf_field() ?><input type="hidden" name="action" value="set_mode"><input type="hidden" name="return" value="<?= h($here) ?>">
        <?php if (reader_auto_apply()): ?><span class="pill sm">Saving automatically</span><button class="btn sm" type="submit" name="auto_apply" value="0">Ask me first</button>
        <?php else: ?><span class="pill sm ok">Asks before saving</span><button class="btn sm ghost" type="submit" name="auto_apply" value="1" onclick="return confirm('Save what the reader finds without asking? (You can still undo from History.)')">Save automatically</button><?php endif; ?>
      </form>
      <?php endif; ?>
    </div>
    <?php if (reader_auto_apply()): ?><div class="flash warn" style="margin-bottom:12px">The reader is set to <b>save automatically</b>, so new changes go straight to History (with ↶ Undo) and do not wait here. <?= $isAdmin ? 'Press “Ask me first” to approve each change yourself.' : 'An Admin can switch this to “Ask me first”.' ?></div><?php endif; ?>
    <form method="get" class="toolbar" style="gap:.5rem; flex-wrap:wrap; margin-bottom:12px"><input type="hidden" name="view" value="review">
      <select name="country" onchange="this.form.submit()"><option value="">All countries</option><?php foreach (reader_access($u)['manage'] as $code): ?><option value="<?= h($code) ?>" <?= $f['country'] === $code ? 'selected' : '' ?>><?= h($countries[$code] ?? $code) ?></option><?php endforeach; ?></select>
      <select name="uni" onchange="this.form.submit()"><option value="">All universities</option><?php foreach ($uniOpts as $o): ?><option value="<?= (int)$o['id'] ?>" <?= $runi === (int)$o['id'] ? 'selected' : '' ?>><?= h($o['name']) ?> (<?= (int)$o['n'] ?>)</option><?php endforeach; ?></select>
      <span class="small muted"><?= count($rows) ?> change<?= count($rows) === 1 ? '' : 's' ?> waiting<?= count($rows) >= 300 ? ' (first 300 shown)' : '' ?></span>
      <?php if ($rows): ?>
      <span style="margin-left:auto" class="row-actions">
        <button form="ur-bulk-ok" class="btn sm primary" type="submit">✓ Approve all shown</button>
        <button form="ur-bulk-no" class="btn sm ghost" type="submit">Reject all shown</button>
      </span>
      <?php endif; ?>
    </form>
    <form id="ur-bulk-ok" method="post" onsubmit="return confirm('Approve and save every change shown?')"><?= csrf_field() ?><input type="hidden" name="action" value="review_bulk"><input type="hidden" name="decision" value="approve"><input type="hidden" name="country" value="<?= h($f['country']) ?>"><input type="hidden" name="uni" value="<?= $runi ?>"><input type="hidden" name="return" value="<?= h($here) ?>"></form>
    <form id="ur-bulk-no" method="post" onsubmit="return confirm('Reject every change shown?')"><?= csrf_field() ?><input type="hidden" name="action" value="review_bulk"><input type="hidden" name="decision" value="reject"><input type="hidden" name="country" value="<?= h($f['country']) ?>"><input type="hidden" name="uni" value="<?= $runi ?>"><input type="hidden" name="return" value="<?= h($here) ?>"></form>
    <?php if (!$rows): ?><p class="muted">Nothing is waiting. Run the reader from the <a href="<?= h(url($self . '?view=runs')) ?>">Reader</a> tab (whole countries or chosen universities), or open a programme and press “Read now”.</p><?php endif; ?>
  </section>
  <?php if ($rows): ?>
  <section class="panel">
    <div class="panel-h"><div><h2>Waiting for approval</h2><p>Per programme: <b>Before</b> (saved now) → <b>After</b> (what the page says). ✓ saves it, ✕ rejects it.</p></div></div>
    <?php foreach ($byProg as $pid => $list): $r0 = $list[0]; ?>
      <div class="ur-change">
        <div class="row-actions" style="justify-content:space-between; align-items:flex-start">
          <div><a href="<?= h(url($self . '?view=program&id=' . $pid)) ?>"><b><?= h($r0['program']) ?></b></a> <small class="muted"><?= h($levelLbl($r0['degree_level'])) ?> · <?= h($r0['university']) ?> · <?= h((string)$r0['country']) ?></small>
            <?php if ($x = $extUrl($r0['source_url'])): ?><div class="small"><a href="<?= h($x) ?>" target="_blank" rel="noopener noreferrer">Page the reader used ↗</a></div><?php endif; ?></div>
          <div class="row-actions">
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="review_all"><input type="hidden" name="pid" value="<?= $pid ?>"><input type="hidden" name="decision" value="approve"><input type="hidden" name="return" value="<?= h($self . '?' . http_build_query($_GET)) ?>"><button class="btn sm primary" type="submit">✓ Approve all</button></form>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="review_all"><input type="hidden" name="pid" value="<?= $pid ?>"><input type="hidden" name="decision" value="reject"><input type="hidden" name="return" value="<?= h($self . '?' . http_build_query($_GET)) ?>"><button class="btn sm ghost" type="submit">Reject all</button></form>
          </div>
        </div>
        <div class="ur-diff ur-diff-h"><span>What</span><span>Before (saved now)</span><span>After (on the page)</span><span></span></div>
        <?php foreach ($list as $c): ?>
          <form method="post" class="ur-diff"><?= csrf_field() ?><input type="hidden" name="action" value="review"><input type="hidden" name="cid" value="<?= (int)$c['id'] ?>"><input type="hidden" name="return" value="<?= h($self . '?' . http_build_query($_GET)) ?>">
            <b><?= h(reader_field_label((string)$c['field'], (string)($c['kind'] ?? 'CRITERIA'))) ?></b>
            <span class="old"><?= $c['old_value'] !== '' && $c['old_value'] !== null ? h($c['old_value']) : '<i>empty</i>' ?></span>
            <input name="value" value="<?= h((string)$c['new_value']) ?>" class="new" aria-label="New value">
            <span class="row-actions"><button class="btn sm primary" name="decision" value="approve" type="submit">✓</button><button class="btn sm ghost" name="decision" value="reject" type="submit" title="Reject">✕</button></span>
          </form>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  </section>
  <?php endif; ?>

<?php elseif ($view === 'runs' && $canEditAny):
    $runs = q('SELECT r.*, us.name AS by_name FROM ur_runs r LEFT JOIN users us ON us.id = r.started_by ORDER BY r.id DESC LIMIT 25')->fetchAll();
    $sched = reader_schedule();
    if (!function_exists('assistant_keys')) require_once APP . '/assistant.php';
    $hasAi = reader_all_keys() !== []; ?>
  <section class="panel">
    <div class="panel-h"><div><h2>Run the reader</h2><p>Opens every programme's apply / admissions page, checks the link works, reads the admission details and <?= reader_auto_apply() ? 'saves what changed (each change goes into the History, where it can be undone)' : 'lists what changed for approval' ?>. Programmes with no link — or a link that stopped working — get their page found automatically on the university's own website.
      It reads gently so universities don't block it: a few seconds between pages of the same site, each page only once per run, and a pause when a site says “too many requests”. It continues in the background, so you can leave this page. <?= $hasAi ? 'AI reading is on.' : 'No Gemini key is set, so pages are read with built-in patterns only — add a Gemini key below (“AI key for the Reader”) for much better results.' ?></p></div></div>
    <form method="post" class="row-actions" style="flex-wrap:wrap; gap:12px"><?= csrf_field() ?><input type="hidden" name="action" value="start_run">
      <?php foreach (reader_access($u)['manage'] as $code): ?><label class="check"><input type="checkbox" name="countries[]" value="<?= h($code) ?>" checked> <?= h($countries[$code] ?? $code) ?></label><?php endforeach; ?>
      <label class="check"><input type="checkbox" name="discover" value="1" checked> Find missing / broken links</label>
      <button class="btn primary" type="submit">▶ Read these countries</button>
    </form>
  </section>
  <?php
    [$sw, $sp] = reader_scope($u, 'un.country_code', 'manage');
    $pickUnis = q("SELECT un.id, un.name, un.city, un.country_code, COUNT(pr.id) AS n FROM ur_universities un LEFT JOIN ur_programs pr ON pr.university_id = un.id
                   WHERE $sw GROUP BY un.id ORDER BY un.country_code, un.name", $sp)->fetchAll(); ?>
  <?php
    [$nw2, $np2] = reader_scope($u, 'pr.country_code', 'manage');
    $noLink = (int)q("SELECT COUNT(*) FROM ur_programs pr WHERE $nw2 AND TRIM(COALESCE(pr.apply_link, '')) = '' AND NOT EXISTS (SELECT 1 FROM ur_links l WHERE l.program_id = pr.id)", $np2)->fetchColumn();
    if ($noLink): ?>
  <section class="panel" id="find-links">
    <div class="panel-h"><div><h2>Programmes without a link: <?= number_format($noLink) ?></h2>
      <p>These programmes have no apply / admissions link saved, so the reader cannot check them. It can look for each one on the university's own website.
      <?= $hasAi ? 'With the Gemini key it searches Google for the page and only keeps a page on the university\'s website that really opens.' : '<b>Add a Gemini key below first</b> — without it the reader can only try a free web search, which usually blocks servers, so few links are found.' ?></p></div>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="find_links"><button class="btn primary" type="submit">🔎 Find missing links</button></form></div>
  </section>
  <?php endif; ?>
  <section class="panel" id="read-unis">
    <div class="panel-h"><div><h2>Read chosen universities</h2><p>Tick one or more universities to read only their programmes — quicker than a whole country.</p></div></div>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="start_run_unis">
      <div class="row-actions" style="gap:10px; margin-bottom:10px; flex-wrap:wrap">
        <input type="search" placeholder="Search university or city…" data-ur-uni-q style="min-width:260px">
        <select data-ur-uni-c><option value="">All countries</option><?php foreach (reader_access($u)['manage'] as $code): ?><option value="<?= h($code) ?>"><?= h($countries[$code] ?? $code) ?></option><?php endforeach; ?></select>
        <span class="small muted" data-ur-uni-n>0 chosen</span>
      </div>
      <div class="ur-unipick">
        <?php foreach ($pickUnis as $pu): ?>
          <label class="check" data-c="<?= h($pu['country_code']) ?>" data-t="<?= h(mb_strtolower($pu['name'] . ' ' . $pu['city'])) ?>"><input type="checkbox" style="width:auto" name="unis[]" value="<?= (int)$pu['id'] ?>" <?= (int)$pu['n'] ? '' : 'disabled' ?>>
            <span><?= h($pu['name']) ?> <small class="muted"><?= h($countries[$pu['country_code']] ?? $pu['country_code']) ?> · <?= (int)$pu['n'] ?> programme<?= (int)$pu['n'] === 1 ? '' : 's' ?></small></span></label>
        <?php endforeach; ?>
      </div>
      <div class="row-actions" style="gap:12px; margin-top:12px">
        <label class="check"><input type="checkbox" style="width:auto" name="discover" value="1" checked> Find missing / broken links</label>
        <button class="btn primary" type="submit">▶ Read chosen universities</button>
      </div>
    </form>
  </section>
  <script>
  (function () {
    var box = document.getElementById('read-unis'); if (!box) return;
    var q = box.querySelector('[data-ur-uni-q]'), c = box.querySelector('[data-ur-uni-c]'), n = box.querySelector('[data-ur-uni-n]');
    function apply() {
      var t = (q.value || '').toLowerCase().trim(), cc = c.value;
      box.querySelectorAll('.ur-unipick label').forEach(function (l) {
        l.style.display = (!cc || l.dataset.c === cc) && (!t || l.dataset.t.indexOf(t) !== -1) ? '' : 'none';
      });
    }
    function count() { n.textContent = box.querySelectorAll('.ur-unipick input:checked').length + ' chosen'; }
    q.addEventListener('input', apply); c.addEventListener('change', apply); box.addEventListener('change', count);
  })();
  </script>
  <?php if ($isAdmin):
    $rk = reader_keys(); $hk = 0;
    try { $hk = count(assistant_keys()); } catch (Throwable) {}
    $mask = fn(string $k) => substr($k, 0, 6) . '…' . substr($k, -4); ?>
  <section class="panel" id="ai-key">
    <div class="panel-h"><div><h2>AI key for the Reader</h2>
      <p>With a Google Gemini key the reader understands the university pages much better (it reads the deadline, fee, CGPA and English the way a person would) and can find missing links. A free key is enough: open <b>aistudio.google.com</b> → <b>Get API key</b> → <b>Create API key</b>, copy it (it starts with <code>AIza</code>) and paste it here.</p></div>
      <span class="pill sm <?= $hasAi ? 'ok' : '' ?>"><?= $hasAi ? 'AI reading on' : 'AI reading off' ?></span></div>
    <p class="small muted" style="margin-top:0">Keys used now: <?= $rk ? count($rk) . ' Reader key' . (count($rk) === 1 ? '' : 's') . ' (' . h(implode(', ', array_map($mask, $rk))) . ')' : 'no Reader key' ?><?= $hk ? ' · then the ' . $hk . ' assistant (Hivo) key' . ($hk === 1 ? '' : 's') : '' ?>. When one key reaches its free daily limit the next one is used.</p>
    <form method="post" class="row-actions" style="gap:10px; flex-wrap:wrap; align-items:flex-end"><?= csrf_field() ?><input type="hidden" name="action" value="ai_keys">
      <textarea name="reader_keys" rows="2" placeholder="Paste one or more Gemini API keys (one per line)" style="flex:1 1 380px; min-width:260px" autocomplete="off" spellcheck="false"></textarea>
      <button class="btn primary" type="submit">Save key &amp; test</button>
      <button class="btn" type="submit" name="test" value="1">Test AI now</button>
      <?php if ($rk): ?><button class="btn ghost" type="submit" name="remove" value="1" onclick="return confirm('Remove the Reader keys?')">Remove Reader keys</button><?php endif; ?>
    </form>
  </section>
  <?php endif; ?>
  <section class="panel">
    <div class="panel-h"><h2>Recent runs</h2></div>
    <div class="tbl"><table class="ur-tbl"><thead><tr><th>Started</th><th>Countries</th><th>Progress</th><th>Links OK / broken</th><th>Links found</th><th>Site asked to wait</th><th>Changes</th><th>Status</th><th></th></tr></thead><tbody>
    <?php foreach ($runs as $r): $pct = $r['total'] ? (int)round(100 * $r['done'] / $r['total']) : 0; ?>
      <tr><td><?= h(substr($r['started_at'], 0, 16)) ?><small style="display:block"><?= h($r['by_name'] ?: ($r['scope'] ?: 'Automatic')) ?></small></td>
        <td><?= h($r['countries'] === 'ALL' ? 'All' : ($r['countries'] === 'SELECTED' ? ($r['scope'] ?: 'Selected programmes') : implode(', ', array_map(fn($c) => $countries[$c] ?? $c, explode(',', $r['countries']))))) ?></td>
        <td style="min-width:160px"><div style="height:8px; background:var(--sunk); border-radius:6px; overflow:hidden"><div style="height:100%; width:<?= $pct ?>%; background:var(--accent)"></div></div><small><?= (int)$r['done'] ?> / <?= (int)$r['total'] ?></small></td>
        <td><?= (int)$r['links_alive'] ?> / <?= (int)$r['links_broken'] ?></td>
        <td><?= (int)$r['links_found'] ?></td>
        <td><?= (int)$r['links_blocked'] ?></td>
        <td><?= (int)$r['changes_found'] ?><?= $r['used_ai'] ? ' <small class="muted">AI</small>' : '' ?></td>
        <td><?= h(ucfirst(strtolower($r['status']))) ?></td>
        <td><?php if (in_array($r['status'], ['QUEUED', 'RUNNING'], true)): ?><form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="stop_run"><input type="hidden" name="run" value="<?= (int)$r['id'] ?>"><button class="btn sm ghost" type="submit">Stop</button></form><?php endif; ?></td></tr>
    <?php endforeach; ?><?php if (!$runs): ?><tr><td colspan="9" class="muted">The reader has not run yet.</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
  <?php if ($isAdmin): ?>
  <section class="panel">
    <div class="panel-h"><div><h2>Automatic reading</h2><p>Read the chosen countries on a schedule (Pakistan time).</p></div></div>
    <form method="post" class="fields"><?= csrf_field() ?><input type="hidden" name="action" value="save_schedule">
      <div class="f wide"><div class="row-actions" style="flex-direction:column; align-items:flex-start; gap:10px">
        <label class="check"><input type="checkbox" style="width:auto" name="auto_apply" value="1" <?= reader_auto_apply() ? 'checked' : '' ?>> Save what the reader finds automatically (kept in History, can be undone). Untick to approve each change first.</label>
        <label class="check"><input type="checkbox" style="width:auto" name="enabled" value="1" <?= $sched['enabled'] ? 'checked' : '' ?>> Read automatically on a schedule</label>
      </div></div>
      <label class="f"><span>How often</span><select name="frequency"><option value="weekly" <?= $sched['frequency'] === 'weekly' ? 'selected' : '' ?>>Every week</option><option value="daily" <?= $sched['frequency'] === 'daily' ? 'selected' : '' ?>>Every day</option></select></label>
      <label class="f"><span>Day (weekly)</span><select name="dow"><?php foreach (['Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'] as $i => $d): ?><option value="<?= $i ?>" <?= (int)$sched['dow'] === $i ? 'selected' : '' ?>><?= $d ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Time</span><input type="time" name="at" value="<?= h((string)$sched['at']) ?>"></label>
      <div class="f wide"><b class="small">Countries <small class="muted">(none ticked = all)</small></b><div class="row-actions" style="gap:16px; margin-top:6px"><?php foreach (reader_countries() as $code => $name): ?><label class="check" style="white-space:nowrap"><input type="checkbox" style="width:auto" name="countries[]" value="<?= h($code) ?>" <?= in_array($code, (array)$sched['countries'], true) ? 'checked' : '' ?>> <?= h($name) ?></label><?php endforeach; ?></div></div>
      <div class="f"><span>&nbsp;</span><button class="btn primary" type="submit">Save</button></div>
    </form>
    <?php if ($sched['last']): ?><p class="small muted">Last automatic run: <?= h(substr((string)$sched['last'], 0, 16)) ?></p><?php endif; ?>
  </section>
  <?php $backups = q('SELECT b.*, us.name AS by_name FROM ur_backups b LEFT JOIN users us ON us.id = b.created_by ORDER BY b.id DESC LIMIT 24')->fetchAll(); ?>
  <section class="panel">
    <div class="panel-h"><div><h2>Monthly backups</h2><p>Every month the portal saves an Excel backup of all universities, programmes and links (with whether each link works), plus the month's changes. The last 24 are kept on the server.</p></div>
      <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="backup_now"><button class="btn sm" type="submit" data-busy-label="Making backup…">Make a backup now</button></form></div>
    <div class="tbl"><table class="ur-tbl"><thead><tr><th>Made</th><th>Universities</th><th>Programmes</th><th>Links</th><th>Size</th><th>By</th><th></th></tr></thead><tbody>
      <?php foreach ($backups as $b): ?><tr><td><?= h(substr($b['created_at'], 0, 16)) ?></td><td><?= (int)$b['universities'] ?></td><td><?= (int)$b['programs'] ?></td><td><?= (int)$b['links'] ?></td><td><?= number_format((int)$b['size'] / 1024) ?> KB</td><td><?= h($b['by_name'] ?: 'Monthly (automatic)') ?></td>
        <td><a class="btn sm" href="<?= h(url($self . '?backup=' . (int)$b['id'])) ?>">⬇ Download</a></td></tr><?php endforeach; ?>
      <?php if (!$backups): ?><tr><td colspan="7" class="muted">The first backup is made automatically within a few minutes of this update.</td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
  <?php endif; ?>
<?php else: ?>
  <section class="panel"><p>This part of the reader is for people who can edit a country.</p></section>
<?php endif; ?>
<?php page_end();
