<?php
declare(strict_types=1);

/**
 * Admissions Reader, part 2:
 *  - history of every change (what it was, what it became, who/what changed it) with undo
 *  - link health history, automatically found links
 *  - polite reading per website (no hammering, back off when a site says "too many requests")
 *  - monthly backups of all universities, programmes and links
 */
return function (PDO $pdo): void {
    $cols = function (string $t) use ($pdo): array { return array_column($pdo->query("PRAGMA table_info($t)")->fetchAll(PDO::FETCH_ASSOC), 'name'); };
    $add = function (string $t, string $col, string $def) use ($pdo, $cols): void { if (!in_array($col, $cols($t), true)) $pdo->exec("ALTER TABLE $t ADD COLUMN $col $def"); };

    $add('ur_changes', 'kind', "TEXT NOT NULL DEFAULT 'CRITERIA'");   // CRITERIA, LINK_DOWN, LINK_RESTORED, LINK_FOUND, LINK_NEEDED, MANUAL
    $add('ur_changes', 'link_id', 'INTEGER NULL');
    $add('ur_changes', 'note', 'TEXT NULL');
    $add('ur_links', 'fail_count', 'INTEGER NOT NULL DEFAULT 0');
    $add('ur_links', 'last_error', 'TEXT NULL');
    $add('ur_queue', 'attempts', 'INTEGER NOT NULL DEFAULT 0');
    $add('ur_queue', 'not_before', 'TEXT NULL');
    $add('ur_runs', 'discover', 'INTEGER NOT NULL DEFAULT 1');
    $add('ur_runs', 'links_blocked', 'INTEGER NOT NULL DEFAULT 0');
    $add('ur_runs', 'links_found', 'INTEGER NOT NULL DEFAULT 0');

    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_changes_prog ON ur_changes(program_id, field)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_ur_changes_when ON ur_changes(detected_at)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_hosts (
        host TEXT PRIMARY KEY, next_ok_at REAL NOT NULL DEFAULT 0, blocked_until REAL NOT NULL DEFAULT 0,
        strikes INTEGER NOT NULL DEFAULT 0, last_status INTEGER NULL, updated_at TEXT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_page_cache (
        run_id INTEGER NOT NULL, url TEXT NOT NULL, data TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY (run_id, url))");
    $pdo->exec("CREATE TABLE IF NOT EXISTS ur_backups (
        id INTEGER PRIMARY KEY AUTOINCREMENT, file TEXT NOT NULL, month TEXT NOT NULL, universities INTEGER NOT NULL DEFAULT 0,
        programs INTEGER NOT NULL DEFAULT 0, links INTEGER NOT NULL DEFAULT 0, size INTEGER NOT NULL DEFAULT 0,
        created_by INTEGER NULL, created_at TEXT NOT NULL)");
};
