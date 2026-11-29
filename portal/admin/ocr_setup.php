<?php
declare(strict_types=1);
// Saves the OCR setup (Team → System → OCR): services / API keys, automatic OCR, students per day. Super Admin only.
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/ocr.php';
$u = require_role('admin');
if ($u['role'] !== 'super_admin') { http_response_code(403); exit('Only the Super Admin can change the OCR setup.'); }
if (!is_post()) redirect('admin/staff.php#ocr-setup');

if (is_post()) {
    csrf_check();
    $a = post('action');
    $id = (int)post('id');
    $now = now();
    if ($a === 'add' || $a === 'save') {
        $prov = (string)post('provider');
        if (!isset(OCR_PROVIDERS[$prov])) { flash('Choose an OCR service.', 'bad'); redirect('admin/staff.php#ocr-setup'); }
        $key = trim((string)post('api_key'));
        $endpoint = trim((string)post('endpoint'));
        if ($endpoint !== '' && !preg_match('#^https?://#i', $endpoint)) { flash('The API address must start with https://', 'bad'); redirect('admin/staff.php#ocr-setup'); }
        $fields = ['provider' => $prov, 'label' => mb_substr(trim((string)post('label')), 0, 60), 'model' => mb_substr(trim((string)post('model')), 0, 80),
                   'endpoint' => mb_substr($endpoint, 0, 300), 'priority' => max(1, min(99, (int)post('priority') ?: 10))];
        if ($a === 'add') {
            if ($key === '') { flash('Paste the API key.', 'bad'); redirect('admin/staff.php#ocr-setup'); }
            q('INSERT INTO ocr_providers (provider, label, api_key, model, endpoint, priority, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)',
              [$fields['provider'], $fields['label'], $key, $fields['model'], $fields['endpoint'], $fields['priority'], $now, $now]);
            log_action('Added OCR service ' . OCR_PROVIDERS[$prov]['name'] . ($fields['label'] ? ' (' . $fields['label'] . ')' : ''), null);
            flash('OCR service added. Use "Test" to check the key.', 'ok');
        } else {
            $sets = 'provider = ?, label = ?, model = ?, endpoint = ?, priority = ?, updated_at = ?';
            $vals = [$fields['provider'], $fields['label'], $fields['model'], $fields['endpoint'], $fields['priority'], $now];
            if ($key !== '') { $sets .= ', api_key = ?, exhausted_until = NULL, last_error = NULL'; $vals[] = $key; }   // new key: start fresh
            q("UPDATE ocr_providers SET $sets WHERE id = ?", array_merge($vals, [$id]));
            log_action('Changed OCR service #' . $id, null);
            flash('Saved.' . ($key !== '' ? ' The new key is used from now on.' : ''), 'ok');
        }
    } elseif ($a === 'toggle') {
        if ($id === 0) set_setting('ocr_env_key_enabled', (string)setting('ocr_env_key_enabled', '1') === '1' ? '0' : '1');
        else q('UPDATE ocr_providers SET active = 1 - active, updated_at = ? WHERE id = ?', [$now, $id]);
        flash('Updated.', 'ok');
    } elseif ($a === 'resume') {
        if ($id === 0) { set_setting('ocr_env_exhausted_until', ''); set_setting('ocr_env_last_error', ''); }
        else q('UPDATE ocr_providers SET exhausted_until = NULL, last_error = NULL, updated_at = ? WHERE id = ?', [$now, $id]);
        flash('The key is in use again.', 'ok');
    } elseif ($a === 'delete') {
        q('DELETE FROM ocr_providers WHERE id = ?', [$id]);
        log_action('Removed OCR service #' . $id, null);
        flash('Removed.', 'ok');
    } elseif ($a === 'test') {
        $p = $id === 0 ? ocr_env_provider() : q('SELECT * FROM ocr_providers WHERE id = ?', [$id])->fetch();
        if ($p) { $t = ocr_test_provider($p); flash(($t['ok'] ? '✓ ' : '✗ ') . $t['message'], $t['ok'] ? 'ok' : 'bad'); }
    } elseif ($a === 'settings') {
        set_setting('ocr_enabled', post('ocr_enabled') === '1' ? '1' : '0');
        set_setting('ocr_batch_size', (string)max(1, min(100, (int)post('ocr_batch_size') ?: 15)));
        set_setting('ocr_students_per_day', (string)max(0, min(500, (int)post('ocr_students_per_day'))));
        flash('OCR settings saved.', 'ok');
    } elseif ($a === 'run') {
        $q = ocr_sync_queue();
        $r = ocr_process_batch(min(10, ocr_batch_size()));
        flash("Queued $q new · read {$r['done']} · failed {$r['failed']} · skipped {$r['skipped']}" . ($r['waiting'] ? ' · waiting for an OCR key' : '') . '.', 'ok');
    } elseif ($a === 'retry') {
        $n = q("UPDATE document_ocr SET status = 'pending', attempts = 0, next_try_at = NULL, updated_at = ? WHERE status = 'failed'", [$now])->rowCount();
        flash("$n failed documents queued again.", 'ok');
    }
    // a key was added / changed / turned on: documents waiting for a service are tried on the next run
    if (in_array($a, ['add', 'save', 'toggle', 'resume'], true)) q("UPDATE document_ocr SET next_try_at = NULL WHERE status = 'pending'");
    redirect('admin/staff.php#ocr-setup');
}
