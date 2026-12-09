<?php
declare(strict_types=1);

/**
 * One-time move of the data from the online Turso database to a local SQLite file
 * (used by start-railway.sh when TURSO_IMPORT is set, to put the database on the Railway /data volume).
 *
 *   php app/turso_import.php /data/portal.sqlite
 *
 * The existing file (if any) is kept as portal.sqlite.before-turso-<date>; nothing is deleted.
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$target = $argv[1] ?? '';
if ($target === '') { fwrite(STDERR, "Usage: php turso_import.php /data/portal.sqlite\n"); exit(2); }
if (!getenv('TURSO_DATABASE_URL') || !getenv('TURSO_AUTH_TOKEN')) { fwrite(STDERR, "TURSO_DATABASE_URL and TURSO_AUTH_TOKEN must be set.\n"); exit(2); }

require_once __DIR__ . '/turso.php';

$tmp = $target . '.importing';
$started = microtime(true);
try {
    turso_snapshot($tmp);
    $chk = new PDO('sqlite:' . $tmp, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if ($chk->query('PRAGMA integrity_check')->fetchColumn() !== 'ok') throw new RuntimeException('The copied database failed the integrity check.');
    $users = (int)$chk->query('SELECT COUNT(*) FROM users')->fetchColumn();
    $students = (int)$chk->query('SELECT COUNT(*) FROM students')->fetchColumn();
    if ($users === 0) throw new RuntimeException('The online database returned no users; refusing to replace the local database.');
    $chk = null;
} catch (Throwable $e) {
    @unlink($tmp);
    fwrite(STDERR, '[Turso import] FAILED: ' . $e->getMessage() . "\n");
    exit(1);
}
if (is_file($target)) {
    $keep = $target . '.before-turso-' . date('Ymd-His');
    if (!rename($target, $keep)) { @unlink($tmp); fwrite(STDERR, "[Turso import] Could not keep the old database file.\n"); exit(1); }
    // keep the old database's unsaved journal with it (its newest changes may still be in the -wal file)
    foreach (['-wal', '-shm'] as $j) if (is_file($target . $j)) @rename($target . $j, $keep . $j);
    echo "[Turso import] Previous database kept as $keep\n";
}
if (!rename($tmp, $target)) { fwrite(STDERR, "[Turso import] Could not move the new database into place.\n"); exit(1); }
@chmod($target, 0664);
printf("[Turso import] Done in %.1fs: %d users, %d students copied to %s\n", microtime(true) - $started, $users, $students, $target);
