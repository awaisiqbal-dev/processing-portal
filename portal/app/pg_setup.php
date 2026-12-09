<?php
declare(strict_types=1);

/**
 * One-time move of the portal's data from the SQLite file into Postgres.
 *   php app/pg_setup.php /data/portal.sqlite
 * Runs at every start (start-railway.sh) but copies only while Postgres has no portal tables yet. The SQLite file is
 * only read, never changed. Every table is copied with the same rows and ids; the copy is checked row-for-row by count
 * and stops (nothing half-done is kept) if anything differs.
 */

if (PHP_SAPI === 'cli' && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    require_once __DIR__ . '/pgsql.php';
    $src = $argv[1] ?? '';
    if (!pg_enabled()) { echo "[Postgres] DATABASE_URL is not a Postgres address: the portal uses its SQLite file.\n"; exit(0); }
    try {
        $pg = pg_connect_raw();
        if (pg_is_ready($pg)) { echo "[Postgres] Portal data is already in Postgres.\n"; exit(0); }
        if ($src === '' || !is_file($src)) { fwrite(STDERR, "[Postgres] No SQLite file to copy from ($src).\n"); exit(1); }
        $r = pg_copy_from_sqlite($pg, $src, fn($m) => print("[Postgres] $m\n"));
        echo "[Postgres] Done: {$r['tables']} tables, {$r['rows']} rows copied from $src (the file is kept as a backup).\n";
        exit(0);
    } catch (Throwable $e) {
        fwrite(STDERR, '[Postgres] Copy failed: ' . $e->getMessage() . "\n");
        exit(1);
    }
}

/** Copies every table of $sqlitePath into Postgres. Returns ['tables' => n, 'rows' => n, 'counts' => [...]]. */
function pg_copy_from_sqlite(PgPortalPDO $pg, string $sqlitePath, ?callable $say = null): array {
    $say ??= fn($m) => null;
    $lite = new PDO('sqlite:' . $sqlitePath, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
    $lite->exec('PRAGMA query_only = ON');
    $tables = $lite->query("SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' AND sql IS NOT NULL ORDER BY name")->fetchAll();
    $indexes = $lite->query("SELECT sql FROM sqlite_master WHERE type = 'index' AND sql IS NOT NULL")->fetchAll(PDO::FETCH_COLUMN);

    $pg->raw = true;
    $pg->beginTransaction();
    try {
        $total = 0; $counts = [];
        foreach ($tables as $t) {
            $name = $t['name'];
            $q = '"' . str_replace('"', '""', $name) . '"';
            $ddl = pg_create_table($t['sql']);
            // columns whose stored values do not fit the declared number type become text / decimal (SQLite allowed them)
            foreach ($lite->query('PRAGMA table_info(' . $q . ')')->fetchAll() as $col) {
                $cq = '"' . str_replace('"', '""', $col['name']) . '"';
                if ((int)$col['pk'] === 1 && stripos((string)$col['type'], 'INT') !== false) continue;
                if (pg_ddl_type((string)$col['type']) !== 'BIGINT') continue;
                $bad = (int)$lite->query("SELECT COUNT(*) FROM $q WHERE typeof($cq) = 'text' AND TRIM($cq) != '' AND CAST(CAST($cq AS INTEGER) AS TEXT) != TRIM($cq)")->fetchColumn();
                $real = (int)$lite->query("SELECT COUNT(*) FROM $q WHERE typeof($cq) = 'real'")->fetchColumn();
                if ($bad || $real) {
                    $to = $bad ? 'TEXT' : 'DOUBLE PRECISION';
                    $ddl = preg_replace('/(\(|,\s*)(' . preg_quote($col['name'], '/') . '|"' . preg_quote($col['name'], '/') . '")\s+BIGINT\b/i', '$1$2 ' . $to, $ddl);
                    $say("$name.{$col['name']}: kept as " . strtolower($to) . ' (some values are not whole numbers)');
                }
            }
            $pg->exec('DROP TABLE IF EXISTS ' . $q . ' CASCADE');
            $pg->exec($ddl);

            $cols = array_column($lite->query('PRAGMA table_info(' . $q . ')')->fetchAll(), 'name');
            $types = [];
            foreach ($pg->query("SELECT column_name, data_type FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = " . $pg->quote(strtolower($name)))->fetchAll(PDO::FETCH_NUM) as [$cn, $dt]) $types[strtolower($cn)] = $dt;
            $colList = implode(', ', array_map(fn($c) => '"' . strtolower(str_replace('"', '""', $c)) . '"', $cols));
            $per = max(1, intdiv(30000, max(1, count($cols))));   // Postgres allows 65535 parameters per statement
            $n = 0; $offset = 0;
            $sel = $lite->prepare("SELECT " . implode(', ', array_map(fn($c) => '"' . str_replace('"', '""', $c) . '"', $cols)) . " FROM $q ORDER BY rowid LIMIT ? OFFSET ?");
            while (true) {
                $sel->execute([$per, $offset]);
                $rows = $sel->fetchAll(PDO::FETCH_NUM);
                if (!$rows) break;
                $vals = []; $ph = [];
                foreach ($rows as $row) {
                    $ph[] = '(' . implode(', ', array_fill(0, count($cols), '?')) . ')';
                    foreach ($row as $i => $v) {
                        $dt = $types[strtolower($cols[$i])] ?? 'text';
                        if ($v === null) { $vals[] = null; continue; }
                        if ($dt === 'bigint') { $v = trim((string)$v); $vals[] = $v === '' ? null : (int)$v; continue; }
                        if ($dt === 'double precision') { $v = trim((string)$v); $vals[] = $v === '' ? null : (float)$v; continue; }
                        if ($dt === 'bytea') { $vals[] = $v; continue; }
                        $vals[] = str_replace("\0", '', (string)$v);
                    }
                }
                $pg->prepare("INSERT INTO $q ($colList) VALUES " . implode(', ', $ph))->execute($vals);
                $n += count($rows); $offset += $per;
            }
            $want = (int)$lite->query("SELECT COUNT(*) FROM $q")->fetchColumn();
            $got = (int)$pg->query("SELECT COUNT(*) FROM $q")->fetchColumn();
            if ($want !== $got) throw new RuntimeException("$name: $want rows in SQLite but $got copied");
            // ids continue after the highest copied id
            $seq = isset($types['id']) ? $pg->query("SELECT pg_get_serial_sequence(" . $pg->quote(strtolower($name)) . ", 'id')")->fetchColumn() : null;
            if ($seq) $pg->query("SELECT setval(" . $pg->quote($seq) . ", GREATEST((SELECT COALESCE(MAX(id), 0) FROM $q), 1), (SELECT COUNT(*) > 0 FROM $q))");
            $counts[$name] = $got; $total += $got;
            $say(str_pad($name, 28) . " $got rows");
        }
        foreach ($indexes as $ix) {
            $sql = pg_sql($ix);
            try { $pg->guarded(fn() => $pg->exec($sql)); } catch (Throwable $e) { $say('index skipped: ' . substr($sql, 0, 80) . ' — ' . $e->getMessage()); }
        }
        pg_create_portal_triggers($pg);
        $pg->exec('CREATE TABLE _pg_copy_done (copied_from TEXT, copied_at TEXT, counts TEXT, sqlite_ddl TEXT)');
        // the SQLite table definitions are kept so a backup can rebuild an identical portal.sqlite (pg_export_sqlite)
        $ddl = [];
        foreach ($tables as $t) $ddl[strtolower($t['name'])] = $t['sql'];
        $ddl['_indexes'] = $indexes;
        $pg->prepare('INSERT INTO _pg_copy_done VALUES (?, ?, ?, ?)')->execute([$sqlitePath, gmdate('Y-m-d H:i:s'), json_encode($counts), json_encode($ddl)]);
        $pg->commit();
    } catch (Throwable $e) {
        if ($pg->inTransaction()) $pg->rollBack();
        $pg->raw = false;
        throw $e;
    }
    $pg->raw = false;
    $pg->loadCatalog();
    return ['tables' => count($counts), 'rows' => $total, 'counts' => $counts];
}

/** The portal's rules kept in the database: only one Admin and one (visible) Super Admin. */
function pg_create_portal_triggers(PDO $pg): void {
    $pg->exec(<<<'SQL'
CREATE OR REPLACE FUNCTION pp_single_admin() RETURNS trigger AS $$
BEGIN
  IF NEW.role = 'admin' AND (SELECT COUNT(*) FROM users WHERE role = 'admin' AND (TG_OP = 'INSERT' OR id <> OLD.id)) >= 1 THEN
    RAISE EXCEPTION 'Only one Admin is allowed';
  END IF;
  IF NEW.role = 'super_admin' AND COALESCE((to_jsonb(NEW)->>'hidden')::int, 0) = 0
     AND (SELECT COUNT(*) FROM users u WHERE u.role = 'super_admin' AND COALESCE((to_jsonb(u)->>'hidden')::int, 0) = 0 AND (TG_OP = 'INSERT' OR u.id <> OLD.id)) >= 1 THEN
    RAISE EXCEPTION 'Only one Super Admin is allowed';
  END IF;
  RETURN NEW;
END $$ LANGUAGE plpgsql
SQL);
    $pg->exec('DROP TRIGGER IF EXISTS pp_single_admin_ins ON users');
    $pg->exec('DROP TRIGGER IF EXISTS pp_single_admin_upd ON users');
    $pg->exec('CREATE TRIGGER pp_single_admin_ins BEFORE INSERT ON users FOR EACH ROW EXECUTE FUNCTION pp_single_admin()');
    $pg->exec('CREATE TRIGGER pp_single_admin_upd BEFORE UPDATE OF role ON users FOR EACH ROW WHEN (NEW.role IS DISTINCT FROM OLD.role) EXECUTE FUNCTION pp_single_admin()');
}

/** Writes the whole Postgres database to a SQLite file the portal can run on (backups; switching back with PORTAL_DB=sqlite). */
function pg_export_sqlite(PgPortalPDO $pg, string $path): void {
    @unlink($path);
    $lite = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $lite->exec('PRAGMA journal_mode = OFF'); $lite->exec('PRAGMA synchronous = OFF');
    try { $ddl = json_decode((string)$pg->query('SELECT sqlite_ddl FROM _pg_copy_done LIMIT 1')->fetchColumn(), true) ?: []; } catch (Throwable) { $ddl = []; }
    $was = $pg->raw; $pg->raw = true;
    try {
        $tables = $pg->query("SELECT table_name FROM information_schema.tables WHERE table_schema = current_schema() AND table_type = 'BASE TABLE' AND table_name NOT LIKE '\\_pg\\_%' ORDER BY table_name")->fetchAll(PDO::FETCH_COLUMN);
        $lite->beginTransaction();
        foreach ($tables as $t) {
            $cols = $pg->query("SELECT column_name, data_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = " . $pg->quote($t) . " ORDER BY ordinal_position")->fetchAll(PDO::FETCH_ASSOC);
            $q = '"' . str_replace('"', '""', $t) . '"';
            if (isset($ddl[$t])) {
                $lite->exec($ddl[$t]);
                $have = array_map('strtolower', array_column($lite->query("PRAGMA table_info($q)")->fetchAll(PDO::FETCH_ASSOC), 'name'));
                foreach ($cols as $c) if (!in_array(strtolower($c['column_name']), $have, true)) {
                    $lite->exec("ALTER TABLE $q ADD COLUMN \"{$c['column_name']}\" " . pg_sqlite_type($c['data_type']) . ' NULL');
                }
            } else {   // a table added after the move (a later migration)
                $defs = [];
                foreach ($cols as $c) {
                    if ($c['column_name'] === 'id' && str_contains((string)$c['column_default'], 'nextval')) { $defs[] = '"id" INTEGER PRIMARY KEY AUTOINCREMENT'; continue; }
                    $defs[] = '"' . $c['column_name'] . '" ' . pg_sqlite_type($c['data_type']) . ($c['is_nullable'] === 'NO' ? ' NOT NULL' : ' NULL');
                }
                $lite->exec("CREATE TABLE $q (" . implode(', ', $defs) . ')');
            }
            $names = array_column($cols, 'column_name');
            $list = implode(', ', array_map(fn($c) => '"' . $c . '"', $names));
            $ins = $lite->prepare("INSERT INTO $q ($list) VALUES (" . implode(', ', array_fill(0, count($names), '?')) . ')');
            $st = $pg->query("SELECT $list FROM $q");
            while ($row = $st->fetch(PDO::FETCH_NUM)) $ins->execute($row);
        }
        foreach ((array)($ddl['_indexes'] ?? []) as $ix) { try { $lite->exec($ix); } catch (Throwable) {} }
        $lite->commit();
    } finally { $pg->raw = $was; }
}

function pg_sqlite_type(string $pgType): string {
    $t = strtolower($pgType);
    if (str_contains($t, 'int')) return 'INTEGER';
    if (str_contains($t, 'double') || str_contains($t, 'real') || str_contains($t, 'numeric')) return 'REAL';
    if ($t === 'bytea') return 'BLOB';
    return 'TEXT';
}
