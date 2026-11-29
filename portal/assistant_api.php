<?php
declare(strict_types=1);
// PMS Assistant endpoint (JSON). Every signed-in person can use it; what it can look up follows their own access.

require_once __DIR__ . '/app/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
$out = function (array $a, int $code = 200): never { http_response_code($code); echo json_encode($a, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE); exit; };

$u = current_user();
if (!$u) $out(['ok' => false, 'error' => 'Your session ended. Please sign in again.', 'reason' => 'auth'], 401);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') $out(['ok' => false, 'error' => 'POST only.'], 405);
csrf_check();
session_write_close();   // the answer can take a while: don't hold the session lock, so the person's other pages keep loading
if (!assistant_enabled()) $out(['ok' => false, 'error' => 'The assistant is not set up yet. The Super Admin can add the Gemini API key in Team → System.']);
@set_time_limit(120);
ignore_user_abort(true);   // if the person opens another page while it is thinking, the answer is still finished and saved

$action = (string)($_POST['action'] ?? '');
$GLOBALS['ASSISTANT_PAGE'] = (string)($_POST['page'] ?? '');
switch ($action) {
    case 'history':
        $out(['ok' => true, 'name' => explode(' ', trim((string)$u['name']))[0], 'bot' => assistant_name()] + assistant_history_view($u));
    case 'chat':
        $out(assistant_chat($u, (string)($_POST['message'] ?? '')));
    case 'transcribe':
        $f = $_FILES['audio'] ?? null;
        if (!$f || ($f['error'] ?? 1) !== UPLOAD_ERR_OK || !is_uploaded_file($f['tmp_name'])) $out(['ok' => false, 'error' => 'The recording did not upload. Please try again.']);
        $mime = (string)($_POST['mime'] ?? $f['type'] ?? 'audio/webm');
        $out(assistant_transcribe($u, (string)file_get_contents($f['tmp_name']), $mime));
    case 'confirm':
        $out(assistant_confirm($u, (string)($_POST['token'] ?? '')));
    case 'clear':
        q('DELETE FROM assistant_messages WHERE user_id = ?', [(int)$u['id']]);
        $out(['ok' => true]);
    default:
        $out(['ok' => false, 'error' => 'Unknown action.'], 400);
}
