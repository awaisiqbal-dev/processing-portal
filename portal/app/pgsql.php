<?php
declare(strict_types=1);

/**
 * Postgres for the portal (Railway's own Postgres service).
 *
 * When DATABASE_URL is a postgres:// address (Railway → processing-portal → Variables, a reference to the Postgres
 * service) the portal keeps all its data in Postgres instead of the portal.sqlite file. PORTAL_DB=sqlite switches
 * back to the file. The portal's queries are written for SQLite; PgPortalPDO translates each one to Postgres before
 * it runs (see pg_sql()), so the rest of the code works unchanged.
 *
 * First start: app/pg_setup.php copies every table from the volume's portal.sqlite into an empty Postgres (see
 * pg_copy_from_sqlite()); the SQLite file stays on the volume untouched as a backup.
 */

/** Postgres settings from DATABASE_URL, or null when the portal should use its SQLite file. */
function pg_config(): ?array {
    if (strtolower((string)getenv('PORTAL_DB')) === 'sqlite') return null;
    $url = trim((string)getenv('DATABASE_URL'));
    if ($url === '' || !preg_match('#^postgres(ql)?://#i', $url)) return null;
    $p = parse_url($url);
    if (!$p || empty($p['host'])) return null;
    parse_str((string)($p['query'] ?? ''), $qs);
    return [
        'host' => $p['host'], 'port' => (int)($p['port'] ?? 5432), 'db' => ltrim((string)($p['path'] ?? '/postgres'), '/') ?: 'postgres',
        'user' => urldecode((string)($p['user'] ?? '')), 'pass' => urldecode((string)($p['pass'] ?? '')),
        'sslmode' => (string)($qs['sslmode'] ?? (str_ends_with((string)$p['host'], '.railway.internal') || in_array($p['host'], ['127.0.0.1', 'localhost'], true) ? 'disable' : 'prefer')),
    ];
}

function pg_enabled(): bool { return pg_config() !== null; }

function pg_connect_raw(): PgPortalPDO {
    $c = pg_config();
    if (!$c) throw new RuntimeException('DATABASE_URL is not a Postgres address.');
    $dsn = "pgsql:host={$c['host']};port={$c['port']};dbname={$c['db']};sslmode={$c['sslmode']}";
    return new PgPortalPDO($dsn, $c['user'], $c['pass']);
}

/** True when the portal's tables are already in Postgres (the copy from SQLite has been done). */
function pg_is_ready(PDO $pg): bool {
    try {
        return (bool)$pg->query("SELECT 1 FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = '_pg_copy_done'")->fetchColumn();
    } catch (Throwable) { return false; }
}

final class PgPortalPDO extends PDO {
    /** @var array<string,bool> lower-case table and column names (to tell "identifiers" from "strings") */
    public array $idents = [];
    /** @var array<string,array> table => primary-key / unique columns (for INSERT OR REPLACE) */
    public array $keys = [];
    public bool $raw = false;   // true while copying: run SQL exactly as given

    public function __construct(string $dsn, string $user, string $pass) {
        parent::__construct($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
        ]);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PgPortalStatement::class, [$this]]);
        parent::exec("SET client_encoding TO 'UTF8'");
        $this->loadCatalog();
    }

    public function loadCatalog(): void {
        $this->idents = []; $this->keys = [];
        try {
            foreach (parent::query("SELECT table_name, column_name FROM information_schema.columns WHERE table_schema = current_schema()")->fetchAll(PDO::FETCH_NUM) as [$t, $c]) {
                $this->idents[strtolower($t)] = true; $this->idents[strtolower($c)] = true;
            }
            $sql = "SELECT tc.table_name, tc.constraint_type, string_agg(kcu.column_name, ',' ORDER BY kcu.ordinal_position)
                    FROM information_schema.table_constraints tc JOIN information_schema.key_column_usage kcu
                      ON kcu.constraint_name = tc.constraint_name AND kcu.table_schema = tc.table_schema
                    WHERE tc.table_schema = current_schema() AND tc.constraint_type IN ('PRIMARY KEY','UNIQUE')
                    GROUP BY tc.table_name, tc.constraint_name, tc.constraint_type";
            foreach (parent::query($sql)->fetchAll(PDO::FETCH_NUM) as [$t, $type, $cols]) {
                $this->keys[strtolower($t)][] = ['type' => $type, 'cols' => explode(',', $cols)];
            }
        } catch (Throwable) { /* empty database */ }
    }

    public function translate(string $sql): string { return $this->raw ? $sql : pg_sql($sql, $this); }

    public function prepare(string $query, array $options = []): PDOStatement|false {
        return parent::prepare($this->translate($query), $options);
    }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $st = $this->prepare($query);
        $st->execute();
        if ($fetchMode !== null) $st->setFetchMode($fetchMode, ...$fetchModeArgs);
        return $st;
    }
    public function exec(string $statement): int|false {
        $sql = $this->translate($statement);
        if (preg_match('/^\s*(CREATE|ALTER|DROP)\b/i', $sql)) {
            $n = $this->guarded(fn() => parent::exec($sql));
            $this->loadCatalog();   // new table / column: the translator must know it
            return $n;
        }
        return $this->guarded(fn() => parent::exec($sql));
    }
    /** Inside a transaction a failed statement must not spoil the whole transaction (SQLite carries on): use a savepoint. */
    public function guarded(callable $fn): mixed {
        if (!$this->inTransaction()) return $fn();
        parent::exec('SAVEPOINT pp_stmt');
        try { $r = $fn(); parent::exec('RELEASE SAVEPOINT pp_stmt'); return $r; }
        catch (Throwable $e) { parent::exec('ROLLBACK TO SAVEPOINT pp_stmt'); throw $e; }
    }
    public function lastInsertId(?string $name = null): string|false {
        try { return (string)parent::query('SELECT lastval()')->fetchColumn(); } catch (Throwable) { return '0'; }
    }
    public function beginTransaction(): bool { return parent::beginTransaction(); }
}

final class PgPortalStatement extends PDOStatement {
    private PgPortalPDO $pdo;
    protected function __construct(PgPortalPDO $pdo) { $this->pdo = $pdo; }

    public function execute(?array $params = null): bool {
        if (is_array($params)) $params = array_map(fn($v) => is_bool($v) ? (int)$v : $v, $params);
        try {
            return $this->pdo->guarded(fn() => parent::execute($params));
        } catch (PDOException $e) {
            // SQLite stores '' in a number column; Postgres refuses it ("invalid input syntax"): treat '' as empty (NULL)
            if (is_array($params) && in_array($e->getCode(), ['22P02', '22007', '22008'], true) && in_array('', $params, true)) {
                $params = array_map(fn($v) => $v === '' ? null : $v, $params);
                return $this->pdo->guarded(fn() => parent::execute($params));
            }
            throw $e;
        }
    }
}

/* ------------------------------------------------------------------------------------------------------------------
 * SQLite → Postgres translation
 * ---------------------------------------------------------------------------------------------------------------- */

const PG_NOW = "to_char(now() AT TIME ZONE 'UTC', 'YYYY-MM-DD HH24:MI:SS')";

/** Splits SQL into code / 'string' / "quoted" parts so rules only touch code. */
function pg_split(string $sql): array {
    $out = []; $n = strlen($sql); $i = 0; $buf = '';
    while ($i < $n) {
        $ch = $sql[$i];
        if ($ch === "'" || $ch === '"') {
            if ($buf !== '') { $out[] = ['c', $buf]; $buf = ''; }
            $j = $i + 1; $s = $ch;
            while ($j < $n) {
                if ($sql[$j] === $ch) { if ($j + 1 < $n && $sql[$j + 1] === $ch) { $s .= $ch . $ch; $j += 2; continue; } break; }
                $s .= $sql[$j]; $j++;
            }
            $s .= $ch; $out[] = [$ch === "'" ? 's' : 'q', $s]; $i = $j + 1; continue;
        }
        if ($ch === '-' && ($sql[$i + 1] ?? '') === '-') { $e = strpos($sql, "\n", $i); $e = $e === false ? $n : $e; $buf .= ' '; $i = $e; continue; }
        $buf .= $ch; $i++;
    }
    if ($buf !== '') $out[] = ['c', $buf];
    return $out;
}

/** Finds the closing parenthesis for the one at $open; returns its index or -1. Strings are skipped. */
function pg_close_paren(string $s, int $open): int {
    $d = 0; $n = strlen($s);
    for ($i = $open; $i < $n; $i++) {
        $c = $s[$i];
        if ($c === "'") { $i++; while ($i < $n && !($s[$i] === "'" && ($s[$i + 1] ?? '') !== "'")) { if ($s[$i] === "'") $i++; $i++; } continue; }
        if ($c === '(') $d++;
        elseif ($c === ')') { $d--; if ($d === 0) return $i; }
    }
    return -1;
}

/** Top-level comma positions inside $s (no nested parentheses or strings). */
function pg_top_commas(string $s): array {
    $d = 0; $pos = []; $n = strlen($s);
    for ($i = 0; $i < $n; $i++) {
        $c = $s[$i];
        if ($c === "'") { $i++; while ($i < $n && !($s[$i] === "'" && ($s[$i + 1] ?? '') !== "'")) { if ($s[$i] === "'") $i++; $i++; } continue; }
        if ($c === '(') $d++; elseif ($c === ')') $d--; elseif ($c === ',' && $d === 0) $pos[] = $i;
    }
    return $pos;
}

/** Rewrites FUNC(args) calls with $fn(name, argsString) → replacement or null to keep. Works on the whole SQL. */
function pg_rewrite_calls(string $sql, string $name, callable $fn): string {
    $offset = 0;
    while (preg_match('/\b' . $name . '\s*\(/i', $sql, $m, PREG_OFFSET_CAPTURE, $offset)) {
        $start = $m[0][1]; $open = $start + strlen($m[0][0]) - 1;
        // skip matches inside a quoted string
        $before = substr($sql, 0, $start);
        if (substr_count(str_replace("''", '', $before), "'") % 2 === 1) { $offset = $open + 1; continue; }
        $close = pg_close_paren($sql, $open);
        if ($close < 0) break;
        $args = substr($sql, $open + 1, $close - $open - 1);
        $rep = $fn($args);
        if ($rep === null) { $offset = $open + 1; continue; }
        $sql = substr($sql, 0, $start) . $rep . substr($sql, $close + 1);
        $offset = $start + strlen($rep);
    }
    return $sql;
}

function pg_ddl_type(string $t): string {
    $u = strtoupper(trim($t));
    if ($u === '') return 'TEXT';
    if (preg_match('/INT/', $u)) return 'BIGINT';
    if (preg_match('/REAL|FLOA|DOUB/', $u)) return 'DOUBLE PRECISION';
    if (str_contains($u, 'BLOB')) return 'BYTEA';
    if (str_contains($u, 'NUMERIC') || str_contains($u, 'DECIMAL')) return 'NUMERIC';
    if (str_contains($u, 'BOOL')) return 'BIGINT';
    return 'TEXT';   // TEXT, VARCHAR(n), DATETIME, DATE … (SQLite keeps these as text; so does the portal)
}

/** CREATE TABLE from SQLite to Postgres (types, autoincrement, defaults; foreign keys dropped like SQLite's default "off"). */
function pg_create_table(string $sql): string {
    $sql = implode('', array_column(pg_split($sql), 1));   // drops -- comments
    if (!preg_match('/^\s*CREATE\s+TABLE\s+(IF\s+NOT\s+EXISTS\s+)?("?[\w]+"?)\s*\(/is', $sql, $m)) return $sql;
    $open = strpos($sql, '(', strlen($m[0]) - 1);
    $close = pg_close_paren($sql, $open);
    $body = substr($sql, $open + 1, $close - $open - 1);
    $parts = []; $prev = 0;
    foreach (array_merge(pg_top_commas($body), [strlen($body)]) as $p) { $parts[] = trim(substr($body, $prev, $p - $prev)); $prev = $p + 1; }
    $cols = [];
    foreach ($parts as $def) {
        if ($def === '') continue;
        if (preg_match('/^(FOREIGN\s+KEY|CONSTRAINT\s+\w+\s+FOREIGN)/i', $def)) continue;
        if (preg_match('/^(PRIMARY\s+KEY|UNIQUE|CHECK|CONSTRAINT)/i', $def)) {
            $cols[] = preg_replace(['/\s+ON\s+CONFLICT\s+\w+/i', '/\s+COLLATE\s+NOCASE/i'], '', $def);
            continue;
        }
        if (!preg_match('/^("?\w+"?)\s*(.*)$/s', $def, $cm)) { $cols[] = $def; continue; }
        $name = $cm[1]; $rest = $cm[2];
        $rest = preg_replace('/\bREFERENCES\s+\w+\s*(\([^)]*\))?(\s+ON\s+(DELETE|UPDATE)\s+(CASCADE|SET\s+NULL|SET\s+DEFAULT|RESTRICT|NO\s+ACTION))*/i', '', $rest);
        $rest = preg_replace(['/\s+COLLATE\s+NOCASE/i', '/\s+ON\s+CONFLICT\s+\w+/i'], '', $rest);
        if (preg_match('/^INTEGER\s+PRIMARY\s+KEY(\s+AUTOINCREMENT)?/i', $rest)) {
            $cols[] = $name . ' BIGSERIAL PRIMARY KEY' . preg_replace('/^INTEGER\s+PRIMARY\s+KEY(\s+AUTOINCREMENT)?/i', '', $rest);
            continue;
        }
        $type = '';
        if (preg_match('/^([A-Za-z]+(\s*\([^)]*\))?)/', $rest, $tm) && !preg_match('/^(NOT|NULL|DEFAULT|PRIMARY|UNIQUE|CHECK)\b/i', $tm[1])) {
            $type = $tm[1]; $rest = substr($rest, strlen($tm[0]));
        }
        $pgType = pg_ddl_type($type);
        $rest = preg_replace_callback('/DEFAULT\s+(\(\s*datetime\(\s*\'now\'\s*\)\s*\)|CURRENT_TIMESTAMP|\(\s*CURRENT_TIMESTAMP\s*\))/i', fn() => 'DEFAULT ' . PG_NOW, $rest);
        $cols[] = trim($name . ' ' . $pgType . ' ' . trim($rest));
    }
    $head = 'CREATE TABLE ' . (trim($m[1] ?? '') !== '' ? 'IF NOT EXISTS ' : '') . $m[2];
    return $head . ' (' . implode(', ', $cols) . ')';
}

/** The translation of one SQLite statement to Postgres (cached per text). */
function pg_sql(string $sql, ?PgPortalPDO $pdo = null): string {
    static $cache = [];
    if (isset($cache[$sql])) return $cache[$sql];
    $orig = $sql;
    $t = trim($sql);

    // --- PRAGMA ---------------------------------------------------------------------------------------------------
    if (preg_match('/^PRAGMA\s+(\w+)\s*(\(\s*["\']?(\w+)["\']?\s*\))?\s*(=.*)?;?$/is', $t, $pm)) {
        $p = strtolower($pm[1]); $tbl = strtolower($pm[3] ?? '');
        $q = match ($p) {
            'table_info', 'table_xinfo' => "SELECT (c.ordinal_position - 1) AS cid, c.column_name AS name, upper(c.data_type) AS type,
                    CASE WHEN c.is_nullable = 'NO' THEN 1 ELSE 0 END AS notnull, c.column_default AS dflt_value,
                    CASE WHEN EXISTS (SELECT 1 FROM information_schema.table_constraints tc JOIN information_schema.key_column_usage k
                         ON k.constraint_name = tc.constraint_name AND k.table_schema = tc.table_schema
                         WHERE tc.table_schema = current_schema() AND tc.table_name = c.table_name AND tc.constraint_type = 'PRIMARY KEY' AND k.column_name = c.column_name) THEN 1 ELSE 0 END AS pk
                 FROM information_schema.columns c WHERE c.table_schema = current_schema() AND c.table_name = '$tbl' ORDER BY c.ordinal_position",
            'index_list' => "SELECT 0 AS seq, indexname AS name, 0 AS \"unique\" FROM pg_indexes WHERE schemaname = current_schema() AND tablename = '$tbl'",
            'integrity_check', 'quick_check' => "SELECT 'ok' AS integrity_check",
            'database_list' => "SELECT 0 AS seq, 'main' AS name, '' AS file",
            default => 'SELECT 1 WHERE false',
        };
        return $cache[$orig] = $q;
    }
    if (preg_match('/^(VACUUM|ANALYZE)\b/i', $t)) return $cache[$orig] = 'SELECT 1 WHERE false';
    if (preg_match('/^BEGIN(\s+(IMMEDIATE|EXCLUSIVE|DEFERRED))?(\s+TRANSACTION)?\s*;?$/i', $t)) return $cache[$orig] = 'BEGIN';

    // --- DDL ------------------------------------------------------------------------------------------------------
    if (preg_match('/^CREATE\s+TABLE/i', $t)) return $cache[$orig] = pg_create_table($t);
    if (preg_match('/^CREATE\s+TRIGGER/i', $t)) return $cache[$orig] = 'SELECT 1 WHERE false';   // the copy creates the portal's triggers
    if (preg_match('/^CREATE\s+(UNIQUE\s+)?INDEX/i', $t)) {
        $t = preg_replace('/\s+COLLATE\s+NOCASE/i', '', $t);
        if (!preg_match('/IF\s+NOT\s+EXISTS/i', $t)) $t = preg_replace('/^CREATE\s+(UNIQUE\s+)?INDEX\s+/i', 'CREATE $1INDEX IF NOT EXISTS ', $t);
        return $cache[$orig] = $t;
    }
    if (preg_match('/^ALTER\s+TABLE\s+("?\w+"?)\s+ADD\s+(COLUMN\s+)?("?\w+"?)\s*(.*)$/is', $t, $am)) {
        $rest = preg_replace('/\bREFERENCES\s+\w+\s*(\([^)]*\))?(\s+ON\s+(DELETE|UPDATE)\s+\w+(\s+\w+)?)*/i', '', $am[4]);
        $type = '';
        if (preg_match('/^([A-Za-z]+(\s*\([^)]*\))?)/', $rest, $tm) && !preg_match('/^(NOT|NULL|DEFAULT)\b/i', $tm[1])) { $type = $tm[1]; $rest = substr($rest, strlen($tm[0])); }
        $rest = preg_replace(['/\s+COLLATE\s+NOCASE/i'], '', $rest);
        $rest = preg_replace('/DEFAULT\s+(\(\s*datetime\(\s*\'now\'\s*\)\s*\)|CURRENT_TIMESTAMP)/i', 'DEFAULT ' . PG_NOW, $rest);
        return $cache[$orig] = 'ALTER TABLE ' . $am[1] . ' ADD COLUMN IF NOT EXISTS ' . $am[3] . ' ' . pg_ddl_type($type) . ' ' . trim(rtrim(trim($rest), ';'));
    }
    if (preg_match('/^DROP\s+(TABLE|INDEX|TRIGGER)\s+/i', $t)) {
        if (preg_match('/^DROP\s+TRIGGER/i', $t)) return $cache[$orig] = 'SELECT 1 WHERE false';
        if (!preg_match('/IF\s+EXISTS/i', $t)) $t = preg_replace('/^DROP\s+(TABLE|INDEX)\s+/i', 'DROP $1 IF EXISTS ', $t);
        return $cache[$orig] = $t;
    }

    // --- whole-statement rewrites (they see strings) ----------------------------------------------------------------
    $sql = preg_replace_callback("/datetime\\(\\s*'now'\\s*(,\\s*'([^']*)'\\s*)?\\)/i", function ($m) {
        if (empty($m[2])) return PG_NOW;
        return "to_char((now() AT TIME ZONE 'UTC') + interval '" . str_replace("'", "''", $m[2]) . "', 'YYYY-MM-DD HH24:MI:SS')";
    }, $sql);
    $sql = preg_replace_callback("/\\bdate\\(\\s*'now'\\s*(,\\s*'([^']*)'\\s*)?\\)/i", function ($m) {
        return "to_char((now() AT TIME ZONE 'UTC')" . (empty($m[2]) ? '' : " + interval '" . str_replace("'", "''", $m[2]) . "'") . ", 'YYYY-MM-DD')";
    }, $sql);
    // x GLOB '[0-9]*' (case-sensitive wildcard) → x ~ '^[0-9].*$'
    $sql = preg_replace_callback("/(\\bNOT\\s+)?\\bGLOB\\s+'((?:[^']|'')*)'/i", function ($m) {
        $g = str_replace("''", "'", $m[2]); $re = '';
        for ($i = 0, $n = strlen($g); $i < $n; $i++) {
            $ch = $g[$i];
            if ($ch === '*') $re .= '.*';
            elseif ($ch === '?') $re .= '.';
            elseif ($ch === '[') { $j = strpos($g, ']', $i + 1); if ($j === false) { $re .= '\\['; continue; } $cls = substr($g, $i + 1, $j - $i - 1); $re .= '[' . (str_starts_with($cls, '^') ? $cls : $cls) . ']'; $i = $j; }
            else $re .= preg_quote($ch, '/');
        }
        return (empty($m[1]) ? '~ ' : '!~ ') . "'^" . str_replace("'", "''", $re) . "$'";
    }, $sql);
    foreach (['MAX' => 'GREATEST', 'MIN' => 'LEAST'] as $f => $pgf) {
        $sql = pg_rewrite_calls($sql, $f, fn($args) => pg_top_commas($args) ? $pgf . '(' . $args . ')' : null);
    }
    $sql = pg_rewrite_calls($sql, 'IFNULL', fn($args) => 'COALESCE(' . $args . ')');
    // SUM(status = 'done'): SQLite counts true as 1; Postgres needs a number
    $sql = pg_rewrite_calls($sql, 'SUM', function ($args) {
        $flat = preg_replace("/'(?:[^']|'')*'/", "''", $args);
        while (preg_match('/\([^()]*\)/', $flat)) $flat = preg_replace('/\([^()]*\)/', '0', $flat);
        if (preg_match('/^\s*CASE\b/i', $args) || !preg_match('/(=|<|>|\bIN\b|\bLIKE\b|\bIS\b|\bAND\b|\bOR\b|\bNOT\b)/i', $flat)) return null;
        return 'SUM(CASE WHEN (' . $args . ') THEN 1 ELSE 0 END)';
    });
    $sql = pg_rewrite_calls($sql, 'GROUP_CONCAT', function ($args) {
        $c = pg_top_commas($args);
        $x = $c ? substr($args, 0, $c[0]) : $args; $sep = $c ? substr($args, $c[0] + 1) : "','";
        $distinct = preg_match('/^\s*DISTINCT\s+/i', $x) ? 'DISTINCT ' : '';
        $x = preg_replace('/^\s*DISTINCT\s+/i', '', $x);
        return 'string_agg(' . $distinct . 'CAST(' . $x . ' AS TEXT), ' . $sep . ')';
    });
    $sql = pg_rewrite_calls($sql, 'instr', fn($args) => 'strpos(' . $args . ')');

    // --- code-only rewrites ----------------------------------------------------------------------------------------
    $parts = pg_split($sql);
    $out = '';
    foreach ($parts as [$kind, $s]) {
        if ($kind === 's') { $out .= $s; continue; }
        if ($kind === 'q') {
            $inner = str_replace('""', '"', substr($s, 1, -1));
            // "x" is a table/column in SQLite only when one exists; otherwise SQLite reads it as the string 'x'
            if ($pdo && !isset($pdo->idents[strtolower($inner)]) && !preg_match('/^(unique|order|group|key|value|type|name|user|count)$/i', $inner)) {
                $out .= "'" . str_replace("'", "''", $inner) . "'";
            } else {
                $out .= '"' . strtolower($inner) . '"';
            }
            continue;
        }
        $c = $s;
        $c = preg_replace('/\bsqlite_master\b/i', "(SELECT 'table' AS type, table_name AS name, table_name AS tbl_name, '' AS sql FROM information_schema.tables WHERE table_schema = current_schema() UNION ALL SELECT 'index', indexname, tablename, indexdef FROM pg_indexes WHERE schemaname = current_schema()) AS sqlite_master", $c);
        $c = preg_replace('/\b([\w.]+)\s+COLLATE\s+NOCASE\b/i', 'LOWER(CAST($1 AS TEXT))', $c);
        $c = preg_replace('/\)\s+COLLATE\s+NOCASE\b/i', ')', $c);
        $c = preg_replace('/\bNOT\s+LIKE\b/i', 'NOT ILIKE', $c);
        $c = preg_replace('/(?<!NOT )(?<!I)\bLIKE\b/i', 'ILIKE', $c);
        $c = preg_replace('/\bLIMIT\s+-1\b/i', 'LIMIT ALL', $c);
        $c = preg_replace('/(?<![<>!=])==(?!=)/', '=', $c);
        $c = preg_replace('/\bCURRENT_TIMESTAMP\b/i', PG_NOW, $c);
        $c = preg_replace('/\bAS\s+REAL\b/i', 'AS DOUBLE PRECISION', $c);
        $c = preg_replace('/\bAS\s+INTEGER\b/i', 'AS BIGINT', $c);
        // aliases with capitals keep their spelling (Postgres folds unquoted names to lower case)
        $c = preg_replace_callback('/\bAS\s+([A-Za-z_][A-Za-z0-9_]*)\b/', fn($m) => preg_match('/[A-Z]/', $m[1]) && !preg_match('/^(TEXT|BIGINT|DOUBLE|NUMERIC|INTEGER|REAL|VARCHAR|DATE|BYTEA|BOOLEAN)$/i', $m[1]) ? 'AS "' . $m[1] . '"' : $m[0], $c);
        $out .= $c;
    }
    $sql = $out;

    // --- INSERT OR IGNORE / OR REPLACE ------------------------------------------------------------------------------
    if (preg_match('/^\s*(INSERT\s+OR\s+(IGNORE|REPLACE)|REPLACE)\s+INTO\s+"?(\w+)"?\s*(\(([^)]*)\))?/i', $sql, $im)) {
        $mode = strtoupper($im[2] ?? '') === 'IGNORE' ? 'IGNORE' : 'REPLACE';
        $sql = preg_replace('/^\s*(INSERT\s+OR\s+(IGNORE|REPLACE)|REPLACE)\s+INTO/i', 'INSERT INTO', $sql);
        $sql = rtrim(trim($sql), ';');
        if ($mode === 'IGNORE') {
            $sql .= ' ON CONFLICT DO NOTHING';
        } else {
            $table = strtolower($im[3]);
            $cols = array_map(fn($x) => strtolower(trim($x, " \"\n\t")), explode(',', $im[5] ?? ''));
            $target = null;
            foreach ($pdo?->keys[$table] ?? [] as $k) { if (!array_diff($k['cols'], $cols)) { $target = $k['cols']; if ($k['type'] === 'PRIMARY KEY') break; } }
            if ($target) {
                $upd = array_values(array_diff($cols, $target));
                $sql .= ' ON CONFLICT (' . implode(', ', $target) . ') DO ' . ($upd ? 'UPDATE SET ' . implode(', ', array_map(fn($x) => "$x = EXCLUDED.$x", $upd)) : 'NOTHING');
            } else {
                $sql .= ' ON CONFLICT DO NOTHING';
            }
        }
    }
    return $cache[$orig] = $sql;
}
