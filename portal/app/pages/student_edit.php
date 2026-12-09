<?php
declare(strict_types=1);
// Shared add/edit page for admin, pms_lead, processing_staff, and counselor. Expects $u.

$admin = is_admin_role($u['role']);
$canManage = can_manage_student_lifecycle($u);
$isCounselor = ($u['role'] === 'counselor');
$isRealCounselor = $isCounselor;
$base = $admin ? 'admin' : 'officer';
$id = (int)(get('id') ?: post('id'));
$isNew = get('new') === '1' || post('mode') === 'new' || ($id === 0 && get('country') !== '');
$r = $isNew ? [] : find_student($u, $id);           // 404s if out of scope

$officers = q("SELECT id, name, role, COALESCE(department, 'backend') AS department FROM users WHERE role IN ('officer', 'pms_lead', 'processing_staff') AND active = 1 ORDER BY CASE WHEN department = 'frontend' THEN 0 ELSE 1 END, name")->fetchAll();
$officerIds = array_map(fn($o) => (int)$o['id'], $officers);
$officerMap = [];
foreach ($officers as $o) {
    $officerMap[(int)$o['id']] = $o['name'];
}
$errors = [];

// ---------- View-only for Admin / PMS Lead on students that are not theirs ----------
$viewOnly = !$isNew && !empty($r) && staff_edit_blocked($u, $r);
if ($isNew && !can_quick_add_student($u)) {
    flash(view_only_message('students.add'), 'bad');
    redirect($base . '/students.php');
}
$viewOnlyAllowed = ['add_remark', 'add_comm'];
if (can_change_assignments($u)) $viewOnlyAllowed[] = 'change_assignment';
if ($viewOnly && is_post() && !in_array(post('action'), $viewOnlyAllowed, true)) {
    http_response_code(403);
    flash(view_only_message('students.edit_all'), 'bad');
    redirect($base . "/student.php?id=$id");
}
if ($viewOnly) { $isCounselor = true; $canManage = false; }   // same read-only screen as counselors (remarks and communication stay open)

// ---------- Counselor Read-Only Security Guard ----------
if ($isRealCounselor && is_post()) {
    $allowedCounselorActions = ['add_remark', 'upload_consent_doc', 'add_comm'];
    if (!in_array(post('action'), $allowedCounselorActions, true)) {
        http_response_code(403);
        flash('Counselors have read-only access to student profile details.', 'bad');
        redirect($base . "/student.php?id=$id");
    }
}

// ---------- delete (admin only) ----------
if (is_post() && post('action') === 'delete') {
    csrf_check();
    if (!$admin) { http_response_code(403); exit('Not allowed.'); }
    if (post('confirm') !== 'yes') { flash('Tick the box to confirm the delete.', 'bad'); redirect("admin/student.php?id=$id"); }
    // Files of this student (documents, other documents, consent forms, meeting recording), then its records.
    $paths = [(string)($r['meeting_video_path'] ?? '')];
    foreach (['student_documents', 'custom_documents', 'consent_documents'] as $ft) {
        try { foreach (q("SELECT file_path FROM $ft WHERE student_id = ?", [$id])->fetchAll(PDO::FETCH_COLUMN) as $fp) $paths[] = (string)$fp; } catch (Throwable) {}
    }
    foreach ($paths as $fp) {
        if ($fp === '' || str_starts_with($fp, 'gdrive:') || !str_starts_with(ltrim($fp, '/'), 'uploads/')) continue;
        $full = realpath(ROOT . '/' . ltrim($fp, '/'));
        $base = realpath(ROOT . '/uploads');
        if ($full && $base && str_starts_with($full, $base) && is_file($full)) @unlink($full);
    }
    foreach (['uploads/documents/', 'uploads/meetings/', 'uploads/cache/'] as $dir) {
        $d = ROOT . '/' . $dir . $id;
        if (is_dir($d)) { foreach (glob($d . '/*') ?: [] as $f) if (is_file($f)) @unlink($f); @rmdir($d); }
    }
    foreach (['student_documents', 'custom_documents', 'consent_documents', 'student_remarks', 'student_applications', 'student_stages',
              'student_stage_history', 'assignment_history', 'student_communications', 'student_payments'] as $ct) {
        try { q("DELETE FROM $ct WHERE student_id = ?", [$id]); } catch (Throwable) {}
    }
    try { q('UPDATE notifications SET student_id = NULL WHERE student_id = ?', [$id]); } catch (Throwable) {}
    q('DELETE FROM users WHERE student_id = ?', [$id]);
    q('DELETE FROM students WHERE id = ?', [$id]);
    log_action('Deleted student ' . $r['name'], null);
    flash('Student deleted.');
    redirect('admin/students.php');
}

// ---------- add remark ----------
if (is_post() && post('action') === 'add_remark') {
    csrf_check();
    $text = post('remark_text');
    $res = add_student_remark($u, $id, (string)$text);
    if ($res['ok']) {
        flash('Remark added successfully.');
    } else {
        flash($res['error'], 'bad');
    }
    redirect($base . "/student.php?id={$id}#remarks");
}

// ---------- edit remark (admin only) ----------
if (is_post() && post('action') === 'edit_remark') {
    csrf_check();
    $rid = (int)post('remark_id');
    $text = post('remark_text');
    $res = edit_student_remark($u, $rid, (string)$text);
    if ($res['ok']) {
        flash('Remark updated.');
    } else {
        flash($res['error'], 'bad');
    }
    redirect($base . "/student.php?id={$id}#remarks");
}

// ---------- delete remark (admin only) ----------
if (is_post() && post('action') === 'delete_remark') {
    csrf_check();
    $rid = (int)post('remark_id');
    $res = delete_student_remark($u, $rid);
    if ($res['ok']) {
        flash('Remark deleted.');
    } else {
        flash($res['error'], 'bad');
    }
    redirect($base . "/student.php?id={$id}#remarks");
}

// ---------- change lifecycle status (Super Admin, Admin, PMS Lead only) ----------
if (is_post() && post('action') === 'change_status') {
    csrf_check();
    if (!$canManage) {
        http_response_code(403);
        flash('Permission denied: Only Admin and PMS Lead can change student lifecycle status.', 'bad');
        redirect($base . "/student.php?id={$id}");
    }
    $newSt = post('student_status');
    $reason = post('disabled_reason');
    $res = change_student_status($u, $id, (string)$newSt, $reason !== '' ? (string)$reason : null);
    if ($res['ok']) {
        flash('Student lifecycle status changed to ' . ucfirst((string)$newSt) . '.');
    } else {
        flash($res['error'], 'bad');
    }
    redirect($base . "/student.php?id={$id}");
}

// ---------- toggle / update verification (Super Admin, Admin, PMS Lead only) ----------
if (is_post() && post('action') === 'toggle_verify') {
    csrf_check();
    if (!$canManage) {
        http_response_code(403);
        flash('Permission denied: Only Admin and PMS Lead can verify student files.', 'bad');
        redirect($base . "/student.php?id={$id}");
    }
    $isVer = post('verify') === '1';
    $res = set_student_verification($u, $id, $isVer);
    if ($res['ok']) {
        flash($isVer ? 'Student marked as Verified.' : 'Student marked as Unverified.');
    } else {
        flash($res['error'], 'bad');
    }
    redirect($base . "/student.php?id={$id}");
}

// ---------- toggle / update refund (Super Admin, Admin, PMS Lead only) ----------
if (is_post() && post('action') === 'update_refund') {
    csrf_check();
    if (!$canManage) {
        http_response_code(403);
        flash('Permission denied: Only Admin and PMS Lead can process student refunds.', 'bad');
        redirect($base . "/student.php?id={$id}");
    }
    $isRef = post('is_refunded') === '1';
    $rDate = post('refund_date');
    $rNote = post('refund_note');
    $res = mark_student_refunded($u, $id, $isRef, $rDate !== '' ? (string)$rDate : null, $rNote !== '' ? (string)$rNote : null);
    if ($res['ok']) {
        flash($isRef ? 'Student marked as Refunded.' : 'Refund status updated.');
    } else {
        flash($res['error'], 'bad');
    }
    redirect($base . "/student.php?id={$id}");
}

// ---------- upload consent document (Counselors and Staff) ----------
if (is_post() && post('action') === 'upload_consent_doc') {
    csrf_check();
    if (empty($_FILES['consent_doc']) || ($_FILES['consent_doc']['error'] ?? 1) !== UPLOAD_ERR_OK) {
        flash('Please choose a valid consent document file (PDF, DOCX, JPG, PNG up to 10MB).', 'bad');
    } else {
        $tplId = (int)post('template_id') ?: null;
        $res = upload_consent_document($u, $id, $tplId, $_FILES['consent_doc']);
        if ($res['ok']) {
            flash('Signed consent document uploaded successfully.');
        } else {
            flash($res['error'], 'bad');
        }
    }
    redirect($base . "/student.php?id={$id}#consent");
}

// ---------- Processing journey: update one stage ----------
if (is_post() && post('action') === 'update_stage') {
    csrf_check();
    $res = update_journey_stage($u, $id, post('stage_key'), post('stage_status'), post('stage_date'), (int)post('stage_assigned_to') ?: null, post('stage_notes'), post('stage_post_remark') === '1');
    flash($res['ok'] ? 'Stage "' . (JOURNEY_STAGES[post('stage_key')][0] ?? '') . '" updated.' . (!empty($res['mirrored']) ? ' Sheet field(s) synced: ' . implode(', ', $res['mirrored']) . '.' : '') : $res['error'], $res['ok'] ? 'ok' : 'bad');
    redirect($base . "/student.php?id={$id}#journey");
}

// ---------- Assignments: counselor / FE / BE / PMS lead (history kept) ----------
if (is_post() && post('action') === 'change_assignment') {
    csrf_check();
    $new = [];
    foreach (array_keys(ASSIGNMENT_FIELDS) as $f) {
        if (array_key_exists($f, $_POST)) $new[$f] = (int)post($f);
    }
    if (post('move_country') !== '') $new['country'] = post('move_country');
    $res = change_assignments($u, $id, $new, post('assignment_note') ?: null);
    flash($res['ok'] ? ($res['changed'] ? 'Assignments updated and recorded in history.' : 'No assignment changed.') : $res['error'], $res['ok'] ? 'ok' : 'bad');
    redirect($base . "/student.php?id={$id}#assignments");
}

// ---------- Front-End officer gives the student to another Front-End officer of the same country ----------
if (is_post() && post('action') === 'change_frontend') {
    csrf_check();
    $res = change_frontend_by_officer($u, $id, (int)post('frontend_officer_id'), post('assignment_note') ?: null);
    if (!$res['ok']) { flash($res['error'], 'bad'); redirect($base . "/student.php?id={$id}#assignments"); }
    if ($res['changed'] && (int)post('frontend_officer_id') !== (int)$u['id']) {
        flash('Front-End officer changed to ' . $res['name'] . ' and recorded in history. The student is in their portal now.');
        redirect($base . '/students.php');
    }
    flash($res['changed'] ? 'Front-End officer updated and recorded in history.' : 'No change.');
    redirect($base . "/student.php?id={$id}#assignments");
}

// ---------- Processing status override (Admin / PMS Lead) ----------
if (is_post() && post('action') === 'set_pstatus') {
    csrf_check();
    if (!$canManage) { flash('Only Admin and PMS Lead can set the processing status manually.', 'bad'); redirect($base . "/student.php?id={$id}"); }
    $ps = post('processing_status');
    $ps = in_array($ps, PROCESSING_STATUSES, true) ? $ps : null;
    q('UPDATE students SET processing_status = ? WHERE id = ?', [$ps, $id]);
    log_activity('student', $id, 'processing_status_set', null, ['processing_status' => $ps ?? 'Automatic'], (int)$u['id']);
    flash($ps ? "Processing status set to {$ps}." : 'Processing status is automatic again.');
    redirect($base . "/student.php?id={$id}");
}

// ---------- Payments ----------
if (is_post() && post('action') === 'save_payment') {
    csrf_check();
    $no = (int)post('installment_no');
    $res = save_payment($u, $id, $no, (string)(post('pay_status') ?: 'Pending'), post('pay_amount'), post('pay_date'), post('pay_method'), post('pay_note'));
    flash($res['ok'] ? payment_name($no, $r['country'] ?? null) . ' payment saved.' : $res['error'], $res['ok'] ? 'ok' : 'bad');
    redirect($base . "/student.php?id={$id}#payments");
}

if (is_post() && post('action') === 'delete_payment') {
    csrf_check();
    $no = (int)post('installment_no');
    $res = delete_payment($u, $id, $no);
    flash($res['ok'] ? payment_name($no, $r['country'] ?? null) . ' payment removed.' : $res['error'], $res['ok'] ? 'ok' : 'bad');
    redirect($base . "/student.php?id={$id}#payments");
}

// ---------- Meeting recording ----------
if (is_post() && in_array(post('action'), ['meeting_save_link', 'meeting_upload_video', 'meeting_no_recording'], true)) {
    csrf_check();
    $res = save_meeting_recording($u, $r, (string)post('action'), $_POST, $_FILES);
    flash($res['ok'] ? $res['message'] : $res['error'], $res['ok'] ? 'ok' : 'bad');
    redirect($base . "/student.php?id={$id}#meeting");
}

// ---------- Communication history ----------
if (is_post() && post('action') === 'add_comm') {
    csrf_check();
    $res = add_communication($u, $id, post('comm_channel'), post('comm_direction'), post('comm_summary'), post('comm_date') ?: date('Y-m-d'), post('comm_follow_up'));
    flash($res['ok'] ? 'Communication logged.' : $res['error'], $res['ok'] ? 'ok' : 'bad');
    redirect($base . "/student.php?id={$id}#communication");
}

// ---------- add university application (Staff only) ----------
if (is_post() && post('action') === 'add_application') {
    csrf_check();
    if ($isCounselor) { http_response_code(403); exit('Access denied.'); }
    $univ = trim((string)post('app_university'));
    $prog = trim((string)post('app_program'));
    if ($univ === '' && $prog === '') {
        flash('Please enter a University or Program name.', 'bad');
    } else {
        q("INSERT INTO student_applications (
               student_id, country, university, program, application_type, deadline, applied_date,
               application_fee, nostrification_status, nostrification_fee, language_req,
               portal_link, portal_id, portal_password, status, submitted_by, remarks, created_at
           ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [
            $id,
            trim((string)(post('app_country') ?: ($r['country'] ?? 'Italy'))),
            $univ ?: null,
            $prog ?: null,
            trim((string)post('app_type')) ?: null,
            trim((string)post('app_deadline')) ?: null,
            trim((string)post('app_applied_date')) ?: null,
            trim((string)post('app_fee')) ?: null,
            trim((string)post('app_nostrification_status')) ?: null,
            trim((string)post('app_nostrification_fee')) ?: null,
            trim((string)post('app_language_req')) ?: null,
            trim((string)post('app_portal_link')) ?: null,
            trim((string)post('app_portal_id')) ?: null,
            trim((string)post('app_portal_password')) ?: null,
            trim((string)(post('app_status') ?: 'Applied')),
            trim((string)(post('app_submitted_by') ?: $u['name'])),
            trim((string)post('app_remarks')) ?: null,
            now(),
        ]);
        log_activity('student', $id, 'application_added', null, ['university' => $univ, 'program' => $prog], (int)$u['id']);
        flash('University application added.');
    }
    redirect($base . "/student.php?id={$id}#applications");
}

// ---------- update university application status ----------
if (is_post() && post('action') === 'update_application_status') {
    csrf_check();
    if ($isCounselor) { http_response_code(403); exit('Access denied.'); }
    $appId = (int)post('app_id');
    $newAppStatus = trim((string)post('app_status'));
    $newAppRemarks = trim((string)post('app_remarks'));
    q("UPDATE student_applications SET status = ?, remarks = ?, updated_at = ? WHERE id = ? AND student_id = ?", [
        $newAppStatus ?: 'Pending',
        $newAppRemarks !== '' ? $newAppRemarks : null,
        now(),
        $appId,
        $id,
    ]);
    log_activity('student', $id, 'application_updated', null, ['app_id' => $appId, 'status' => $newAppStatus], (int)$u['id']);
    flash('University application updated.');
    redirect($base . "/student.php?id={$id}#applications");
}

// ---------- full edit of one application / quick "submitted" ----------
if (is_post() && in_array(post('action'), ['update_application', 'quick_submit_application'], true)) {
    csrf_check();
    if ($isCounselor) { http_response_code(403); exit('Access denied.'); }
    $appId = (int)post('app_id');
    $ex = q('SELECT * FROM student_applications WHERE id = ? AND student_id = ?', [$appId, $id])->fetch();
    if (!$ex) { flash('Application not found.', 'bad'); redirect($base . "/student.php?id={$id}#applications"); }
    if (post('action') === 'quick_submit_application') {
        q('UPDATE student_applications SET status = ?, applied_date = COALESCE(NULLIF(applied_date, \'\'), ?), submitted_by = COALESCE(NULLIF(submitted_by, \'\'), ?), updated_at = ? WHERE id = ?', ['Applied', date('Y-m-d'), $u['name'], now(), $appId]);
        log_activity('student', $id, 'application_submitted', ['status' => $ex['status']], ['app_id' => $appId, 'university' => $ex['university'], 'status' => 'Applied'], (int)$u['id']);
        flash(($ex['university'] ?: 'Application') . ' marked submitted.');
        redirect($base . "/student.php?id={$id}#app-{$appId}");
    }
    $f = fn($k, $max = 255) => ($v = trim(mb_substr((string)post($k), 0, $max))) === '' ? null : $v;
    $set = [
        'university' => $f('app_university') ?? $ex['university'], 'program' => $f('app_program'), 'application_type' => $f('app_type', 80),
        'status' => $f('app_status', 60) ?? 'Shortlisted', 'deadline' => $f('app_deadline', 40), 'applied_date' => $f('app_applied_date', 40),
        'application_fee' => $f('app_fee', 80), 'nostrification_status' => $f('app_nostrification_status', 80), 'language_req' => $f('app_language_req', 120),
        'portal_link' => $f('app_portal_link', 500), 'portal_id' => $f('app_portal_id', 120), 'submitted_by' => $f('app_submitted_by', 120), 'remarks' => $f('app_remarks', 1000),
    ];
    if (post('app_portal_password') !== null && post('app_portal_password') !== '') $set['portal_password'] = $f('app_portal_password', 200);
    if (app_is_submitted($set['status']) && !$set['applied_date']) $set['applied_date'] = date('Y-m-d');
    $cols = implode(', ', array_map(fn($c) => "$c = ?", array_keys($set)));
    q("UPDATE student_applications SET $cols, updated_at = ? WHERE id = ? AND student_id = ?", array_merge(array_values($set), [now(), $appId, $id]));
    $changed = array_keys(array_filter($set, fn($v, $k) => (string)$v !== (string)($ex[$k] ?? ''), ARRAY_FILTER_USE_BOTH));
    log_activity('student', $id, 'application_updated', null, ['app_id' => $appId, 'changed' => implode(', ', $changed)], (int)$u['id']);
    flash('Application saved.');
    redirect($base . "/student.php?id={$id}#app-{$appId}");
}

// ---------- delete university application ----------
if (is_post() && post('action') === 'delete_application') {
    csrf_check();
    if ($isCounselor) { http_response_code(403); exit('Access denied.'); }
    $appId = (int)post('app_id');
    $ex = q('SELECT university, program, status FROM student_applications WHERE id = ? AND student_id = ?', [$appId, $id])->fetch();
    if (!$ex) { flash('That university is already removed.', 'bad'); redirect($base . "/student.php?id={$id}#applications"); }
    q("DELETE FROM student_applications WHERE id = ? AND student_id = ?", [$appId, $id]);
    log_activity('student', $id, 'application_deleted', ['university' => $ex['university'], 'program' => $ex['program'], 'status' => $ex['status']], ['app_id' => $appId], (int)$u['id']);
    flash(trim(($ex['university'] ?: 'University') . ($ex['program'] ? ' – ' . $ex['program'] : '')) . ' removed from the list.');
    redirect($base . "/student.php?id={$id}#applications");
}

// ---------- save student profile fields ----------
if (is_post() && post('action') === 'save') {
    csrf_check();
    if ($isCounselor) {
        http_response_code(403);
        exit('Access denied.');
    }

    // first + last name -> the full name used everywhere
    if (array_key_exists('first_name', $_POST) || array_key_exists('last_name', $_POST)) {
        $_POST['name'] = compose_student_name(post('first_name'), post('last_name'));
        if (mb_strlen(trim(post('first_name'))) < 2) $errors[] = 'Enter the first name.';
    }
    $data = [];
    foreach (FIELD_GROUPS as $fields) {
        foreach ($fields as $k => $f) {
            $type = $f[1];
            if ($type === 'officer' || $type === 'readonly_textarea') continue;
            if ($type === 'counselor') {
                if (!$isNew && !array_key_exists($k, $_POST)) continue;
                $cv = trim(mb_substr(post($k), 0, 150));
                if ($cv === '__new__') {   // "+ Add counselor…": the typed name joins the counselor list
                    $added = add_counselor_name(post('counselor_new'), $u);
                    if ($added === null) { $errors[] = 'Type the counselor name (letters only).'; $cv = (string)($r['counselor'] ?? ''); }
                    else $cv = $added;
                }
                $data[$k] = $cv === '' ? null : $cv;
                $data['assigned_counselor_id'] = counselor_id_by_name($cv) ?? ($cv === (string)($r['counselor'] ?? '') ? ($r['assigned_counselor_id'] ?? null) : null);
                continue;
            }
            if (!$isNew && !array_key_exists($k, $_POST)) continue;
            $v = mb_substr(post($k), 0, $type === 'textarea' ? 5000 : 500);
            if ($type === 'yn' && !in_array($v, ['', 'Yes', 'No'], true)) $v = '';
            if ($type === 'select' && !in_array($v, match ($k) { 'country' => array_merge([''], portal_countries(true), ['Other']), 'branch' => array_merge([''], branch_list()), default => $f[2] }, true)) $v = $r[$k] ?? '';
            if ($type === 'date' && $v !== '' && !valid_date($v)) { $errors[] = $f[0] . ' is not a valid date.'; }
            if ($type === 'url' && $v !== '' && !safe_link($v)) { $errors[] = 'The Drive link must start with https://'; }
            $data[$k] = $v === '' ? null : $v;
        }
    }
    if (!$data['name']) $errors[] = 'Enter the student name.';
    if (array_key_exists('first_name', $_POST) || array_key_exists('last_name', $_POST)) {
        $fnv = trim(mb_substr(post('first_name'), 0, 80)); $lnv = trim(mb_substr(post('last_name'), 0, 80));
        $data['first_name'] = $fnv !== '' ? $fnv : null; $data['last_name'] = $lnv !== '' ? $lnv : null;
    }
    if (array_key_exists('docs_source', $_POST)) {
        $data['docs_source'] = in_array(post('docs_source'), ['drive', 'upload'], true) ? post('docs_source') : null;
    }
    // "nothing else needed" clears the old sheet note
    if (array_key_exists('pending_docs_note', $_POST) && trim((string)post('pending_docs_note')) === '') {
        $data['pending_docs_note'] = null;
    }

    if ($admin) {
        if (array_key_exists('officer_id', $_POST) || $isNew) {
            $oid = post('officer_id');
            $data['officer_id'] = ($oid !== '' && in_array((int)$oid, $officerIds, true)) ? (int)$oid : null;
        }
        if (array_key_exists('frontend_officer_id', $_POST) || $isNew) {
            $foid = post('frontend_officer_id');
            $data['frontend_officer_id'] = ($foid !== '' && in_array((int)$foid, $officerIds, true)) ? (int)$foid : null;
            $data['frontend_officer_name'] = $data['frontend_officer_id'] ? ($officerMap[$data['frontend_officer_id']] ?? null) : null;
        }
    } elseif ($isNew) {
        $myDept = q('SELECT COALESCE(department, "backend") FROM users WHERE id = ?', [(int)$u['id']])->fetchColumn();
        if ($myDept === 'frontend') {
            $data['frontend_officer_id'] = (int)$u['id'];
            $data['frontend_officer_name'] = $u['name'];
        } else {
            $data['officer_id'] = (int)$u['id'];
        }
    }

    if (!$errors) {
        if ($isNew) {
            $data['entered_by'] = (int)$u['id'];
            $res = create_student($u, $data);
            if (!$res['ok']) {
                $errors[] = $res['error'] ?? 'Failed to create student.';
            } else {
                $id = (int)$res['id'];
                if (!empty(post('new_remark_text'))) {
                    add_student_remark($u, $id, (string)post('new_remark_text'));
                }
                // Save any initial university applications submitted on creation
                $initUnivs = $_POST['init_app_university'] ?? [];
                $initProgs = $_POST['init_app_program'] ?? [];
                $initTypes = $_POST['init_app_type'] ?? [];
                $initDeadlines = $_POST['init_app_deadline'] ?? [];
                $initFees  = $_POST['init_app_fee'] ?? [];
                $initLinks = $_POST['init_app_portal_link'] ?? [];
                $initStatuses = $_POST['init_app_status'] ?? [];
                if (is_array($initUnivs)) {
                    foreach ($initUnivs as $aIdx => $uVal) {
                        $uVal = trim((string)$uVal);
                        $pVal = trim((string)($initProgs[$aIdx] ?? ''));
                        if ($uVal === '' && $pVal === '') continue;
                        q("INSERT INTO student_applications (student_id, country, university, program, application_type, deadline, application_fee, portal_link, status, submitted_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)", [
                            $id,
                            $data['country'] ?? 'Italy',
                            $uVal ?: null,
                            $pVal ?: null,
                            trim((string)($initTypes[$aIdx] ?? '')) ?: null,
                            trim((string)($initDeadlines[$aIdx] ?? '')) ?: null,
                            trim((string)($initFees[$aIdx] ?? '')) ?: null,
                            trim((string)($initLinks[$aIdx] ?? '')) ?: null,
                            trim((string)($initStatuses[$aIdx] ?? '')) ?: 'Applied',
                            $u['name'],
                            now(),
                        ]);
                    }
                }
            }
        } else {
            // Staff data change: update last_edited_at and last_edited_by; mark pending_since if not already pending
            $now = now();
            $data['updated_at'] = $now;
            $data['last_edited_at'] = $now;
            $data['last_edited_by'] = (int)$u['id'];
            // Assignment history for officer / counselor changes made through the sheet form
            foreach (['frontend_officer_id', 'officer_id', 'assigned_counselor_id'] as $af) {
                if (array_key_exists($af, $data) && (int)($data[$af] ?? 0) !== (int)($r[$af] ?? 0)) {
                    $nm = staff_name_map();
                    $oldNm = $af === 'assigned_counselor_id' ? ($r['counselor'] ?? null) : ($nm[(int)($r[$af] ?? 0)] ?? null);
                    $newNm = $af === 'assigned_counselor_id' ? ($data['counselor'] ?? null) : ($nm[(int)($data[$af] ?? 0)] ?? null);
                    record_assignment_change($id, $af, (int)($r[$af] ?? 0) ?: null, $oldNm, (int)($data[$af] ?? 0) ?: null, $newNm, (int)$u['id'], 'Profile form');
                }
            }
            $set = implode(', ', array_map(fn($c) => "$c = ?", array_keys($data)));
            [$w, $p] = scope_sql($u, 'students');
            q("UPDATE students SET $set, pending_since = COALESCE(pending_since, ?) WHERE id = ? AND $w", array_merge(array_values($data), [$now, $id], $p));
            log_action('Updated student', $id);
            // which fields changed (old → new), for the Daily Work Report; passwords are never written here
            $chg = [];
            foreach ($data as $k => $v) {
                if (in_array($k, ['updated_at', 'last_edited_at', 'last_edited_by', 'pending_since'], true) || !array_key_exists($k, $r)) continue;
                $ov = trim((string)($r[$k] ?? '')); $nv = trim((string)($v ?? ''));
                if ($ov === $nv || (is_numeric($ov) && is_numeric($nv) && (float)$ov === (float)$nv)) continue;
                $chg[$k] = preg_match('/pass(word)?|pwd/i', $k) ? ['', 'changed'] : [mb_substr($ov, 0, 200), mb_substr($nv, 0, 200)];
            }
            log_activity('student', $id, 'updated', $chg ? ['changes' => $chg] : null, ['name' => $data['name'] ?? ($r['name'] ?? '')], (int)$u['id']);
            // Sheet payment fields -> Payments panel (amount typed = received)
            $extraPays = is_array($_POST['inst_extra'] ?? null) ? array_map(fn($x) => trim(mb_substr((string)$x, 0, 40)), $_POST['inst_extra']) : [];
            sync_sheet_to_payments($u, $id, $r, $data, $extraPays);

            if (!empty(post('new_remark_text'))) {
                add_student_remark($u, $id, (string)post('new_remark_text'));
            }
        }

        // documents and file uploads
        foreach (DOCS as $i => $docName) {
            $v = post('doc_' . $i);
            $existingDoc = q('SELECT * FROM student_documents WHERE student_id = ? AND doc_index = ?', [$id, $i])->fetch();
            $filePath = $existingDoc['file_path'] ?? null;
            $fileName = $existingDoc['file_name'] ?? null;
            $fileSize = $existingDoc['file_size'] ?? null;
            $mimeType = $existingDoc['mime_type'] ?? null;
            $uploadedAt = $existingDoc['uploaded_at'] ?? null;
            $uploadedBy = $existingDoc['uploaded_by'] ?? null;

            // Check if removal requested
            if (post('remove_doc_file_' . $i) === '1') {
                if ($filePath && is_file(ROOT . '/' . ltrim($filePath, '/\\'))) {
                    @unlink(ROOT . '/' . ltrim($filePath, '/\\'));
                }
                $filePath = null; $fileName = null; $fileSize = null; $mimeType = null; $uploadedAt = null; $uploadedBy = null;
            }

            // Check if a new file was uploaded
            if (!empty($_FILES['doc_file_' . $i]['name']) && ($_FILES['doc_file_' . $i]['error'] ?? 1) === UPLOAD_ERR_OK) {
                $file = $_FILES['doc_file_' . $i];
                $origName = basename((string)$file['name']);
                $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
                $allowedExts = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'zip'];

                if (in_array($ext, $allowedExts, true) && $file['size'] <= 15 * 1024 * 1024) {
                    $targetDir = ROOT . '/uploads/documents/' . $id;
                    if (!is_dir($targetDir)) {
                        @mkdir($targetDir, 0755, true);
                    }
                    $safeDiskName = 'doc_' . $i . '_' . time() . '_' . bin2hex(random_bytes(5)) . '.' . $ext;
                    $destPath = $targetDir . '/' . $safeDiskName;

                    if (move_uploaded_file($file['tmp_name'], $destPath)) {
                        if ($filePath && is_file(ROOT . '/' . ltrim($filePath, '/\\'))) {
                            @unlink(ROOT . '/' . ltrim($filePath, '/\\'));
                        }
                        $filePath = 'uploads/documents/' . $id . '/' . $safeDiskName;
                        $fileName = $origName;
                        $fileSize = (int)$file['size'];
                        $mimeType = mime_content_type($destPath) ?: 'application/octet-stream';
                        $uploadedAt = now();
                        $uploadedBy = (int)$u['id'];
                    }
                } else {
                    $errors[] = "Document \"{$docName}\" has an invalid file format or exceeds 15MB limit.";
                }
            }

            if (!in_array($v, DOC_STATUS, true) && !$filePath) {
                q('DELETE FROM student_documents WHERE student_id = ? AND doc_index = ?', [$id, $i]);
                continue;
            }

            $docStatus = in_array($v, DOC_STATUS, true) ? $v : ($existingDoc['status'] ?? 'Pending');
            // Received / Verified may be marked without an upload: the file can be in the student's Google Drive folder
            if ($docStatus === '') $docStatus = 'Pending';
            $newFile = $filePath && $filePath !== ($existingDoc['file_path'] ?? null);
            if ($newFile && in_array($docStatus, ['Pending', 'Requested', 'Verified'], true)) $docStatus = 'Received';   // a new file is received and must be checked again
            // Only PMS Lead / Admin / Super Admin with "Verify documents" access may mark Verified
            if ($docStatus === 'Verified' && ($existingDoc['status'] ?? '') !== 'Verified' && !can_verify_docs($u)) $docStatus = $existingDoc['status'] ?? 'Received';
            if ($existingDoc && $docStatus === ($existingDoc['status'] ?? '') && $filePath === ($existingDoc['file_path'] ?? null)) continue;   // unchanged
            if ($existingDoc) {
                q('UPDATE student_documents SET status = ?, file_path = ?, file_name = ?, file_size = ?, mime_type = ?, uploaded_at = ?, uploaded_by = ?, updated_by = ?, updated_at = ? WHERE student_id = ? AND doc_index = ?',
                  [$docStatus, $filePath, $fileName, $fileSize, $mimeType, $uploadedAt, $uploadedBy, (int)$u['id'], now(), $id, $i]);
            } else {
                q('INSERT INTO student_documents (student_id, doc_index, status, file_path, file_name, file_size, mime_type, uploaded_at, uploaded_by, updated_by, updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
                  [$id, $i, $docStatus, $filePath, $fileName, $fileSize, $mimeType, $uploadedAt, $uploadedBy, (int)$u['id'], now()]);
            }
        }

        sync_docs_checklist($id);
        single_officer_normalize((int)$id, (int)$u['id']);   // China: one Processing Officer, no front-end slot
        flash('Student saved.');
        redirect($base . "/student.php?id=$id");
    }
}

// Reload fresh record for edit
$docs = [];
$docRows = [];
$studentRemarksList = [];
$consentDocs = [];
$consentTemplates = [];
$activityEntries = [];

if (!$isNew) {
    $r = find_student($u, $id);
    $freshM = q("SELECT meeting_link FROM students WHERE id = ?", [$id])->fetchColumn();
    if ($freshM) $r['meeting_link'] = $freshM;
    foreach (q('SELECT * FROM student_documents WHERE student_id = ?', [$id]) as $d) {
        $docs[(int)$d['doc_index']] = $d['status'];
        $docRows[(int)$d['doc_index']] = $d;
    }
    $customDocs = q('SELECT * FROM custom_documents WHERE student_id = ? ORDER BY id ASC', [$id])->fetchAll();
    require_once APP . '/ocr.php';
    $ocrRows = ocr_rows_for_student((int)$id);
    $studentRemarksList = get_student_remarks($id);
    $studentApps = q("SELECT * FROM student_applications WHERE student_id = ? ORDER BY id ASC", [$id])->fetchAll();
    
    // Consent documents & templates
    $consentDocs = q("SELECT cd.*, u.name AS uploader_name FROM consent_documents cd LEFT JOIN users u ON u.id = cd.uploaded_by WHERE cd.student_id = ? ORDER BY cd.created_at DESC", [$id])->fetchAll();
    $studentCountry = $r['country'] ?? '';
    $applicableTemplate = get_applicable_consent_template($studentCountry);
    // Only this student's country form (and General ones) — never another country's form
    $consentTemplates = q("SELECT ct.*, u.name AS uploader_name FROM consent_templates ct LEFT JOIN users u ON u.id = ct.uploaded_by
        WHERE LOWER(TRIM(COALESCE(ct.country, ''))) IN (LOWER(TRIM(?)), '', 'general')
        ORDER BY CASE WHEN LOWER(TRIM(ct.country)) = LOWER(TRIM(?)) THEN 0 ELSE 1 END, ct.title", [$studentCountry, $studentCountry])->fetchAll();
    
    // Audit Activity Logs
    $activityEntries = q("SELECT al.*, u.name AS actor_name, u.role AS actor_role FROM activity_logs al LEFT JOIN users u ON u.id = al.user_id WHERE al.entity_type = 'student' AND al.entity_id = ? ORDER BY al.created_at DESC LIMIT 50", [$id])->fetchAll();
} else {
    $customDocs = [];
    $ocrRows = [];
    $studentApps = [];
}
if ($errors) foreach (DOCS as $i => $_) $docs[$i] = post('doc_' . $i);
$login = (!$isNew && $admin) ? q("SELECT id, username, active, last_login FROM users WHERE student_id = ?", [$id])->fetch() : null;

$activeCountry = trim((string)(get('country') ?: post('country') ?: ($r['country'] ?? 'Italy')));
if ($activeCountry === '') $activeCountry = 'Italy';
if ($isNew) {
    $r['country'] = $activeCountry;
    if (empty($r['program_level'])) $r['program_level'] = 'MS';
    if (empty($r['received_date'])) $r['received_date'] = today();
    if (empty($r['officer_id']) && ($cDef = (int)(country_row($activeCountry)['default_officer_id'] ?? 0))) {
        $r['officer_id'] = $cDef;             // default back-end officer set in Admin → Countries
    }
    if (empty($r['officer_id'])) {
        $defaultOfficerUser = match ($activeCountry) {
            'France'                   => 'muhammad.usman',
            'Germany'                  => 'nabeel',
            'Czech Republic', 'Austria'=> 'hamza',
            'China'                    => 'zeeshan',
            default                    => null,
        };
        if ($defaultOfficerUser) {
            $defOid = q("SELECT id FROM users WHERE username = ? LIMIT 1", [$defaultOfficerUser])->fetchColumn();
            if ($defOid) $r['officer_id'] = (int)$defOid;
        }
    }
}
$activeFieldGroups = country_field_groups($activeCountry);

page_start($isNew ? "Add {$activeCountry} Student" : $r['name'], $u, PORTALS[$u['role']]['label']);
?>
<p class="small"><a href="<?= h(url($base . '/students.php' . ($activeCountry ? '?country=' . rawurlencode($activeCountry) : ''))) ?>">← Back to <?= h($activeCountry) ?> students</a></p>

<!-- Branch 30% Legacy Data Error Flag (If unresolved in record) -->
<?php if (!$isNew && (($r['branch'] ?? '') === '30%')): ?>
<div class="flash bad" style="border-left:5px solid #dc2626; margin-bottom:1rem; background:rgba(239,68,68,0.08); border-color:#dc2626;">
  <b>⚠ Legacy Data Error Flag:</b> This student record has <code>branch = '30%'</code> due to a column offset in the legacy CSV import. Please correct the branch and refund policy tiers when appropriate.
</div>
<?php endif; ?>

<!-- Counselor Read-Only Informational Notice -->
<?php if ($viewOnly): ?>
<div class="flash" style="margin-bottom:1rem; border-left:5px solid var(--accent); background:var(--surface);">
  <b>View only:</b> this student is not assigned to you, so you can see everything and add remarks or log communication, but not change the record. <?= user_can($u, 'students.edit_all') ? '' : 'The Super Admin can give you “Edit any student” access.' ?>
</div>
<?php elseif ($isCounselor): ?>
<div class="flash" style="margin-bottom:1rem; border-left:5px solid var(--accent); background:var(--surface);">
  <b>Counselor Workspace:</b> You are viewing your assigned student in read-only mode. You can add internal remarks below and upload signed consent forms.
</div>
<?php endif; ?>

<div class="panel-h">
  <div>
    <h1><?= $isNew ? 'Add student' : h($r['name']) ?></h1>

  </div>
  <?php if (!$isNew): 
    $dl = safe_link($r['drive_link'] ?? '');
    $ml = url('meeting.php?id=' . (int)$id);
    $hasMeetBtn = student_has_meeting($r);
  ?>
    <div style="display:flex; gap:0.4rem; flex-wrap:wrap; align-items:center;">
      <?php if ($dl): ?>
        <a class="btn sm" href="<?= h($dl) ?>" target="_blank" rel="noopener noreferrer" title="Open Student Documents Folder in Google Drive">📁 Open Docs Folder</a>
      <?php endif; ?>
      <?php if ($hasMeetBtn): ?>
        <a class="btn sm" href="<?= h($ml) ?>" target="_blank" rel="noopener noreferrer" title="Open Recorded Meeting Video / Zoom Session">🎥 Open Meeting</a>
      <?php else: ?>
        <span class="pill" title="No recorded meeting file found in student folder">🎥 Meeting: Not Available</span>
      <?php endif; ?>
      <a class="btn sm" href="<?= h(url($base . '/progress.php?id=' . (int)$id)) ?>">View Progress</a>
      <a class="btn sm primary" href="<?= h(url($base . '/report.php?id=' . (int)$id . '&format=pdf')) ?>">⬇ Download Report (PDF)</a>
      <a class="btn sm ghost" href="<?= h(url($base . '/report.php?id=' . (int)$id . '&format=csv')) ?>">Download CSV</a>
    </div>
  <?php endif; ?>
</div>

<?php if (!$isNew) { require APP . '/pages/_student_workspace.php'; } ?>

<?php if (!$isNew): 
    $stStatus = $r['student_status'] ?? 'active';
    $isVerified = ($r['csc_status'] ?? '') === 'Verified' || !empty($r['csc_verified_at']);
    $isRefunded = !empty($r['is_refunded']);
?>
<!-- Phase 2 & 3: Lifecycle Status, Verification & Refund Controls (Restricted to Super Admin, Admin, PMS Lead) -->
<section class="panel" style="margin-bottom:1.25rem;">
  <div class="panel-h">
    <h2>Student Status &amp; Controls</h2>
    <div style="display:flex; gap:0.5rem; align-items:center; flex-wrap:wrap;">
      <span class="pill <?= $stStatus === 'active' ? 'ok' : ($stStatus === 'disabled' ? 'bad' : 'warn') ?>" style="<?= $stStatus === 'disabled' ? 'background:#64748b;color:#fff;' : '' ?>">
        Status: <?= h(ucfirst($stStatus)) ?>
      </span>
      <span class="pill <?= $isVerified ? 'ok' : 'acc' ?>">
        <?= $isVerified ? '✓ Verified' : 'Unverified' ?>
      </span>
      <?php if ($isRefunded): ?>
        <span class="pill bad">⚠ Refunded</span>
      <?php endif; ?>
      <?php if (!empty($r['last_edited_at']) && (empty($r['last_remark_at']) || $r['last_remark_at'] < $r['last_edited_at'])): ?>
        <span class="pill bad" style="font-weight:700;">⚠ PENDING ACTION</span>
      <?php endif; ?>
    </div>
  </div>

  <?php if ($canManage): ?>
  <div style="display:flex; gap:1.25rem; flex-wrap:wrap; align-items:flex-start; padding:0.5rem 0;">
    <!-- Status Transition Form -->
    <form method="post" style="display:flex; gap:0.4rem; align-items:center; flex-wrap:wrap;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="change_status">
      <input type="hidden" name="id" value="<?= (int)$id ?>">
      <label class="small muted" style="font-weight:600;">Change Status:</label>
      <select name="student_status" id="status-select" aria-label="Student status" onchange="document.getElementById('disabled-reason-box').style.display = (this.value === 'disabled' ? 'inline-block' : 'none');">
        <option value="active" <?= $stStatus === 'active' ? 'selected' : '' ?>>Active</option>
        <option value="inactive" <?= $stStatus === 'inactive' ? 'selected' : '' ?>>Inactive</option>
        <option value="disabled" <?= $stStatus === 'disabled' ? 'selected' : '' ?>>Disabled</option>
      </select>
      <span id="disabled-reason-box" style="display:<?= $stStatus === 'disabled' ? 'inline-block' : 'none' ?>;">
        <input name="disabled_reason" placeholder="Reason for disabling (required)..." value="<?= h($r['disabled_reason'] ?? '') ?>" style="font-size:0.82rem; padding:0.3rem 0.5rem; width:220px;">
      </span>
      <button class="btn sm" type="submit">Update Status</button>
    </form>

    <!-- Verification Toggle -->
    <form method="post" style="display:flex; gap:0.4rem; align-items:center;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="toggle_verify">
      <input type="hidden" name="id" value="<?= (int)$id ?>">
      <input type="hidden" name="verify" value="<?= $isVerified ? '0' : '1' ?>">
      <button class="btn sm <?= $isVerified ? 'ghost' : 'primary' ?>" type="submit">
        <?= $isVerified ? 'Unmark Verification' : 'Mark as Verified' ?>
      </button>
    </form>

    <!-- Refund Toggle Form -->
    <form method="post" style="display:flex; gap:0.4rem; align-items:center; flex-wrap:wrap;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="update_refund">
      <input type="hidden" name="id" value="<?= (int)$id ?>">
      <label class="check small">
        <input type="checkbox" name="is_refunded" value="1" <?= $isRefunded ? 'checked' : '' ?> onchange="this.form.submit()">
        <span>Mark Refunded</span>
      </label>
      <?php if ($isRefunded): ?>
        <input type="date" name="refund_date" value="<?= h($r['refund_date'] ?? '') ?>" style="font-size:0.82rem; padding:0.25rem 0.4rem;" title="Refund Date">
        <input name="refund_note" value="<?= h($r['refund_note'] ?? '') ?>" placeholder="Refund note..." style="font-size:0.82rem; padding:0.25rem 0.4rem; width:150px;">
        <button class="btn sm" type="submit">Save Refund Details</button>
      <?php endif; ?>
    </form>
  </div>
  <?php else: ?>
  <p class="small muted" style="margin:0.25rem 0 0 0;">
    Lifecycle status, verification, and refunds are managed by Administrators and PMS Leads.
  </p>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($errors): ?><div class="flash bad" role="alert"><?= implode('<br>', array_map('h', $errors)) ?></div><?php endif; ?>

<!-- Main Student Profile Fields Form -->
<form method="post" enctype="multipart/form-data" class="stack" id="sheet-details">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="save">
  <input type="hidden" name="mode" value="<?= $isNew ? 'new' : 'edit' ?>">
  <input type="hidden" name="id" value="<?= (int)$id ?>">
<!-- Country Sheet Entry Format Selector Bar -->
<div class="sheet-switch">
  <div style="display:flex; align-items:center; gap:0.4rem; flex-wrap:wrap;">
    <span class="small" style="font-weight:700; color:var(--fg); margin-right:0.3rem;">Sheet format:</span>
    <?php
      $cFlags = country_flags_map();
      foreach (portal_countries() as $cOpt):
          $switchHref = $isNew
              ? url($base . '/student.php?new=1&country=' . rawurlencode($cOpt))
              : url($base . '/student.php?id=' . (int)$id . '&country=' . rawurlencode($cOpt));
    ?>
      <a href="<?= h($switchHref) ?>" class="btn sm <?= $activeCountry === $cOpt ? 'primary' : 'ghost' ?>" style="font-weight:600;">
        <?= $cFlags[$cOpt] ?? '📍' ?> <?= h($cOpt) ?> Sheet
      </a>
    <?php endforeach; ?>
  </div>
  <span class="small muted">Form fields automatically match the <b><?= h($activeCountry) ?></b> centralized processing sheet</span>
</div>


  <?php foreach ($activeFieldGroups as $group => $fields): ?>
  <fieldset><legend><?= country_flag($activeCountry) ?> <?= h($group) ?></legend><div class="fields">
    <?php $sheetPays = $sheetPays ?? (!$isNew ? student_payments($r) : []);
      foreach ($fields as $k => $f):
        if ($k === 'drive_link') continue;   // the Drive folder link is entered once, in the Documents section
        if (!$isNew && in_array($k, ['meeting_link', 'pending_docs_note', 'docs_checklist'], true)) continue;  // shown in Documents / Meeting sections
        if ($isNew && in_array($k, ['pending_docs_note', 'docs_checklist'], true)) continue;
        $v = (string)($r[$k] ?? '');
        if (str_starts_with($k, 'installment_')) $v = clean_amount($v);
        if ($k === 'name'):
            [$nmFirst, $nmLast] = $isNew ? [(string)($_POST['first_name'] ?? ''), (string)($_POST['last_name'] ?? '')] : student_name_parts($r); ?>
      <label class="f"><span>First name *</span><input name="first_name" value="<?= h($nmFirst) ?>" required minlength="2" maxlength="80" placeholder="As on passport" autocomplete="off" <?= $isCounselor ? 'readonly' : '' ?>></label>
      <label class="f"><span>Last name</span><input name="last_name" value="<?= h($nmLast) ?>" maxlength="80" placeholder="Surname / family name" autocomplete="off" <?= $isCounselor ? 'readonly' : '' ?>></label>
      <?php continue; endif;
        $wide = in_array($f[1], ['textarea', 'readonly_textarea', 'url'], true) || in_array($k, ['disc2', 'disc3'], true) ? ' wide' : ''; ?>
      <label class="f<?= $wide ?>"><span><?= h($f[0]) ?><?= $k === 'name' ? ' *' : '' ?></span>
      <?php switch ($f[1]):
        case 'officer':
            if ($admin): ?>
              <select name="<?= $k ?>" <?= $isCounselor ? 'disabled' : '' ?>><option value="">Not assigned</option>
                <?php foreach ($officers as $o):
                  $deptTag = is_single_officer_country($r['country'] ?? null) ? '' : ' (' . (($o['department'] ?? 'backend') === 'frontend' ? 'Front End' : 'Back End') . ')';   // China: one officer, no team
                ?><option value="<?= $o['id'] ?>" <?= (string)$o['id'] === $v ? 'selected' : '' ?>><?= h($o['name']) ?><?= $deptTag ?></option><?php endforeach; ?>
              </select>
            <?php else: ?><input value="<?= h($officerMap[(int)$v] ?? 'Not assigned') ?>" disabled><?php endif;
            break;
        case 'counselor':
            $cOpts = staff_options()['counselor'];
            foreach (extra_counselor_names() as $xn) $cOpts[] = ['name' => $xn];   // names added with "+ Add counselor…"
            usort($cOpts, fn($a, $b) => strcasecmp((string)$a['name'], (string)$b['name']));
            $cNames = array_map(fn($c) => $c['name'], $cOpts);
            $cAdd = !$isCounselor && can_add_counselor_name($u); ?>
              <select name="<?= $k ?>" <?= $isCounselor ? 'disabled' : '' ?> data-searchable="Search counselor…" data-counselor-select>
                <option value="">Not assigned</option>
                <?php if ($v !== '' && !in_array(strtolower($v), array_map('strtolower', $cNames), true)): ?>
                  <option value="<?= h($v) ?>" selected><?= h($v) ?> (from old sheet)</option>
                <?php endif; ?>
                <?php foreach ($cOpts as $c): ?><option value="<?= h($c['name']) ?>" <?= strcasecmp($v, $c['name']) === 0 ? 'selected' : '' ?>><?= h($c['name']) ?></option><?php endforeach; ?>
                <?php if ($cAdd): ?><option value="__new__">+ Add counselor…</option><?php endif; ?>
              </select>
              <?php if ($cAdd): ?><input name="counselor_new" maxlength="60" placeholder="Type the counselor's name" data-counselor-new hidden><?php endif; ?>
              <?php if (is_admin_role($u['role'] ?? null)): ?><a class="small" href="<?= h(url('admin/counselor_names.php')) ?>">Manage added counselor names</a><?php endif; ?>
        <?php break;
        case 'yn': ?>
              <select name="<?= $k ?>" <?= $isCounselor ? 'disabled' : '' ?>><?php foreach (['' => 'Not set', 'Yes' => 'Yes', 'No' => 'No'] as $ov => $ol): ?><option value="<?= $ov ?>" <?= $v === $ov ? 'selected' : '' ?>><?= $ol ?></option><?php endforeach; ?></select>
        <?php break;
        case 'select': ?>
              <select name="<?= $k ?>" <?= $isCounselor ? 'disabled' : '' ?> <?= ($k === 'country' && $isNew) ? 'onchange="window.location.href=\'?new=1&country=\'+encodeURIComponent(this.value)"' : '' ?>><?php if ($v !== '' && !in_array($v, $f[2], true)): ?><option value="<?= h($v) ?>" selected><?= h($v) ?></option><?php endif; ?><?php foreach ($f[2] as $ov): ?><option value="<?= h($ov) ?>" <?= $v === $ov ? 'selected' : '' ?>><?= $ov === '' ? 'Not set' : h($ov) ?></option><?php endforeach; ?></select>
        <?php break;
        case 'readonly_textarea': ?>
              <textarea rows="2" readonly disabled style="background:var(--sunk); color:var(--muted);"><?= h($v) ?></textarea>
              <span class="small muted">Remarks are append-only. Use the "Add Remark" section below.</span>
        <?php break;
        case 'textarea': ?>
              <textarea name="<?= $k ?>" rows="3" <?= $isCounselor ? 'readonly' : '' ?>><?= h($v) ?></textarea>
        <?php break;
        case 'date': ?>
              <input type="date" name="<?= $k ?>" value="<?= h($v) ?>" <?= $isCounselor ? 'readonly' : '' ?>>
        <?php break;
        case 'url': ?>
              <input type="url" name="<?= $k ?>" value="<?= h($v) ?>" placeholder="https://drive.google.com/..." <?= $isCounselor ? 'readonly' : '' ?>>
              <?php if (safe_link($v)): ?>
                <a class="small" href="<?= h($v) ?>" target="_blank" rel="noopener noreferrer" style="font-weight:600; display:inline-block; margin-top:0.2rem;">
                  <?= $k === 'meeting_link' ? '🎥 Open Meeting / Recording ↗' : '📁 Open Drive Folder ↗' ?>
                </a>
              <?php endif; ?>
        <?php break;
        default:
              $sugg = $isCounselor ? [] : field_suggestions($k); ?>
              <input name="<?= $k ?>" value="<?= h($v) ?>" <?= $k === 'name' ? 'required' : '' ?> <?= $isCounselor ? 'readonly' : '' ?> <?= $sugg ? 'list="dl-' . h($k) . '" autocomplete="off"' : '' ?>>
              <?php if ($sugg): ?><datalist id="dl-<?= h($k) ?>"><?php foreach ($sugg as $sv): ?><option value="<?= h($sv) ?>"></option><?php endforeach; ?></datalist><?php endif; ?>
      <?php endswitch; ?>
      <?php if (!$isNew && (str_starts_with($k, 'installment_') || $k === 'consult1')): ?><span class="small muted sync-hint">↔ synced with Payments</span><?php endif; ?>
      </label>
      <?php if (!$isNew && $k === 'installment_4'): foreach ($sheetPays as $xp): $xn = (int)$xp['installment_no']; if ($xn <= 4) continue; ?>
        <label class="f"><span><?= ordinal_label($xn) ?> Installment status</span>
          <input name="inst_extra[<?= $xn ?>]" value="<?= h($xp['status'] === 'Waived' ? 'Waived' : ($xp['status'] === 'Pending' ? '' : (($xp['amount'] ? clean_amount($xp['amount']) : 'Received') . ($xp['status'] === 'Partially received' ? ' (partial)' : '')))) ?>" <?= $isCounselor ? 'readonly' : '' ?>>
          <span class="small muted sync-hint">↔ synced with Payments</span>
        </label>
      <?php endforeach; endif; ?>
    <?php endforeach; ?>
  </div></fieldset>
  <?php endforeach; ?>

  <?php if ($isNew): ?>
  <fieldset><legend>🏛 Initial University Applications &amp; Remarks (<?= h($activeCountry) ?> Sheet)</legend>
    <p class="muted small">Enter shortlisted or applied universities and any initial remarks for this <?= h($activeCountry) ?> student.</p>
    <div style="display:flex; flex-direction:column; gap:0.6rem; margin-bottom:0.85rem;">
      <?php for ($appRow = 1; $appRow <= 3; $appRow++): ?>
      <div style="display:grid; grid-template-columns:repeat(auto-fit, minmax(150px, 1fr)); gap:0.5rem; background:var(--sunk); padding:0.6rem 0.75rem; border-radius:6px; border:1px solid var(--border);">
        <label class="f" style="margin:0;"><span>University #<?= $appRow ?></span><input name="init_app_university[]" placeholder="University name"></label>
        <label class="f" style="margin:0;"><span>Program / Course</span><input name="init_app_program[]" placeholder="e.g. MSc Data Science"></label>
        <label class="f" style="margin:0;"><span>Track / Type</span><input name="init_app_type[]" placeholder="Campus France / Uni-Assist / Direct"></label>
        <label class="f" style="margin:0;"><span>Deadline</span><input name="init_app_deadline[]" placeholder="YYYY-MM-DD"></label>
        <label class="f" style="margin:0;"><span>Application Fee</span><input name="init_app_fee[]" placeholder="e.g. 60 EUR"></label>
        <label class="f" style="margin:0;"><span>Portal URL</span><input name="init_app_portal_link[]" placeholder="https://..."></label>
        <label class="f" style="margin:0;"><span>Status</span><input name="init_app_status[]" value="Shortlisted" placeholder="Applied / Shortlisted"></label>
      </div>
      <?php endfor; ?>
    </div>
    <div class="fields">
      <label class="f wide">
        <span>Initial Remark / Last Contacted Note</span>
        <textarea name="new_remark_text" rows="2" placeholder="Enter initial remark for this student..."></textarea>
      </label>
    </div>
  </fieldset>
  <?php endif; ?>

  <?php // "drive" / "upload" once an officer has chosen; imported students with only a sheet Drive link show both until someone chooses
    $docsSrc = ($r['docs_source'] ?? '') ?: (safe_link($r['drive_link'] ?? '') ? 'unset' : 'upload'); ?>
  <fieldset id="documents" class="docs-box" data-src="<?= h($docsSrc) ?>" data-link="<?= safe_link($r['drive_link'] ?? '') ? '1' : '0' ?>"><legend>Documents</legend>
    <?php
      $dsInfo = student_pending_docs($r, array_map(fn($d) => $d === 'Uploaded' ? 'Received' : $d, $docs));
      $dsPct = (int)round($dsInfo['in_hand'] / max(1, $dsInfo['required']) * 100);
      $dsMsg = "Assalam o Alaikum " . ($r['name'] ?? '') . ",\nFor your " . ($r['country'] ?? '') . " file, please share the following documents:\n"
             . implode("\n", array_map(fn($x) => '• ' . $x, $dsInfo['missing']))
             . "\n\nRegards,\n" . $u['name'] . "\nScholarshipHive Edutancy";
      $dsWa = preg_replace('/\D+/', '', (string)($r['contact_number'] ?? ''));
      if (str_starts_with($dsWa, '0')) $dsWa = '92' . substr($dsWa, 1);
    ?>
    <?php if (!$isNew): ?>
    <div class="doc-summary">
      <div class="doc-summary-row">
        <?php if ($dsInfo['complete'] && docs_in_drive($r)): ?>
          <span class="pill ok">✓ All documents are in Google Drive</span> <span class="small muted">· counted as Received</span>
        <?php elseif ($dsInfo['complete']): ?>
          <span class="pill ok">✓ All required documents received</span><?php if ($dsInfo['by_sheet']): ?> <span class="small muted">· <?= $dsInfo['by_sheet'] ?> confirmed on the sheet (“Docs checklist”), not ticked one by one yet</span><?php endif; ?>
        <?php else: ?>
          <b class="bad-t"><?= $dsInfo['count'] ?> document<?= $dsInfo['count'] === 1 ? '' : 's' ?> pending</b>
          <span class="muted small">· <?= $dsInfo['in_hand'] ?> of <?= $dsInfo['required'] ?> required in hand</span>
        <?php endif; ?>
        <?php $ocrState = $ocrRows ? ocr_student_state((int)$id) : ''; ?>
        <?php if ($ocrState !== ''): ?><a class="small" href="<?= h(url((is_admin_role($u['role'] ?? '') ? 'admin' : 'officer') . '/ocr_student.php?id=' . (int)$id)) ?>">OCR details — check against originals →</a><?php endif; ?>
        <span style="flex:1"></span>
        <?php if (!$dsInfo['complete'] && !$isCounselor): ?>
          <button type="button" class="btn sm" data-mark-all-docs title="Ticks every required document as Received — then press Save">✓ Mark all received</button>
          <button type="button" class="btn sm" data-copy-text="<?= h($dsMsg) ?>">📋 Copy request</button>
          <?php if (strlen($dsWa) >= 10): ?><a class="btn sm" target="_blank" rel="noopener noreferrer" href="https://wa.me/<?= h($dsWa) ?>?text=<?= rawurlencode($dsMsg) ?>">💬 WhatsApp request</a><?php endif; ?>
        <?php endif; ?>
      </div>
      <div class="doc-summary-bar"><i style="width:<?= $dsPct ?>%"></i></div>
      <?php if (!$dsInfo['complete']): ?><div class="chip-row"><?php foreach ($dsInfo['missing'] as $mdoc): ?><span class="doc-chip"><?= h($mdoc) ?></span><?php endforeach; ?></div><?php endif; ?>
    </div>
    <?php endif; ?>

    <div class="src-switch" role="radiogroup" aria-label="Where are the documents kept?">
      <span class="small muted">Where are this student's documents?<?= $docsSrc === 'unset' ? ' <b class="warn-t">Choose one</b>' : '' ?></span>
      <label><input type="radio" name="docs_source" value="drive" <?= $docsSrc === 'drive' ? 'checked' : '' ?> <?= $isCounselor ? 'disabled' : '' ?>><span>📁 In Google Drive</span></label>
      <label><input type="radio" name="docs_source" value="upload" <?= $docsSrc === 'upload' ? 'checked' : '' ?> <?= $isCounselor ? 'disabled' : '' ?>><span>⬆ Upload here</span></label>
    </div>
    <div class="src-drive">
      <label class="f"><span>Google Drive folder link</span>
        <div class="input-row"><input type="url" name="drive_link" value="<?= h($r['drive_link'] ?? '') ?>" placeholder="https://drive.google.com/drive/folders/…" <?= $isCounselor ? 'readonly' : '' ?>>
        <?php if ($dlk = safe_link($r['drive_link'] ?? '')): ?><a class="btn sm" href="<?= h($dlk) ?>" target="_blank" rel="noopener noreferrer">Open folder ↗</a><?php endif; ?></div>
      </label>
      <p class="small muted src-drive-help">Once the folder link is saved, <b>all required documents count as Received</b> — no need to tick them one by one. Something still missing? Write it in <b>Other documents still needed</b> below.</p>
    </div>

    <div class="doc-grid">
    <?php foreach (DOCS as $i => $d):
      $v = $docs[$i] ?? '';
      if ($v === 'Uploaded') $v = 'Received';
      $dRow = $docRows[$i] ?? null;
      $hasFile = !empty($dRow['file_path']);
      $inDrive = $hasFile && str_starts_with((string)$dRow['file_path'], 'gdrive:');
      $fileName = $dRow['file_name'] ?? '';
      $fileKb = round(($dRow['file_size'] ?? 0) / 1024, 1);
      $optional = $i >= 9 || ($i === 4 && strtoupper((string)($r['program_level'] ?? '')) === 'BS');
    ?>
      <div class="doc-card ds-<?= h(strtolower(str_replace(' ', '-', $v ?: 'none'))) ?><?= $hasFile ? ' has-file' : '' ?><?= $optional ? ' is-optional' : '' ?>">
        <div class="doc-head"><b><?= h($d) ?></b><?php if ($optional): ?><span class="pill sm">later / optional</span><?php endif; ?><?php if ($inDrive): ?><span class="pill sm acc">in Drive</span><?php endif; ?></div>
        <?php if ($hasFile): ?>
          <div class="doc-attachment-box">
            <div class="doc-attachment-name">📎 <?= h($fileName) ?><?php if ($fileKb > 0): ?> <span class="muted" style="font-size:0.75rem;">(<?= $fileKb ?> KB)</span><?php endif; ?></div>
            <div style="display:flex; gap:0.4rem; align-items:center; margin-top:0.3rem;">
              <a class="btn sm" href="<?= h(url('document.php?id=' . $id . '&doc=' . $i)) ?>" target="_blank">View</a>
              <a class="btn sm" href="<?= h(url('document.php?id=' . $id . '&doc=' . $i . '&download=1')) ?>">⬇</a>
              <?php if (!$isCounselor && !$inDrive): ?><label class="small check doc-remove-label"><input type="checkbox" name="remove_doc_file_<?= $i ?>" value="1"> Remove</label><?php endif; ?>
            </div>
            <?php if (!empty($ocrRows['doc:' . $i])): ?><div class="doc-ocr" style="display:flex;gap:0.3rem;align-items:center;flex-wrap:wrap;margin-top:0.3rem;"><?= ocr_badge_html($ocrRows['doc:' . $i], (int)$id) ?></div><?php endif; ?>
          </div>
        <?php endif; ?>
        <?php if (!$isCounselor): ?>
          <label class="dropzone src-upload-only"><input type="file" name="doc_file_<?= $i ?>" accept=".pdf,.jpg,.jpeg,.png,.doc,.docx,.zip"><span data-dz-label>⬆ <?= $hasFile ? 'Replace file' : 'Drop file or click to upload' ?></span></label>
        <?php endif; ?>
        <div class="seg seg-sm doc-status" role="radiogroup" aria-label="<?= h($d) ?> status">
          <?php foreach (['Pending' => 'Pending', 'Requested' => 'Asked', 'Received' => 'Received', 'Verified' => 'Verified', 'Not Required' => 'N/A'] as $ov => $ol): ?>
            <?php $vDis = $isCounselor || ($ov === 'Verified' && $v !== 'Verified' && !can_verify_docs($u)); ?>
            <label title="<?= h($ov === 'Verified' && !can_verify_docs($u) ? 'Verified is set by the PMS Lead after checking' : $ov) ?>"><input type="radio" name="doc_<?= $i ?>" value="<?= h($ov) ?>" <?= ($v === $ov || ($v === '' && $ov === 'Pending')) ? 'checked' : '' ?> <?= $vDis ? 'disabled' : '' ?>><span><?= h($ol) ?></span></label>
          <?php endforeach; ?>
        </div>
      </div>
    <?php endforeach; ?>
    </div>
    <label class="f" style="margin-top:12px;"><span>Other documents still needed <small class="muted">(e.g. LOR, experience letter — leave empty when nothing else is needed)</small></span>
      <input name="pending_docs_note" value="<?= h(doc_note_is_empty($r['pending_docs_note'] ?? '') ? '' : ($r['pending_docs_note'] ?? '')) ?>" placeholder="e.g. LOR, Experience letter" <?= $isCounselor ? 'readonly' : '' ?>>
    </label>
  </fieldset>

  <div class="actions">
    <?php if (!$isCounselor): ?>
      <button class="btn primary" type="submit"><?= $isNew ? 'Create student' : 'Save profile changes' ?></button>
    <?php else: ?>
      <span class="pill muted" style="font-size:0.85rem; padding:0.4rem 0.8rem;"><?= $viewOnly ? 'View only' : 'Counselor Read-Only Access' ?></span>
    <?php endif; ?>
    <a class="btn" href="<?= h(url($base . '/students.php')) ?>">Back to list</a>
  </div>
</form>

<?php if (!$isNew): ?>
<!-- Multi-Country University Applications & Shortlisted Programs Section -->
<?php
  $apSent = array_values(array_filter($studentApps, fn($x) => app_is_submitted($x['status'])));
  $apLeft = array_values(array_filter($studentApps, fn($x) => app_is_remaining($x['status'])));
  $apOther = array_values(array_filter($studentApps, fn($x) => !app_is_submitted($x['status']) && !app_is_remaining($x['status'])));
  $apOffers = count(array_filter($studentApps, fn($x) => preg_match('/offer|accept|enrol|admit/i', (string)$x['status'])));
  $apRejected = count(array_filter($studentApps, fn($x) => preg_match('/reject|refus/i', (string)$x['status'])));
  $apTot = count($apSent) + count($apLeft);
  $apTone = function (string $st): string {
      if (preg_match('/reject|refus/i', $st)) return 'bad';
      if (preg_match('/offer|accept|enrol|admit/i', $st)) return 'ok';
      return app_is_submitted($st) ? 'acc' : 'warn';
  };
  $isDate = fn($v) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$v);
  $appCard = function (array $app) use ($id, $isCounselor, $apTone, $isDate, $u): string {
      $aid = (int)$app['id']; $st = (string)($app['status'] ?: 'Shortlisted');
      $left = app_is_remaining($st);
      $late = $left && $isDate($app['deadline'] ?? '') && $app['deadline'] < date('Y-m-d');
      $soon = $left && $isDate($app['deadline'] ?? '') && !$late && $app['deadline'] <= date('Y-m-d', strtotime('+14 days'));
      $pl = safe_link($app['portal_link'] ?? null);
      ob_start(); ?>
      <article class="pa-card <?= $left ? 'is-left' : 'is-sent' ?>" id="app-<?= $aid ?>">
        <div class="pa-top">
          <div class="pa-uni"><b><?= h($app['university'] ?: 'University') ?></b><small><?= h($app['program'] ?: '—') ?></small></div>
          <span class="pill sm <?= $apTone($st) ?>"><?= h($st) ?></span>
        </div>
        <div class="pa-meta">
          <?php if (!empty($app['application_type'])): ?><span class="pa-tag"><?= h($app['application_type']) ?></span><?php endif; ?>
          <?php if (!empty($app['deadline'])): ?><span class="pa-tag <?= $late ? 'is-bad' : ($soon ? 'is-warn' : '') ?>" title="Deadline">⏰ <?= h($isDate($app['deadline']) ? fmt_date($app['deadline']) : mb_strimwidth((string)$app['deadline'], 0, 30, '…')) ?><?= $late ? ' · passed' : ($soon ? ' · soon' : '') ?></span><?php endif; ?>
          <?php if (!empty($app['applied_date'])): ?><span class="pa-tag is-ok">✓ Applied <?= h($isDate($app['applied_date']) ? fmt_date($app['applied_date']) : $app['applied_date']) ?></span><?php endif; ?>
          <?php if (!empty($app['application_fee'])): ?><span class="pa-tag">💳 <?= h($app['application_fee']) ?></span><?php endif; ?>
          <?php if (!empty($app['nostrification_status'])): ?><span class="pa-tag">Nostr. <?= h($app['nostrification_status']) ?></span><?php endif; ?>
          <?php if (!empty($app['language_req'])): ?><span class="pa-tag">🗣 <?= h(mb_strimwidth((string)$app['language_req'], 0, 40, '…')) ?></span><?php endif; ?>
        </div>
        <?php if ($pl || !empty($app['portal_id']) || !empty($app['portal_password'])): ?>
        <div class="pa-portal">
          <?php if ($pl): ?><a class="btn sm" href="<?= h($pl) ?>" target="_blank" rel="noopener noreferrer">🔗 Portal ↗</a><?php endif; ?>
          <?php if (!empty($app['portal_id'])): ?><span class="pa-cred">ID <code><?= h($app['portal_id']) ?></code><button type="button" class="pa-copy" data-copy-text="<?= h($app['portal_id']) ?>" title="Copy ID">⧉</button></span><?php endif; ?>
          <?php if (!empty($app['portal_password']) && !$isCounselor): ?><span class="pa-cred">Password <code data-secret="<?= h($app['portal_password']) ?>">••••••</code><button type="button" class="pa-copy" data-reveal title="Show / hide">👁</button><button type="button" class="pa-copy" data-copy-text="<?= h($app['portal_password']) ?>" title="Copy password">⧉</button></span><?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if (!empty($app['remarks'])): ?><p class="pa-note">“<?= h($app['remarks']) ?>”</p><?php endif; ?>
        <?php if (!empty($app['submitted_by'])): ?><small class="muted">By <?= h($app['submitted_by']) ?></small><?php endif; ?>
        <?php if (!$isCounselor): ?>
        <div class="pa-actions">
          <?php if ($left): ?>
            <form method="post"><?= csrf_field() ?><input type="hidden" name="action" value="quick_submit_application"><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="app_id" value="<?= $aid ?>"><button class="btn sm primary" type="submit">✓ Mark submitted</button></form>
          <?php endif; ?>
          <button type="button" class="btn sm" data-pa-edit>✎ Edit</button>
          <button class="btn sm danger-ghost" type="submit" form="pa-del-<?= $aid ?>" title="Remove this university from the shortlist">🗑 Remove</button>
        </div>
        <form method="post" class="pa-edit fields" hidden>
          <?= csrf_field() ?><input type="hidden" name="action" value="update_application"><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="app_id" value="<?= $aid ?>">
          <label class="f"><span>University</span><input name="app_university" value="<?= h($app['university'] ?? '') ?>" list="dl-unis" required></label>
          <label class="f"><span>Program</span><input name="app_program" value="<?= h($app['program'] ?? '') ?>" list="dl-progs"></label>
          <label class="f"><span>Status</span><select name="app_status"><?php if (!in_array($st, APPLICATION_STATUSES, true)): ?><option selected><?= h($st) ?></option><?php endif; ?><?php foreach (APPLICATION_STATUSES as $o): ?><option <?= $o === $st ? 'selected' : '' ?>><?= h($o) ?></option><?php endforeach; ?></select></label>
          <label class="f"><span>Track / type</span><input name="app_type" value="<?= h($app['application_type'] ?? '') ?>" list="dl-app-types"></label>
          <label class="f"><span>Deadline</span><input name="app_deadline" value="<?= h($app['deadline'] ?? '') ?>" placeholder="YYYY-MM-DD"></label>
          <label class="f"><span>Applied on</span><input name="app_applied_date" value="<?= h($app['applied_date'] ?? '') ?>" placeholder="YYYY-MM-DD"></label>
          <label class="f"><span>Application fee</span><input name="app_fee" value="<?= h($app['application_fee'] ?? '') ?>"></label>
          <label class="f"><span>Nostrification</span><input name="app_nostrification_status" value="<?= h($app['nostrification_status'] ?? '') ?>"></label>
          <label class="f"><span>Language requirement</span><input name="app_language_req" value="<?= h($app['language_req'] ?? '') ?>"></label>
          <label class="f"><span>Portal link</span><input name="app_portal_link" value="<?= h($app['portal_link'] ?? '') ?>" placeholder="https://…"></label>
          <label class="f"><span>Portal ID</span><input name="app_portal_id" value="<?= h($app['portal_id'] ?? '') ?>"></label>
          <label class="f"><span>Portal password</span><input name="app_portal_password" placeholder="<?= !empty($app['portal_password']) ? 'saved — leave empty to keep' : '' ?>" autocomplete="off"></label>
          <label class="f"><span>Submitted by</span><input name="app_submitted_by" value="<?= h($app['submitted_by'] ?? '') ?>"></label>
          <label class="f wide"><span>Remarks</span><input name="app_remarks" value="<?= h($app['remarks'] ?? '') ?>"></label>
          <div class="pa-edit-act wide"><button class="btn sm primary" type="submit">Save changes</button><button type="button" class="btn sm ghost" data-pa-edit>Cancel</button>
            <span style="flex:1"></span>
            <button class="btn sm danger-ghost" type="submit" form="pa-del-<?= $aid ?>">🗑 Delete application</button></div>
        </form>
        <form method="post" id="pa-del-<?= $aid ?>" onsubmit="return confirm('Remove <?= h(addslashes((string)($app['university'] ?: 'this university'))) ?><?= !empty($app['program']) ? ' – ' . h(addslashes((string)$app['program'])) : '' ?> from this student\'s list?');" hidden><?= csrf_field() ?><input type="hidden" name="action" value="delete_application"><input type="hidden" name="id" value="<?= (int)$id ?>"><input type="hidden" name="app_id" value="<?= $aid ?>"></form>
        <?php endif; ?>
      </article>
      <?php return (string)ob_get_clean();
  };
?>
<section class="panel" id="applications" style="margin-top:1.5rem;">
  <div class="panel-h">
    <div><div class="eyebrow">University applications</div><h2>🏛 Shortlisted &amp; submitted</h2>
      <p>Every university for <?= h($r['name']) ?> — still to submit, submitted, and results. Portal logins are kept with each application.</p></div>
    <div class="row-actions"><a class="btn sm primary" href="<?= h(url($base . '/matchmaker.php?id=' . (int)$id)) ?>" title="Universities in the catalogue that fit this student">🎯 Match Maker</a> <a class="btn sm ghost" href="<?= h(url($base . '/programs.php?country=' . rawurlencode((string)($r['country'] ?? '')))) ?>">University programs →</a></div>
  </div>
  <?php if (!$studentApps): ?>
    <div class="empty" style="margin-bottom:1rem;">No universities shortlisted yet. Add the first one below.</div>
  <?php else: ?>
    <div class="pa-sum">
      <span class="pa-stat"><b><?= count($studentApps) ?></b> universities</span>
      <span class="pa-stat ok"><b><?= count($apSent) ?></b> submitted</span>
      <span class="pa-stat warn"><b><?= count($apLeft) ?></b> still to submit</span>
      <?php if ($apOffers): ?><span class="pa-stat ok"><b><?= $apOffers ?></b> offers</span><?php endif; ?>
      <?php if ($apRejected): ?><span class="pa-stat bad"><b><?= $apRejected ?></b> rejected</span><?php endif; ?>
      <div class="pa-progress" title="<?= $apTot ? round(count($apSent) / $apTot * 100) : 0 ?>% submitted"><i style="width:<?= $apTot ? round(count($apSent) / $apTot * 100) : 0 ?>%"></i></div>
    </div>
    <?php if ($apLeft): ?><h3 class="pa-h warn-t">📝 Still to submit (<?= count($apLeft) ?>)</h3><div class="pa-grid"><?php foreach ($apLeft as $app) echo $appCard($app); ?></div><?php endif; ?>
    <?php if ($apSent): ?><h3 class="pa-h ok-t">✅ Submitted (<?= count($apSent) ?>)</h3><div class="pa-grid"><?php foreach ($apSent as $app) echo $appCard($app); ?></div><?php endif; ?>
    <?php if ($apOther): ?><h3 class="pa-h muted">Withdrawn (<?= count($apOther) ?>)</h3><div class="pa-grid"><?php foreach ($apOther as $app) echo $appCard($app); ?></div><?php endif; ?>
  <?php endif; ?>

  <?php if (!$isCounselor): ?>
  <details style="background:var(--sunk); border:1px solid var(--border); border-radius:6px; padding:0.85rem 1rem;">
    <summary style="cursor:pointer; font-weight:700; font-size:0.9rem;">➕ Add a university</summary>
    <form method="post" class="fields" style="margin-top:0.85rem;">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="add_application">
      <input type="hidden" name="id" value="<?= (int)$id ?>">
      <input type="hidden" name="app_country" value="<?= h($r['country'] ?: 'Italy') ?>">
      <label class="f"><span>University Name *</span><input name="app_university" required list="dl-unis" autocomplete="off" placeholder="Start typing — suggestions from the programs directory"></label>
      <label class="f"><span>Program / Course *</span><input name="app_program" list="dl-progs" autocomplete="off" placeholder="e.g. MSc Data Science, BSc Economics"></label>
      <?php
        $uniCountry = (string)($r['country'] ?? '');
        $uniList = cache_remember('unis_' . $uniCountry, 600, fn() => q("SELECT DISTINCT university FROM university_programs WHERE university IS NOT NULL AND university != '' AND (? = '' OR LOWER(country) = LOWER(?)) UNION SELECT DISTINCT university FROM student_applications WHERE university IS NOT NULL AND university != '' AND (? = '' OR LOWER(country) = LOWER(?)) ORDER BY 1 LIMIT 400", [$uniCountry, $uniCountry, $uniCountry, $uniCountry])->fetchAll(PDO::FETCH_COLUMN));
        $progList = cache_remember('progs_' . $uniCountry, 600, fn() => q("SELECT DISTINCT programme FROM university_programs WHERE programme IS NOT NULL AND programme != '' AND (? = '' OR LOWER(country) = LOWER(?)) UNION SELECT DISTINCT program FROM student_applications WHERE program IS NOT NULL AND program != '' AND (? = '' OR LOWER(country) = LOWER(?)) ORDER BY 1 LIMIT 500", [$uniCountry, $uniCountry, $uniCountry, $uniCountry])->fetchAll(PDO::FETCH_COLUMN));
      ?>
      <datalist id="dl-unis"><?php foreach ($uniList as $o): ?><option value="<?= h($o) ?>"></option><?php endforeach; ?></datalist>
      <datalist id="dl-progs"><?php foreach ($progList as $o): ?><option value="<?= h($o) ?>"></option><?php endforeach; ?></datalist>
      <label class="f"><span>Application Track / Type</span><input name="app_type" list="dl-app-types" placeholder="e.g. Campus France, Uni-Assist, Direct"></label>
      <datalist id="dl-app-types"><?php foreach (APPLICATION_TYPES as $o): ?><option value="<?= h($o) ?>"></option><?php endforeach; ?></datalist>
      <label class="f"><span>Status</span><select name="app_status"><?php foreach (APPLICATION_STATUSES as $o): ?><option <?= $o === 'Shortlisted' ? 'selected' : '' ?>><?= h($o) ?></option><?php endforeach; ?></select></label>
      <label class="f"><span>Deadline</span><input type="date" name="app_deadline"></label>
      <label class="f"><span>Applied Date</span><input type="date" name="app_applied_date"></label>
      <label class="f"><span>Application Fee</span><input name="app_fee" placeholder="e.g. 60 EUR - Paid"></label>
      <label class="f"><span>Nostrification Status</span><input name="app_nostrification_status" placeholder="e.g. Paid / Waived / Pending"></label>
      <label class="f"><span>Portal URL</span><input name="app_portal_link" placeholder="https://..."></label>
      <label class="f"><span>Portal Login / ID</span><input name="app_portal_id" placeholder="Username or ID"></label>
      <label class="f"><span>Portal Password</span><input name="app_portal_password" placeholder="Portal password"></label>
      <label class="f"><span>Submitted By</span><input name="app_submitted_by" value="<?= h($u['name']) ?>"></label>
      <label class="f wide"><span>Application Remarks / Notes</span><input name="app_remarks" placeholder="Any notes on documents, interview, or offer status..."></label>
      <div class="f"><span>&nbsp;</span><button class="btn primary sm" type="submit">Add University Application</button></div>
    </form>
  </details>
  <?php endif; ?>
</section>

<!-- Phase 3: Signed Student Consent Documents Section -->
<section class="panel" id="consent" style="margin-top:1.5rem;">
  <div class="panel-h">
    <h2>Signed Consent Documents &amp; Country Templates</h2>
    <p>Upload signed student consent forms and download country-specific templates.</p>
  </div>

  <div style="display:grid; grid-template-columns: repeat(auto-fit, minmax(300px, 1fr)); gap:1.25rem;">
    <!-- Upload Signed Consent -->
    <div style="background:var(--sunk); border:1px solid var(--border); border-radius:6px; padding:1rem;">
      <h3 style="font-size:0.95rem; margin-top:0; margin-bottom:0.5rem;">Upload Signed Consent</h3>
      <form method="post" enctype="multipart/form-data" class="stack">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="upload_consent_doc">
        <input type="hidden" name="id" value="<?= (int)$id ?>">
        
        <?php if (!empty($consentTemplates)): ?>
        <label class="f">
          <span>Associated Template:</span>
          <select name="template_id">
            <option value="">General / None</option>
            <?php foreach ($consentTemplates as $ct): ?>
              <option value="<?= (int)$ct['id'] ?>"><?= h($ct['title']) ?> (<?= h($ct['country'] ?: 'Global') ?>)</option>
            <?php endforeach; ?>
          </select>
        </label>
        <?php endif; ?>

        <label class="f">
          <span>Select File (PDF, DOCX, JPG, PNG &le; 10MB):</span>
          <input type="file" name="consent_doc" accept=".pdf,.docx,.jpg,.jpeg,.png" required style="font-size:0.82rem;">
        </label>
        <div>
          <button class="btn sm primary" type="submit">Upload Signed Consent</button>
        </div>
      </form>
    </div>

    <!-- Country Consent Templates Available -->
    <div style="background:var(--sunk); border:1px solid var(--border); border-radius:6px; padding:1rem;">
      <h3 style="font-size:0.95rem; margin-top:0; margin-bottom:0.5rem;">Official Consent Templates</h3>
      
      <?php if ($applicableTemplate): ?>
        <div style="background:var(--surface); border:1.5px solid var(--accent, #0284c7); border-radius:6px; padding:0.75rem 0.85rem; margin-bottom:0.75rem;">
          <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
            <div>
              <span class="pill sm acc" style="font-weight:700;">
                <?= !empty($applicableTemplate['country']) ? '📍 ' . h($applicableTemplate['country']) : '🌐 General Template' ?>
              </span>
              <div style="font-weight:700; font-size:0.92rem; margin-top:0.25rem;"><?= h($applicableTemplate['title']) ?></div>
              <div class="small muted"><?= h($applicableTemplate['original_name']) ?> &middot; <?= round((int)$applicableTemplate['file_size'] / 1024, 1) ?> KB</div>
            </div>
            <a class="btn sm primary" href="<?= h(url('consent_download.php?type=template&id=' . (int)$applicableTemplate['id'] . '&download=1')) ?>">⬇ Download Template</a>
          </div>
        </div>
      <?php endif; ?>

      <?php if (empty($consentTemplates)): ?>
        <p class="small muted">No consent templates configured in the system yet.</p>
      <?php else: ?>
        <div class="small muted" style="margin-bottom:0.35rem; font-weight:600;">All Available System Templates:</div>
        <div style="display:flex; flex-direction:column; gap:0.4rem;">
          <?php foreach ($consentTemplates as $ct): ?>
            <div style="display:flex; justify-content:space-between; align-items:center; background:var(--surface); border:1px solid var(--border); border-radius:4px; padding:0.4rem 0.6rem;">
              <div>
                <b style="font-size:0.85rem;"><?= h($ct['title']) ?></b>
                <div class="small muted"><?= h($ct['country'] ?: 'General') ?> &middot; <?= round((int)$ct['file_size'] / 1024, 1) ?> KB</div>
              </div>
              <a class="btn sm" href="<?= h(url('consent_download.php?type=template&id=' . (int)$ct['id'] . '&download=1')) ?>">⬇ Download</a>
            </div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Uploaded Consent Documents List -->
  <div style="margin-top:1.25rem;">
    <h3 style="font-size:0.95rem; margin-bottom:0.5rem;">Uploaded Consent Files for this Student</h3>
    <?php if (empty($consentDocs)): ?>
      <p class="small muted">No signed consent documents attached yet.</p>
    <?php else: ?>
      <div class="tbl"><table>
        <thead>
          <tr>
            <th>Document</th>
            <th>Size</th>
            <th>Uploaded By</th>
            <th>Date</th>
            <th>Action</th>
          </tr>
        </thead>
        <tbody>
          <?php foreach ($consentDocs as $cd): ?>
            <tr>
              <td><b>📄 <?= h($cd['original_name']) ?></b></td>
              <td><?= round((int)$cd['file_size'] / 1024, 1) ?> KB</td>
              <td><?= h($cd['uploader_name'] ?: 'Staff') ?></td>
              <td class="num"><?= h(fmt_date(substr((string)$cd['created_at'], 0, 10))) ?></td>
              <td>
                <a class="btn sm primary" href="<?= h(url('consent_download.php?type=doc&id=' . (int)$cd['id'])) ?>">⬇ Download</a>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table></div>
    <?php endif; ?>
  </div>
</section>

<?php require APP . '/pages/_student_comms.php'; ?>

<!-- Phase 2: Append-Only Remarks Timeline & Form -->
<section class="panel" id="remarks" style="margin-top:1.5rem;">
  <div class="panel-h">
    <h2>Remarks &amp; Activity Log (<?= count($studentRemarksList) ?>)</h2>
    <p>Remarks are append-only. Adding a remark clears the Pending status.</p>
  </div>

  <!-- Add Remark Form (Available to all staff and counselors) -->
  <form method="post" class="fields" style="margin-bottom:1.25rem;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="add_remark">
    <input type="hidden" name="id" value="<?= (int)$id ?>">
    <label class="f wide">
      <span>Add New Internal Remark</span>
      <textarea name="remark_text" rows="3" required placeholder="Type a new remark or update for this student..."></textarea>
    </label>
    <div class="f">
      <span>&nbsp;</span>
      <button class="btn primary" type="submit">Add Remark</button>
    </div>
  </form>

  <!-- Remarks List -->
  <div class="list">
  <?php if (empty($studentRemarksList)): ?>
    <div class="empty">No remarks recorded yet.</div>
  <?php else: ?>
    <?php foreach ($studentRemarksList as $rem):
        $isLegacy = ($rem['author_name'] === 'Legacy import') || empty($rem['author_id']);
        $isCounselorRemark = (($rem['author_role'] ?? '') === 'counselor');
    ?>
      <div class="li" style="flex-direction:column; align-items:flex-start; gap:0.4rem; padding:0.85rem 1rem;">
        <div style="display:flex; justify-content:space-between; width:100%; align-items:center; flex-wrap:wrap; gap:0.5rem;">
          <div style="font-size:0.85rem;">
            <b><?= h($rem['author_name']) ?></b>
            <?php if ($isLegacy): ?>
              <span class="pill" style="font-size:0.7rem; margin-left:0.35rem; font-weight:600;">Legacy</span>
            <?php else: ?>
              <?php if ($isCounselorRemark): ?>
                <span class="pill sm" style="background:#0284c7; color:#fff; font-size:0.68rem; font-weight:600; margin-left:0.35rem;">Counselor</span>
              <?php endif; ?>
              <span class="muted small" style="margin-left:0.35rem;">· <?= h(fmt_date(substr((string)$rem['created_at'], 0, 10))) ?> (<?= h(time_ago((string)$rem['created_at'])) ?>)</span>
            <?php endif; ?>
          </div>
          <?php if ($admin && !$isLegacy): ?>
            <div style="display:flex; gap:0.3rem;">
              <form method="post" style="display:inline;" onsubmit="return confirm('Delete this remark?');">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete_remark">
                <input type="hidden" name="id" value="<?= (int)$id ?>">
                <input type="hidden" name="remark_id" value="<?= (int)$rem['id'] ?>">
                <button class="btn sm bad" type="submit" style="padding:0.15rem 0.4rem; font-size:0.72rem;">Delete</button>
              </form>
            </div>
          <?php endif; ?>
        </div>
        <div style="font-size:0.9rem; line-height:1.5; color:var(--fg); white-space:pre-wrap;"><?= h($rem['remark_text']) ?></div>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
  </div>
</section>

<!-- Phase 3: Audit Activity Log Section -->
<section class="panel" id="audit-log" style="margin-top:1.5rem;">
  <div class="panel-h">
    <h2>Student Audit History (<?= count($activityEntries) ?> entries)</h2>
    <p>Comprehensive audit record of updates, remarks, and status changes for compliance.</p>
  </div>

  <?php if (empty($activityEntries)): ?>
    <p class="small muted">No audit activity recorded yet for this student.</p>
  <?php else: ?>
    <div class="tbl"><table>
      <thead>
        <tr>
          <th>Action</th>
          <th>Actor</th>
          <th>Details</th>
          <th>Timestamp</th>
        </tr>
      </thead>
      <tbody>
        <?php foreach ($activityEntries as $ae): 
            $actionLabel = ucwords(str_replace('_', ' ', (string)$ae['action']));
            $newV = json_decode((string)($ae['new_values'] ?? ''), true);
            $oldV = json_decode((string)($ae['old_values'] ?? ''), true);
        ?>
          <tr>
            <td><span class="pill sm"><?= h($actionLabel) ?></span></td>
            <td>
              <b><?= h($ae['actor_name'] ?: 'System') ?></b>
              <?php if (!empty($ae['actor_role'])): ?>
                <span class="small muted">(<?= h(role_label($ae['actor_role'])) ?>)</span>
              <?php endif; ?>
            </td>
            <td class="small">
              <?php if ($ae['action'] === 'status_changed'): ?>
                Status changed: <s><?= h($oldV['student_status'] ?? 'unknown') ?></s> &rarr; <b><?= h($newV['student_status'] ?? '') ?></b>
                <?php if (!empty($newV['disabled_reason'])): ?> (Reason: <?= h($newV['disabled_reason']) ?>)<?php endif; ?>
              <?php elseif ($ae['action'] === 'remark_added'): ?>
                Added remark: <i>"<?= h(mb_substr($newV['remark'] ?? '', 0, 75)) ?>"</i>
              <?php elseif ($ae['action'] === 'bulk_updated'): ?>
                Bulk updated: <?php if (isset($newV['program_level'])): ?>Program: <b><?= h($newV['program_level']) ?></b> <?php endif; ?><?php if (isset($newV['country'])): ?>Country: <b><?= h($newV['country']) ?></b><?php endif; ?>
              <?php elseif ($ae['action'] === 'refund_updated'): ?>
                Refund: <b><?= !empty($newV['is_refunded']) ? 'Marked Refunded' : 'Unmarked' ?></b>
              <?php elseif ($ae['action'] === 'verification_updated'): ?>
                Verification: <b><?= h($newV['csc_status'] ?? '') ?></b>
              <?php else: ?>
                <?= h(json_encode($newV, JSON_UNESCAPED_UNICODE)) ?>
              <?php endif; ?>
            </td>
            <td class="num small"><?= h($ae['created_at']) ?></td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table></div>
  <?php endif; ?>
</section>
<?php endif; ?>

<?php if ($login): ?>
<section class="panel danger" style="margin-top:20px;">
  <div class="panel-h"><h2>Student login account</h2><p>Credentials this student uses to access their portal.</p></div>
  <p>Username: <code class="mono"><?= h($login['username']) ?></code> &middot; Status: <span class="pill <?= $login['active'] ? 'ok' : 'bad' ?>"><?= $login['active'] ? 'Active' : 'Disabled' ?></span> &middot; Last sign-in: <?= $login['last_login'] ? h(fmt_date(substr($login['last_login'], 0, 10))) : 'Never' ?></p>
  <form method="post" class="row-actions"><?= csrf_field() ?>
    <input type="hidden" name="student_id" value="<?= (int)$id ?>">
    <button class="btn sm" formaction="<?= h(url('admin/logins.php')) ?>" name="action" value="reset">Reset password</button>
    <button class="btn sm" formaction="<?= h(url('admin/logins.php')) ?>" name="action" value="toggle"><?= $login['active'] ? 'Disable account' : 'Enable account' ?></button>
  </form>
</section>
<?php endif; ?>

<?php if (!$isNew && $admin): ?>
<section class="panel danger" style="margin-top:20px;">
  <div class="panel-h"><h2>Delete student</h2><p>Removes the student record, all uploaded document files, and their portal login account permanently.</p></div>
  <form method="post" class="stack"><?= csrf_field() ?><input type="hidden" name="action" value="delete">
    <label class="check"><input type="checkbox" name="confirm" value="yes"><span>I understand this cannot be undone</span></label>
    <div><button class="btn bad" type="submit">Delete student</button></div>
  </form>
</section>
<?php endif; ?>

<?php page_end();
