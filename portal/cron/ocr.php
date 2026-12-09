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
// "Read everything" (Admin → OCR): keep reading batches for up to 4 minutes (the worker starts again 5 minutes later),
// until nothing is left that can be read now or every OCR key is at its limit.
if (ocr_read_all()) {
    $until = microtime(true) + 240;
    while (microtime(true) < $until && ($res['done'] + $res['failed'] + $res['skipped']) > 0) {
        $more = ocr_process_batch((int)($argv[1] ?? 0));
        foreach (['done', 'failed', 'skipped', 'waiting'] as $k) $res[$k] += $more[$k];
        if (($more['done'] + $more['failed'] + $more['skipped']) === 0) break;   // nothing more that can be read right now
    }
}
// documents read before the "details" feature: take their details out, a few per run (more while reading everything)
try { require_once APP . '/ocr_fields.php'; $res['details'] = ocr_fields_backfill(ocr_read_all() ? 40 : 8); } catch (Throwable $e) { $res['details_error'] = $e->getMessage(); }
// Matchmaker profiles: built / rebuilt when a student's documents or record changed (one AI request per student)
try { require_once APP . '/match_profile.php'; $res['match_profiles'] = mp_backfill(ocr_read_all() ? 25 : 10); } catch (Throwable $e) { $res['match_profiles_error'] = $e->getMessage(); }
// documents read before page pictures existed: make their pictures (shown next to the OCR data), a few per run
try { $res['pictures'] = ocr_preview_backfill(ocr_read_all() ? 60 : 20); } catch (Throwable $e) { $res['pictures_error'] = $e->getMessage(); }
unset($res['messages']);
echo json_encode(['ok' => true, 'queued' => $queued] + $res + ['totals' => ocr_stats()]), "\n";
flock($lock, LOCK_UN);
