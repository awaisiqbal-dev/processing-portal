<?php
declare(strict_types=1);
require __DIR__ . '/../app/bootstrap.php';
require APP . '/layout.php';
$u = require_role('admin');
$isSuper = ($u['role'] === 'super_admin');
$id = (int)(get('id') ?: post('id'));
$t = q("SELECT * FROM users WHERE id = ? AND role != 'student'", [$id])->fetch();
if ($t && (int)($t['hidden'] ?? 0) === 1 && (int)$t['id'] !== (int)$u['id']) $t = false;   // hidden developer account: not shown to anyone else
if (!$t) { http_response_code(404); exit('Person not found.'); }
$self = (int)$t['id'] === (int)$u['id'];
$canSecurity = !$self && $t['role'] !== 'super_admin' && ($isSuper || (user_can($u, 'staff.manage') && !is_admin_role($t['role'])));
$back = 'admin/staff_member.php?id=' . $id;
// Admin and Super Admin can correct anyone's name; only the Super Admin can rename the Super Admin.
$canRename = in_array($u['role'], ['admin', 'super_admin'], true) && ($isSuper || $t['role'] !== 'super_admin');

/** Copy a corrected staff name onto the student records that keep the name as text, so the new name shows everywhere. */
function staff_rename_sync(int $id, string $old, string $new): int {
    $n = 0;
    try {   // front-end officer name kept on the student
        $n += (int)q('SELECT COUNT(*) FROM students WHERE frontend_officer_id = ? AND COALESCE(frontend_officer_name, \'\') != ?', [$id, $new])->fetchColumn();
        q('UPDATE students SET frontend_officer_name = ? WHERE frontend_officer_id = ?', [$new, $id]);
    } catch (Throwable) {}
    try {   // counselor name typed on the student sheet: only where it still shows this person's old name
        $old = trim($old);
        if ($old !== '') {
            $sameName = (int)q("SELECT COUNT(*) FROM users WHERE id != ? AND role != 'student' AND LOWER(TRIM(name)) = LOWER(?)", [$id, $old])->fetchColumn();
            $w = $sameName ? 'assigned_counselor_id = ?' : '(assigned_counselor_id = ? OR assigned_counselor_id IS NULL)';
            $n += (int)q("SELECT COUNT(*) FROM students WHERE $w AND LOWER(TRIM(counselor)) = LOWER(?)", [$id, $old])->fetchColumn();
            q("UPDATE students SET counselor = ? WHERE $w AND LOWER(TRIM(counselor)) = LOWER(?)", [$new, $id, $old]);
        }
    } catch (Throwable) {}
    return $n;
}

if (is_post()) {
    csrf_check();
    $a = post('action');
    $res = ['ok' => false, 'error' => 'Unknown action.'];
    if ($a === 'details') {
        $res = update_staff_details($u, $id, $_POST);
        if ($res['ok']) {
            $newName = (string)q('SELECT name FROM users WHERE id = ?', [$id])->fetchColumn();
            if ($newName !== '' && $newName !== $t['name']) staff_rename_sync($id, (string)$t['name'], $newName);
        }
    } elseif ($a === 'rename') {
        $newName = trim((string)preg_replace('/\s+/u', ' ', (string)post('name')));
        if (!$canRename) {
            $res = ['ok' => false, 'error' => 'You cannot change this person’s name.'];
        } elseif (mb_strlen($newName) < 2 || mb_strlen($newName) > 150) {
            $res = ['ok' => false, 'error' => 'Type the full name (2 to 150 letters).'];
        } elseif ($newName === $t['name']) {
            $res = ['ok' => true, 'message' => 'The name is the same — nothing changed.'];
        } else {
            q('UPDATE users SET name = ? WHERE id = ?', [$newName, $id]);
            $moved = staff_rename_sync($id, (string)$t['name'], $newName);
            staff_log($id, 'details', 'Name: ' . $t['name'], $newName, 0, 'Name corrected', (int)$u['id']);
            log_action('Changed staff name (' . $t['username'] . '): ' . $t['name'] . ' → ' . $newName);
            $res = ['ok' => true, 'message' => 'Name changed to ' . $newName . '. It now shows everywhere' . ($moved ? ' (' . $moved . ' student records updated)' : '') . '.'];
        }
    } elseif ($a === 'role') {
        $res = change_staff_role($u, $id, (string)post('role'), post('department') ?: null, [
            'students' => post('students'), 'to_frontend' => post('to_frontend'), 'to_backend' => post('to_backend'),
            'to_counselor' => post('to_counselor'), 'to_lead' => post('to_lead'), 'note' => post('note'),
            'perms' => $_POST['perms'] ?? [],
        ]);
    } elseif ($a === 'officer_country') {
        $res = set_officer_country($u, $id, (string)post('officer_country'));
    } elseif ($a === 'transfer') {
        $res = transfer_cases($u, $id, (int)post('to'), (string)post('which'), (array)($_POST['sids'] ?? []), (string)post('note'), (string)post('move_country'));
    } elseif ($a === 'reader_access') {
        require_once APP . '/reader.php';
        $want = [];
        foreach ((array)($_POST['ur'] ?? []) as $code => $lvl) if (in_array($lvl, ['view', 'manage'], true)) $want[(string)$code] = $lvl;
        $res = reader_set_access($u, $id, $want);
    } elseif ($a === 'report_view') {
        $res = set_report_view_right($u, $id, post('on') === '1');
    } elseif ($a === 'access') {
        $res = set_staff_permissions($u, $id, $_POST['perms'] ?? []);
    } elseif ($a === 'countries') {
        $res = set_extra_countries($u, $id, (array)($_POST['countries'] ?? []));
    } elseif ($a === 'reset' && $canSecurity) {
        $pw = random_password(12);
        q('UPDATE users SET password_hash = ?, must_change_password = 1 WHERE id = ?', [password_hash($pw, PASSWORD_DEFAULT), $id]);
        log_action('Reset password for ' . $t['username']);
        staff_log($id, 'password', null, 'Password reset', 0, null, (int)$u['id']);
        $_SESSION['new_cred'] = ['name' => $t['name'], 'username' => $t['username'], 'password' => $pw, 'role' => $t['role'], 'phone' => $t['phone'] ?? null, 'email' => $t['email'] ?? null];
        redirect($back . '#security');
    } elseif ($a === 'toggle' && $canSecurity) {
        $res = toggle_staff_active($u, $id);
        if ($res['ok']) staff_log($id, 'status', null, $res['active'] ? 'Enabled' : 'Disabled', 0, null, (int)$u['id']);
    } elseif ($a === 'signout' && $canSecurity) {
        $res = force_sign_out($u, $id);
    } elseif (in_array($a, ['reset', 'toggle', 'signout'], true)) {
        $res = ['ok' => false, 'error' => 'You cannot do that for this person.'];
    }
    flash($res['ok'] ? ($res['message'] ?? 'Saved.') : ($res['error'] ?? 'Could not save.'), $res['ok'] ? 'ok' : 'bad');
    redirect($back . match ($a) { 'role' => '#role', 'transfer' => '#transfer', 'reader_access' => '#reader', 'access', 'report_view' => '#access', 'details', 'rename' => '#details', 'countries' => '#countries', default => '#security' });
}

$cred = $_SESSION['new_cred'] ?? null; unset($_SESSION['new_cred']);
$t = q('SELECT * FROM users WHERE id = ?', [$id])->fetch();
$role = $t['role'] === 'officer' ? 'processing_staff' : $t['role'];
$dept = $t['department'] ?: 'backend';
$load = staff_caseload($id);
$perms = user_perms($t);
$history = staff_history($id);
$opts = staff_options();
$leads = array_values(array_filter($opts['pms_lead'], fn($o) => (int)$o['id'] !== $id));
$feOpts = array_values(array_filter($opts['frontend'], fn($o) => (int)$o['id'] !== $id));
$beOpts = array_values(array_filter($opts['backend'], fn($o) => (int)$o['id'] !== $id));
$cnOpts = array_values(array_filter($opts['counselor'], fn($o) => (int)$o['id'] !== $id));
/** <option>s for "who gets the students": the whole processing team, grouped Front End / Back End. */
$teamOptions = function () use ($feOpts, $beOpts): string {
    $home = staff_home_countries();
    $g = fn(string $label, array $list) => $list ? '<optgroup label="' . h($label) . '">' . implode('', array_map(fn($o) => '<option value="' . (int)$o['id'] . '" data-country="' . h($home[(int)$o['id']] ?? '') . '">' . h($o['name']) . ($o['role'] === 'pms_lead' ? ' (PMS Lead)' : '') . '</option>', $list)) . '</optgroup>' : '';
    return $g('Front End', $feOpts) . $g('Back End', $beOpts);
};
$caseRows = is_officer_like_role($t['role']) ? q("SELECT id, name, country, CASE WHEN frontend_officer_id = ? THEN 'FE' ELSE '' END AS fe, CASE WHEN officer_id = ? THEN 'BE' ELSE '' END AS be FROM students WHERE frontend_officer_id = ? OR officer_id = ? ORDER BY name COLLATE NOCASE", [$id, $id, $id, $id])->fetchAll() : [];
$canTransfer = $caseRows && can_change_assignments($u);
$adminTaken = (bool)q("SELECT 1 FROM users WHERE role = 'admin' AND id != ?", [$id])->fetchColumn();
$officerLike = is_officer_like_role($t['role']);
$wa = wa_link($t['phone'] ?? null);
$editable = $isSuper && $t['role'] !== 'super_admin';
$kindIcon = ['created' => '✨', 'role' => '🔁', 'team' => '↔', 'access' => '🔑', 'details' => '✎', 'status' => '⏻', 'password' => '🔒'];

page_start($t['name'] . ' · Team', $u, PORTALS[$u['role']]['label']);
?>
<p><a href="<?= h(url('admin/staff.php')) ?>">← Team</a></p>

<?php if ($cred): $msg = login_message($cred['name'], $cred['username'], $cred['password']); $wl = wa_link($cred['phone'] ?? null, $msg); ?>
<div class="cred" role="status">
  <b>New password for <?= h($cred['name']) ?></b>
  <div>Username: <code><?= h($cred['username']) ?></code> · Temporary password: <code><?= h($cred['password']) ?></code></div>
  <div class="row-actions" style="margin-top:6px">
    <button type="button" class="btn sm" data-copy-text="<?= h($msg) ?>">📋 Copy login message</button>
    <?php if ($wl): ?><a class="btn sm primary" href="<?= h($wl) ?>" target="_blank" rel="noopener noreferrer">💬 Send on WhatsApp</a><?php endif; ?>
    <?php if (!empty($cred['email'])): ?><a class="btn sm" href="mailto:<?= h($cred['email']) ?>?subject=<?= rawurlencode('Your ScholarshipHive portal password') ?>&body=<?= rawurlencode($msg) ?>">✉ Email</a><?php endif; ?>
  </div>
  <p class="small">Shown only once.</p>
</div>
<?php endif; ?>

<section class="panel member-head">
  <span class="avatar lg"><?= h(user_initials($t['name'])) ?></span>
  <div class="member-main">
    <h1><?= h($t['name']) ?> <?= $self ? '<span class="pill sm">You</span>' : '' ?></h1>
    <div class="order-tags">
      <span class="pill <?= is_admin_role($t['role']) ? 'ok' : ($t['role'] === 'counselor' ? 'acc' : '') ?>"><?= h(STAFF_ROLE_OPTIONS[$role] ?? role_label($role)) ?></span>
      <?php if ($officerLike): ?><span class="pill <?= $dept === 'frontend' ? 'acc' : '' ?>"><?= h(officer_team_label($t)) ?></span><?php endif; ?>
      <span class="pill <?= $t['active'] ? 'ok' : 'bad' ?>"><?= $t['active'] ? 'Active' : 'Disabled' ?></span>
      <?php if ($t['branch']): ?><span class="pill">📍 <?= h($t['branch']) ?></span><?php endif; ?>
    </div>
    <div class="small muted" style="margin-top:6px">
      <span class="mono"><?= h($t['username']) ?></span><?= $t['job_title'] ? ' · ' . h($t['job_title']) : '' ?>
      · Joined <?= h(fmt_date(substr((string)$t['created_at'], 0, 10)) ?: '—') ?>
      · Last sign-in <?= $t['last_login'] ? h(fmt_date(substr((string)$t['last_login'], 0, 10))) : 'never' ?>
    </div>
  </div>
  <div class="row-actions">
    <?php if ($canRename): ?><a class="btn sm" href="#details">✎ Edit name</a><?php endif; ?>
    <?php if (!empty($t['email'])): ?><a class="btn sm" href="mailto:<?= h($t['email']) ?>">✉ <?= h($t['email']) ?></a><?php endif; ?>
    <?php if ($wa): ?><a class="btn sm" href="<?= h($wa) ?>" target="_blank" rel="noopener noreferrer">💬 <?= h($t['phone']) ?></a><?php endif; ?>
    <?php if ($officerLike): ?><a class="btn sm primary" href="<?= h(url('admin/officers.php?id=' . $id)) ?>">Open caseload →</a><?php endif; ?>
  </div>
</section>

<div class="kpis" style="margin:14px 0">
  <div class="kpi"><div class="l">Front-end students</div><div class="v"><?= $load['frontend'] ?></div></div>
  <div class="kpi"><div class="l">Back-end students</div><div class="v"><?= $load['backend'] ?></div></div>
  <?php if ($load['counselor'] || $t['role'] === 'counselor'): ?><div class="kpi"><div class="l">Counselled students</div><div class="v"><?= $load['counselor'] ?></div></div><?php endif; ?>
  <?php if ($load['lead'] || $t['role'] === 'pms_lead'): ?><div class="kpi"><div class="l">Students as lead</div><div class="v"><?= $load['lead'] ?></div></div><?php endif; ?>
</div>

<div class="member-grid">
<section class="panel" id="details">
  <div class="panel-h"><h2>Details</h2><p><?= $editable ? 'Name, sign-in and contact. A new name shows everywhere — student files, sheets and lists.' : ($canRename ? 'You can correct the name — it shows everywhere at once. The rest only the Super Admin can change.' : 'Only the Super Admin can change these.') ?></p></div>
  <?php if (!$editable && $canRename): ?>
  <form method="post" class="fields" style="margin-bottom:10px">
    <?= csrf_field() ?><input type="hidden" name="action" value="rename"><input type="hidden" name="id" value="<?= $id ?>">
    <label class="f"><span>Full name</span><input name="name" id="staff-name" value="<?= h($t['name']) ?>" required minlength="2" maxlength="150"></label>
    <div class="f"><span>&nbsp;</span><button class="btn primary" type="submit">Save name</button></div>
  </form>
  <?php endif; ?>
  <form method="post" class="fields">
    <?= csrf_field() ?><input type="hidden" name="action" value="details"><input type="hidden" name="id" value="<?= $id ?>">
    <?php $ro = $editable ? '' : 'disabled'; ?>
    <?php if ($editable || !$canRename): ?><label class="f"><span>Full name</span><input name="name" id="staff-name" value="<?= h($t['name']) ?>" required maxlength="150" <?= $ro ?>></label><?php endif; ?>
    <label class="f"><span>Username</span><input name="username" value="<?= h($t['username']) ?>" required pattern="[a-z0-9._\-]{3,40}" <?= $ro ?>></label>
    <label class="f"><span>Email</span><input type="email" name="email" value="<?= h($t['email'] ?? '') ?>" required <?= $ro ?>></label>
    <label class="f"><span>WhatsApp number</span><input type="tel" name="phone" value="<?= h($t['phone'] ?? '') ?>" required placeholder="0300 1234567" <?= $ro ?>></label>
    <label class="f"><span>Branch</span><select name="branch" data-branch-select <?= $ro ?>><option value="">—</option><?= branch_options($t['branch'] ?? null, $editable) ?></select>
      <input name="branch_new" maxlength="40" placeholder="New branch name" data-branch-new hidden></label>
    <label class="f"><span>Job title</span><input name="job_title" value="<?= h($t['job_title'] ?? '') ?>" maxlength="80" <?= $ro ?>></label>
    <?php if ($editable): ?><div class="f"><span>&nbsp;</span><button class="btn primary" type="submit">Save details</button></div><?php endif; ?>
  </form>
</section>

<?php if ($editable && in_array($t['role'], ['processing_staff', 'officer'], true)): $oc = officer_country($t); $ocSet = json_decode((string)($t['countries'] ?? ''), true); ?>
<section class="panel" id="country">
  <div class="panel-h"><h2>Country they work on</h2><p>China has one Processing Officer per student (no Front End / Back End). Other countries keep the Front End / Back End teams.</p></div>
  <form method="post" class="fields">
    <?= csrf_field() ?><input type="hidden" name="action" value="officer_country"><input type="hidden" name="id" value="<?= $id ?>">
    <label class="f"><span>Country</span><select name="officer_country">
      <option value="">Not set<?= $oc && !$ocSet ? ' (works mostly on ' . h($oc) . ')' : '' ?></option>
      <?php foreach (portal_countries() as $c): ?><option value="<?= h($c) ?>" <?= is_array($ocSet) && in_array($c, $ocSet, true) ? 'selected' : '' ?>><?= h($c) ?><?= is_single_officer_country($c) ? ' — one officer per student' : '' ?></option><?php endforeach; ?>
    </select></label>
    <div class="f"><span>&nbsp;</span><button class="btn" type="submit">Save country</button></div>
  </form>
</section>
<?php endif; ?>

<?php if ($editable): ?>
<section class="panel" id="role">
  <div class="panel-h"><h2>Change role or team</h2><p>Promote, move between Front End and Back End, and decide what happens to their students. Every student move is written to that student’s assignment history.</p></div>
  <form method="post" data-role-wizard
        data-old-role="<?= h($role) ?>" data-old-dept="<?= h($dept) ?>"
        data-fe="<?= $load['frontend'] ?>" data-be="<?= $load['backend'] ?>" data-cn="<?= $load['counselor'] ?>" data-ld="<?= $load['lead'] ?>"
        data-be-taken="<?= $load['be_taken'] ?>" data-fe-taken="<?= $load['fe_taken'] ?>" data-name="<?= h($t['name']) ?>">
    <?= csrf_field() ?><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= $id ?>">
    <div class="role-cards compact" role="radiogroup" aria-label="New role">
      <?php foreach (STAFF_ROLE_OPTIONS as $rk => $rl): ?>
        <label class="role-card"><input type="radio" name="role" value="<?= $rk ?>" <?= $role === $rk ? 'checked' : '' ?> <?= $rk === 'admin' && $adminTaken ? 'disabled' : '' ?>><span><b><?= h($rl) ?></b><?php if ($role === $rk): ?><small>current</small><?php elseif ($rk === 'admin' && $adminTaken): ?><small>one Admin already exists</small><?php endif; ?></span></label>
      <?php endforeach; ?>
    </div>
    <div class="f" data-rw-team style="margin-top:12px"><span>Team</span>
      <div class="seg" role="radiogroup" aria-label="Team">
        <label><input type="radio" name="department" value="frontend" <?= $dept === 'frontend' ? 'checked' : '' ?>><span>Front End</span></label>
        <label><input type="radio" name="department" value="backend" <?= $dept !== 'frontend' ? 'checked' : '' ?>><span>Back End</span></label>
      </div>
    </div>

    <div class="rw-box" data-rw-students hidden>
      <b>Their students</b>
      <div class="rw-opts">
        <label class="check" data-opt="carry"><input type="radio" name="students" value="carry"> <span><span data-carry-text>Take their students along</span> <span class="pill sm ok">Recommended</span></span></label>
        <label class="check" data-opt="keep"><input type="radio" name="students" value="keep"> <span>Keep their students as they are</span></label>
        <label class="check" data-opt="handover"><input type="radio" name="students" value="handover"> <span data-handover-text>Hand their students over to a colleague</span></label>
      </div>
      <div class="fields" style="margin-top:8px">
        <label class="f" data-to="frontend"><span data-to-label>Front-end students go to</span>
          <select name="to_frontend"><option value="" data-empty>Choose who gets them…</option><?= $teamOptions() ?></select></label>
        <label class="f" data-to="backend"><span data-to-label>Back-end students go to</span>
          <select name="to_backend"><option value="" data-empty>Choose who gets them…</option><?= $teamOptions() ?></select></label>
        <label class="f" data-to="counselor"><span>Counselled students go to</span>
          <select name="to_counselor"><option value="">Leave without counselor</option><?php foreach ($cnOpts as $o): ?><option value="<?= (int)$o['id'] ?>"><?= h($o['name']) ?></option><?php endforeach; ?></select></label>
        <label class="f" data-to="lead"><span>Students they lead go to</span>
          <select name="to_lead"><option value="">Leave without lead</option><?php foreach ($leads as $o): ?><option value="<?= (int)$o['id'] ?>"><?= h($o['name']) ?></option><?php endforeach; ?></select></label>
      </div>
    </div>

    <div class="rw-box" data-rw-perms hidden>
      <b>Access</b> <span class="small muted">— they can always view everything; tick what they may also change</span>
      <div class="perm-grid" style="margin-top:8px">
        <?php foreach (PERMISSIONS as $pk => [$pl, $pd]): ?>
          <label class="perm"><input type="checkbox" name="perms[]" value="<?= h($pk) ?>" data-cur="<?= in_array($pk, $perms, true) ? 1 : 0 ?>" data-def-admin="<?= in_array($pk, ROLE_DEFAULT_PERMISSIONS['admin'], true) ? 1 : 0 ?>" data-def-pms_lead="<?= in_array($pk, ROLE_DEFAULT_PERMISSIONS['pms_lead'], true) ? 1 : 0 ?>" <?= in_array($pk, $perms, true) ? 'checked' : '' ?>><span><b><?= h($pl) ?></b><small><?= h($pd) ?></small></span></label>
        <?php endforeach; ?>
      </div>
    </div>

    <label class="f" style="margin-top:12px"><span>Reason / note <small class="muted">(saved in the history)</small></span><input name="note" maxlength="400" placeholder="e.g. Promoted after 6 months, moved to back end"></label>
    <p class="rw-summary" data-rw-summary></p>
    <button class="btn primary" type="submit" data-rw-submit>Apply change</button>
  </form>
</section>
<?php endif; ?>

<?php if (!in_array($t['role'], array_merge(CONFIGURABLE_PERM_ROLES, ['super_admin']), true) && in_array($u['role'], ['super_admin', 'admin'], true)):
    $rv = user_can($t, 'reports.officers_view'); ?>
<section class="panel" id="access">
  <div class="panel-h"><h2>Extra access</h2><p>Rights you can give on top of their role.</p></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="report_view"><input type="hidden" name="id" value="<?= $id ?>">
    <div class="perm-grid">
      <label class="perm"><input type="checkbox" name="on" value="1" <?= $rv ? 'checked' : '' ?>><span><b><?= h(PERMISSIONS['reports.officers_view'][0]) ?></b><small><?= h(PERMISSIONS['reports.officers_view'][1]) ?> It appears in their menu as Officer Pending Reports.</small></span></label>
    </div>
    <div class="actions" style="margin-top:12px"><button class="btn primary" type="submit">Save</button></div>
  </form>
</section>
<?php endif; ?>
<?php if (in_array($t['role'], CONFIGURABLE_PERM_ROLES, true)): ?>
<section class="panel" id="access">
  <div class="panel-h"><h2>Access</h2><p><?= h(STAFF_ROLE_OPTIONS[$role]) ?> can view every student, officer and report<?= $t['role'] === 'pms_lead' && extra_countries($id) ? ' of the countries they lead (' . h(implode(', ', extra_countries($id))) . ')' : '' ?>. <?= $isSuper ? 'Tick what they may also change.' : '' ?></p></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="access"><input type="hidden" name="id" value="<?= $id ?>">
    <div class="perm-grid">
      <label class="perm is-fixed"><input type="checkbox" checked disabled><span><b>View everything</b><small><?= $t['role'] === 'pms_lead' && extra_countries($id) ? 'Students, officers, pending tracker and dashboards of their countries.' : 'All students, officers, pending tracker and dashboards.' ?></small></span></label>
      <?php if ($t['role'] === 'pms_lead'): ?><label class="perm is-fixed"><input type="checkbox" checked disabled><span><b>Edit own students</b><small>Students where they are the front-end or back-end officer.</small></span></label><?php endif; ?>
      <?php foreach (PERMISSIONS as $pk => [$pl, $pd]): ?>
        <label class="perm"><input type="checkbox" name="perms[]" value="<?= h($pk) ?>" <?= in_array($pk, $perms, true) ? 'checked' : '' ?> <?= $isSuper ? '' : 'disabled' ?>><span><b><?= h($pl) ?></b><small><?= h($pd) ?></small></span></label>
      <?php endforeach; ?>
    </div>
    <?php if ($isSuper): ?><div class="actions" style="margin-top:12px"><button class="btn primary" type="submit">Save access</button></div><?php endif; ?>
  </form>
</section>
<?php endif; ?>

<?php if ($t['role'] === 'pms_lead'): $leadC = extra_countries($id); ?>
<section class="panel" id="countries">
  <div class="panel-h"><h2>Countries they lead</h2><p><?= $leadC ? 'They see only the students, officers and reports of the ticked countries.' : 'No country ticked yet, so they currently see every country. Tick one or more to limit them to those countries.' ?></p></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="countries"><input type="hidden" name="id" value="<?= $id ?>">
    <div class="perm-grid">
      <?php foreach (array_values(array_unique(array_merge(portal_countries(), all_countries()))) as $c): $on = in_array($c, $leadC, true); ?>
        <label class="perm"><input type="checkbox" name="countries[]" value="<?= h($c) ?>" <?= $on ? 'checked' : '' ?> <?= $isSuper ? '' : 'disabled' ?>><span><b><?= country_flag($c) ?> <?= h($c) ?></b><small><?= $on ? 'Leads this country' : 'No access' ?></small></span></label>
      <?php endforeach; ?>
    </div>
    <?php if ($isSuper): ?><div class="actions" style="margin-top:12px"><button class="btn primary" type="submit">Save countries</button></div><?php endif; ?>
  </form>
</section>
<?php endif; ?>

<?php if (!in_array($t['role'], ['super_admin', 'admin', 'pms_lead'], true)):
    $ownC = caseload_countries($id); $extraC = extra_countries($id); ?>
<section class="panel" id="countries">
  <div class="panel-h"><h2>Countries</h2><p>Which country's forms they see (Forms page and student profiles). Their own countries come from their students; tick more to give extra access.</p></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="countries"><input type="hidden" name="id" value="<?= $id ?>">
    <div class="perm-grid">
      <?php foreach (all_countries() as $c): $own = in_array($c, $ownC, true); ?>
        <label class="perm <?= $own ? 'is-fixed' : '' ?>"><input type="checkbox" name="countries[]" value="<?= h($c) ?>" <?= $own || in_array($c, $extraC, true) ? 'checked' : '' ?> <?= $own || !$isSuper ? 'disabled' : '' ?>><span><b><?= country_flag($c) ?> <?= h($c) ?></b><small><?= $own ? 'Own country (has students here)' : (in_array($c, $extraC, true) ? 'Extra access' : 'No access') ?></small></span></label>
      <?php endforeach; ?>
    </div>
    <?php if ($isSuper): ?><div class="actions" style="margin-top:12px"><button class="btn primary" type="submit">Save countries</button></div><?php endif; ?>
  </form>
</section>
<?php endif; ?>

<?php if ($canSecurity): ?>
<section class="panel" id="security">
  <div class="panel-h"><h2>Security</h2><p>One device at a time is enforced for every staff account.</p></div>
  <div class="sec-rows">
    <form method="post" class="sec-row"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="reset">
      <div><b>Reset password</b><div class="small muted">Creates a temporary password to send them. They set their own on next sign-in.</div></div>
      <button class="btn sm" type="submit">Reset password</button></form>
    <form method="post" class="sec-row"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="signout">
      <div><b>Sign out now</b><div class="small muted"><?= $t['session_started_at'] ? 'Signed in since ' . h(fmt_date(substr((string)$t['session_started_at'], 0, 10))) . ($t['session_ip'] ? ' from ' . h($t['session_ip']) : '') : 'No active sign-in recorded.' ?></div></div>
      <button class="btn sm" type="submit">Sign out</button></form>
    <form method="post" class="sec-row" onsubmit="return confirm('<?= $t['active'] ? 'Disable this account? They are signed out at once.' : 'Enable this account?' ?>')"><?= csrf_field() ?><input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="action" value="toggle">
      <div><b><?= $t['active'] ? 'Disable account' : 'Enable account' ?></b><div class="small muted"><?= $t['active'] ? 'Blocks sign-in. Their students stay assigned — hand them over first with “Change role or team” if needed.' : 'Lets them sign in again.' ?></div></div>
      <button class="btn sm <?= $t['active'] ? 'danger-ghost' : 'primary' ?>" type="submit"><?= $t['active'] ? 'Disable' : 'Enable' ?></button></form>
  </div>
</section>
<?php endif; ?>

<?php if (!in_array($t['role'], ['super_admin', 'admin', 'student'], true) && in_array($u['role'], ['super_admin', 'admin'], true)):
    require_once APP . '/reader.php';
    $urAll = reader_countries(false); $urMine = reader_access($t); ?>
<section class="panel" id="reader">
  <div class="panel-h"><div><h2>Admissions Reader</h2><p>Which countries' university requirements <?= h($t['name']) ?> can use. "Edit" also lets them run the reader, approve its changes and edit programmes for that country.</p></div></div>
  <form method="post">
    <?= csrf_field() ?><input type="hidden" name="action" value="reader_access"><input type="hidden" name="id" value="<?= $id ?>">
    <div class="tbl"><table><thead><tr><th>Country</th><th>No access</th><th>View</th><th>View + edit</th></tr></thead><tbody>
    <?php foreach ($urAll as $code => $name): $lvl = in_array($code, $urMine['manage'], true) ? 'manage' : (in_array($code, $urMine['view'], true) ? 'view' : ''); ?>
      <tr><td><b><?= h($name) ?></b></td>
        <td><input type="radio" name="ur[<?= h($code) ?>]" value="" <?= $lvl === '' ? 'checked' : '' ?> aria-label="No access to <?= h($name) ?>"></td>
        <td><input type="radio" name="ur[<?= h($code) ?>]" value="view" <?= $lvl === 'view' ? 'checked' : '' ?> aria-label="View <?= h($name) ?>"></td>
        <td><input type="radio" name="ur[<?= h($code) ?>]" value="manage" <?= $lvl === 'manage' ? 'checked' : '' ?> aria-label="View and edit <?= h($name) ?>"></td></tr>
    <?php endforeach; ?>
    </tbody></table></div>
    <div class="actions" style="margin-top:12px"><button class="btn primary" type="submit">Save</button></div>
  </form>
</section>
<?php endif; ?>
<?php if ($canTransfer): $nFe = count(array_filter($caseRows, fn($r) => $r['fe'])); $nBe = count(array_filter($caseRows, fn($r) => $r['be'])); ?>
<section class="panel" id="transfer">
  <div class="panel-h"><h2>Transfer cases</h2><p>Give <?= h($t['name']) ?>'s students to someone else, who carries on from where each case is (for example when someone leaves). Each move is kept in the student's history, and the new officer gets a notification.</p></div>
  <form method="post" class="stack" data-transfer-form data-country-move onsubmit="return confirm('Transfer the selected cases? The new officer will be notified.');">
    <?= csrf_field() ?><input type="hidden" name="action" value="transfer"><input type="hidden" name="id" value="<?= $id ?>">
    <div class="rw-opts">
      <label class="check"><input type="radio" name="which" value="all" checked> <span>All their cases (<?= count($caseRows) ?>)</span></label>
      <?php if ($nFe && $nBe): ?>
      <label class="check"><input type="radio" name="which" value="fe"> <span>Only front-end cases (<?= $nFe ?>)</span></label>
      <label class="check"><input type="radio" name="which" value="be"> <span>Only back-end cases (<?= $nBe ?>)</span></label>
      <?php endif; ?>
      <label class="check"><input type="radio" name="which" value="some"> <span>Choose students</span></label>
    </div>
    <details data-transfer-pick>
      <summary class="small">Students (<?= count($caseRows) ?>) — tick the ones to transfer</summary>
      <input type="search" placeholder="Search…" data-transfer-q style="margin:8px 0; max-width:280px">
      <div class="perm-grid" style="max-height:280px; overflow:auto">
        <?php foreach ($caseRows as $cr): ?>
          <label class="perm" data-name="<?= h(mb_strtolower((string)$cr['name'])) ?>"><input type="checkbox" name="sids[]" value="<?= (int)$cr['id'] ?>"><span><b><?= h($cr['name']) ?></b><small><?= h(trim($cr['fe'] . ' ' . $cr['be'])) ?><?= $cr['country'] ? ' · ' . h($cr['country']) : '' ?></small></span></label>
        <?php endforeach; ?>
      </div>
    </details>
    <div class="fields">
      <label class="f"><span>Give to</span><select name="to" required data-officer-pick><option value="">Choose who takes over…</option><?= $teamOptions() ?></select></label>
      <label class="f"><span>Country (process)</span><select name="move_country" data-country-select data-current="">
        <option value="">Keep each student's country</option>
        <?php foreach (portal_countries() as $tc): ?><option value="<?= h($tc) ?>">Move them to <?= h($tc) ?></option><?php endforeach; ?>
      </select><small class="muted" data-country-hint>Students moved to another country show only under that country.</small></label>
      <label class="f"><span>Reason <small class="muted">(saved in the history)</small></span><input name="note" maxlength="300" placeholder="e.g. Left the company — Farwa continues these cases"></label>
    </div>
    <div><button class="btn primary" type="submit">Transfer cases</button></div>
  </form>
</section>
<?php endif; ?>

<section class="panel" id="history">
  <div class="panel-h"><h2>History</h2><p>Role, team, access and account changes.</p></div>
  <?php if (!$history): ?><p class="empty">No changes recorded yet.</p><?php else: ?>
  <ul class="timeline">
    <?php foreach ($history as $hc): ?>
      <li><span class="muted small"><?= h(fmt_date(substr((string)$hc['changed_at'], 0, 10))) ?> · <?= h(substr((string)$hc['changed_at'], 11, 5)) ?></span>
        <?= $kindIcon[$hc['kind']] ?? '•' ?> <b><?= h(ucfirst($hc['kind'] === 'details' ? 'Details changed' : ($hc['kind'] === 'access' ? 'Access' : ($hc['kind'] === 'team' ? 'Team change' : ($hc['kind'] === 'role' ? 'Role change' : $hc['kind']))))) ?></b>:
        <?= $hc['old_value'] ? h($hc['old_value']) . ' → ' : '' ?><b><?= h($hc['new_value'] ?? '') ?></b>
        <?= (int)$hc['students_moved'] ? ' · <span class="pill sm">' . (int)$hc['students_moved'] . ' student moves</span>' : '' ?>
        <span class="muted">by <?= h($hc['by_name'] ?: 'System') ?></span>
        <?= $hc['note'] ? '<div class="small">' . h($hc['note']) . '</div>' : '' ?></li>
    <?php endforeach; ?>
  </ul>
  <?php endif; ?>
</section>
</div>
<?php page_end();
