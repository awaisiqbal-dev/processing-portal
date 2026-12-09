<?php
declare(strict_types=1);
// Counselor names added with "+ Add counselor…" on the student sheet / Add Student (counselors without a portal login).
// Admin and Super Admin can remove a name from the dropdowns; students who already have it keep it.
require __DIR__ . '/../app/bootstrap.php';
require APP . '/layout.php';
$u = require_role('admin');

if (is_post()) {
    csrf_check();
    if (post('action') === 'remove') {
        $name = (string)post('name');
        flash(remove_counselor_name($name, $u) ? "$name removed from the counselor list. Students who already have this counselor keep it." : 'That name is not in the list.', 'ok');
    }
    redirect('admin/counselor_names.php');
}

$names = extra_counselor_names();
$counts = q("SELECT LOWER(TRIM(counselor)) c, COUNT(*) n FROM students WHERE counselor IS NOT NULL AND counselor != '' GROUP BY 1")->fetchAll(PDO::FETCH_KEY_PAIR);
page_start('Counselor names', $u, PORTALS[$u['role']]['label']);
?>
<section class="panel">
  <div class="panel-h"><div><h1>Counselor names</h1><p class="muted">Counselors typed in with “+ Add counselor…” on the student sheet or in Add Student. They appear in every counselor dropdown. Removing a name takes it out of the dropdowns only — students who already have this counselor keep it.</p></div></div>
  <?php if (!$names): ?>
    <div class="empty">No counselor names have been added yet.</div>
  <?php else: ?>
  <div class="tbl"><table>
    <thead><tr><th>Counselor</th><th>Students</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($names as $n): ?>
      <tr>
        <td><?= h($n) ?></td>
        <td><?= (int)($counts[mb_strtolower($n)] ?? 0) ?: '—' ?></td>
        <td style="text-align:right"><form method="post" onsubmit="return confirm('Remove <?= h(addslashes($n)) ?> from the counselor list?')"><?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="name" value="<?= h($n) ?>"><button class="btn sm ghost">Remove</button></form></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
  <?php endif; ?>
</section>
<?php page_end(); ?>
