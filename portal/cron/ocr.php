<?php
declare(strict_types=1);
// OCR worker: queues new / changed documents and reads a few of them. Command line only (run by start-railway.sh).
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/../app/bootstrap.php';
require_once APP . '/ocr.php';

$lockDir = is_dir('/data') && is_writable('/data') ? '/data' : sys_get_temp_dir();
$lock = fopen(rtrim($lockDir, '/\\') . '/ptp_cron_ocr.lock', 'c');
if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) { echo json_encode(['ok' => true, 'skipped' => 'another OCR run is busy']), "\n"; exit; }

if (!ocr_enabled()) { echo json_encode(['ok' => true, 'skipped' => 'OCR is switched off in Admin → OCR']), "\n"; exit; }
$queued = ocr_sync_queue();
$res = ocr_process_batch((int)($argv[1] ?? 0));
unset($res['messages']);
echo json_encode(['ok' => true, 'queued' => $queued] + $res + ['totals' => ocr_stats()]), "\n";
flock($lock, LOCK_UN);
