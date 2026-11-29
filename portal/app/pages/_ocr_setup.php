<?php
// Team → System → "OCR (reading documents)": the setup of the OCR feature. Included by admin/staff.php (Super Admin).
require_once APP . '/ocr.php';
$rows = ocr_provider_rows();
$ocrUsable = (bool)ocr_provider_rows(true);
?>
<details class="mail-box" id="ocr-setup" <?= $ocrUsable ? '' : 'open' ?>><summary><b>OCR (reading documents)</b> — <?= !ocr_enabled() ? '<span class="pill sm">Turned off</span>' : ($ocrUsable ? '<span class="pill sm ok">On</span>' : '<span class="pill sm warn">No OCR key</span>') ?> · <a href="<?= h(url('admin/ocr.php')) ?>">Open the OCR overview →</a></summary>
  <p class="small muted">Reads the text of every document in the background and saves it as Markdown and Word. PDFs that already contain text and Word files are read for free; scans and photos need an OCR key below (top one first; when a key's limit is full it is paused for 12 hours and the next key is used). New uploads are read straight away; documents already in the portal are read a set number of students per day.</p>
  <form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" class="fields" style="align-items:end">
    <?= csrf_field() ?><input type="hidden" name="action" value="settings">
    <label class="f"><span>Automatic OCR</span><select name="ocr_enabled"><option value="1" <?= ocr_enabled() ? 'selected' : '' ?>>On</option><option value="0" <?= ocr_enabled() ? '' : 'selected' ?>>Off</option></select></label>
    <label class="f"><span>Old students per day</span><input type="number" name="ocr_students_per_day" min="0" max="500" value="<?= ocr_students_per_day() ?>" title="Students already saved in the portal: all documents of this many students are read each day. New uploads are read straight away."></label>
    <label class="f"><span>Documents per run (every 5 minutes)</span><input type="number" name="ocr_batch_size" min="1" max="100" value="<?= ocr_batch_size() ?>"></label>
    <div class="f"><span>&nbsp;</span><button class="btn sm primary">Save</button></div>
  </form>
  <h4 style="margin:14px 0 6px">OCR services and API keys</h4>
  <?php if (!$rows): ?><p class="muted">No OCR service yet. PDFs with text and Word files are still read; scans and photos wait until a service is added.</p><?php endif; ?>
  <?php if ($rows): ?><div class="tbl"><table>
    <thead><tr><th>#</th><th>Service</th><th>Key</th><th>Model / API address</th><th>Status</th><th>This month</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $p): if (!empty($p['is_env'])): $def = OCR_PROVIDERS[$p['provider']]; $paused = !empty($p['exhausted_until']) && $p['exhausted_until'] > now(); ?>
      <tr>
        <td class="small muted">last</td>
        <td><?= h($def['name']) ?><div class="small muted">From Railway → Variables (OCR_PROVIDER / OCR_API_KEY)</div></td>
        <td><code><?= h(ocr_mask_key((string)$p['api_key'])) ?></code><div class="small muted">Change it in Railway, or add your own key above: keys added here are used first.</div></td>
        <td class="small"><?= h($p['model'] ?: ($def['model'] ?: 'default')) ?><?= $p['endpoint'] ? '<br>' . h($p['endpoint']) : '' ?></td>
        <td class="small"><?php if ((int)$p['active'] !== 1): ?><span class="pill">Off</span><?php elseif ($paused): ?><span class="pill warn">Limit full — paused until <?= h(substr((string)$p['exhausted_until'], 0, 16)) ?></span><?php else: ?><span class="pill ok">In use</span><?php endif; ?>
          <?php if (!empty($p['last_error'])): ?><div class="muted" style="max-width:260px"><?= h(mb_substr((string)$p['last_error'], 0, 160)) ?></div><?php endif; ?></td>
        <td class="small"><?= $p['pages_month'] === date('Y-m') ? (int)$p['pages_used'] : 0 ?> pages</td>
        <td class="nowrap">
          <form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="test"><input type="hidden" name="id" value="0"><button class="btn sm">Test</button></form>
          <?php if ($paused): ?><form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="resume"><input type="hidden" name="id" value="0"><button class="btn sm">Use again</button></form><?php endif; ?>
          <form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="0"><button class="btn sm ghost"><?= (int)$p['active'] === 1 ? 'Turn off' : 'Turn on' ?></button></form>
        </td>
      </tr>
    <?php continue; endif; ?>
    <?php $def = OCR_PROVIDERS[$p['provider']] ?? ['name' => $p['provider']]; $paused = !empty($p['exhausted_until']) && $p['exhausted_until'] > now(); $fid = 'op' . (int)$p['id']; ?>
      <tr>
        <td><input type="number" name="priority" form="<?= $fid ?>" value="<?= (int)$p['priority'] ?>" min="1" max="99" style="width:56px" aria-label="Order"></td>
        <td><select name="provider" form="<?= $fid ?>"><?php foreach (OCR_PROVIDERS as $k => $d): ?><option value="<?= h($k) ?>" <?= $k === $p['provider'] ? 'selected' : '' ?>><?= h($d['name']) ?></option><?php endforeach; ?></select>
          <input name="label" form="<?= $fid ?>" value="<?= h($p['label']) ?>" placeholder="Label, e.g. Paid key" style="margin-top:4px"></td>
        <td><code><?= h(ocr_mask_key((string)$p['api_key'])) ?></code><input name="api_key" form="<?= $fid ?>" type="password" autocomplete="new-password" placeholder="Paste a new key to change" style="margin-top:4px"></td>
        <td><input name="model" form="<?= $fid ?>" value="<?= h($p['model']) ?>" placeholder="<?= h(($def['model'] ?? '') ?: 'default') ?>">
          <input name="endpoint" form="<?= $fid ?>" value="<?= h($p['endpoint']) ?>" placeholder="<?= h($def['endpoint'] ?? '') ?>" style="margin-top:4px"></td>
        <td class="small"><?php if ((int)$p['active'] !== 1): ?><span class="pill">Off</span><?php elseif ($paused): ?><span class="pill warn">Limit full — paused until <?= h(substr((string)$p['exhausted_until'], 0, 16)) ?></span><?php else: ?><span class="pill ok">In use</span><?php endif; ?>
          <?php if (!empty($p['last_error'])): ?><div class="muted" style="max-width:260px"><?= h(mb_substr((string)$p['last_error'], 0, 160)) ?></div><?php endif; ?></td>
        <td class="small"><?= $p['pages_month'] === date('Y-m') ? (int)$p['pages_used'] : 0 ?> pages</td>
        <td class="nowrap">
          <form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" id="<?= $fid ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="save"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn sm primary">Save</button></form>
          <form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="test"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn sm">Test</button></form>
          <?php if ($paused): ?><form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="resume"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn sm">Use again</button></form><?php endif; ?>
          <form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" style="display:inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn sm ghost"><?= (int)$p['active'] === 1 ? 'Turn off' : 'Turn on' ?></button></form>
          <form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" style="display:inline" onsubmit="return confirm('Remove this OCR key?')"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= (int)$p['id'] ?>"><button class="btn sm ghost danger">Remove</button></form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div><?php endif; ?>

  <h4 style="margin:14px 0 6px">Add an OCR service</h4>
  <form method="post" action="<?= h(url('admin/ocr_setup.php')) ?>" class="fields">
    <?= csrf_field() ?><input type="hidden" name="action" value="add">
    <label class="f"><span>Service *</span><select name="provider" required><?php foreach (OCR_PROVIDERS as $k => $d): ?><option value="<?= h($k) ?>"><?= h($d['name']) ?></option><?php endforeach; ?></select></label>
    <label class="f"><span>API key *</span><input name="api_key" type="password" autocomplete="new-password" required placeholder="Paid or free key"></label>
    <label class="f"><span>Label</span><input name="label" maxlength="60" placeholder="e.g. Free key, Office card"></label>
    <label class="f"><span>Order</span><input name="priority" type="number" min="1" max="99" value="<?= count($rows) + 1 ?>"></label>
    <label class="f"><span>Model <small class="muted">(optional)</small></span><input name="model" placeholder="leave empty for the default"></label>
    <label class="f"><span>API address <small class="muted">(optional)</small></span><input name="endpoint" placeholder="only for OpenAI-compatible or a custom address"></label>
    <div class="f"><span>&nbsp;</span><button class="btn primary sm" type="submit">Add</button></div>
  </form>
  <details class="small muted" style="margin-top:8px"><summary>Where do I get a key?</summary>
    <ul>
      <li><b>Google Gemini</b>: aistudio.google.com → Get API key. On the free tier Google may use the files to improve its products; turn on billing for passports and ID cards.</li>
      <li><b>Google Cloud Vision</b>: console.cloud.google.com → enable "Cloud Vision API" → Credentials → API key.</li>
      <li><b>Mistral OCR</b>: console.mistral.ai → API keys.</li>
      <li><b>OCR.space</b>: ocr.space/ocrapi → free key by email (small files only) or a PRO key.</li>
      <li><b>Railway variables</b> (optional): set <code>OCR_PROVIDER</code> (gemini, google_vision, mistral, ocr_space or openai) and <code>OCR_API_KEY</code>, and optionally <code>OCR_MODEL</code> / <code>OCR_ENDPOINT</code>. That key then appears in the list above as the last one; keys you add here are used before it and can be changed here at any time without a redeploy.</li>
      <li><b>OpenAI-compatible</b>: any service with a /chat/completions API that reads images (OpenAI, OpenRouter, Groq …). Put its address in "API address" and the model name in "Model".</li>
    </ul></details>
</details>
<script>if (location.hash === '#ocr-setup') { var d = document.getElementById('ocr-setup'); if (d) { d.open = true; d.scrollIntoView(); } }</script>
