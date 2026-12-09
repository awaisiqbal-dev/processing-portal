<?php
declare(strict_types=1);
// Admin → Daily Work Report. Three views:
//   officers (default)  overview per officer, then everything each officer did, student by student
//   country             per country: who logged in and what they did for that country's students
//   archive             all reports: every day with recorded work, to open any old day again
// Only people who logged in / worked that day are shown. The developer account is never shown: its work appears as Admin.
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/layout.php';
require_once APP . '/work_report.php';

$u = require_role('admin');

$view = in_array(get('view'), ['officers', 'country', 'archive'], true) ? get('view') : 'officers';
$date = (string)get('date');
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || strtotime($date) === false) $date = today();
if ($date > today()) $date = today();
$who = (int)get('officer') ?: null;
$month = preg_match('/^\d{4}-\d{2}$/', (string)get('month')) ? (string)get('month') : substr($date, 0, 7);
if ($month > date('Y-m')) $month = date('Y-m');

$link = fn(array $p) => url('admin/work_report.php?' . http_build_query(array_filter($p, fn($v) => $v !== null && $v !== '')));

if ($view !== 'archive') {
    $data = work_report_data($date, $who);
    $overview = work_report_overview($data);
    if (get('download') === 'xlsx') {
        require_once APP . '/xlsx_styled.php';
        log_action('Downloaded the Daily Work Report for ' . $date);
        if (!xlsx_styled_download('Daily_Work_Report_' . $date . '.xlsx', work_report_sheets($data, $overview, $date))) { http_response_code(500); exit('Excel could not be made on this server.'); }
        exit;
    }
    $byCountry = work_report_by_country($data);
    $working = array_filter($overview, fn($o) => $o['total'] > 0);
    $allStudents = [];
    foreach ($working as $o) $allStudents += $o['students'];
    $totals = array_fill_keys(array_keys(WR_CATS), 0);
    foreach ($working as $o) foreach ($o['cats'] as $c => $n) $totals[$c] += $n;
    $entries = array_sum(array_map(fn($o) => $o['total'], $working));
    $catCols = array_filter(array_keys(WR_CATS), fn($c) => $totals[$c] > 0);   // only columns that have something on that day
    $staffPick = array_filter($data['staff'], fn($s) => (int)$s['active'] === 1 && in_array($s['role'], ['processing_staff', 'officer', 'pms_lead', 'admin', 'super_admin', 'counselor'], true));
    uasort($staffPick, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    $sname = fn(int $id) => $data['staff'][$id]['name'] ?? ('#' . $id);
    $flags = function_exists('country_flags_map') ? country_flags_map() : [];
} else {
    $days = work_report_days($month);
    [$devIds, $adminId, $dropIds] = wr_developer_map();
    $names = [WR_ADMIN_ID => 'Admin'];
    foreach (q("SELECT id, name FROM users WHERE role != 'student'")->fetchAll() as $r) if (!isset($devIds[(int)$r['id']]) && !isset($dropIds[(int)$r['id']])) $names[(int)$r['id']] = $r['name'];
}
$isToday = $date === today();
$nice = date('l, j F Y', strtotime($date));

/** One officer's entries, student by student (used by both day views). */
$renderEntries = function (array $list) use (&$data) {
    $byStudent = [];
    foreach ($list as $e) $byStudent[$e['sid'] ?: 0][] = $e;
    uksort($byStudent, fn($a, $b) => ($a === 0) <=> ($b === 0) ?: strcmp($byStudent[$a][0]['at'], $byStudent[$b][0]['at']));
    if (!$byStudent) { echo '<p class="small muted" style="margin:0">Logged in — no changes recorded.</p>'; return; }
    foreach ($byStudent as $sid => $items) {
        $st = $sid ? ($data['students'][$sid] ?? ['Student #' . $sid, '']) : null; ?>
      <div class="wr-stu">
        <div class="wr-stu-h">
          <?php if ($st): ?><a href="<?= h(url('admin/student.php?id=' . $sid)) ?>"><b><?= h($st[0]) ?></b></a> <span class="small muted">#<?= (int)$sid ?><?= $st[1] !== '' ? ' · ' . h($st[1]) : '' ?></span>
          <?php else: ?><b>Other work</b> <span class="small muted">(not about one student)</span><?php endif; ?>
          <span class="small muted" style="margin-left:auto"><?= count($items) ?> <?= count($items) === 1 ? 'entry' : 'entries' ?></span>
        </div>
        <ul class="wr-list">
          <?php foreach ($items as $e): ?>
            <li>
              <span class="wr-time"><?= h($e['time']) ?></span>
              <span class="wr-cat wr-<?= h($e['cat']) ?>"><?= WR_CATS[$e['cat']][1] ?? '' ?> <?= h(WR_CATS[$e['cat']][0] ?? $e['cat']) ?></span>
              <div class="wr-what">
                <?= h($e['text']) ?>
                <?php if ($e['changes']): ?>
                  <table class="wr-ch"><?php foreach ($e['changes'] as [$lab, $old, $new]): ?>
                    <tr><td><?= h($lab) ?></td><td><?php if ($old !== ''): ?><s><?= h($old) ?></s> → <?php endif; ?><b><?= $new !== '' ? h($new) : '<span class="muted">(empty)</span>' ?></b></td></tr>
                  <?php endforeach; ?></table>
                <?php endif; ?>
                <?php if ($e['note'] !== ''): ?><div class="wr-note"><?= nl2br(h($e['note'])) ?></div><?php endif; ?>
              </div>
            </li>
          <?php endforeach; ?>
        </ul>
      </div>
<?php }
};
/** Count chips for one person. */
$chips = function (array $p) {
    $n = count($p['students']);
    echo '<span class="pill sm acc">' . $n . ' student' . ($n === 1 ? '' : 's') . '</span>';
    foreach ($p['cats'] as $c => $k) if ($k) echo '<span class="pill sm">' . WR_CATS[$c][1] . ' ' . $k . ' ' . h(mb_strtolower(WR_CATS[$c][0])) . '</span>';
    echo '<span class="small muted">' . ($p['signin'] ? 'signed in ' . h($p['signin']) . ' · ' : '') . ($p['first'] ? 'active ' . h($p['first'] . '–' . $p['last']) : '') . '</span>';
};

page_start('Daily Work Report', $u, PORTALS[$u['role']]['label']);
?>
<div class="panel-h" style="margin-bottom:1rem;">
  <div>
    <h1>Daily Work Report</h1>
    <?php if ($view === 'archive'): ?><p>All reports — every day's work is kept. Open any day to see who logged in and what they changed.</p>
    <?php else: ?><p>Who logged in on <b><?= h($nice) ?></b><?= $isToday ? ' (today, so far)' : '' ?> and what they did<?= $view === 'country' ? ', country by country' : ' — overview first, then each officer\'s work student by student' ?>.</p><?php endif; ?>
  </div>
  <?php if ($view !== 'archive'): ?>
  <div class="row-actions no-print">
    <a class="btn sm primary" href="<?= h($link(['view' => $view, 'date' => $date, 'officer' => $who, 'download' => 'xlsx'])) ?>">⬇ Excel</a>
    <button type="button" class="btn sm ghost" onclick="document.querySelectorAll('details.wr-off').forEach(d=>d.open=true);window.print()">🖨 Print / PDF</button>
  </div>
  <?php endif; ?>
</div>

<div class="no-print" style="display:flex; flex-wrap:wrap; gap:0.5rem; margin-bottom:1rem; border-bottom:1.5px solid var(--border); padding-bottom:0.5rem;">
  <a class="btn sm ghost" href="<?= h(url('admin/reports.php?tab=operations')) ?>">Operations &amp; Performance</a>
  <a class="btn sm primary" href="<?= h(url('admin/work_report.php')) ?>">Daily Work Report</a>
  <a class="btn sm ghost" href="<?= h(url('admin/reports.php?tab=monthly')) ?>">Monthly Archive</a>
  <a class="btn sm ghost" href="<?= h(url('admin/reports.php?tab=overview')) ?>">Processing Overview</a>
  <a class="btn sm ghost" href="<?= h(url('admin/pending_report.php')) ?>">Officer Pending Reports</a>
</div>

<div class="wr-views no-print" role="tablist">
  <a class="<?= $view === 'officers' ? 'on' : '' ?>" href="<?= h($link(['date' => $date, 'officer' => $who])) ?>">👤 Officer-wise</a>
  <a class="<?= $view === 'country' ? 'on' : '' ?>" href="<?= h($link(['view' => 'country', 'date' => $date, 'officer' => $who])) ?>">🌍 Country-wise</a>
  <a class="<?= $view === 'archive' ? 'on' : '' ?>" href="<?= h($link(['view' => 'archive', 'month' => substr($date, 0, 7)])) ?>">🗂 All reports</a>
</div>

<?php if ($view === 'archive'): /* ------------------------------------------------ all reports */
    $pm = date('Y-m', strtotime($month . '-01 -1 month'));
    $nm = date('Y-m', strtotime($month . '-01 +1 month')); ?>
<section class="panel">
  <div class="panel-h">
    <div><h2>Reports of <?= h(date('F Y', strtotime($month . '-01'))) ?></h2><p><?= count($days) ?> days with work. Click a day to open its report.</p></div>
    <div class="row-actions no-print">
      <a class="btn sm ghost" href="<?= h($link(['view' => 'archive', 'month' => $pm])) ?>">◀ <?= h(date('M Y', strtotime($pm . '-01'))) ?></a>
      <?php if ($month < date('Y-m')): ?><a class="btn sm ghost" href="<?= h($link(['view' => 'archive', 'month' => $nm])) ?>"><?= h(date('M Y', strtotime($nm . '-01'))) ?> ▶</a><?php endif; ?>
    </div>
  </div>
  <?php if (!$days): ?><p class="muted">No work was recorded in this month.</p><?php else: ?>
  <div class="tbl"><table>
    <thead><tr><th>Day</th><th class="num">People logged in</th><th class="num">Things done</th><th>Who worked most</th><th class="no-print">Open</th></tr></thead>
    <tbody>
    <?php foreach ($days as $d): arsort($d['people']); $top = array_slice($d['people'], 0, 4, true); ?>
      <tr>
        <td><a href="<?= h($link(['date' => $d['date']])) ?>"><b><?= h(date('D j M Y', strtotime($d['date']))) ?></b></a><?= $d['date'] === today() ? ' <span class="pill sm acc">today</span>' : '' ?></td>
        <td class="num"><?= count($d['people']) ?></td>
        <td class="num"><b><?= (int)$d['total'] ?></b></td>
        <td class="wrap small"><?php foreach ($top as $uid => $n): ?><span class="pill sm"><?= h($names[$uid] ?? ('#' . $uid)) ?> · <?= (int)$n ?></span> <?php endforeach; ?><?= count($d['people']) > 4 ? '<span class="muted">+' . (count($d['people']) - 4) . ' more</span>' : '' ?></td>
        <td class="no-print nowrap"><a class="btn sm ghost" href="<?= h($link(['date' => $d['date']])) ?>">Officer-wise</a> <a class="btn sm ghost" href="<?= h($link(['view' => 'country', 'date' => $d['date']])) ?>">Country-wise</a> <a class="btn sm ghost" href="<?= h($link(['date' => $d['date'], 'download' => 'xlsx'])) ?>">⬇ Excel</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>

<?php else: /* ------------------------------------------------ one day */ ?>
<section class="panel no-print" style="padding:0.85rem 1.1rem; margin-bottom:1rem;">
  <form method="get" action="<?= h(url('admin/work_report.php')) ?>" class="wr-filter">
    <?php if ($view !== 'officers'): ?><input type="hidden" name="view" value="<?= h($view) ?>"><?php endif; ?>
    <a class="btn sm ghost" href="<?= h($link(['view' => $view === 'officers' ? null : $view, 'date' => date('Y-m-d', strtotime($date . ' -1 day')), 'officer' => $who])) ?>" title="Day before">◀</a>
    <input type="date" name="date" value="<?= h($date) ?>" max="<?= h(today()) ?>" aria-label="Day">
    <?php if (!$isToday): ?><a class="btn sm ghost" href="<?= h($link(['view' => $view === 'officers' ? null : $view, 'date' => date('Y-m-d', strtotime($date . ' +1 day')), 'officer' => $who])) ?>" title="Next day">▶</a><?php endif; ?>
    <select name="officer" aria-label="Officer">
      <option value="">Everyone</option>
      <?php foreach ($staffPick as $id => $s): ?><option value="<?= (int)$id ?>" <?= $who === (int)$id ? 'selected' : '' ?>><?= h($s['name']) ?> — <?= h(wr_team_label($s)) ?></option><?php endforeach; ?>
    </select>
    <button class="btn sm primary" type="submit">Show</button>
    <?php if (!$isToday || $who): ?><a class="btn sm ghost" href="<?= h($link(['view' => $view === 'officers' ? null : $view])) ?>">Today · everyone</a><?php endif; ?>
  </form>
</section>

<div class="kpis kpi-glow" style="margin-bottom:1rem;">
  <div class="kpi kg kg-blue"><span class="kg-ic">👥</span><div class="l">People logged in</div><div class="v"><?= count($overview) ?></div><div class="s"><?= count($working) ?> made changes</div></div>
  <div class="kpi kg kg-violet"><span class="kg-ic">🎓</span><div class="l">Students worked on</div><div class="v"><?= count($allStudents) ?></div><div class="s"><?= $totals['added'] ?> new students added</div></div>
  <div class="kpi kg kg-teal"><span class="kg-ic">🧾</span><div class="l">Things done</div><div class="v"><?= $entries ?></div><div class="s">edits, documents, remarks, steps …</div></div>
  <div class="kpi kg kg-amber"><span class="kg-ic">💬</span><div class="l">Remarks &amp; calls</div><div class="v"><?= $totals['remarks'] + $totals['calls'] ?></div><div class="s"><?= $totals['remarks'] ?> remarks · <?= $totals['calls'] ?> calls / messages</div></div>
  <div class="kpi kg kg-green"><span class="kg-ic">🌍</span><div class="l">Countries worked on</div><div class="v"><?= count(array_filter(array_keys($byCountry), fn($c) => $c !== '')) ?></div><div class="s"><?= $totals['documents'] ?> document entries</div></div>
</div>

<?php if (!$overview): ?>
  <section class="panel"><p class="muted">Nobody<?= $who ? ' (' . h($sname($who)) . ')' : '' ?> logged in or worked on this day<?= $isToday ? ' yet' : '' ?>.</p></section>

<?php elseif ($view === 'country'): /* ------------------------------------------------ country-wise */ ?>
  <?php foreach ($byCountry as $c => $g): $cid = 'c' . substr(md5($c), 0, 8); ?>
  <section class="panel wr-country">
    <div class="panel-h">
      <div><h2><?= $c !== '' ? ($flags[$c] ?? '') . ' ' . h($c) : 'Other work' /* the flag is the portal's own flag markup */ ?></h2>
        <p><?= count($g['people']) ?> <?= count($g['people']) === 1 ? 'person' : 'people' ?> logged in · <?= count($g['students']) ?> student<?= count($g['students']) === 1 ? '' : 's' ?> worked on · <?= (int)$g['total'] ?> things done<?= $c === '' ? ' · work not about one student, and people with no country set' : '' ?></p></div>
    </div>
    <div class="tbl"><table class="wr-ov">
      <thead><tr><th>Officer</th><th>Signed in</th><th>Active</th><th class="num">Students</th>
        <?php foreach ($catCols as $k): ?><th class="num" title="<?= h(WR_CATS[$k][0]) ?>"><?= WR_CATS[$k][1] ?> <?= h(WR_CATS[$k][0]) ?></th><?php endforeach; ?><th class="num">Total</th></tr></thead>
      <tbody>
      <?php foreach ($g['people'] as $p): $s = $data['staff'][$p['uid']] ?? null; ?>
        <tr>
          <td><a href="#<?= $cid ?>-<?= (int)$p['uid'] ?>" data-wr-open="<?= $cid ?>-<?= (int)$p['uid'] ?>"><b><?= h($sname($p['uid'])) ?></b></a><div class="small muted"><?= h($s ? wr_team_label($s) : '') ?></div></td>
          <td><?= h($p['signin'] ?? '—') ?></td>
          <td class="small"><?= h($p['first'] ? $p['first'] . ($p['last'] !== $p['first'] ? ' – ' . $p['last'] : '') : '—') ?></td>
          <td class="num"><b><?= count($p['students']) ?></b></td>
          <?php foreach ($catCols as $k): ?><td class="num <?= $p['cats'][$k] ? '' : 'muted' ?>"><?= $p['cats'][$k] ?: '·' ?></td><?php endforeach; ?>
          <td class="num"><b><?= $p['total'] ?></b><?= $p['total'] ? '' : '<div class="small muted">logged in only</div>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table></div>
    <?php foreach ($g['people'] as $p): if (!$p['total']) continue;
        $mine = array_values(array_filter($data['events'], fn($e) => $e['uid'] === $p['uid'] && $e['cat'] !== 'session' && $e['country'] === $c)); ?>
      <details class="wr-off" id="<?= $cid ?>-<?= (int)$p['uid'] ?>" <?= $who ? 'open' : '' ?>>
        <summary><span class="wr-name"><?= h($sname($p['uid'])) ?></span><span class="small muted"><?= $c !== '' ? 'in ' . h($c) : 'other work' ?></span><span class="wr-chips"><?php $chips($p); ?></span></summary>
        <div class="wr-body"><?php $renderEntries($mine); ?></div>
      </details>
    <?php endforeach; ?>
  </section>
  <?php endforeach; ?>

<?php else: /* ------------------------------------------------ officer-wise */ ?>
<section class="panel">
  <div class="panel-h"><div><h2>Overview — officer by officer</h2><p>Everyone who logged in. Click a name to open that officer's detailed report.</p></div></div>
  <div class="tbl"><table class="wr-ov">
    <thead><tr><th>Officer</th><th>Signed in</th><th>Active</th><th class="num">Students</th>
      <?php foreach ($catCols as $c): ?><th class="num" title="<?= h(WR_CATS[$c][0]) ?>"><?= WR_CATS[$c][1] ?> <?= h(WR_CATS[$c][0]) ?></th><?php endforeach; ?>
      <th class="num">Total</th></tr></thead>
    <tbody>
    <?php $max = max(1, max(array_map(fn($o) => $o['total'], $overview))); foreach ($overview as $o): $s = $data['staff'][$o['uid']] ?? null; ?>
      <tr>
        <td><a href="#o<?= (int)$o['uid'] ?>" data-wr-open="o<?= (int)$o['uid'] ?>"><b><?= h($sname($o['uid'])) ?></b></a><div class="small muted"><?= h($s ? wr_team_label($s) : '') ?></div></td>
        <td><?= h($o['signin'] ?? '—') ?></td>
        <td class="small"><?= h($o['first'] . ($o['last'] !== $o['first'] ? ' – ' . $o['last'] : '')) ?></td>
        <td class="num"><b><?= count($o['students']) ?></b></td>
        <?php foreach ($catCols as $c): ?><td class="num <?= $o['cats'][$c] ? '' : 'muted' ?>"><?= $o['cats'][$c] ?: '·' ?></td><?php endforeach; ?>
        <td class="num"><b><?= $o['total'] ?></b><?= $o['total'] ? '<div class="wr-bar"><span style="width:' . round($o['total'] / $max * 100) . '%"></span></div>' : '<div class="small muted">logged in only</div>' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</section>

<section class="panel">
  <div class="panel-h"><div><h2>Detailed report</h2><p>Everything each officer did, grouped by student, with the changes (old → new).</p></div>
    <div class="row-actions no-print"><button type="button" class="btn sm ghost" onclick="document.querySelectorAll('details.wr-off').forEach(d=>d.open=true)">Open all</button><button type="button" class="btn sm ghost" onclick="document.querySelectorAll('details.wr-off').forEach(d=>d.open=false)">Close all</button></div></div>
  <?php foreach ($overview as $o):
      $mine = array_values(array_filter($data['events'], fn($e) => $e['uid'] === $o['uid'] && $e['cat'] !== 'session'));
      $s = $data['staff'][$o['uid']] ?? null; ?>
    <details class="wr-off" id="o<?= (int)$o['uid'] ?>" <?= $who || count($overview) === 1 ? 'open' : '' ?>>
      <summary><span class="wr-name"><?= h($sname($o['uid'])) ?></span><span class="small muted"><?= h($s ? wr_team_label($s) : '') ?></span><span class="wr-chips"><?php $chips($o); ?></span></summary>
      <div class="wr-body"><?php $renderEntries($mine); ?></div>
    </details>
  <?php endforeach; ?>
</section>
<?php endif; ?>
<?php endif; ?>

<style>
  .wr-views { display: flex; gap: 6px; margin-bottom: 1rem; flex-wrap: wrap; }
  .wr-views a { padding: 8px 14px; border-radius: 999px; border: 1px solid var(--line); background: var(--surface); text-decoration: none; color: var(--fg); font-weight: 600; font-size: 13.5px; }
  .wr-views a.on { background: var(--brand-trust, #1392CB); border-color: transparent; color: #fff; }
  .wr-filter { display: flex; flex-wrap: wrap; gap: .5rem; align-items: center; }
  .wr-filter input[type=date], .wr-filter select { padding: .4rem .6rem; }
  .wr-filter select { min-width: 240px; }
  table.wr-ov td { vertical-align: middle; }
  table.wr-ov th.num, table.wr-ov td.num { text-align: center; }
  .wr-bar { height: 4px; background: var(--line); border-radius: 4px; margin-top: 4px; min-width: 60px; }
  .wr-bar span { display: block; height: 100%; background: var(--brand-trust, #1392CB); border-radius: 4px; }
  .wr-country .tbl { margin-bottom: 8px; }
  details.wr-off { border: 1px solid var(--line); border-radius: 12px; margin: 10px 0; background: var(--surface); }
  details.wr-off > summary { cursor: pointer; padding: 12px 14px; display: flex; flex-wrap: wrap; gap: 8px 12px; align-items: center; list-style: none; }
  details.wr-off > summary::-webkit-details-marker { display: none; }
  details.wr-off > summary::before { content: '▸'; color: var(--muted); transition: transform .15s; }
  details.wr-off[open] > summary::before { transform: rotate(90deg); }
  details.wr-off[open] > summary { border-bottom: 1px solid var(--line); }
  .wr-name { font-weight: 700; font-size: 15px; }
  .wr-chips { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin-left: auto; }
  .wr-body { padding: 10px 14px 14px; display: grid; gap: 10px; }
  .wr-stu { border: 1px solid var(--line); border-radius: 10px; overflow: hidden; }
  .wr-stu-h { display: flex; gap: 8px; align-items: baseline; padding: 8px 12px; background: var(--surface-2, #f6f8fa); }
  .wr-stu-h a { text-decoration: none; color: var(--fg); }
  .wr-list { list-style: none; margin: 0; padding: 0; }
  .wr-list li { display: grid; grid-template-columns: 52px 150px 1fr; gap: 10px; padding: 8px 12px; border-top: 1px solid var(--line); font-size: 13.5px; align-items: start; }
  .wr-list li:first-child { border-top: 0; }
  .wr-time { font-variant-numeric: tabular-nums; color: var(--muted); font-weight: 600; }
  .wr-cat { font-size: 12px; padding: 2px 8px; border-radius: 999px; background: #eef3f8; color: #33506b; justify-self: start; white-space: nowrap; }
  .wr-cat.wr-added { background: #e9f7ef; color: #14632f; } .wr-cat.wr-documents { background: #eaf4ff; color: #1f5fa8; }
  .wr-cat.wr-remarks, .wr-cat.wr-calls { background: #fff6e0; color: #7a5300; } .wr-cat.wr-stages { background: #f1ecff; color: #5b3fb0; }
  .wr-cat.wr-assign { background: #fdecec; color: #9b1c1c; } .wr-cat.wr-applications, .wr-cat.wr-payments { background: #e8f8f6; color: #0f6b62; }
  table.wr-ch { width: auto; margin-top: 4px; font-size: 12.5px; }
  table.wr-ch td { padding: 2px 10px 2px 0; border: 0; white-space: normal; vertical-align: top; }
  table.wr-ch td:first-child { color: var(--muted); white-space: nowrap; }
  table.wr-ch s { color: #9b1c1c; }
  .wr-note { margin-top: 4px; padding: 6px 9px; background: var(--surface-2, #f6f8fa); border-left: 3px solid var(--line); border-radius: 6px; white-space: normal; }
  @media (max-width: 760px) { .wr-list li { grid-template-columns: 46px 1fr; } .wr-list .wr-what { grid-column: 1 / -1; } .wr-chips { margin-left: 0; } }
  @media print { details.wr-off > summary::before { content: ''; } .wr-stu { break-inside: avoid; } }
</style>
<script>
  document.querySelectorAll('[data-wr-open]').forEach(function (a) {
    a.addEventListener('click', function () { var d = document.getElementById(a.getAttribute('data-wr-open')); if (d) d.open = true; });
  });
  if (location.hash) { var d = document.getElementById(location.hash.slice(1)); if (d && d.tagName === 'DETAILS') d.open = true; }
</script>
<?php page_end();
