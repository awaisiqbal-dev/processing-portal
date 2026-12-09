<?php
declare(strict_types=1);

/**
 * Migration 032 — Italy catalogue update + Match Maker (4 Dec 2026).
 *
 * 1. Loads the processing team's updated "Study in Italy" workbook (data_032_italy_catalogue.json, made with
 *    app/italy_excel_to_json.py) into the Admissions Reader catalogue that the Match Maker reads:
 *      - ur_universities : one row per Italian university; the "Universities Status" sheet fills the new columns
 *                          (status, application portal, fee, English certificate, intake dates, CGPA rule, video)
 *      - ur_programs     : master + bachelor programmes (MS sheet, BS sheet, direct pre-enrolment sheets).
 *                          A programme already in the catalogue (same university, same name, same level) is updated;
 *                          a new one is added. Every changed value is written to the Reader history (ur_changes,
 *                          status SAVED) so it shows under Admissions Reader → History and can be undone there.
 *                          Old Excel rows of Italy that are not in the new workbook get status REMOVED (also in the
 *                          history, undoable) — programmes staff added by hand in the Reader are never touched.
 * 2. ur_country_notes: the workbook's "No Courses SUBJECTS" and "Italy Package 2027" sheets, shown by the Match Maker.
 *
 * Since 033 the data file is gone (033 replaces Italy completely), so 032 only adds the columns and the notes table.
 * Nothing is invented: empty cells stay empty, programme dates are never borrowed from the university row.
 */
return function (PDO $pdo): void {
    $now = date('Y-m-d H:i:s');
    $cols = fn(string $t): array => array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    $add = function (string $t, string $col, string $def) use ($pdo, $cols): void { if (!in_array($col, $cols($t), true)) $pdo->exec("ALTER TABLE $t ADD COLUMN $col $def"); };

    // ---------------------------------------------------------------- schema
    foreach (['portal_name', 'apply_link', 'apply_method', 'video_link', 'status', 'apply_fee', 'english_required', 'cgpa_required', 'intakes', 'notes', 'source_sheet', 'info_updated_at'] as $c) {
        $add('ur_universities', $c, 'TEXT NULL');
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_country_notes (
        id INTEGER PRIMARY KEY AUTOINCREMENT, country_code TEXT NOT NULL, kind TEXT NOT NULL, subject TEXT NULL,
        note TEXT NULL, source TEXT NULL, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_country_notes ON ur_country_notes(country_code, kind)");

    $file = __DIR__ . '/data_032_italy_catalogue.json';
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($data) || empty($data['programs'])) { echo "  -> data_032_italy_catalogue.json missing — schema only\n"; return; }
    $cc = 'IT';
    $source = (string)($data['source'] ?? 'Study in Italy workbook');
    $pdo->prepare('INSERT OR IGNORE INTO ur_countries (code, name, active, created_at) VALUES (?,?,1,?)')->execute([$cc, 'Italy', $now]);

    // ---------------------------------------------------------------- names
    $fold = function (?string $s): string {
        $s = (string)$s;
        $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
        $s = strtolower($t !== false ? $t : $s);
        $s = str_replace(['&'], ' and ', $s);
        return trim((string)preg_replace('/\s+/', ' ', (string)preg_replace('/[^a-z0-9]+/', ' ', $s)));
    };
    // spellings used in the sheets → one key per university
    $alias = [   // keys and values are already folded (lower case, without "university", "of", "di" …)
        'padua' => 'padova', 'univeristy padova' => 'padova',
        'politecino milano' => 'politecnico milano',
        'milan bicocca' => 'milano bicocca', 'milan university bicocca' => 'milano bicocca', 'milano bicocca' => 'milano bicocca',
        'milan university' => 'milan', 'milano' => 'milan',
        'polytechnic turin' => 'politecnico torino', 'polytechnic torino' => 'politecnico torino',
        'genoa' => 'genova',
        'tor vergata' => 'rome tor vergata', 'tor vergata rome' => 'rome tor vergata',
        'napoli federico ii' => 'naples federico ii',
        'napoli parthenope' => 'naples parthenope',
        'modena' => 'modena and reggio emilia',
        'peraguia' => 'perugia', 'foro italico rome' => 'rome foro italico',
        'sapienza rome' => 'sapienza',
        'polytechnic bari' => 'politecnico bari',
    ];
    $uniKey = function (?string $name) use ($fold, $alias): string {
        $k = $fold(preg_replace('/\(.*?\)|\*/', ' ', (string)$name));
        $k = trim((string)preg_replace('/\b(the|university|universita|universit|degli|studi|of|di|della|del)\b/', ' ', $k));
        $k = trim((string)preg_replace('/\s+/', ' ', $k));
        return $alias[$k] ?? $k;
    };
    $progKey = fn(?string $n): string => $fold(preg_replace('/\s+1 jan$/i', '', trim((string)$n)));

    // ---------------------------------------------------------------- universities
    $unis = [];   // key => ['id' => .., 'name' => .., 'n' => programmes]
    foreach ($pdo->query("SELECT u.id, u.name, (SELECT COUNT(*) FROM ur_programs p WHERE p.university_id = u.id) AS n FROM ur_universities u WHERE u.country_code = 'IT' ORDER BY u.id")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $k = $uniKey($u['name']);
        if (!isset($unis[$k]) || (int)$u['n'] > $unis[$k]['n']) $unis[$k] = ['id' => (int)$u['id'], 'name' => $u['name'], 'n' => (int)$u['n']];
    }
    $sameKeyIds = [];   // key => every university id with that key (old duplicates)
    foreach ($pdo->query("SELECT id, name FROM ur_universities WHERE country_code = 'IT'")->fetchAll(PDO::FETCH_ASSOC) as $u) $sameKeyIds[$uniKey($u['name'])][] = (int)$u['id'];

    $insUni = $pdo->prepare("INSERT INTO ur_universities (country_code, name, website, origin, created_at, updated_at) VALUES ('IT', ?, ?, 'excel', ?, ?)");
    $ensureUni = function (string $name, ?string $site = null) use (&$unis, &$sameKeyIds, $uniKey, $insUni, $pdo, $now): int {
        $k = $uniKey($name);
        if (isset($unis[$k])) return $unis[$k]['id'];
        $insUni->execute([trim($name), $site, $now, $now]);
        $id = (int)$pdo->lastInsertId();
        $unis[$k] = ['id' => $id, 'name' => trim($name), 'n' => 0];
        $sameKeyIds[$k][] = $id;
        return $id;
    };
    $uniInfo = [];
    $updUni = $pdo->prepare('UPDATE ur_universities SET portal_name = ?, apply_link = ?, apply_method = ?, video_link = ?, status = ?, apply_fee = ?, english_required = ?,
        cgpa_required = ?, intakes = ?, notes = ?, source_sheet = ?, info_updated_at = ?, updated_at = ? WHERE id = ?');
    $nu = 0;
    foreach ($data['universities'] ?? [] as $u) {
        if (empty($u['name']) || empty($u['listed'])) continue;   // names written under the table without any detail
        $id = $ensureUni($u['name']);
        $uniInfo[$uniKey($u['name'])] = $u;
        $updUni->execute([$u['portal_name'], $u['apply_link'], $u['apply_method'], $u['video_link'], $u['status'], $u['apply_fee'], $u['english_required'],
            $u['cgpa_required'], $u['intakes'], $u['notes'], $source . ' :: Universities Status', $now, $now, $id]);
        $nu++;
    }
    // website from the MS sheet (the link under the university name), only where none is saved
    $setSite = $pdo->prepare("UPDATE ur_universities SET website = ? WHERE id = ? AND COALESCE(website, '') = ''");

    // ---------------------------------------------------------------- programmes
    $existing = [];   // uniKey|progKey|level => row
    $uniKeyById = [];
    foreach ($pdo->query("SELECT id, name FROM ur_universities WHERE country_code = 'IT'")->fetchAll(PDO::FETCH_ASSOC) as $u) $uniKeyById[(int)$u['id']] = $uniKey($u['name']);
    foreach ($pdo->query("SELECT * FROM ur_programs WHERE country_code = 'IT' ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $k = ($uniKeyById[(int)$p['university_id']] ?? '?') . '|' . $progKey($p['name']) . '|' . strtoupper((string)$p['degree_level']);
        $existing[$k] ??= $p;
    }
    $fields = ['name', 'degree_level', 'field', 'application_opening_date', 'deadline', 'apply_link', 'portal_name', 'apply_fee', 'fee_amount', 'fee_currency',
               'cgpa_required', 'status', 'english_required', 'requirements_text', 'notes', 'source_sheet'];
    $log = $pdo->prepare("INSERT INTO ur_changes (run_id, program_id, country_code, field, old_value, new_value, read_value, source_url, status, kind, note, detected_at)
        VALUES (NULL, ?, 'IT', ?, ?, ?, ?, NULL, 'SAVED', 'MANUAL', ?, ?)");
    $note = 'Updated from ' . $source . ' (Match Maker import, 4 Dec 2026)';
    $cgpaHint = '/(\d(?:\.\d{1,2})?\s*(?:\/\s*4(?:\.0)?)?\s*\+?\s*CGPA|CGPA\s*\d|\d{2}\s*%|\d{2}\s*\/\s*100|NO CGPA)/i';
    $seen = []; $added = 0; $updated = 0; $changed = 0; $same = 0;
    foreach ($data['programs'] as $p) {
        if (empty($p['university']) || empty($p['name'])) continue;
        $uid = $ensureUni($p['university'], $p['university_site'] ?? null);
        if (!empty($p['university_site'])) $setSite->execute([$p['university_site'], $uid]);
        $uk = $uniKey($p['university']);
        $u = $uniInfo[$uk] ?? [];
        $level = strtoupper((string)$p['degree_level']);
        $req = $p['requirements_text'] ?? null;
        // CGPA: the programme's own rule when its requirements mention one, otherwise the university's rule (masters only)
        $cgpa = ($req && preg_match($cgpaHint, $req)) ? $req : ($level === 'MASTER' ? ($u['cgpa_required'] ?? null) : null);
        $row = [
            'name' => trim((string)$p['name']),
            'degree_level' => $level,
            'application_opening_date' => $p['application_opening_date'] ?? null,
            'deadline' => $p['deadline'] ?? null,
            'apply_link' => ($p['apply_link'] ?? null) ?: ($u['apply_link'] ?? null),
            'portal_name' => ($p['portal_name'] ?? null) ?: ($u['portal_name'] ?? null),
            'apply_fee' => $p['apply_fee'] ?? null,
            'fee_amount' => $p['fee_amount'] ?? null,
            'fee_currency' => $p['fee_currency'] ?? null,
            'cgpa_required' => $cgpa,
            'status' => $p['status'] ?? null,
            'english_required' => ($p['english_required'] ?? null) ?: ($u['english_required'] ?? null),
            'requirements_text' => $req,
            'notes' => implode(' · ', array_filter([$p['notes'] ?? null, $p['link_label'] ?? null ? 'Programme page: ' . $p['link_label'] : null])) ?: null,
            'source_sheet' => $p['source_sheet'] ?? $source,
        ];
        $ids = $sameKeyIds[$uk] ?? [$uid];
        $key = $uk . '|' . $progKey($row['name']) . '|' . $level;
        if (isset($seen[$key])) continue;          // the same programme twice in the workbook: first row wins
        $seen[$key] = true;
        $old = $existing[$key] ?? null;
        if ($old && in_array((int)$old['university_id'], $ids, true)) {
            $set = []; $vals = [];
            foreach ($row as $f => $v) {
                if ($f === 'name' || $f === 'degree_level') continue;
                $ov = $old[$f];
                $same_ = $f === 'fee_amount' ? ((string)($ov === null ? '' : (float)$ov) === (string)($v === null ? '' : (float)$v)) : (trim((string)$ov) === trim((string)$v));
                if ($same_) continue;
                $set[] = "$f = ?"; $vals[] = $v;
                if ($f !== 'source_sheet') { $log->execute([(int)$old['id'], $f, $ov === null ? null : (string)$ov, $v === null ? null : (string)$v, $v === null ? null : (string)$v, $note, $now]); $changed++; }
            }
            if ($set) { $pdo->prepare('UPDATE ur_programs SET ' . implode(', ', $set) . ', updated_at = ? WHERE id = ?')->execute(array_merge($vals, [$now, (int)$old['id']])); $updated++; }
            else $same++;
            $existing[$key]['_kept'] = true;
        } else {
            $c = array_keys($row);
            $pdo->prepare('INSERT INTO ur_programs (university_id, country_code, ' . implode(', ', $c) . ", origin, created_at, updated_at) VALUES (?, 'IT', " . implode(', ', array_fill(0, count($c), '?')) . ", 'excel', ?, ?)")
                ->execute(array_merge([$uid], array_values($row), [$now, $now]));
            $added++;
        }
    }

    // ---------------------------------------------------------------- old Excel rows that are no longer in the workbook
    // Only where the workbook really lists that university at that level, and its block is not damaged
    // (a block where most rows repeat the same few programmes is a copy/drag mistake in the sheet: keep the old rows).
    $rowsIn = []; $uniqueIn = [];
    foreach ($data['programs'] as $p) {
        if (empty($p['university']) || empty($p['name'])) continue;
        $b = $uniKey($p['university']) . '|' . strtoupper((string)$p['degree_level']);
        $rowsIn[$b] = ($rowsIn[$b] ?? 0) + 1;
        $uniqueIn[$b][$progKey($p['name'])] = true;
    }
    $damaged = [];
    foreach ($rowsIn as $b => $n) if ($n >= 6 && count($uniqueIn[$b]) / $n < 0.5) $damaged[$b] = count($uniqueIn[$b]) . ' different programmes in ' . $n . ' rows';
    $removed = 0;
    foreach ($existing as $k => $p) {
        if (!empty($p['_kept']) || ($p['origin'] ?? '') !== 'excel' || str_starts_with((string)$p['source_sheet'], $source) || strtoupper((string)$p['status']) === 'REMOVED') continue;
        $b = ($uniKeyById[(int)$p['university_id']] ?? '?') . '|' . strtoupper((string)$p['degree_level']);
        if (!isset($rowsIn[$b]) || isset($damaged[$b])) continue;
        $pdo->prepare("UPDATE ur_programs SET status = 'REMOVED', updated_at = ? WHERE id = ?")->execute([$now, (int)$p['id']]);
        $log->execute([(int)$p['id'], 'status', $p['status'], 'REMOVED', 'REMOVED', 'Not in ' . $source . ' any more (Match Maker import, 4 Dec 2026)', $now]);
        $removed++;
    }

    // ---------------------------------------------------------------- notes for the Match Maker
    $pdo->prepare("DELETE FROM ur_country_notes WHERE country_code = ? AND source = ?")->execute([$cc, $source]);
    $insNote = $pdo->prepare('INSERT INTO ur_country_notes (country_code, kind, subject, note, source, created_at) VALUES (?,?,?,?,?,?)');
    foreach ($data['notes'] ?? [] as $n) $insNote->execute([$cc, $n['kind'], $n['subject'], $n['note'], $source, $now]);

    echo "  -> Italy catalogue from $source: $nu universities updated, $added programmes added, $updated updated ($changed values, in the Reader history), $same unchanged, $removed old rows marked REMOVED; " . count($data['notes'] ?? []) . " Match Maker notes\n";
    foreach ($damaged as $b => $why) echo "  !! check the workbook: $b — $why (old catalogue rows of this university kept)\n";
};
