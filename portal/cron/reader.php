<?php
declare(strict_types=1);
// Admissions Reader worker: starts the scheduled run when it is due, makes the monthly backup and reads the next queued programmes.
// Command line only (run by start-railway.sh every 2 minutes).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/reader.php';

$lockDir = is_dir('/data') && is_writable('/data') ? '/data' : sys_get_temp_dir();
$lock = fopen(rtrim($lockDir, '/\\') . '/ptp_cron_reader.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo json_encode(['ok' => true, 'skipped' => 'another reader run is busy']), "\n"; exit; }

$out = ['ok' => true];
if (reader_schedule_due()) {
    $s = reader_schedule();
    $r = reader_start_run(null, (array)($s['countries'] ?? []), [], 'Scheduled (' . $s['frequency'] . ')');
    $s['last'] = date('Y-m-d H:i:s');
    reader_save_schedule($s);
    $out['scheduled'] = $r;
}
if (reader_backup_due()) {                       // once a month: Excel backup of all universities, programmes and links
    try { $out['backup'] = reader_backup_make(null); } catch (Throwable $e) { $out['backup'] = ['ok' => false, 'error' => $e->getMessage()]; }
}
$out += reader_process(UR_BATCH * 2, 100.0);
echo json_encode($out), "\n";
flock($lock, LOCK_UN);
