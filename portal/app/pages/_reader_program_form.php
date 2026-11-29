<?php
// Admissions Reader: add / edit programme form. Expects $pr (programme row or ['university_id'=>…]) and $isNew.
$v = fn(string $k) => h((string)($pr[$k] ?? ''));
?>
<form method="post" class="fields" style="margin-top:10px">
  <?= csrf_field() ?><input type="hidden" name="action" value="save_program">
  <?php if ($isNew): ?><input type="hidden" name="university_id" value="<?= (int)$pr['university_id'] ?>"><?php else: ?><input type="hidden" name="pid" value="<?= (int)$pr['id'] ?>"><?php endif; ?>
  <label class="f wide"><span>Programme name</span><input name="name" value="<?= $v('name') ?>" required maxlength="600"></label>
  <label class="f"><span>Level</span><select name="degree_level"><option value="MASTER" <?= ($pr['degree_level'] ?? 'MASTER') === 'MASTER' ? 'selected' : '' ?>>Master's</option><option value="BACHELOR" <?= ($pr['degree_level'] ?? '') === 'BACHELOR' ? 'selected' : '' ?>>Bachelor's</option></select></label>
  <label class="f"><span>Field</span><input name="field" value="<?= $v('field') ?>" maxlength="200"></label>
  <label class="f"><span>Language</span><input name="language" value="<?= $v('language') ?>" maxlength="200"></label>
  <label class="f"><span>Status</span><select name="status"><option value="">Not known</option><option value="OPEN" <?= ($pr['status'] ?? '') === 'OPEN' ? 'selected' : '' ?>>Open</option><option value="CLOSE" <?= ($pr['status'] ?? '') === 'CLOSE' ? 'selected' : '' ?>>Closed</option></select></label>
  <label class="f"><span>Applications open</span><input name="application_opening_date" value="<?= $v('application_opening_date') ?>" placeholder="e.g. 2026-11-01 or Open now"></label>
  <label class="f"><span>Deadline</span><input name="deadline" value="<?= $v('deadline') ?>" placeholder="e.g. 2027-03-31"></label>
  <label class="f"><span>Application fee</span><input name="apply_fee" value="<?= $v('apply_fee') ?>" placeholder="e.g. 30 EUR"></label>
  <label class="f"><span>CGPA required</span><input name="cgpa_required" value="<?= $v('cgpa_required') ?>"></label>
  <label class="f"><span>English</span><input name="english_required" value="<?= $v('english_required') ?>" placeholder="e.g. IELTS 6.0 / Without IELTS"></label>
  <label class="f wide"><span>Apply / admissions link <small class="muted">(the page the reader checks)</small></span><input name="apply_link" type="url" value="<?= $v('apply_link') ?>" placeholder="https://"></label>
  <label class="f"><span>Portal name</span><input name="portal_name" value="<?= $v('portal_name') ?>"></label>
  <label class="f wide"><span>Requirements</span><textarea name="requirements_text" rows="3"><?= $v('requirements_text') ?></textarea></label>
  <label class="f wide"><span>Notes</span><textarea name="notes" rows="3"><?= $v('notes') ?></textarea></label>
  <div class="f"><span>&nbsp;</span><button class="btn primary" type="submit"><?= $isNew ? 'Add programme' : 'Save changes' ?></button></div>
</form>
