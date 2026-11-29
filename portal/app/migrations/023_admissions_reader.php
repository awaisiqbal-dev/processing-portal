<?php
declare(strict_types=1);

/**
 * Migration 023 — Admissions Reader (from the stand-alone "University Requirement Reader" / ReaderSH app).
 *   ur_countries / ur_universities / ur_programs / ur_links : the requirements catalogue (Italy, Czech Republic, France …)
 *   ur_runs / ur_queue / ur_changes                          : the reader — what it read, and changes waiting for approval
 *   ur_access                                                : which staff may use which country (and who may edit)
 * The catalogue that came with the reader is loaded once from seed_023_admissions_reader.json.
 * Nothing existing is changed.
 */
return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_countries (
        code TEXT PRIMARY KEY, name TEXT NOT NULL, active INTEGER NOT NULL DEFAULT 1, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_universities (
        id INTEGER PRIMARY KEY AUTOINCREMENT, country_code TEXT NOT NULL, name TEXT NOT NULL, city TEXT NULL, type TEXT NULL,
        website TEXT NULL, contact TEXT NULL, origin TEXT NOT NULL DEFAULT 'excel', created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_univ_country ON ur_universities(country_code)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_programs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, university_id INTEGER NOT NULL, country_code TEXT NOT NULL, name TEXT NOT NULL,
        degree_level TEXT NOT NULL DEFAULT 'MASTER', field TEXT NULL, language TEXT NULL,
        application_opening_date TEXT NULL, deadline TEXT NULL, apply_link TEXT NULL, portal_name TEXT NULL,
        apply_fee TEXT NULL, fee_amount REAL NULL, fee_currency TEXT NULL, cgpa_required TEXT NULL, status TEXT NULL,
        english_required TEXT NULL, requirements_text TEXT NULL, notes TEXT NULL, source_sheet TEXT NULL,
        origin TEXT NOT NULL DEFAULT 'excel', last_read_at TEXT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_prog_univ ON ur_programs(university_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_prog_country ON ur_programs(country_code, degree_level, status)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_links (
        id INTEGER PRIMARY KEY AUTOINCREMENT, program_id INTEGER NULL, university_id INTEGER NOT NULL, url TEXT NOT NULL,
        link_type TEXT NOT NULL DEFAULT 'APPLY', label TEXT NULL, http_status INTEGER NULL, is_alive INTEGER NULL,
        broken_since TEXT NULL, is_auto INTEGER NOT NULL DEFAULT 0, last_checked_at TEXT NULL, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_links_prog ON ur_links(program_id)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_links_univ ON ur_links(university_id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, countries TEXT NOT NULL DEFAULT 'ALL', scope TEXT NULL, status TEXT NOT NULL DEFAULT 'QUEUED',
        total INTEGER NOT NULL DEFAULT 0, done INTEGER NOT NULL DEFAULT 0, links_alive INTEGER NOT NULL DEFAULT 0,
        links_broken INTEGER NOT NULL DEFAULT 0, changes_found INTEGER NOT NULL DEFAULT 0, used_ai INTEGER NOT NULL DEFAULT 0,
        message TEXT NULL, started_by INTEGER NULL, started_at TEXT NOT NULL, finished_at TEXT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_queue (
        run_id INTEGER NOT NULL, program_id INTEGER NOT NULL, state TEXT NOT NULL DEFAULT 'todo', note TEXT NULL,
        PRIMARY KEY (run_id, program_id))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_changes (
        id INTEGER PRIMARY KEY AUTOINCREMENT, run_id INTEGER NULL, program_id INTEGER NOT NULL, country_code TEXT NOT NULL,
        field TEXT NOT NULL, old_value TEXT NULL, new_value TEXT NULL, read_value TEXT NULL, source_url TEXT NULL,
        status TEXT NOT NULL DEFAULT 'PENDING', reviewed_by INTEGER NULL, reviewed_at TEXT NULL, detected_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_changes_status ON ur_changes(status, country_code)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_access (
        user_id INTEGER NOT NULL, country_code TEXT NOT NULL, can_manage INTEGER NOT NULL DEFAULT 0, granted_by INTEGER NULL, created_at TEXT NOT NULL,
        PRIMARY KEY (user_id, country_code))");

    // ---- load the catalogue that came with the reader (only into empty tables)
    if ((int)$pdo->query('SELECT COUNT(*) FROM ur_programs')->fetchColumn() > 0) return;
    $file = __DIR__ . '/seed_023_admissions_reader.json';
    $seed = is_file($file) ? json_decode((string)file_get_contents($file), true) : null;
    if (!is_array($seed)) return;
    $now = date('Y-m-d H:i:s');
    $code = [];
    $ins = $pdo->prepare('INSERT OR IGNORE INTO ur_countries (code, name, active, created_at) VALUES (?,?,?,?)');
    foreach ($seed['countries'] as $c) { $code[$c['id']] = strtoupper($c['code']); $ins->execute([strtoupper($c['code']), $c['name'], (int)$c['is_active'], $now]); }
    $uid = [];
    $ins = $pdo->prepare('INSERT INTO ur_universities (country_code, name, city, type, website, contact, origin, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)');
    foreach ($seed['universities'] as $u) {
        if (!isset($code[$u['country_id']])) continue;
        $ins->execute([$code[$u['country_id']], $u['name'], $u['city'], $u['type'], $u['website'], $u['contact'], $u['origin'] ?: 'excel', $now, $now]);
        $uid[$u['id']] = (int)$pdo->lastInsertId();
    }
    $pid = [];
    $pc = array_flip($seed['program_cols']);
    $ins = $pdo->prepare('INSERT INTO ur_programs (university_id, country_code, name, degree_level, field, language, application_opening_date, deadline, apply_link, portal_name,
        apply_fee, fee_amount, fee_currency, cgpa_required, status, english_required, requirements_text, notes, source_sheet, origin, created_at, updated_at)
        VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)');
    foreach ($seed['programs'] as $p) {
        $g = fn(string $k) => $p[$pc[$k]];
        if (!isset($uid[$g('university_id')], $code[$g('country_id')])) continue;
        $ins->execute([$uid[$g('university_id')], $code[$g('country_id')], $g('name'), $g('degree_level') ?: 'MASTER', $g('field'), $g('language'),
            $g('application_opening_date'), $g('deadline'), $g('apply_link'), $g('portal_name'), $g('apply_fee'), $g('fee_amount'), $g('fee_currency'),
            $g('cgpa_required'), $g('status'), $g('english_required'), $g('requirements_text'), $g('notes'), $g('source_sheet'), $g('origin') ?: 'excel', $now, $now]);
        $pid[$g('id')] = (int)$pdo->lastInsertId();
    }
    $lc = array_flip($seed['link_cols']);
    $ins = $pdo->prepare('INSERT INTO ur_links (program_id, university_id, url, link_type, label, http_status, is_alive, is_auto, created_at) VALUES (?,?,?,?,?,?,?,?,?)');
    foreach ($seed['links'] as $l) {
        $g = fn(string $k) => $l[$lc[$k]];
        if (!isset($uid[$g('university_id')]) || trim((string)$g('url')) === '') continue;
        $ins->execute([$pid[$g('program_id')] ?? null, $uid[$g('university_id')], $g('url'), $g('link_type') ?: 'APPLY', $g('label'),
            $g('http_status'), $g('is_alive') === null ? null : (int)$g('is_alive'), (int)$g('is_auto_discovered'), $now]);
    }
};
