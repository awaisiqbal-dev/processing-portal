<?php
declare(strict_types=1);

// Always open our own (unlimited) output buffer. Hosts often run with output_buffering=4096, which
// flushes headers part-way through a page — the session cookie then never updates and flash
// messages ("Student saved.") kept re-appearing on every page.
if (PHP_SAPI !== 'cli') {
    ob_start();
}

define('APP', __DIR__);
define('ROOT', dirname(__DIR__));

$CONFIG = require APP . '/config.php';
if (is_file(APP . '/config.local.php')) {
    $CONFIG = array_merge($CONFIG, require APP . '/config.local.php');
}

date_default_timezone_set($CONFIG['timezone'] ?? 'Asia/Karachi');
error_reporting(E_ALL);
ini_set('display_errors', !empty($CONFIG['debug']) ? '1' : '0');
ini_set('log_errors', '1');

// ---------- Production Condition 1 & 3: Railway Persistent Volume Check ----------
$isRailwayEnv = (bool)(getenv('RAILWAY_ENVIRONMENT') || getenv('RAILWAY_PROJECT_ID'));
$railwayVolumeDir = getenv('RAILWAY_VOLUME_MOUNT_PATH') ?: '/data';
$GLOBALS['RAILWAY_VOLUME_MISSING'] = false;

if ($isRailwayEnv) {
    if (!is_dir($railwayVolumeDir) || !is_writable($railwayVolumeDir)) {
        $GLOBALS['RAILWAY_VOLUME_MISSING'] = true;
        // Block non-GET write requests in production when volume is missing
        $method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
        if ($method !== 'GET' && php_sapi_name() !== 'cli') {
            http_response_code(503);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'ok' => false,
                'error' => 'Railway persistent volume /data is not mounted or writable. Writes are disabled to prevent data loss.'
            ]);
            exit;
        }
    }
}

// ---------- security headers ----------
if (!headers_sent()) {
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: camera=(), microphone=(self), geolocation=()');
    header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; form-action 'self'; frame-ancestors 'none'; base-uri 'self'");
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
}

// ---------- base URL ----------
function base_url(): string {
    global $CONFIG;
    static $b = null;
    if ($b !== null) return $b;
    if (getenv('VERCEL')) return $b = '';
    if (!empty($CONFIG['base_url'])) return $b = rtrim($CONFIG['base_url'], '/');
    $doc = realpath($_SERVER['DOCUMENT_ROOT'] ?? '') ?: '';
    $root = realpath(ROOT) ?: ROOT;
    $b = '';
    if ($doc !== '' && str_starts_with($root, $doc)) {
        $b = str_replace('\\', '/', substr($root, strlen($doc)));
    }
    return $b = rtrim($b, '/');
}
function url(string $path = ''): string { return base_url() . '/' . ltrim($path, '/'); }
/** Asset URL with a version stamp, so browsers pick up new CSS / JS right after an update (no Ctrl+F5 needed). */
function asset_url(string $path): string {
    static $v = [];
    if (!isset($v[$path])) {
        $f = ROOT . '/' . ltrim($path, '/');
        $v[$path] = is_file($f) ? substr(md5((string)filesize($f) . '|' . (string)filemtime($f)), 0, 10) : '0';
    }
    return url($path) . '?v=' . $v[$path];
}

// ---------- session ----------
$https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
      || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https')
      || (bool)getenv('VERCEL');
if ($https && !headers_sent()) {
    header('Strict-Transport-Security: max-age=31536000');
}

require_once APP . '/turso.php';
require_once APP . '/pgsql.php';

// Unexpected errors: write the reason to the server log and show a readable page instead of a blank "HTTP ERROR 500".
if (PHP_SAPI !== 'cli') set_exception_handler(function (Throwable $e): void {
    $ref = strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
    error_log("Portal error $ref on " . ($_SERVER['REQUEST_METHOD'] ?? '') . ' ' . ($_SERVER['REQUEST_URI'] ?? '') . ': '
        . get_class($e) . ': ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    while (ob_get_level() > 0) @ob_end_clean();
    if (!headers_sent()) { http_response_code(500); header('Content-Type: text/html; charset=utf-8'); }
    $showReason = false;
    try { $cu = function_exists('current_user') ? current_user() : null; $showReason = $cu && is_admin_role($cu['role'] ?? ''); } catch (Throwable) {}
    $back = htmlspecialchars((string)($_SERVER['HTTP_REFERER'] ?? '/'), ENT_QUOTES);
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>Something went wrong</title>'
       . '<div style="font-family:system-ui,sans-serif;max-width:560px;margin:12vh auto;padding:0 16px;color:#1d2b3a">'
       . '<h2>Something went wrong</h2><p>Your last action could not be completed. Please go back and try again. '
       . 'If it happens again, tell the Admin this code: <b>' . $ref . '</b></p>'
       . ($showReason ? '<p style="font-size:13px;color:#7a2b2b;background:#fff3f3;padding:8px 10px;border-radius:6px">Reason: ' . htmlspecialchars($e->getMessage(), ENT_QUOTES) . ' (' . htmlspecialchars(basename($e->getFile()), ENT_QUOTES) . ':' . $e->getLine() . ')</p>' : '')
       . '<p><a href="' . $back . '">← Go back</a></p></div>';
});
if (turso_enabled()) {
    // Sessions live in the shared online database, so every server copy sees the same sign-in.
    session_set_save_handler(new TursoSessionHandler(), true);
} elseif (getenv('VERCEL') && is_writable(sys_get_temp_dir())) {
    session_save_path(sys_get_temp_dir());
}

// Standard, single session cookie across all portals and routes
session_name('PTPSESSID');
session_set_cookie_params([
    'lifetime' => 0,
    'path'     => base_url() === '' ? '/' : base_url() . '/',
    'secure'   => $https,
    'httponly' => true,
    'samesite' => 'Lax',
]);
ini_set('session.use_strict_mode', '1');
// Keep server-side session files at least as long as the staff idle timeout (some hosts default to 24 min)
ini_set('session.gc_maxlifetime', '14400');
ini_set('session.use_only_cookies', '1');

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// An upload bigger than the server allows arrives with an empty form (no security token either), which used to show
// "Security session expired". Say what really happened and go back to the page.
if (PHP_SAPI !== 'cli' && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && empty($_POST) && empty($_FILES)) {
    $toBytes = function (string $v): int { $v = trim($v); $n = (int)$v; $u = strtolower(substr($v, -1)); return $u === 'g' ? $n * 1073741824 : ($u === 'm' ? $n * 1048576 : ($u === 'k' ? $n * 1024 : $n)); };
    $limit = $toBytes((string)ini_get('post_max_size'));
    if ($limit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit) {
        $mb = (int)floor($toBytes((string)ini_get('upload_max_filesize')) / 1048576);
        $_SESSION['flash'][] = ['bad', "This file is too large. The limit is {$mb} MB per upload. For bigger files (such as meeting recordings) upload them to Google Drive and save the link instead."];
        $ref = (string)($_SERVER['HTTP_REFERER'] ?? '');
        $sameHost = $ref !== '' && parse_url($ref, PHP_URL_HOST) === parse_url('http://' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST);
        header('Location: ' . ($sameHost ? $ref : '/'), true, 303);
        exit;
    }
}

// Stateless HMAC-signed cookie fallback for serverless environments (Vercel)
// The signing secret never lives in the code: PORTAL_COOKIE_SECRET must be set in the host's environment variables.
// Web requests stop with an error when it is missing (fail closed); command-line scripts (migrations, cron) do not use it.
define('PTP_COOKIE_SECRET', (string)(getenv('PORTAL_COOKIE_SECRET') ?: ''));
define('PTP_COOKIE_SECRET_FROM_ENV', PTP_COOKIE_SECRET !== '');
if (PTP_COOKIE_SECRET === '' && PHP_SAPI !== 'cli') {
    error_log('PORTAL_COOKIE_SECRET is not set; refusing to serve requests.');
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit('Server configuration error: PORTAL_COOKIE_SECRET is not set. Add it to the environment variables and redeploy.');
}
if (turso_enabled() && !empty($_COOKIE['PTPSESSDATA']) && !headers_sent()) {
    // not needed with shared sessions: remove the old signed cookie
    setcookie('PTPSESSDATA', '', ['expires' => 1, 'path' => base_url() === '' ? '/' : base_url() . '/', 'secure' => $https, 'httponly' => true, 'samesite' => 'Lax']);
}
if (!turso_enabled() && !empty($_COOKIE['PTPSESSDATA'])) {
    $parts = explode('.', (string)$_COOKIE['PTPSESSDATA'], 2);
    if (count($parts) === 2 && hash_equals(hash_hmac('sha256', $parts[0], PTP_COOKIE_SECRET), $parts[1])) {
        $decoded = json_decode((string)base64_decode($parts[0], true), true);
        // "Password already set in this sign-in" always carries over, so no server copy asks for it again.
        if (is_array($decoded) && !empty($decoded['pw_set']) && is_array($decoded['pw_set'])) {
            $_SESSION['pw_set'] = ($_SESSION['pw_set'] ?? []) + array_filter($decoded['pw_set']);
        }
        // Only fall back to the signed cookie when the server-side session is empty (serverless cold start).
        $nativeSessionAlive = !empty($_SESSION['csrf']) || !empty($_SESSION['auth']);
        if (is_array($decoded) && !$nativeSessionAlive) {
            foreach (['auth', 'last_login_role', 'csrf', 'flash', 'last', 'staff_last_active', 'pw_set'] as $k) {
                if (empty($_SESSION[$k]) && isset($decoded[$k])) {
                    $_SESSION[$k] = $decoded[$k];
                }
            }
            // Inactivity check on restored cookie session for staff roles (Fix 6)
            $staffRoles = ['super_admin', 'admin', 'pms_lead', 'processing_staff', 'officer', 'counselor'];
            $idleTimeoutSec = 20 * 60; // 20 minutes
            $now = time();
            foreach ($staffRoles as $sr) {
                if (!empty($_SESSION['auth'][$sr])) {
                    $lastActive = $_SESSION['last'][$sr] ?? $_SESSION['staff_last_active'] ?? 0;
                    if ($lastActive > 0 && ($now - $lastActive) >= $idleTimeoutSec) {
                        unset($_SESSION['auth'][$sr]);
                        unset($_SESSION['last'][$sr]);
                        $_SESSION['idle_logged_out'] = true;
                    }
                }
            }
        }
    }
}

if (!turso_enabled()) register_shutdown_function(function () use ($https): void {
    if (!headers_sent()) {
        $payload = [
            'auth'              => $_SESSION['auth'] ?? [],
            'last_login_role'   => $_SESSION['last_login_role'] ?? null,
            'csrf'              => $_SESSION['csrf'] ?? null,
            'flash'             => $_SESSION['flash'] ?? [],
            'last'              => $_SESSION['last'] ?? [],
            'staff_last_active' => $_SESSION['staff_last_active'] ?? null,
            'pw_set'            => $_SESSION['pw_set'] ?? [],
        ];
        $b64 = base64_encode((string)json_encode($payload));
        $sig = hash_hmac('sha256', $b64, PTP_COOKIE_SECRET);
        setcookie('PTPSESSDATA', $b64 . '.' . $sig, [
            'expires'  => 0,
            'path'     => base_url() === '' ? '/' : base_url() . '/',
            'secure'   => $https,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
    }
});

require APP . '/db.php';
require APP . '/helpers.php';
require APP . '/stages.php';
require APP . '/auth.php';
require APP . '/services.php';
require APP . '/workflow.php';
require APP . '/staff.php';
require APP . '/quick_actions.php';
require APP . '/password.php';
require APP . '/assistant.php';

// Apply pending additive schema migrations automatically (once) so a plain `php -S` run works too.
if (PHP_SAPI !== 'cli' && empty($GLOBALS['MIGRATION_RUNNING'])) {
    try {
        $latestMig = basename((string)(array_slice(glob(APP . '/migrations/*.php') ?: [], -1)[0] ?? ''), '.php');
        $migMarker = turso_enabled() ? turso_marker('mig_' . $latestMig) : null;
        $hasMig = ($migMarker && is_file($migMarker))
            || (q("SELECT 1 FROM sqlite_master WHERE type='table' AND name='schema_migrations'")->fetchColumn()
                && q("SELECT 1 FROM schema_migrations WHERE version = ?", [$latestMig])->fetchColumn());
        if ($hasMig && $migMarker && !is_file($migMarker)) @touch($migMarker);
        if (!$hasMig) {
            require_once APP . '/migrate.php';
            ob_start();
            run_migrations(false);
            ob_end_clean();
            $GLOBALS['MIGRATION_RUNNING'] = false;
        }
    } catch (Throwable $e) {
        if (ob_get_level() > 1) { @ob_end_clean(); }
        error_log('Auto-migration failed: ' . $e->getMessage());
    }
}

readonly_gate();
