<?php
declare(strict_types=1);

/**
 * Migration 027 — Merge of the 1 Dec sheets: Italy Front-End + Back-End dashboards, China and France (with France's
 * university & programme list). Puts back students who are missing from the portal and fills what is still empty.
 * Runs on the live database, so nothing staff entered on the portal is lost:
 *  - a student is matched by e-mail, else by name in the same country (plus counselor / registration date when two
 *    students share a name); a sheet name spelt slightly differently (e.g. "Umar Massod") also matches;
 *  - a new student is added only when no match is found; two students with the same name are never merged;
 *  - a field is filled only while it is still empty; nothing already in the portal is overwritten;
 *  - remarks and university applications are added only when the same one is not already there.
 * Running it again (or on another copy of the database) changes nothing that is already there.
 * The plan is in data_027_sheets_01dec.json (built from the four sheets).
 */
return function (PDO $pdo): void {
    $plan = json_decode((string)file_get_contents(__DIR__ . '/data_027_sheets_01dec.json'), true);
    if (!is_array($plan)) throw new RuntimeException('027: plan file missing or unreadable');
    $now = gmdate('Y-m-d H:i:s');
    $key = function ($s): string {
        $s = mb_strtolower((string)$s);
        $s = preg_replace('/\s*-\s*bs\b/', '', $s);
        $s = preg_replace('#\b(bs|ms|s/o.*|process stop|\d+\s*apply)\b#', '', $s);
        return preg_replace('/[^a-z]/', '', $s);
    };
    $ck = fn($c): string => explode(' ', trim(preg_replace('/[^a-z ]/', '', mb_strtolower((string)$c))) ?: '')[0] ?? '';
    $mail = function ($m): string { $m = mb_strtolower(trim((string)$m)); return str_contains($m, '@') ? $m : ''; };
    $nt = fn($s) => preg_replace('/\W+/u', '', mb_strtolower((string)$s));

    $scols = array_column($pdo->query('PRAGMA table_info(students)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $acols = array_column($pdo->query('PRAGMA table_info(student_applications)')->fetchAll(PDO::FETCH_ASSOC), 'name');

    // staff by name: officers (processing staff / PMS leads) and counselors
    $staff = ['officer' => [], 'counselor' => []];
    foreach ($pdo->query("SELECT id, name, role FROM users WHERE COALESCE(active, 1) = 1 AND role IN ('processing_staff','pms_lead','officer','counselor')")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $staff[$u['role'] === 'counselor' ? 'counselor' : 'officer'][mb_strtolower(trim((string)$u['name']))] = (int)$u['id'];
    }

    // students already in the portal, per country
    $pool = [];
    foreach ($pdo->query("SELECT id, name, COALESCE(country,'') country, COALESCE(email,'') email, COALESCE(counselor,'') counselor, COALESCE(received_date,'') received FROM students")->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $pool[mb_strtolower($s['country'])][] = $s;
    }
    $match = function (array $op) use (&$pool, $key, $ck, $mail) {
        $list = $pool[mb_strtolower($op['country'])] ?? [];
        $f = $op['fill']; $em = $mail($f['email'] ?? ''); $d = (string)($f['received_date'] ?? '');
        if ($em !== '') {
            $m = array_values(array_filter($list, fn($e) => $mail($e['email']) === $em));
            if (count($m) === 1) return (int)$m[0]['id'];
        }
        $keys = array_map($key, array_merge([$op['name']], (array)($op['alias'] ?? [])));
        $c = array_values(array_filter($list, fn($e) => in_array($key($e['name']), $keys, true)));
        if (!$c) return null;
        $other = fn($e) => $em !== '' && $mail($e['email']) !== '' && $mail($e['email']) !== $em && $d !== '' && substr($e['received'], 0, 10) !== '' && substr($e['received'], 0, 10) !== $d;
        $sc = fn($e) => $ck($e['counselor']) !== '' && $ck($e['counselor']) === $ck($f['counselor'] ?? '');
        $sd = fn($e) => $d !== '' && substr($e['received'], 0, 10) === $d;
        foreach ([fn($e) => $sc($e) && $sd($e), fn($e) => $sc($e) && !$other($e), $sd] as $test) {
            $m = array_values(array_filter($c, $test));
            if (count($m) === 1) return (int)$m[0]['id'];
            if (count($m) > 1) return 'ambiguous';
        }
        if (count($c) === 1 && ($ck($c[0]['counselor']) === '' || empty($f['counselor'])) && !$other($c[0])) return (int)$c[0]['id'];
        return 'new';   // same name but another counselor and date: another student
    };

    $pendingIsEmpty = ['drive_link', 'email', 'student_password', 'portal_id', 'portal_password', 'recovery_email', 'last_degree', 'gpa', 'intake', 'applied_for', 'contact_number'];
    $n = ['new' => 0, 'fields' => 0, 'remarks' => 0, 'apps' => 0, 'ambiguous' => 0];
    foreach ($plan as $op) {
        $f = (array)($op['fill'] ?? []);
        // staff names -> portal accounts
        if (!empty($f['officer']) && isset($staff['officer'][mb_strtolower($f['officer'])])) $f['officer_id'] = $staff['officer'][mb_strtolower($f['officer'])];
        if (!empty($f['frontend_officer'])) {
            $f['frontend_officer_name'] = $f['frontend_officer'];
            if (isset($staff['officer'][mb_strtolower($f['frontend_officer'])])) $f['frontend_officer_id'] = $staff['officer'][mb_strtolower($f['frontend_officer'])];
        }
        if (!empty($f['counselor']) && isset($staff['counselor'][mb_strtolower($f['counselor'])])) $f['assigned_counselor_id'] = $staff['counselor'][mb_strtolower($f['counselor'])];
        unset($f['officer'], $f['frontend_officer']);

        $sid = $match($op);
        if ($sid === 'ambiguous') { $n['ambiguous']++; continue; }
        if (!is_int($sid)) {
            $parts = preg_split('/\s+/', trim((string)$op['name']), 2);
            $ins = ['name' => trim((string)$op['name']), 'country' => $op['country'], 'student_status' => 'active', 'is_legacy' => 0, 'is_refunded' => 0,
                    'entered_by' => 1, 'created_at' => $now, 'updated_at' => $now, 'pending_since' => $now, 'last_edited_at' => $now,
                    'first_name' => $parts[0] ?? '', 'last_name' => $parts[1] ?? ''];
            $ins = array_intersect_key($ins, array_flip($scols));
            $pdo->prepare('INSERT INTO students (' . implode(',', array_map(fn($c) => "\"$c\"", array_keys($ins))) . ') VALUES (' . implode(',', array_fill(0, count($ins), '?')) . ')')
                ->execute(array_values($ins));
            $sid = (int)$pdo->lastInsertId();
            $pool[mb_strtolower($op['country'])][] = ['id' => $sid, 'name' => $ins['name'], 'country' => $op['country'], 'email' => (string)($f['email'] ?? ''),
                                                      'counselor' => (string)($f['counselor'] ?? ''), 'received' => (string)($f['received_date'] ?? '')];
            $n['new']++;
        }
        foreach ($f as $col => $val) {
            if (!in_array($col, $scols, true) || $val === null || $val === '') continue;
            // "Pending" written in place of a missing detail (drive link, e-mail, degree …) counts as empty; a real status is kept
            $placeholder = in_array($col, $pendingIsEmpty, true) ? " OR LOWER(TRIM(CAST(\"$col\" AS TEXT))) IN ('pending', 'n/a')" : '';
            $u = $pdo->prepare("UPDATE students SET \"$col\" = ? WHERE id = ? AND (\"$col\" IS NULL OR TRIM(CAST(\"$col\" AS TEXT)) = ''$placeholder)");
            $u->execute([$val, $sid]);
            $n['fields'] += $u->rowCount();
        }
        if (!empty($op['remarks'])) {
            $have = array_map($nt, $pdo->query('SELECT remark_text FROM student_remarks WHERE deleted_at IS NULL AND student_id = ' . $sid)->fetchAll(PDO::FETCH_COLUMN));
            foreach ($op['remarks'] as [$text, $date, $author]) {
                if (in_array($nt($text), $have, true)) continue;
                $ts = $date ? $date . ' 12:00:00' : $now;
                $pdo->prepare('INSERT INTO student_remarks (student_id, remark_text, author_id, author_name, created_at) VALUES (?,?,NULL,?,?)')->execute([$sid, $text, $author, $ts]);
                $pdo->prepare("UPDATE students SET last_remark_at = MAX(COALESCE(last_remark_at, ''), ?), remarks = COALESCE(NULLIF(TRIM(remarks), ''), ?) WHERE id = ?")->execute([$ts, $text, $sid]);
                $have[] = $nt($text); $n['remarks']++;
            }
        }
        foreach ((array)($op['apps'] ?? []) as $a) {
            $d = $pdo->prepare('SELECT 1 FROM student_applications WHERE student_id = ? AND LOWER(TRIM(university)) = LOWER(TRIM(?)) AND LOWER(TRIM(program)) = LOWER(TRIM(?))');
            $d->execute([$sid, $a['university'], $a['program']]);
            if ($d->fetchColumn()) continue;
            $a = array_intersect_key($a, array_flip($acols));
            $a['student_id'] = $sid; $a['created_at'] = $now; $a['updated_at'] = $now;
            $cols = array_keys($a);
            $pdo->prepare('INSERT INTO student_applications (' . implode(',', array_map(fn($c) => "\"$c\"", $cols)) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
                ->execute(array_values($a));
            $n['apps']++;
        }
    }
    echo "  -> 1 Dec sheets: {$n['new']} students added back, {$n['fields']} empty fields filled, {$n['remarks']} remarks, {$n['apps']} applications"
       . ($n['ambiguous'] ? " ({$n['ambiguous']} left alone: more than one student with that name)" : '') . "\n";
};
