<?php
declare(strict_types=1);

/**
 * Daily Work Report (Admin → Reports → Daily Work): what every officer did on one day.
 * Read only — it collects what the portal already records:
 *   activity_logs (structured changes), activity_log (uploads, sign-ins …), student_remarks, student_communications,
 *   student_stage_history (journey steps) and assignment_history (officer / counselor / country changes).
 */

const WR_CATS = [
    'added'        => ['Students added',   '➕'],
    'edit'         => ['Profile edits',    '✏️'],
    'documents'    => ['Documents',        '📄'],
    'remarks'      => ['Remarks',          '💬'],
    'calls'        => ['Calls & messages', '📞'],
    'stages'       => ['Journey steps',    '🧭'],
    'applications' => ['Applications',     '🎓'],
    'payments'     => ['Payments',         '💳'],
    'status'       => ['Status / refund',  '🚦'],
    'assign'       => ['Assignments',      '🔀'],
    'admin'        => ['Admin & settings', '⚙️'],
    'other'        => ['Other',            '•'],
];

const WR_ACTIONS = [   // activity_logs action => [what it means, category]
    'created' => ['Added the student', 'added'],
    'updated' => ['Edited the profile', 'edit'],
    'bulk_updated' => ['Bulk update', 'edit'],
    'meeting_updated' => ['Updated the meeting', 'edit'],
    'documents_received' => ['Marked documents received', 'documents'],
    'consent_received' => ['Consent received', 'documents'],
    'first_meeting_held' => ['First meeting held', 'edit'],
    'first_meeting_followup' => ['First meeting follow-up', 'edit'],
    'tax_meeting_held' => ['Tax meeting held', 'edit'],
    'tax_meeting_followup' => ['Tax meeting follow-up', 'edit'],
    'shortlisting_added' => ['Added university shortlisting', 'applications'],
    'credentials_added' => ['Added email / portal accounts', 'edit'],
    'document_status' => ['Changed a document status', 'documents'],
    'ocr_details_checked' => ['Checked OCR details against the original', 'documents'],
    'ocr_details_corrected' => ['Corrected OCR details', 'documents'],
    'remark_edited' => ['Edited a remark', 'remarks'],
    'remark_deleted' => ['Deleted a remark', 'remarks'],
    'assistant_remark' => ['Remark through the assistant', 'remarks'],
    'status_changed' => ['Changed the student status', 'status'],
    'refunded' => ['Updated refund', 'status'],
    'verified' => ['Updated verification', 'status'],
    'processing_status_set' => ['Set the processing status', 'status'],
    'payment_updated' => ['Updated a payment', 'payments'],
    'payment_removed' => ['Removed a payment', 'payments'],
    'payments_synced_from_sheet' => ['Payments taken from the sheet', 'payments'],
    'application_added' => ['Added an application', 'applications'],
    'application_updated' => ['Updated an application', 'applications'],
    'application_submitted' => ['Submitted an application', 'applications'],
    'application_unsubmitted' => ['Marked an application not submitted', 'applications'],
    'application_deleted' => ['Deleted an application', 'applications'],
    'cases_transferred' => ['Transferred cases', 'assign'],
];
// recorded better in their own tables (read below), so not taken twice
const WR_SKIP = ['stage_updated', 'assignment_changed', 'country_changed', 'communication_logged', 'remark_added'];

function wr_field_label(string $k): string {
    static $map = ['frontend_officer_id' => 'Front-End officer', 'officer_id' => 'Back-End officer', 'assigned_counselor_id' => 'Counselor',
        'assigned_pms_lead_id' => 'PMS Lead', 'csc_status' => 'Verification', 'student_status' => 'Student status', 'is_refunded' => 'Refunded',
        'program_level' => 'Program level', 'applied_for' => 'Applying for', 'received_date' => 'Registration date', 'contact_number' => 'Contact',
        'follow_up_1' => 'Follow-up 1', 'follow_up_2' => 'Follow-up 2', 'follow_up_3' => 'Follow-up 3', 'cgpa' => 'CGPA', 'ielts' => 'IELTS'];
    return $map[$k] ?? ucfirst(str_replace('_', ' ', $k));
}

/** A value as shown in the report: passwords are never shown, long text is cut. */
function wr_value(string $key, mixed $v): string {
    if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
    $v = trim((string)$v);
    if ($v !== '' && preg_match('/pass(word)?|pwd|secret|token/i', $key)) return '••••';
    return mb_strlen($v) > 160 ? mb_substr($v, 0, 160) . '…' : $v;
}

/** [label, old, new] rows from an activity_logs entry. */
function wr_changes(string $action, ?array $old, ?array $new): array {
    $out = [];
    if ($action === 'updated' && isset($old['changes']) && is_array($old['changes'])) {
        foreach ($old['changes'] as $k => $pair) $out[] = [wr_field_label((string)$k), wr_value((string)$k, $pair[0] ?? ''), wr_value((string)$k, $pair[1] ?? '')];
        return $out;
    }
    if ($action === 'updated') return [];
    $hide = ['remark_id', 'document_ocr', 'author', 'deleted_at', 'deleted_by', 'name', 'token', 'id'];
    foreach ((array)$new as $k => $v) {
        if (in_array($k, $hide, true)) continue;
        $o = is_array($old) && array_key_exists($k, $old) ? $old[$k] : '';
        $out[] = [wr_field_label((string)$k), wr_value((string)$k, $o), wr_value((string)$k, $v)];
    }
    foreach ((array)$old as $k => $v) {   // e.g. a deleted remark's text
        if (in_array($k, $hide, true) || array_key_exists($k, (array)$new)) continue;
        $out[] = [wr_field_label((string)$k), wr_value((string)$k, $v), ''];
    }
    return $out;
}

/**
 * Everything done on $date (Y-m-d), optionally by one person.
 * Returns ['events' => [...], 'staff' => [id => user row], 'students' => [id => [name, country]]].
 * An event: uid, time (H:i), at (full), cat, sid (student id or null), text, changes [[label, old, new]], note.
 */
function work_report_data(string $date, ?int $onlyUser = null): array {
    $from = $date . ' 00:00:00';
    $to = date('Y-m-d', strtotime($date . ' +1 day')) . ' 00:00:00';
    $ev = [];
    [$devIds, $adminId, $dropIds] = wr_developer_map();
    $add = function (?int $uid, string $at, string $cat, ?int $sid, string $text, array $changes = [], string $note = '') use (&$ev, $onlyUser, $devIds, $adminId, $dropIds) {
        if ($uid && isset($dropIds[$uid])) return;
        if ($uid && isset($devIds[$uid])) {   // the developer's work is shown as Admin's; their sign-ins are not shown
            if ($cat === 'session') return;
            $uid = $adminId;
        }
        if (!$uid || ($onlyUser && $uid !== $onlyUser)) return;
        $ev[] = ['uid' => $uid, 'at' => $at, 'time' => substr($at, 11, 5), 'cat' => $cat, 'sid' => $sid ?: null, 'text' => $text, 'changes' => $changes, 'note' => $note];
    };
    $safe = function (callable $fn) { try { $fn(); } catch (Throwable $e) { error_log('work report: ' . $e->getMessage()); } };

    // 1. structured changes
    $safe(function () use ($from, $to, $add) {
        foreach (q('SELECT * FROM activity_logs WHERE created_at >= ? AND created_at < ? ORDER BY created_at, id', [$from, $to]) as $r) {
            $a = (string)$r['action'];
            if (in_array($a, WR_SKIP, true)) continue;
            $old = json_decode((string)($r['old_values'] ?? ''), true);
            $new = json_decode((string)($r['new_values'] ?? ''), true);
            $isStudent = $r['entity_type'] === 'student';
            [$text, $cat] = WR_ACTIONS[$a] ?? [ucfirst(str_replace('_', ' ', $a)), $isStudent ? 'edit' : 'admin'];
            if (!$isStudent) {
                $text = ucfirst(str_replace('_', ' ', (string)$r['entity_type'])) . ': ' . mb_strtolower($text);
                if ($a !== 'cases_transferred') $cat = str_starts_with((string)$r['entity_type'], 'consent_document') ? 'documents' : 'admin';
            }
            $add((int)$r['user_id'], (string)$r['created_at'], $cat, $isStudent ? (int)$r['entity_id'] : null, $text, wr_changes($a, is_array($old) ? $old : null, is_array($new) ? $new : null));
        }
    });
    // 2. simple log lines (uploads, document status, sign-in / sign-out, downloads …)
    $safe(function () use ($from, $to, $add) {
        foreach (q('SELECT * FROM activity_log WHERE created_at >= ? AND created_at < ? ORDER BY created_at, id', [$from, $to]) as $r) {
            $a = trim((string)$r['action']);
            if (in_array($a, ['Updated student', 'Added student'], true)) continue;   // already in 1. with the details
            $cat = match (true) {
                in_array($a, ['Signed in', 'Signed out'], true) => 'session',
                (bool)preg_match('/^(Uploaded|Deleted custom document|Marked document|Marked all core)/', $a) => 'documents',
                str_starts_with($a, 'Attached meeting') => 'edit',
                (bool)preg_match('/^(Viewed|Previewed|Downloaded|Exported)/', $a) => 'other',
                default => $r['student_id'] ? 'other' : 'admin',
            };
            $add((int)$r['user_id'], (string)$r['created_at'], $cat, (int)($r['student_id'] ?? 0) ?: null, $a);
        }
    });
    // 3. remarks (full text)
    $safe(function () use ($from, $to, $add) {
        foreach (q('SELECT id, student_id, remark_text, author_id, created_at, deleted_at FROM student_remarks WHERE created_at >= ? AND created_at < ? ORDER BY created_at, id', [$from, $to]) as $r) {
            $t = trim((string)$r['remark_text']);
            $add((int)$r['author_id'], (string)$r['created_at'], 'remarks', (int)$r['student_id'], 'Added a remark' . ($r['deleted_at'] ? ' (deleted later)' : ''), [], mb_strlen($t) > 400 ? mb_substr($t, 0, 400) . '…' : $t);
        }
    });
    // 4. calls / WhatsApp / email logged
    $safe(function () use ($from, $to, $add) {
        foreach (q('SELECT * FROM student_communications WHERE created_at >= ? AND created_at < ? ORDER BY created_at, id', [$from, $to]) as $r) {
            $what = trim(ucfirst((string)$r['channel']) . ' ' . ($r['direction'] ? '(' . $r['direction'] . ')' : ''));
            $add((int)$r['created_by'], (string)$r['created_at'], 'calls', (int)$r['student_id'], 'Logged ' . ($what !== '' ? $what : 'a contact'),
                 $r['follow_up_date'] ? [['Follow-up date', '', (string)$r['follow_up_date']]] : [], trim((string)$r['summary']));
        }
    });
    // 5. journey steps
    $safe(function () use ($from, $to, $add) {
        foreach (q('SELECT * FROM student_stage_history WHERE changed_at >= ? AND changed_at < ? ORDER BY changed_at, id', [$from, $to]) as $r) {
            $label = defined('JOURNEY_STAGES') ? (JOURNEY_STAGES[$r['stage_key']][0] ?? $r['stage_key']) : $r['stage_key'];
            $add((int)$r['changed_by'], (string)$r['changed_at'], 'stages', (int)$r['student_id'], 'Journey step: ' . $label,
                 [['Status', (string)($r['old_status'] ?? ''), (string)($r['new_status'] ?? '')]], trim((string)($r['notes'] ?? '')));
        }
    });
    // 6. officer / counselor / country changes
    $safe(function () use ($from, $to, $add) {
        foreach (q('SELECT * FROM assignment_history WHERE changed_at >= ? AND changed_at < ? ORDER BY changed_at, id', [$from, $to]) as $r) {
            $label = $r['field'] === 'country' ? 'Country' : (ASSIGNMENT_FIELDS[$r['field']] ?? wr_field_label((string)$r['field']));
            $add((int)$r['changed_by'], (string)$r['changed_at'], 'assign', (int)$r['student_id'], 'Changed ' . $label,
                 [[$label, (string)($r['old_name'] ?? ''), (string)($r['new_name'] ?? '')]], trim((string)($r['note'] ?? '')));
        }
    });

    usort($ev, fn($a, $b) => strcmp($a['at'], $b['at']));

    $staff = [];
    if ($adminId === WR_ADMIN_ID) $staff[WR_ADMIN_ID] = ['id' => WR_ADMIN_ID, 'name' => 'Admin', 'username' => '', 'role' => 'super_admin', 'department' => '', 'countries' => '', 'country_list' => '', 'branch' => '', 'active' => 1];
    foreach (q("SELECT id, name, username, role, COALESCE(department, 'backend') AS department, countries, branch, active FROM users WHERE role != 'student'")->fetchAll() as $s) {
        if (isset($devIds[(int)$s['id']]) || isset($dropIds[(int)$s['id']])) continue;   // the developer accounts are never listed
        $c = json_decode((string)($s['countries'] ?? ''), true);
        $s['country_list'] = is_array($c) ? implode(', ', $c) : '';
        $staff[(int)$s['id']] = $s;
    }
    $students = [];
    $ids = array_values(array_unique(array_filter(array_map(fn($e) => $e['sid'], $ev))));
    foreach (array_chunk($ids, 400) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        foreach (q("SELECT id, name, country FROM students WHERE id IN ($ph)", $chunk) as $s) $students[(int)$s['id']] = [(string)$s['name'], (string)($s['country'] ?? '')];
    }
    foreach ($ev as &$e) $e['country'] = $e['sid'] ? trim($students[$e['sid']][1] ?? '') : '';
    unset($e);
    return ['events' => $ev, 'staff' => $staff, 'students' => $students];
}

/** Per person: counts per category, students worked on, first / last time, sign-in. Sorted by most work. */
function work_report_overview(array $data): array {
    $rows = [];
    foreach ($data['events'] as $e) {
        $r = &$rows[$e['uid']];
        $r ??= ['uid' => $e['uid'], 'cats' => array_fill_keys(array_keys(WR_CATS), 0), 'total' => 0, 'students' => [], 'first' => null, 'last' => null, 'signin' => null];
        if ($e['cat'] === 'session') {
            if (str_starts_with($e['text'], 'Signed in') && !$r['signin']) $r['signin'] = $e['time'];
        } else {
            $r['cats'][$e['cat']]++;
            $r['total']++;
            if ($e['sid']) $r['students'][$e['sid']] = true;
        }
        $r['first'] ??= $e['time'];
        $r['last'] = $e['time'];
        unset($r);
    }
    $rows = array_values($rows);
    usort($rows, fn($a, $b) => [$b['total'], count($b['students'])] <=> [$a['total'], count($a['students'])]);
    return $rows;
}

const WR_ADMIN_ID = -1;   // "Admin" when there is no ordinary admin account to show the developer's work under

/**
 * The developer account(s) (users.hidden = 1) never appear in the report: what they do is shown as done by Admin
 * (the main Admin account, or an "Admin" line). Hidden view-only accounts are left out.
 * Returns [developer ids => true, id to show instead, left-out ids => true].
 */
function wr_developer_map(): array {
    static $m = null;
    if ($m !== null) return $m;
    $dev = []; $drop = [];
    try {
        foreach (q('SELECT id, COALESCE(read_only, 0) AS ro FROM users WHERE COALESCE(hidden, 0) = 1')->fetchAll() as $r) {
            if ((int)$r['ro'] === 1) $drop[(int)$r['id']] = true; else $dev[(int)$r['id']] = true;   // hidden view-only accounts: left out completely
        }
    } catch (Throwable) {}
    $admin = null;
    if ($dev) {
        try {
            $admin = (int)q("SELECT id FROM users WHERE role IN ('super_admin', 'admin') AND active = 1 AND COALESCE(hidden, 0) = 0 AND COALESCE(read_only, 0) = 0
                             ORDER BY CASE WHEN LOWER(username) = 'admin' THEN 0 ELSE 1 END, CASE role WHEN 'super_admin' THEN 0 ELSE 1 END, id LIMIT 1")->fetchColumn() ?: null;
        } catch (Throwable) {}
    }
    return $m = [$dev, $admin ?: WR_ADMIN_ID, $drop];
}

/**
 * Country-wise: for every country, the people who logged in / worked on that country's students, with their counts.
 * People who signed in but changed nothing are shown under their own country (Team), or under "Other work".
 * Returns [country => ['people' => [uid => row like the overview], 'students' => [sid => true], 'total' => n]], biggest first.
 */
function work_report_by_country(array $data): array {
    $out = [];
    $touch = function (string $c, int $uid) use (&$out) {
        $out[$c] ??= ['people' => [], 'students' => [], 'total' => 0];
        $out[$c]['people'][$uid] ??= ['uid' => $uid, 'cats' => array_fill_keys(array_keys(WR_CATS), 0), 'total' => 0, 'students' => [], 'first' => null, 'last' => null, 'signin' => null];
        return $c;
    };
    $signin = []; $span = [];
    foreach ($data['events'] as $e) {
        if ($e['cat'] === 'session' && str_starts_with($e['text'], 'Signed in')) $signin[$e['uid']] ??= $e['time'];
        $span[$e['uid']][0] ??= $e['time'];
        $span[$e['uid']][1] = $e['time'];
        if ($e['cat'] === 'session') continue;
        $c = $touch($e['country'] !== '' ? $e['country'] : '', $e['uid']);
        $p = &$out[$c]['people'][$e['uid']];
        $p['cats'][$e['cat']]++;
        $p['total']++;
        $p['first'] ??= $e['time'];
        $p['last'] = $e['time'];
        if ($e['sid']) { $p['students'][$e['sid']] = true; $out[$c]['students'][$e['sid']] = true; }
        $out[$c]['total']++;
        unset($p);
    }
    // signed in, nothing changed: under their own country
    $lists = function_exists('staff_country_lists') ? staff_country_lists() : [];
    foreach ($span as $uid => $t) {
        $found = false;
        foreach ($out as $c => $g) if (isset($g['people'][$uid])) $found = true;
        if ($found) continue;
        $own = $lists[$uid] ?? [];
        $c = $own ? ucwords($own[0]) : '';
        foreach (function_exists('portal_countries') ? portal_countries(true) : [] as $pc) if ($own && strcasecmp($pc, $own[0]) === 0) $c = $pc;
        $touch($c, $uid);
        $out[$c]['people'][$uid]['first'] = $t[0];
        $out[$c]['people'][$uid]['last'] = $t[1];
    }
    foreach ($out as &$g) {
        foreach ($g['people'] as $uid => &$p) $p['signin'] = $signin[$uid] ?? null;
        unset($p);
        uasort($g['people'], fn($a, $b) => [$b['total'], count($b['students'])] <=> [$a['total'], count($a['students'])]);
    }
    unset($g);
    uksort($out, fn($a, $b) => ($a === '') <=> ($b === '') ?: ($out[$b]['total'] <=> $out[$a]['total'] ?: strcasecmp($a, $b)));
    return $out;
}

/**
 * All reports: every day of a month (Y-m) that has recorded work, newest first, with how many people worked and
 * how much was done. The records are never deleted, so the report of any old day can always be opened again.
 */
function work_report_days(string $month): array {
    $from = $month . '-01 00:00:00';
    $to = date('Y-m-01', strtotime($month . '-01 +1 month')) . ' 00:00:00';
    [$devIds, $adminId, $dropIds] = wr_developer_map();
    $days = [];
    $sources = [
        ['activity_logs', 'created_at', 'user_id', "action NOT IN ('" . implode("','", WR_SKIP) . "')"],
        ['activity_log', 'created_at', 'user_id', "action NOT IN ('Signed out', 'Updated student', 'Added student')"],
        ['student_remarks', 'created_at', 'author_id', '1=1'],
        ['student_communications', 'created_at', 'created_by', '1=1'],
        ['student_stage_history', 'changed_at', 'changed_by', '1=1'],
        ['assignment_history', 'changed_at', 'changed_by', '1=1'],
    ];
    foreach ($sources as [$t, $col, $ucol, $where]) {
        try {
            $rows = q("SELECT SUBSTR(CAST($col AS TEXT), 1, 10) AS d, $ucol AS uid, COUNT(*) AS n,
                              SUM(CASE WHEN " . ($t === 'activity_log' ? "action = 'Signed in'" : '1 = 0') . " THEN 1 ELSE 0 END) AS s
                       FROM $t WHERE $col >= ? AND $col < ? AND $ucol IS NOT NULL AND $where GROUP BY SUBSTR(CAST($col AS TEXT), 1, 10), $ucol", [$from, $to])->fetchAll();
        } catch (Throwable $e) { error_log('work report days: ' . $e->getMessage()); continue; }
        foreach ($rows as $r) {
            $uid = (int)$r['uid'];
            if (isset($dropIds[$uid])) continue;
            $work = (int)$r['n'] - (int)$r['s'];
            if (isset($devIds[$uid])) { if ($work <= 0) continue; $uid = $adminId; }
            $d = (string)$r['d'];
            $days[$d] ??= ['date' => $d, 'people' => [], 'total' => 0];
            $days[$d]['people'][$uid] = ($days[$d]['people'][$uid] ?? 0) + max(0, $work);
            $days[$d]['total'] += max(0, $work);
        }
    }
    krsort($days);
    return array_values($days);
}

function wr_team_label(array $s): string {
    $role = function_exists('role_label') ? role_label($s['role']) : $s['role'];
    if (in_array($s['role'], ['processing_staff', 'officer'], true)) $role = $s['department'] === 'frontend' ? 'Front End' : 'Back End';
    return trim($role . ($s['country_list'] !== '' ? ' · ' . $s['country_list'] : ''));
}

/** Excel: Overview + Details. */
function work_report_sheets(array $data, array $overview, string $date): array {
    $nice = date('D j M Y', strtotime($date));
    $ov = [];
    foreach ($overview as $o) {
        $s = $data['staff'][$o['uid']] ?? ['name' => '#' . $o['uid'], 'role' => '', 'department' => '', 'country_list' => ''];
        $row = [$s['name'], wr_team_label($s), $o['signin'] ?? '', $o['first'] ?? '', $o['last'] ?? '', count($o['students'])];
        foreach (array_keys(WR_CATS) as $c) $row[] = $o['cats'][$c];
        $row[] = $o['total'];
        $ov[] = $row;
    }
    $cw = [];
    foreach (work_report_by_country($data) as $c => $g) {
        foreach ($g['people'] as $p) {
            $s = $data['staff'][$p['uid']] ?? ['name' => '#' . $p['uid'], 'role' => '', 'department' => '', 'country_list' => ''];
            $row = [$c !== '' ? $c : 'Other work', $s['name'], wr_team_label($s), $p['signin'] ?? '', trim(($p['first'] ?? '') . ' – ' . ($p['last'] ?? ''), ' –'), count($p['students'])];
            foreach (array_keys(WR_CATS) as $k) $row[] = $p['cats'][$k];
            $row[] = $p['total'];
            $cw[] = $row;
        }
    }
    $det = [];
    foreach ($data['events'] as $e) {
        if ($e['cat'] === 'session') continue;
        $st = $e['sid'] ? ($data['students'][$e['sid']] ?? ['#' . $e['sid'], '']) : ['', ''];
        $ch = implode("\n", array_map(fn($c) => $c[0] . ': ' . ($c[1] !== '' ? $c[1] . ' → ' : '') . ($c[2] !== '' ? $c[2] : '(empty)'), $e['changes']));
        $det[] = [$e['time'], $data['staff'][$e['uid']]['name'] ?? '#' . $e['uid'], WR_CATS[$e['cat']][0] ?? $e['cat'], $e['sid'] ?: '', $st[0], $st[1], $e['text'], $ch, $e['note']];
    }
    return [
        ['name' => 'Overview', 'title' => 'Daily Work Report — ' . $nice, 'subtitle' => count($overview) . ' people worked · ' . count($data['events']) . ' entries · made ' . date('Y-m-d H:i'),
         'freeze_cols' => 1, 'filter' => true,
         'headers' => array_merge(['Officer', 'Team', 'Signed in', 'First', 'Last', 'Students worked on'], array_map(fn($c) => $c[0], array_values(WR_CATS)), ['Total']), 'rows' => $ov],
        ['name' => 'By country', 'title' => 'Country-wise — ' . $nice, 'subtitle' => 'Who logged in for each country and what they did', 'freeze_cols' => 2, 'filter' => true,
         'headers' => array_merge(['Country', 'Officer', 'Team', 'Signed in', 'Active', 'Students'], array_map(fn($c) => $c[0], array_values(WR_CATS)), ['Total']), 'rows' => $cw],
        ['name' => 'Details', 'title' => 'What each officer did — ' . $nice, 'freeze_cols' => 2, 'filter' => true, 'wrap' => [6, 7, 8],
         'headers' => ['Time', 'Officer', 'Type', 'Student #', 'Student', 'Country', 'What', 'Changes (old → new)', 'Text / note'], 'rows' => $det],
    ];
}
