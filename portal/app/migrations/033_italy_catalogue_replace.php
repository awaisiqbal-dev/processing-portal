<?php
declare(strict_types=1);

/**
 * Migration 033 — Italy catalogue: old data out, the new workbook in (4 Dec 2026).
 *
 * The Italy team asked for a clean catalogue so the Admissions Reader can verify every programme once:
 *   1. a backup of the whole catalogue first (Admissions Reader backup workbook, on the volume in reader_backups/;
 *      if that cannot be made, a JSON copy of the Italy rows in the same folder) — nothing is lost;
 *   2. every Italy university, programme, link, queued read and change history is removed
 *      (Italy stays in the country list, and who may use / edit Italy in the Reader stays as it is);
 *   3. the new workbook is added: data_033_italy_catalogue.json, made with app/italy_excel_to_json.py from
 *      Study_In_Italy_Complete.xlsx — MS sheet, BS sheet, direct pre-enrolment sheets and "Master's Degree Programs
 *      in English" (its links fill programmes that had none), plus the "Universities Status" details.
 * Empty cells stay empty; programme dates are never borrowed from the university row. last_read_at is empty, so
 * the Reader sees every Italy programme as not read yet.
 */
return function (PDO $pdo): void {
    $file = __DIR__ . '/data_033_italy_catalogue.json';
    $data = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($data) || empty($data['programs'])) { echo "  -> data_033_italy_catalogue.json missing — nothing changed\n"; return; }
    $now = date('Y-m-d H:i:s');
    $source = (string)($data['source'] ?? 'Study in Italy workbook');

    // 032 adds these; make sure they are there even if 032 was skipped
    $cols = fn(string $t): array => array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach (['portal_name', 'apply_link', 'apply_method', 'video_link', 'status', 'apply_fee', 'english_required', 'cgpa_required', 'intakes', 'notes', 'source_sheet', 'info_updated_at'] as $c) {
        if (!in_array($c, $cols('ur_universities'), true)) $pdo->exec("ALTER TABLE ur_universities ADD COLUMN $c TEXT NULL");
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_country_notes (id INTEGER PRIMARY KEY AUTOINCREMENT, country_code TEXT NOT NULL, kind TEXT NOT NULL, subject TEXT NULL, note TEXT NULL, source TEXT NULL, created_at TEXT NOT NULL)");

    // ------------------------------------------------------------ 1. backup
    $backup = 'no backup';
    try {
        require_once APP . '/reader.php';
        $b = reader_backup_make(null);
        $backup = 'backup ' . ($b['file'] ?? 'made');
    } catch (Throwable $e) {
        try {
            $dir = function_exists('reader_backup_dir') ? reader_backup_dir() : (dirname((string)(getenv('PORTAL_SQLITE') ?: APP . '/portal.sqlite')) . '/reader_backups');
            if (!is_dir($dir)) @mkdir($dir, 0775, true);
            $dump = [
                'universities' => $pdo->query("SELECT * FROM ur_universities WHERE country_code = 'IT'")->fetchAll(PDO::FETCH_ASSOC),
                'programs' => $pdo->query("SELECT * FROM ur_programs WHERE country_code = 'IT'")->fetchAll(PDO::FETCH_ASSOC),
                'links' => $pdo->query("SELECT l.* FROM ur_links l JOIN ur_universities u ON u.id = l.university_id WHERE u.country_code = 'IT'")->fetchAll(PDO::FETCH_ASSOC),
                'changes' => $pdo->query("SELECT * FROM ur_changes WHERE country_code = 'IT'")->fetchAll(PDO::FETCH_ASSOC),
            ];
            $f = $dir . '/italy_before_033_' . date('Ymd_His') . '.json';
            file_put_contents($f, json_encode($dump, JSON_UNESCAPED_UNICODE));
            $backup = 'JSON backup ' . basename($f) . ' (' . $e->getMessage() . ')';
        } catch (Throwable $e2) { $backup = 'backup failed: ' . $e2->getMessage() . ' — the migration backup of the database still has everything'; }
    }

    // ------------------------------------------------------------ 2. old Italy data out
    $old = [
        'programmes' => (int)$pdo->query("SELECT COUNT(*) FROM ur_programs WHERE country_code = 'IT'")->fetchColumn(),
        'universities' => (int)$pdo->query("SELECT COUNT(*) FROM ur_universities WHERE country_code = 'IT'")->fetchColumn(),
    ];
    $pdo->exec("DELETE FROM ur_queue WHERE program_id IN (SELECT id FROM ur_programs WHERE country_code = 'IT')");
    $pdo->exec("DELETE FROM ur_changes WHERE country_code = 'IT' OR program_id IN (SELECT id FROM ur_programs WHERE country_code = 'IT')");
    $pdo->exec("DELETE FROM ur_links WHERE university_id IN (SELECT id FROM ur_universities WHERE country_code = 'IT') OR program_id IN (SELECT id FROM ur_programs WHERE country_code = 'IT')");
    $pdo->exec("DELETE FROM ur_programs WHERE country_code = 'IT'");
    $pdo->exec("DELETE FROM ur_universities WHERE country_code = 'IT'");
    $pdo->exec("DELETE FROM ur_country_notes WHERE country_code = 'IT'");
    $pdo->prepare("INSERT OR IGNORE INTO ur_countries (code, name, active, created_at) VALUES ('IT', 'Italy', 1, ?)")->execute([$now]);

    // ------------------------------------------------------------ 3. new data in
    $uniId = []; $uniInfo = [];
    $insUni = $pdo->prepare("INSERT INTO ur_universities (country_code, name, website, origin, portal_name, apply_link, apply_method, video_link, status, apply_fee, english_required,
        cgpa_required, intakes, notes, source_sheet, info_updated_at, created_at, updated_at) VALUES ('IT', ?, NULL, 'excel', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    foreach ($data['universities'] ?? [] as $u) {
        if (empty($u['name']) || empty($u['listed']) || isset($uniId[$u['name']])) continue;
        $insUni->execute([$u['name'], $u['portal_name'], $u['apply_link'], $u['apply_method'], $u['video_link'], $u['status'], $u['apply_fee'], $u['english_required'],
            $u['cgpa_required'], $u['intakes'], $u['notes'], $source . ' :: Universities Status', $now, $now, $now]);
        $uniId[$u['name']] = (int)$pdo->lastInsertId();
        $uniInfo[$u['name']] = $u;
    }
    $plain = $pdo->prepare("INSERT INTO ur_universities (country_code, name, website, origin, source_sheet, created_at, updated_at) VALUES ('IT', ?, ?, 'excel', ?, ?, ?)");
    $setSite = $pdo->prepare("UPDATE ur_universities SET website = ? WHERE id = ? AND COALESCE(website, '') = ''");
    $cgpaHint = '/(\d(?:\.\d{1,2})?\s*(?:\/\s*4(?:\.0)?)?\s*\+?\s*CGPA|CGPA\s*\d|\d{2}\s*%|\d{2}\s*\/\s*100|NO CGPA)/i';
    $cols = ['university_id', 'name', 'degree_level', 'language', 'application_opening_date', 'deadline', 'apply_link', 'portal_name', 'apply_fee', 'fee_amount', 'fee_currency',
             'cgpa_required', 'status', 'english_required', 'requirements_text', 'notes', 'source_sheet'];
    $insP = $pdo->prepare('INSERT INTO ur_programs (country_code, ' . implode(', ', $cols) . ", origin, created_at, updated_at) VALUES ('IT', " . implode(', ', array_fill(0, count($cols), '?')) . ", 'excel', ?, ?)");
    $n = 0; $links = 0;
    foreach ($data['programs'] as $p) {
        $uname = trim((string)($p['university'] ?? ''));
        if ($uname === '' || empty($p['name'])) continue;
        if (!isset($uniId[$uname])) { $plain->execute([$uname, $p['university_site'] ?? null, $p['source_sheet'] ?? $source, $now, $now]); $uniId[$uname] = (int)$pdo->lastInsertId(); }
        if (!empty($p['university_site'])) $setSite->execute([$p['university_site'], $uniId[$uname]]);
        $u = $uniInfo[$uname] ?? [];
        $level = strtoupper((string)$p['degree_level']);
        $req = $p['requirements_text'] ?? null;
        $link = $p['apply_link'] ?? null;
        $links += $link ? 1 : 0;
        $insP->execute([
            $uniId[$uname], trim((string)$p['name']), $level, $p['language'] ?? null,
            $p['application_opening_date'] ?? null, $p['deadline'] ?? null, $link,
            ($p['portal_name'] ?? null) ?: ($u['portal_name'] ?? null),
            $p['apply_fee'] ?? null, $p['fee_amount'] ?? null, $p['fee_currency'] ?? null,
            ($req && preg_match($cgpaHint, $req)) ? $req : ($level === 'MASTER' ? ($u['cgpa_required'] ?? null) : null),
            $p['status'] ?? null,
            ($p['english_required'] ?? null) ?: ($u['english_required'] ?? null),
            $req,
            implode(' · ', array_filter([$p['notes'] ?? null, !empty($p['link_label']) ? 'Programme page: ' . $p['link_label'] : null])) ?: null,
            $p['source_sheet'] ?? $source, $now, $now,
        ]);
        $n++;
    }
    $insNote = $pdo->prepare("INSERT INTO ur_country_notes (country_code, kind, subject, note, source, created_at) VALUES ('IT', ?, ?, ?, ?, ?)");
    foreach ($data['notes'] ?? [] as $x) $insNote->execute([$x['kind'], $x['subject'], $x['note'], $source, $now]);

    echo "  -> Italy: removed {$old['programmes']} old programmes and {$old['universities']} universities ($backup); added " . count($uniId) . " universities and $n programmes ($links with their own link) from $source\n";
};
