<?php
declare(strict_types=1);
// Match Maker — shared page for admin/ and officer/. Expects $u.
//   1. Run   : one student, one country, or all students (app/matchmaker.php mm_run) — the result is saved (migration 034)
//   2. List  : the students with their saved shortlist (left)
//   3. Detail: one student's shortlisted universities and, beside each programme, what is the same / what to check (right)
// Students are limited by scope_sql (the same students the person sees everywhere else). The catalogue is the Admissions
// Reader catalogue (read only). Only "Run" (saved results) and "Add to applications" write anything.
require_once APP . '/matchmaker.php';

if (($u['role'] ?? '') === 'student') { http_response_code(403); exit('Access denied.'); }
$base = is_admin_role($u['role']) ? 'admin' : 'officer';
$self = $base . '/matchmaker.php';
$link = fn(array $q = []) => url($self . ($q ? '?' . http_build_query(array_filter($q, fn($v) => $v !== '' && $v !== null)) : ''));
$view = get('view') ?: 'results';
$catalogue = [];
try {
    foreach (q("SELECT c.code, c.name, COUNT(DISTINCT u.id) AS unis, COUNT(p.id) AS progs
                FROM ur_countries c LEFT JOIN ur_universities u ON u.country_code = c.code
                LEFT JOIN ur_programs p ON p.university_id = u.id AND COALESCE(p.status, '') != 'REMOVED'
                WHERE c.active = 1 GROUP BY c.code, c.name ORDER BY c.name")->fetchAll() as $c) $catalogue[$c['code']] = $c;
} catch (Throwable) { $catalogue = []; }
$fCountry = isset($_GET['country']) ? get('country') : (isset($catalogue['IT']) ? 'Italy' : '');
$levels = ['MASTER' => 'Master (MS)', 'BACHELOR' => 'Bachelor (BS)'];
$canRun = !user_is_read_only($u);

// ------------------------------------------------------------------ actions
if (is_post()) {
    csrf_check();
    if (post('action') === 'run') {
        if (!$canRun) { flash('View-only accounts cannot run the Match Maker.', 'bad'); redirect($self); }
        $scope = in_array(post('scope'), ['student', 'country', 'all'], true) ? post('scope') : 'all';
        $value = $scope === 'student' ? (string)(int)preg_replace('/\D.*$/', '', post('student')) : ($scope === 'country' ? post('country') : '');
        if ($scope === 'student' && (int)$value === 0) { flash('Pick a student from the list first.', 'bad'); redirect($self); }
        if ($scope === 'country' && $value === '') { flash('Pick a country first.', 'bad'); redirect($self); }
        $r = mm_run($u, $scope, $value);
        if (!$r['ok']) flash($r['error'], 'bad');
        else flash('Match Maker ran — ' . $r['label'] . ': ' . $r['students'] . ' student' . ($r['students'] === 1 ? '' : 's') . ', ' . $r['matches'] . ' programmes shortlisted, in ' . $r['seconds'] . ' s.');
        redirect($self . '?' . http_build_query($scope === 'student' ? ['id' => (int)$value] : ($scope === 'country' ? ['country' => $value] : ['country' => ''])));
    }
    $sid = (int)post('sid');
    $st = mm_students($u, '', '', $sid)[0] ?? null;
    if (!$st) { flash('Student not found.', 'bad'); redirect($self); }
    // add one programme to the student's applications: 'added' | 'exists' | 'missing'
    $addApp = function (int $pid) use ($sid, $st, $u): string {
        $p = q('SELECT p.*, u.name AS university_name FROM ur_programs p JOIN ur_universities u ON u.id = p.university_id WHERE p.id = ?', [$pid])->fetch();
        if (!$p) return 'missing';
        if (q('SELECT 1 FROM student_applications WHERE student_id = ? AND LOWER(COALESCE(university, \'\')) = LOWER(?) AND LOWER(COALESCE(program, \'\')) = LOWER(?)', [$sid, $p['university_name'], $p['name']])->fetchColumn()) return 'exists';
        $dl = mm_date($p['deadline'])['date'] ?? null;
        q('INSERT INTO student_applications (student_id, country, university, program, application_type, deadline, application_fee, language_req, portal_link, status, submitted_by, remarks, created_at)
           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
          [$sid, $st['country'], $p['university_name'], $p['name'], $p['portal_name'] ?: null, $dl, $p['apply_fee'] ?: null, $p['english_required'] ?: null,
           mm_link($p['apply_link']) ?: mm_link(q('SELECT apply_link FROM ur_universities WHERE id = ?', [(int)$p['university_id']])->fetchColumn() ?: null), 'Shortlisted', $u['name'],
           'Added from the Match Maker — check the current call before applying', now()]);
        log_action('Match Maker: shortlisted ' . $p['university_name'] . ' — ' . $p['name'], $sid);
        return 'added';
    };
    $mayEdit = !user_is_read_only($u) && ($u['role'] ?? '') !== 'counselor' && can_edit_student($u, $st);
    $back = ['id' => $sid, 'find' => post('find')];
    if (in_array(post('action'), ['shortlist', 'shortlist_many'], true) && !$mayEdit) flash('You can view this student but not change the applications.', 'bad');
    elseif (post('action') === 'shortlist') {
        $res = $addApp((int)post('pid'));
        flash(['added' => 'Added to Applications (status Shortlisted).', 'exists' => 'Already in Applications.', 'missing' => 'Programme not found — run the Match Maker again.'][$res], $res === 'added' ? 'ok' : 'warn');
    } elseif (post('action') === 'shortlist_many') {
        $pids = array_slice(array_values(array_unique(array_filter(array_map('intval', (array)($_POST['pids'] ?? []))))), 0, 300);
        // only programmes saved for this student by the Match Maker
        $ok = $pids ? array_map('intval', q('SELECT programme_id FROM mm_results WHERE student_id = ? AND programme_id IN (' . implode(',', $pids) . ')', [$sid])->fetchAll(PDO::FETCH_COLUMN)) : [];
        $n = ['added' => 0, 'exists' => 0, 'missing' => 0];
        if (!$ok) flash('Tick at least one programme first.', 'warn');
        else {
            $pdo = db(); $pdo->beginTransaction();
            try { foreach ($ok as $pid) $n[$addApp($pid)]++; $pdo->commit(); }
            catch (Throwable $e) { if ($pdo->inTransaction()) $pdo->rollBack(); flash('Nothing was added: ' . $e->getMessage(), 'bad'); redirect($self . '?' . http_build_query($back)); }
            flash($n['added'] . ' programme' . ($n['added'] === 1 ? '' : 's') . ' added to Applications (status Shortlisted)' . ($n['exists'] ? ' · ' . $n['exists'] . ' already there' : '') . ($n['missing'] ? ' · ' . $n['missing'] . ' not found' : '') . '.', $n['added'] ? 'ok' : 'warn');
        }
    }
    redirect($self . '?' . http_build_query(array_filter($back, fn($v) => $v !== '')) . (post('pid') ? '#p' . (int)post('pid') : ''));
}

// ------------------------------------------------------------------ exports
$export = get('export');
if ($export !== '') {
    @set_time_limit(180);
    require_once APP . '/xlsx_styled.php';
    $withClosed = get('closed') === '1';
    $keys = array_keys(MM_EXPORT_FIELDS);
    if (get('id') !== '') {                                    // one student
        $st = mm_students($u, '', '', (int)get('id'))[0] ?? null;
        if (!$st) { http_response_code(404); exit('Student not found.'); }
        if (isset($levels[get('level')])) $st['_level_override'] = get('level');
        $r = mm_report($st);
        $name = 'Match Maker ' . preg_replace('/[^A-Za-z0-9 ._-]+/', '', $r['student']['display_name']) . ' ' . $r['as_of'];
        log_action('Match Maker: downloaded matches (' . strtoupper($export) . ')', (int)$st['id']);
        if ($export === 'xlsx' && xlsx_styled_download($name . '.xlsx', mm_report_sheets($r))) exit;
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $name . '.csv"');
        header('Cache-Control: no-store');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['Student', $r['student']['display_name'], 'As of', $r['as_of'], $r['source']]);
        foreach ($r['groups'] as $g => $list) {
            fputcsv($out, []); fputcsv($out, [mm_group_label($g) . ' (' . count($list) . ')']); fputcsv($out, array_values(MM_EXPORT_FIELDS));
            foreach ($list as $x) fputcsv($out, array_map('mm_csv_safe', mm_row($x, $keys)));
        }
        exit;
    }
    // every student of the filter
    $students = mm_students($u, $fCountry, get('q'));
    $head = array_merge(['Student #', 'Student', 'SR #', 'Country', 'Group'], array_values(MM_EXPORT_FIELDS));
    $name = 'Match Maker all students ' . ($fCountry ?: 'all countries') . ' ' . mm_today();
    log_action('Match Maker: downloaded all matches (' . strtoupper($export) . ', ' . ($fCountry ?: 'all countries') . ', ' . count($students) . ' students)');
    if ($export === 'xlsx') {
        $rows = [];
        $b = mm_bulk($students, null, function ($x) use (&$rows, $keys) { $rows[] = array_merge([$x['student_id'], $x['student_name'], (string)$x['serial'], (string)$x['country'], mm_group_label($x['group'])], mm_row($x, $keys)); }, $withClosed);
        $sum = array_map(fn($s) => [$s['id'], $s['name'], (string)$s['country'], $s['level'], (string)$s['degree'], $s['counts']['ready'], $s['counts']['direct'], $s['counts']['related'], $s['counts']['check'], $s['counts']['closed'], $s['universities'], implode(', ', $s['missing'])], $b['students']);
        if (xlsx_styled_download($name . '.xlsx', [
            ['name' => 'Students', 'title' => 'Match Maker — every student', 'subtitle' => count($sum) . ' students · ' . $b['as_of'], 'freeze_cols' => 2, 'filter' => true,
             'headers' => ['Student #', 'Student', 'Country', 'Level', 'Last degree', 'Ready', 'Direct', 'Related', 'CGPA to confirm', 'Closed', 'Universities', 'Missing for matching'], 'rows' => $sum],
            ['name' => 'Matches', 'title' => 'Programmes per student', 'subtitle' => count($rows) . ' rows' . ($withClosed ? ' (closed calls included)' : ' (closed calls left out)'), 'freeze_cols' => 2, 'filter' => true,
             'headers' => $head, 'rows' => $rows, 'wrap' => [16, 21]],
        ])) exit;
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . $name . '.csv"');
    header('Cache-Control: no-store');
    $out = fopen('php://output', 'w');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $head);
    mm_bulk($students, null, function ($x) use ($out, $keys) { fputcsv($out, array_map('mm_csv_safe', array_merge([(string)$x['student_id'], $x['student_name'], (string)$x['serial'], (string)$x['country'], mm_group_label($x['group'])], mm_row($x, $keys)))); }, $withClosed);
    exit;
}

// ------------------------------------------------------------------ page
$gradeTxt = function (array $grades): string {
    if (!$grades) return '—';
    return implode(' · ', array_map(fn($k, $g) => h((string)$g['value']) . ($k === 'percent' ? '%' : ($k === '4.0' ? ' / 4' : ' / ' . h((string)($g['scale'] ?? '')))), array_keys($grades), $grades));
};
$engTxt = function (array $e): string {
    if (!$e['kind'] && !$e['moi']) return '—';
    return h(trim(($e['kind'] ?? '') . ' ' . ($e['score'] ?? ''))) . ($e['moi'] && $e['kind'] !== 'MOI' ? ' + MOI' : '');
};
$icon = fn(string $s) => ['pass' => '<i class="mk-i ok">✓</i>', 'fail' => '<i class="mk-i bad">✕</i>'][$s] ?? '<i class="mk-i warn">!</i>';
$grpName = ['ready' => 'Ready', 'direct' => 'Direct match', 'related' => 'Related subject', 'check' => 'Check CGPA'];
$grpTone = ['ready' => 'ok', 'direct' => 'ok', 'related' => '', 'check' => 'warn'];
$lastRun = mm_runs_ready() ? (q('SELECT r.*, us.name AS by_name FROM mm_runs r LEFT JOIN users us ON us.id = r.started_by ORDER BY r.id DESC LIMIT 1')->fetch() ?: null) : null;
$pickList = $canRun ? mm_students($u) : [];

page_start('Match Maker', $u, PORTALS[$u['role']]['label']);
?>
<style>
.mk-run{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px;margin-top:12px}
.mk-run form{border:1px solid var(--line);border-radius:12px;padding:12px;background:var(--surface);display:flex;flex-direction:column;gap:8px}
.mk-run form b{font-size:14px}
.mk-run form small{color:var(--muted);font-size:12.5px}
.mk-run input,.mk-run select{width:100%}
.mk-wrap{display:grid;grid-template-columns:340px minmax(0,1fr);gap:14px;align-items:start}
.mk-list{max-height:calc(100vh - 160px);overflow:auto;padding:0}
.mk-list a{display:block;padding:10px 14px;border-top:1px solid var(--line);text-decoration:none;color:var(--fg)}
.mk-list a:hover{background:var(--sunk)}
.mk-list a.on{background:color-mix(in srgb,var(--brand-trust,#2563eb) 10%,transparent);border-left:3px solid var(--brand-trust,#2563eb)}
.mk-list a b{display:block;font-weight:600}
.mk-list a small{color:var(--muted);font-size:12px}
.mk-list a .mk-badges{display:flex;gap:4px;margin-top:4px;flex-wrap:wrap}
.mk-prof{display:grid;grid-template-columns:repeat(auto-fit,minmax(130px,1fr));gap:8px 16px;margin:10px 0 4px}
.mk-prof div small{display:block;color:var(--muted);font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.mk-uni{border:1px solid var(--line);border-radius:12px;margin-top:12px;overflow:hidden;background:var(--surface)}
.mk-uni>header{display:flex;justify-content:space-between;align-items:center;gap:8px;padding:10px 14px;background:var(--sunk)}
.mk-uni>header b{font-size:15px}
.mk-p{padding:10px 14px;border-top:1px solid var(--line)}
.mk-p-top{display:flex;gap:10px;align-items:center;justify-content:space-between;flex-wrap:wrap}
.mk-p-top .nm{font-weight:600}
.mk-fit{display:inline-flex;align-items:center;gap:6px;font-size:12.5px;font-weight:700}
.mk-fit span{display:inline-block;width:70px;height:6px;border-radius:6px;background:var(--sunk);overflow:hidden}
.mk-fit span i{display:block;height:100%;background:var(--ok)}
.mk-chips{display:flex;gap:6px;flex-wrap:wrap;margin-top:6px}
.mk-chip{display:inline-flex;align-items:center;gap:4px;font-size:12px;padding:2px 8px;border-radius:20px;background:var(--sunk)}
.mk-cmp{width:100%;border-collapse:collapse;margin-top:8px;font-size:13px}
.mk-cmp th{text-align:left;font-size:11px;text-transform:uppercase;color:var(--muted);padding:4px 6px;border-bottom:1px solid var(--line)}
.mk-cmp td{padding:6px;border-bottom:1px dashed var(--line);vertical-align:top}
.mk-cmp td:first-child{font-weight:600;white-space:nowrap}
.mk-cmp td small{display:block;color:var(--muted)}
.mk-i{display:inline-grid;place-items:center;width:17px;height:17px;border-radius:50%;font-size:10.5px;font-weight:800;font-style:normal;flex:none}
.mk-i.ok{background:var(--ok-soft);color:var(--ok)} .mk-i.bad{background:var(--bad-soft);color:var(--bad)} .mk-i.warn{background:var(--warn-soft);color:var(--warn)}
.mk-p details summary{cursor:pointer;font-size:12.5px;font-weight:600;color:var(--brand-trust,#2563eb);margin-top:6px}
.mk-bar{position:sticky;top:8px;z-index:5;display:flex;flex-wrap:wrap;gap:8px;align-items:center;margin-top:12px;padding:10px;border:1px solid var(--line);border-radius:12px;background:var(--surface);box-shadow:0 4px 14px rgba(0,0,0,.06)}
.mk-bar #mk-find{flex:1 1 260px;min-width:0}
.mk-bulk{display:flex;gap:8px;align-items:center;margin-left:auto;flex-wrap:wrap}
.mk-pick{display:inline-flex;gap:8px;align-items:center;cursor:pointer}
.mk-pick input{width:17px;height:17px;flex:none}
.mk-p.sel{background:color-mix(in srgb,var(--brand-trust,#2563eb) 7%,transparent)}
mark.mk-hl{background:#fde68a;color:inherit;border-radius:3px;padding:0 1px}
.mk-note{border-left:4px solid var(--warn);background:var(--warn-soft);padding:7px 11px;border-radius:8px;margin:8px 0;font-size:13px}
@media (max-width:900px){.mk-run{grid-template-columns:1fr}.mk-wrap{grid-template-columns:1fr}.mk-list{max-height:320px}}
@media (max-width:600px){.mk-cmp thead{display:none}.mk-cmp tr{display:block;border-bottom:1px solid var(--line);padding:4px 0}.mk-cmp td{display:block;border:0;padding:2px 0}}
</style>

<section class="panel">
  <div class="panel-h">
    <div><div class="eyebrow">Universities for each student</div><h1>🎯 Match Maker</h1>
      <p>Checks each student against every university programme in the Admissions Reader, saves the shortlist, and shows beside each programme what is the same and what still needs checking.</p></div>
    <div class="seg-chips">
      <a class="<?= $view === 'results' ? 'on' : '' ?>" href="<?= h($link(['country' => $fCountry])) ?>">👤 Students</a>
      <a class="<?= $view === 'universities' ? 'on' : '' ?>" href="<?= h($link(['view' => 'universities', 'country' => $fCountry ?: 'Italy'])) ?>">🏛 Universities</a>
    </div>
  </div>
  <?php if ($canRun && mm_runs_ready()): ?>
  <div class="mk-run">
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="run"><input type="hidden" name="scope" value="student">
      <b>👤 One student</b><small>Type a name and pick from the list</small>
      <input name="student" list="mk-students" placeholder="Student name…" required autocomplete="off">
      <datalist id="mk-students"><?php foreach ($pickList as $p): ?><option value="<?= (int)$p['id'] ?> · <?= h($p['name']) ?> (<?= h($p['country'] ?: '—') ?>)"><?php endforeach; ?></datalist>
      <button class="btn sm primary" type="submit">Run for this student</button></form>
    <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="run"><input type="hidden" name="scope" value="country">
      <b>🌍 One country</b><small>Every student of the country</small>
      <select name="country" required><?php foreach ($catalogue as $c): ?><option <?= strcasecmp($fCountry, $c['name']) === 0 ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
      <button class="btn sm primary" type="submit">Run for the country</button></form>
    <form method="post" onsubmit="this.querySelector('button').disabled=true;this.querySelector('button').textContent='Running…'"><?= csrf_field() ?><input type="hidden" name="action" value="run"><input type="hidden" name="scope" value="all">
      <b>🌐 All students</b><small><?= count($pickList) ?> students · takes a few seconds</small>
      <span style="flex:1"></span>
      <button class="btn sm primary" type="submit">Run for everyone</button></form>
  </div>
  <?php elseif (!mm_runs_ready()): ?><div class="mk-note">The Match Maker tables are created on the next deploy (migration 034).</div><?php endif; ?>
  <?php if ($lastRun): ?><p class="small muted" style="margin:10px 0 0">Last run: <b><?= h($lastRun['label']) ?></b> · <?= (int)$lastRun['students'] ?> students · <?= (int)$lastRun['matches'] ?> programmes · <?= h(substr((string)$lastRun['started_at'], 0, 16)) ?><?= $lastRun['by_name'] ? ' · ' . h($lastRun['by_name']) : '' ?></p><?php endif; ?>
</section>

<?php
// ================================================================== results: list + detail
if ($view === 'results'):
    [$w, $wp] = scope_sql($u, 's');
    $sql = "SELECT s.id, s.name, s.country, s.last_degree, r.ready, r.direct, r.related, r.check_n, r.universities, r.missing, r.ran_at,
                   (SELECT MAX(fit) FROM mm_results m WHERE m.student_id = s.id) AS best
            FROM mm_student_runs r JOIN students s ON s.id = r.student_id WHERE $w";
    if ($fCountry !== '') { $sql .= ' AND LOWER(TRIM(COALESCE(s.country, \'\'))) = ?'; $wp[] = mb_strtolower($fCountry); }
    if (get('q') !== '') {   // a student's name, or a programme / university in the saved shortlist ("mathematics")
        $like = '%' . mb_strtolower(get('q')) . '%';
        $sql .= ' AND (LOWER(s.name) LIKE ? OR EXISTS (SELECT 1 FROM mm_results m WHERE m.student_id = s.id AND (LOWER(m.programme) LIKE ? OR LOWER(m.university) LIKE ?)))';
        array_push($wp, $like, $like, $like);
    }
    $list = mm_runs_ready() ? q($sql . ' ORDER BY r.universities DESC, s.name', $wp)->fetchAll() : [];
    $sid = (int)get('id');
?>
<div class="mk-wrap">
  <section class="panel mk-list">
    <form method="get" class="toolbar" action="<?= h(url($self)) ?>" style="padding:12px 14px 0;margin:0">
      <?php if ($sid): ?><input type="hidden" name="id" value="<?= $sid ?>"><?php endif; ?>
      <select name="country" data-autosubmit aria-label="Country" style="flex:1"><option value="">All countries</option><?php foreach ($catalogue as $c): ?><option <?= strcasecmp($fCountry, $c['name']) === 0 ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
      <input type="search" name="q" value="<?= h(get('q')) ?>" placeholder="Student, programme or university…" style="flex:1 1 100%">
    </form>
    <p class="small muted" style="padding:6px 14px;margin:0"><?= count($list) ?> students with a saved shortlist</p>
    <?php if (!$list): ?><div class="empty" style="padding:18px">Nothing saved yet — run the Match Maker above.</div><?php endif; ?>
    <?php foreach ($list as $r): ?>
      <a class="<?= $sid === (int)$r['id'] ? 'on' : '' ?>" href="<?= h($link(['id' => (int)$r['id'], 'country' => $fCountry, 'q' => get('q'), 'find' => get('q')])) ?>">
        <b><?= h($r['name']) ?></b>
        <small><?= country_flag($r['country']) ?> <?= h($r['country'] ?: '—') ?> · <?= h(mb_strimwidth((string)($r['last_degree'] ?: 'degree ?'), 0, 32, '…')) ?></small>
        <span class="mk-badges">
          <span class="pill sm <?= (int)$r['universities'] ? 'ok' : 'warn' ?>"><?= (int)$r['universities'] ?> universit<?= (int)$r['universities'] === 1 ? 'y' : 'ies' ?></span>
          <?php if ($r['best'] !== null): ?><span class="pill sm">best fit <?= (int)$r['best'] ?>%</span><?php endif; ?>
          <?php $mm = array_filter(array_map('trim', explode(',', (string)$r['missing'])), fn($x) => $x !== '' && $x !== 'English test or MOI'); if ($mm): ?><span class="pill sm warn" title="<?= h($r['missing']) ?>">missing: <?= h(implode(', ', $mm)) ?></span><?php endif; ?>
        </span>
      </a>
    <?php endforeach; ?>
  </section>

  <section class="panel">
  <?php
    $st = $sid ? (mm_students($u, '', '', $sid)[0] ?? null) : null;
    if (!$st): ?>
      <div class="empty">👈 Pick a student on the left to see the shortlisted universities and why each one fits.</div>
  <?php else:
      $s = mm_student($st);
      $saved = mm_saved($sid);
      $meta = q('SELECT * FROM mm_student_runs WHERE student_id = ?', [$sid])->fetch() ?: null;
      $notes = ($code = mm_catalogue_code($st['country'] ?? '')) ? mm_notes($code, $s) : ['warnings' => [], 'package' => [], 'rules' => []];
      $short = [];
      foreach (q('SELECT LOWER(COALESCE(university, \'\')) || \'|\' || LOWER(COALESCE(program, \'\')) AS k, status FROM student_applications WHERE student_id = ?', [$sid])->fetchAll() as $a) $short[$a['k']] = $a['status'] ?: 'Shortlisted';
      $canShort = $canRun && ($u['role'] ?? '') !== 'counselor' && can_edit_student($u, $st);
      $nProg = array_sum(array_map('count', $saved)); ?>
    <div class="panel-h" style="margin-bottom:0">
      <div><div class="eyebrow"><?= country_flag($st['country']) ?> <?= h($st['country'] ?: '—') ?> · student #<?= $sid ?></div><h2 style="margin:2px 0"><?= h($s['display_name']) ?></h2>
        <p class="small muted" style="margin:0"><?= $meta ? 'Matched ' . h(substr((string)$meta['ran_at'], 0, 16)) . ' · ' . count($saved) . ' universities · ' . $nProg . ' programmes' : 'Not matched yet' ?></p></div>
      <div class="row-actions">
        <?php if ($canRun): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="run"><input type="hidden" name="scope" value="student"><input type="hidden" name="student" value="<?= $sid ?>"><button class="btn sm primary">↻ Run again</button></form><?php endif; ?>
        <a class="btn sm ghost" href="<?= h($link(['id' => $sid, 'export' => 'xlsx'])) ?>">⬇ Excel</a>
        <a class="btn sm ghost" href="<?= h(url($base . '/student.php?id=' . $sid)) ?>">Open student</a>
      </div>
    </div>
    <div class="mk-prof">
      <div><small>Level</small><?= h($levels[mm_level($s['_level'])] ?? '—') ?></div>
      <div><small>Last degree</small><?= h($s['_degree'] ?: '—') ?></div>
      <div><small>CGPA</small><?= $gradeTxt($s['_grades']) ?></div>
      <div><small>English</small><?= $engTxt($s['_english']) ?></div>
      <div><small>Intake</small><?= h($st['intake'] ?: '—') ?></div>
    </div>
    <?php if ($m = mm_missing($s)): ?><div class="mk-note">Missing in the student's record: <b><?= h(implode(', ', $m)) ?></b> — those checks stay “to check”.</div><?php endif; ?>
    <?php foreach ($notes['warnings'] as $wn): ?><div class="mk-note">⚠ <?= h($wn) ?></div><?php endforeach; ?>
    <?php if ($notes['package']): ?><div class="mk-note" style="border-color:var(--brand-trust,#2563eb);background:color-mix(in srgb,var(--brand-trust,#2563eb) 8%,transparent)">📦 Package: <?= h(implode(' · ', $notes['package'])) ?></div><?php endif; ?>

    <?php if (!$meta): ?>
      <div class="empty">This student has not been matched yet. Press <b>Run again</b> above.</div>
    <?php elseif (!$saved): ?>
      <div class="empty">No open programme fits right now<?= (int)$meta['closed'] ? ' (' . (int)$meta['closed'] . ' fit but their calls are closed)' : '' ?>.<?= $meta['missing'] ? '<br><small>Missing: ' . h($meta['missing']) . '</small>' : '' ?></div>
    <?php endif; ?>

    <?php if ($saved):
        $find = get('find');
        if ($find !== '') { $hit = false; foreach ($saved as $un => $rs) foreach ($rs as $x) if (mb_stripos($x['programme'] . ' ' . $un, $find) !== false) $hit = true; if (!$hit) $find = ''; }   // a student's name typed on the left is not a programme filter ?>
    <div class="mk-bar" id="mk-bar">
      <input type="search" id="mk-find" value="<?= h($find) ?>" placeholder="🔍 Search programme or university — e.g. mathematics" aria-label="Search programmes">
      <select id="mk-grp" aria-label="Group"><option value="">All groups</option><?php foreach ($grpName as $k => $l): ?><option value="<?= $k ?>"><?= h($l) ?></option><?php endforeach; ?></select>
      <select id="mk-show" aria-label="Show"><option value="">Everything</option><option value="open">Open now</option><option value="new">Not in applications yet</option><option value="cgpa">CGPA meets</option></select>
      <span class="small muted" id="mk-count"></span>
      <?php if ($canShort): ?>
      <form method="post" id="mk-bulk" class="mk-bulk"><?= csrf_field() ?><input type="hidden" name="action" value="shortlist_many"><input type="hidden" name="sid" value="<?= $sid ?>"><input type="hidden" name="find" id="mk-bulk-find" value="">
        <label class="small"><input type="checkbox" id="mk-all"> Select all shown</label>
        <button class="btn sm primary" type="submit" id="mk-add" disabled>➕ Add selected to applications</button>
      </form>
      <?php endif; ?>
    </div>
    <div class="empty" id="mk-none" hidden>No programme matches this search.</div>
    <?php endif; ?>

    <?php foreach ($saved as $uni => $rows): ?>
      <div class="mk-uni">
        <header><b>🏛 <?= h($uni) ?></b><span class="small muted"><?= count($rows) ?> programme<?= count($rows) === 1 ? '' : 's' ?> · best <?= (int)$rows[0]['fit'] ?>%</span></header>
        <?php foreach ($rows as $r): $onList = $short[mb_strtolower((string)$r['university']) . '|' . mb_strtolower((string)$r['programme'])] ?? null; ?>
          <?php $cmp = array_column($r['compare'], 'state', 'what'); ?>
          <div class="mk-p" id="p<?= (int)$r['programme_id'] ?>" data-text="<?= h(mb_strtolower($r['programme'] . ' ' . $uni)) ?>" data-grp="<?= h($r['grp']) ?>"
               data-open="<?= ($cmp['Admission'] ?? '') === 'pass' ? 1 : 0 ?>" data-cgpa="<?= ($cmp['CGPA'] ?? '') === 'pass' ? 1 : 0 ?>" data-new="<?= $onList ? 0 : 1 ?>">
            <div class="mk-p-top">
              <label class="nm mk-pick"><?php if ($canShort && !$onList): ?><input type="checkbox" name="pids[]" value="<?= (int)$r['programme_id'] ?>" form="mk-bulk" class="mk-cb" aria-label="Select <?= h($r['programme']) ?>"><?php endif; ?><?= h($r['programme']) ?></label>
              <span class="mk-actions" style="display:flex;gap:6px;align-items:center;flex-wrap:wrap">
                <span class="mk-fit"><span><i style="width:<?= (int)$r['fit'] ?>%"></i></span><?= (int)$r['fit'] ?>%</span>
                <span class="pill sm <?= $grpTone[$r['grp']] ?? '' ?>"><?= h($grpName[$r['grp']] ?? $r['grp']) ?></span>
                <?php if ($r['apply_link']): ?><a class="btn sm ghost" href="<?= h($r['apply_link']) ?>" target="_blank" rel="noopener noreferrer">Apply ↗</a><?php endif; ?>
                <?php if ($onList): ?><span class="pill sm ok">In applications · <?= h($onList) ?></span>
                <?php elseif ($canShort): ?><form method="post" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="shortlist"><input type="hidden" name="sid" value="<?= $sid ?>"><input type="hidden" name="pid" value="<?= (int)$r['programme_id'] ?>"><button class="btn sm">➕ Add to applications</button></form><?php endif; ?>
              </span>
            </div>
            <div class="mk-chips"><?php foreach ($r['compare'] as $c): ?><span class="mk-chip"><?= $icon($c['state']) ?><?= h($c['what']) ?></span><?php endforeach; ?></div>
            <details>
              <summary>Student ↔ programme — what is the same</summary>
              <table class="mk-cmp"><thead><tr><th></th><th>Student</th><th>Programme</th><th>Result</th></tr></thead><tbody>
                <?php foreach ($r['compare'] as $c): ?><tr><td><?= h($c['what']) ?></td><td><?= h($c['student']) ?></td><td><?= h(mb_strimwidth((string)$c['programme'], 0, 160, '…')) ?></td><td><?= $icon($c['state']) ?> <small style="display:inline"><?= h($c['note']) ?></small></td></tr><?php endforeach; ?>
              </tbody></table>
              <?php $todo = array_filter($r['checks'], fn($c) => $c['state'] !== 'pass' && !in_array($c['check'], ['gpa', 'english', 'academic relevance', 'Admission window'], true));
                    if ($todo): ?><p class="small" style="margin:8px 0 0"><b>Also check:</b> <?= h(implode(' · ', array_map(fn($c) => $c['reason'], $todo))) ?></p><?php endif; ?>
            </details>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
  </section>
</div>
<script>
(function () {
  var find = document.getElementById('mk-find'); if (!find) return;
  var grp = document.getElementById('mk-grp'), show = document.getElementById('mk-show'), count = document.getElementById('mk-count');
  var all = document.getElementById('mk-all'), add = document.getElementById('mk-add'), none = document.getElementById('mk-none'), bf = document.getElementById('mk-bulk-find');
  var items = Array.prototype.slice.call(document.querySelectorAll('.mk-p[data-text]'));
  var names = items.map(function (el) { var n = el.querySelector('.mk-pick'); return { el: n, html: n.innerHTML, text: n.textContent }; });
  function esc(t) { return t.replace(/[&<>"]/g, function (c) { return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]; }); }
  function apply() {
    var words = find.value.toLowerCase().trim().split(/\s+/).filter(Boolean), g = grp.value, sh = show.value, shown = 0;
    items.forEach(function (el, i) {
      var ok = words.every(function (w) { return el.dataset.text.indexOf(w) !== -1; })
        && (!g || el.dataset.grp === g) && (!sh || (sh === 'open' && el.dataset.open === '1') || (sh === 'new' && el.dataset.new === '1') || (sh === 'cgpa' && el.dataset.cgpa === '1'));
      el.hidden = !ok; if (ok) shown++;
      var cb = el.querySelector('.mk-cb'); if (!ok && cb) cb.checked = false;
      // highlight the words in the programme name (checkbox kept)
      var n = names[i], input = n.el.querySelector('input'), label = n.text;
      var out = esc(label);
      words.forEach(function (w) { out = out.replace(new RegExp('(' + w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&') + ')', 'ig'), '<mark class="mk-hl">$1</mark>'); });
      n.el.innerHTML = out; if (input) n.el.insertBefore(input, n.el.firstChild);
    });
    document.querySelectorAll('.mk-uni').forEach(function (u) { u.hidden = !u.querySelector('.mk-p[data-text]:not([hidden])'); });
    count.textContent = shown + ' of ' + items.length + ' programmes';
    none.hidden = shown !== 0; if (bf) bf.value = find.value; sync();
  }
  function sync() {
    if (!add) return;
    var vis = items.filter(function (el) { return !el.hidden; }).map(function (el) { return el.querySelector('.mk-cb'); }).filter(Boolean);
    var n = vis.filter(function (c) { return c.checked; }).length;
    items.forEach(function (el) { var c = el.querySelector('.mk-cb'); el.classList.toggle('sel', !!(c && c.checked)); });
    add.disabled = n === 0; add.textContent = n ? '➕ Add ' + n + ' selected to applications' : '➕ Add selected to applications';
    all.checked = vis.length > 0 && n === vis.length; all.indeterminate = n > 0 && n < vis.length; all.disabled = vis.length === 0;
  }
  [find, grp, show].forEach(function (x) { x.addEventListener('input', apply); x.addEventListener('change', apply); });
  if (all) all.addEventListener('change', function () { items.forEach(function (el) { var c = el.querySelector('.mk-cb'); if (c && !el.hidden) c.checked = all.checked; }); sync(); });
  document.addEventListener('change', function (e) { if (e.target.classList && e.target.classList.contains('mk-cb')) sync(); });
  var form = document.getElementById('mk-bulk');
  if (form) form.addEventListener('submit', function (e) {
    var n = items.filter(function (el) { var c = el.querySelector('.mk-cb'); return c && c.checked && !el.hidden; }).length;
    if (!n) { e.preventDefault(); return; }
    add.disabled = true; add.textContent = 'Adding ' + n + '…';
  });
  apply();
})();
</script>

<?php
elseif ($view === 'universities'):
    $code = mm_catalogue_code($fCountry) ?? (array_key_first($catalogue) ?? '');
    $uid = (int)get('uni');
    $ucols = array_column(db()->query('PRAGMA table_info(ur_universities)')->fetchAll(), 'name');
    $hasInfo = in_array('intakes', $ucols, true);
    $unis = $code ? q("SELECT u.*, COUNT(p.id) AS progs, SUM(CASE WHEN p.status = 'OPEN' THEN 1 ELSE 0 END) AS open_n,
                              SUM(CASE WHEN p.degree_level = 'MASTER' THEN 1 ELSE 0 END) AS ms, SUM(CASE WHEN p.degree_level = 'BACHELOR' THEN 1 ELSE 0 END) AS bs
                       FROM ur_universities u LEFT JOIN ur_programs p ON p.university_id = u.id AND COALESCE(p.status, '') != 'REMOVED'
                       WHERE u.country_code = ? GROUP BY u.id ORDER BY progs DESC, u.name", [$code])->fetchAll() : [];
?>
<section class="panel">
  <form method="get" class="toolbar" action="<?= h(url($self)) ?>">
    <input type="hidden" name="view" value="universities">
    <select name="country" data-autosubmit aria-label="Country"><?php foreach ($catalogue as $c): ?><option <?= $c['code'] === $code ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?></select>
    <span class="count num" style="margin-left:auto"><?= count($unis) ?> universities</span>
  </form>
  <?php if ($uid && ($one = q('SELECT * FROM ur_universities WHERE id = ? AND country_code = ?', [$uid, $code])->fetch())):
        $progs = q("SELECT * FROM ur_programs WHERE university_id = ? ORDER BY CASE WHEN status = 'REMOVED' THEN 1 ELSE 0 END, degree_level DESC, name", [$uid])->fetchAll(); ?>
    <div class="mm-card">
      <header><div><b><?= h($one['name']) ?></b><small><?= h(trim(($one['city'] ?? '') . ' · ' . ($one['type'] ?: 'type not saved'), ' ·')) ?></small></div>
        <a class="btn sm ghost" href="<?= h($link(['view' => 'universities', 'country' => $fCountry])) ?>">← All universities</a></header>
      <?php if ($hasInfo): ?>
      <div class="mm-meta">
        <span><em>Status</em> <?= h($one['status'] ?: '—') ?></span><span><em>Portal</em> <?= h($one['portal_name'] ?: ($one['apply_method'] ?: '—')) ?></span>
        <span><em>Fee</em> <?= h($one['apply_fee'] ?: '—') ?></span><span><em>English</em> <?= h($one['english_required'] ?: '—') ?></span>
        <span><em>CGPA</em> <?= h($one['cgpa_required'] ?: '—') ?></span>
        <?php if (mm_link($one['apply_link'])): ?><span><a href="<?= h($one['apply_link']) ?>" target="_blank" rel="noopener noreferrer">Application portal ↗</a></span><?php endif; ?>
        <?php if (mm_link($one['website'])): ?><span><a href="<?= h($one['website']) ?>" target="_blank" rel="noopener noreferrer">Website ↗</a></span><?php endif; ?>
        <?php if (mm_link($one['video_link'])): ?><span><a href="<?= h($one['video_link']) ?>" target="_blank" rel="noopener noreferrer">How-to-apply video ↗</a></span><?php endif; ?>
      </div>
      <?php if ($one['intakes']): ?><p class="small" style="margin:8px 0 0"><b>Intakes:</b> <?= h($one['intakes']) ?></p><?php endif; ?>
      <?php if ($one['notes']): ?><p class="small muted" style="margin:4px 0 0"><?= h($one['notes']) ?></p><?php endif; ?>
      <?php endif; ?>
    </div>
    <div class="tbl"><table>
      <thead><tr><th>Programme</th><th>Level</th><th>Status</th><th>Opens</th><th>Deadline</th><th>CGPA</th><th>English</th><th>Requirements</th><th>Link</th></tr></thead>
      <tbody><?php foreach ($progs as $pr): ?>
        <tr style="<?= $pr['status'] === 'REMOVED' ? 'opacity:.55' : '' ?>"><td><b><?= h($pr['name']) ?></b></td><td><?= h($pr['degree_level']) ?></td>
          <td><span class="pill sm <?= $pr['status'] === 'OPEN' ? 'ok' : ($pr['status'] === 'REMOVED' ? 'bad' : '') ?>"><?= h($pr['status'] ?: '—') ?></span></td>
          <td><?= h($pr['application_opening_date'] ?: '—') ?></td><td><?= h($pr['deadline'] ?: '—') ?></td>
          <td><small><?= h(mb_strimwidth((string)($pr['cgpa_required'] ?: '—'), 0, 60, '…')) ?></small></td><td><small><?= h($pr['english_required'] ?: '—') ?></small></td>
          <td><small><?= h(mb_strimwidth((string)($pr['requirements_text'] ?: ''), 0, 90, '…')) ?></small></td>
          <td><?php if (mm_link($pr['apply_link'])): ?><a href="<?= h($pr['apply_link']) ?>" target="_blank" rel="noopener noreferrer">↗</a><?php endif; ?></td></tr>
      <?php endforeach; ?></tbody></table></div>
  <?php else: ?>
    <div class="tbl"><table>
      <thead><tr><th>University</th><th class="mm-n">Programmes</th><th class="mm-n">MS</th><th class="mm-n">BS</th><th class="mm-n">Marked open</th><?php if ($hasInfo): ?><th>Status</th><th>Portal</th><th>CGPA rule</th><th>English</th><?php endif; ?></tr></thead>
      <tbody><?php foreach ($unis as $un): ?>
        <tr><td><a href="<?= h($link(['view' => 'universities', 'country' => $fCountry, 'uni' => $un['id']])) ?>"><b><?= h($un['name']) ?></b></a><?= $un['type'] ? ' <small class="muted">' . h($un['type']) . '</small>' : '' ?></td>
          <td class="mm-n"><?= (int)$un['progs'] ?></td><td class="mm-n"><?= (int)$un['ms'] ?></td><td class="mm-n"><?= (int)$un['bs'] ?></td><td class="mm-n"><?= (int)$un['open_n'] ?></td>
          <?php if ($hasInfo): ?><td><?= $un['status'] ? '<span class="pill sm ' . ($un['status'] === 'OPEN' ? 'ok' : '') . '">' . h($un['status']) . '</span>' : '' ?></td><td><small><?= h($un['portal_name'] ?: ($un['apply_method'] ?? '')) ?></small></td>
          <td><small><?= h(mb_strimwidth((string)($un['cgpa_required'] ?? ''), 0, 50, '…')) ?></small></td><td><small><?= h($un['english_required'] ?? '') ?></small></td><?php endif; ?></tr>
      <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
</section>

<?php
endif; ?>
<?php page_end();
