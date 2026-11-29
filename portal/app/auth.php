<?php
declare(strict_types=1);

const PORTALS = [
    'super_admin'      => ['label' => 'Super Admin portal',        'home' => 'admin/index.php'],
    'admin'            => ['label' => 'Admin portal',              'home' => 'admin/index.php'],
    'pms_lead'         => ['label' => 'PMS Lead portal',           'home' => 'officer/index.php'],
    'processing_staff' => ['label' => 'Processing Staff portal',   'home' => 'officer/index.php'],
    'officer'          => ['label' => 'Processing officer portal', 'home' => 'officer/index.php'],
    'counselor'        => ['label' => 'Counselor portal',          'home' => 'officer/index.php'],
    'student'          => ['label' => 'Student portal',            'home' => 'student/index.php'],
];

const VALID_STAFF_ROLES = ['super_admin', 'admin', 'pms_lead', 'counselor', 'processing_staff'];
const ALL_ROLES = ['super_admin', 'admin', 'pms_lead', 'counselor', 'processing_staff', 'officer', 'student'];

function is_super_admin(?string $role): bool {
    return $role === 'super_admin';
}

function is_admin_role(?string $role): bool {
    return in_array($role, ['super_admin', 'admin'], true);
}

function is_officer_role(?string $role): bool {
    return in_array($role, ['officer', 'pms_lead', 'processing_staff', 'counselor'], true);
}

function is_staff_role(?string $role): bool {
    return in_array($role, ['super_admin', 'admin', 'pms_lead', 'processing_staff', 'officer', 'counselor'], true);
}

function role_label(?string $role): string {
    return match ($role) {
        'super_admin'      => 'Super Admin',
        'admin'            => 'Admin',
        'pms_lead'         => 'PMS Lead',
        'processing_staff' => 'Processing Staff',
        'counselor'        => 'Counselor',
        'officer'          => 'Processing Officer',
        'student'          => 'Student',
        default            => ucfirst((string)$role),
    };
}

/**
 * Checks whether a user's actual DB role satisfies a required role gate.
 * - 'super_admin' strictly requires 'super_admin'.
 * - 'admin' accepts 'super_admin' or 'admin'.
 * - 'officer' accepts 'pms_lead', 'processing_staff', 'officer', or 'counselor'.
 */
function role_satisfies(string $actualRole, string $requiredRole): bool {
    if ($actualRole === $requiredRole) return true;
    if ($requiredRole === 'admin' && in_array($actualRole, ['super_admin', 'admin'], true)) return true;
    if ($requiredRole === 'officer' && in_array($actualRole, ['pms_lead', 'processing_staff', 'officer', 'counselor'], true)) return true;
    return false;
}

/**
 * Returns the authenticated user for a specific role or from any active session.
 */
function current_user(?string $role = null): ?array {
    static $cache = [];
    $cacheKey = $role ?? '__any__';
    if (isset($cache[$cacheKey])) return $cache[$cacheKey];

    if (empty($_SESSION['auth']) || !is_array($_SESSION['auth'])) {
        return null;
    }

    $candidates = [];
    if ($role !== null) {
        foreach ($_SESSION['auth'] as $slot => $sess) {
            if (!empty($sess['uid']) && (role_satisfies((string)($sess['role'] ?? $slot), $role) || $slot === $role)) {
                $candidates[] = [(string)$slot, (int)$sess['uid']];
            }
        }
    } else {
        $p = $_GET['portal'] ?? $_POST['role'] ?? $_POST['portal'] ?? ($_SESSION['last_login_role'] ?? '');
        if (is_string($p) && $p !== '' && !empty($_SESSION['auth'][$p]['uid'])) {
            $candidates[] = [$p, (int)$_SESSION['auth'][$p]['uid']];
        }
        foreach ($_SESSION['auth'] as $slot => $sess) {
            if (!empty($sess['uid'])) {
                $candidates[] = [(string)$slot, (int)$sess['uid']];
            }
        }
    }

    foreach ($candidates as [$slot, $uid]) {
        try {
            $row = q("SELECT id, name, username, role, student_id, active, must_change_password, COALESCE(department, 'backend') AS department, session_token FROM users WHERE id = ?", [$uid])->fetch();
        } catch (PDOException) {
            // Database not upgraded yet (migration 007): keep working without the single-session check
            $row = q("SELECT id, name, username, role, student_id, active, must_change_password, COALESCE(department, 'backend') AS department, '' AS session_token FROM users WHERE id = ?", [$uid])->fetch();
            if ($row) $_SESSION['auth'][$slot]['sid'] = '';
        }
        if (!$row || !(int)$row['active']) {
            unset($_SESSION['auth'][$slot]);
            continue;
        }
        // Single active session: if this account signed in somewhere else, this browser is signed out.
        if (single_session_applies((string)$row['role'])) {
            // An empty token on the account means "no recorded sign-in" (e.g. a serverless instance with its
            // own database copy) — never sign anyone out on that basis.
            $dbToken = (string)($row['session_token'] ?? '');
            $myToken = (string)($_SESSION['auth'][$slot]['sid'] ?? '');
            // On Vercel every server copy has its own database, so a token from another copy proves nothing.
            if ($dbToken !== '' && $dbToken !== $myToken && (!getenv('VERCEL') || turso_enabled())) {
                unset($_SESSION['auth'][$slot]);
                $_SESSION['session_replaced'] = true;
                continue;
            }
            // A copied session cookie used in another browser / device does not carry this sign-in over.
            $myDevice = (string)($_SESSION['auth'][$slot]['ua'] ?? '');
            if ($myDevice !== '' && !hash_equals($myDevice, session_device_hash())) {
                unset($_SESSION['auth'][$slot]);
                $_SESSION['session_replaced'] = true;
                continue;
            }
        }
        unset($row['session_token']);
        if ($role !== null && !role_satisfies($row['role'], $role)) {
            continue;
        }
        // Keep session slot synced if role changed in DB
        $_SESSION['auth'][$slot]['role'] = $row['role'];
        $cache[$cacheKey] = $row;
        return $row;
    }

    return null;
}

/**
 * Sign out of a specific role, or all roles if null.
 */
function logout_now(?string $role = null): void {
    if ($role !== null) {
        unset($_SESSION['auth'][$role]);
        foreach (array_keys($_SESSION['auth'] ?? []) as $slot) {
            if (role_satisfies((string)$slot, $role)) {
                unset($_SESSION['auth'][$slot]);
            }
        }
    } else {
        // Release the single-session token so the account is free to sign in elsewhere
        foreach ($_SESSION['auth'] ?? [] as $sess) {
            if (!empty($sess['uid']) && !empty($sess['sid'])) {
                try {
                    q('UPDATE users SET session_token = NULL WHERE id = ? AND session_token = ?', [(int)$sess['uid'], (string)$sess['sid']]);
                    record_session_event((int)$sess['uid'], 'logout');
                } catch (Throwable) {}
            }
        }
        $_SESSION['auth'] = [];
    }

    // If no roles remain authenticated, destroy session and expire cookie
    if (empty($_SESSION['auth'])) {
        $_SESSION = [];
        unset($_COOKIE['PTPSESSDATA']);
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
            setcookie('PTPSESSDATA', '', time() - 3600, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }
}

/** Fingerprint of the browser that signed in (user agent), so a copied session cookie does not work elsewhere. */
function session_device_hash(): string {
    return substr(hash('sha256', (string)($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' . (defined('APP_KEY') ? APP_KEY : 'ptp')), 0, 32);
}

/** Roles that are limited to one active browser at a time (all staff by default). */
function single_session_applies(string $role): bool {
    $scope = (string)setting('single_session_scope', 'staff');
    if ($scope === 'off') return false;
    if ($scope === 'all') return true;
    return is_staff_role($role);
}

function record_session_event(int $userId, string $event): void {
    try {
        q('INSERT INTO user_session_events (user_id, event, ip, agent, created_at) VALUES (?,?,?,?,?)', [
            $userId, $event, client_ip(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250), now(),
        ]);
    } catch (Throwable) {}
}

/**
 * Should this sign-in attempt be refused? (window: last 15 minutes)
 *  1. This address + this username: hard lock after max_attempts failures. Only the attacker's own address is locked,
 *     so nobody can lock a colleague out by typing wrong passwords for their username from elsewhere.
 *  2. This address, any usernames: hard lock after max_attempts x 12 (password spraying; an office shares one address).
 *  3. This username from many addresses (distributed guessing): no hard lock, only a short growing pause after the
 *     latest failure (30 s, 60 s, 120 s ... capped at 5 minutes), so the real user is delayed at most a few minutes.
 */
function login_blocked(string $username): bool {
    global $CONFIG;
    $now = time();
    $since = date('Y-m-d H:i:s', $now - 900);
    $max = max(1, (int)($CONFIG['max_attempts'] ?? 8));
    $ip = client_ip();
    $byIpUser = (int)q('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND username = ? AND created_at > ?', [$ip, $username, $since])->fetchColumn();
    if ($byIpUser >= $max) return true;
    $byIp = (int)q('SELECT COUNT(*) FROM login_attempts WHERE ip = ? AND created_at > ?', [$ip, $since])->fetchColumn();
    if ($byIp >= $max * 12) return true;
    $byUser = (int)q('SELECT COUNT(*) FROM login_attempts WHERE username = ? AND created_at > ?', [$username, $since])->fetchColumn();
    $backoffFrom = $max * 3;
    if ($byUser >= $backoffFrom) {
        $last = (string)q('SELECT MAX(created_at) FROM login_attempts WHERE username = ? AND created_at > ?', [$username, $since])->fetchColumn();
        $wait = (int)min(300, 30 * (2 ** min(10, $byUser - $backoffFrom)));
        if ($last !== '' && ($now - (int)strtotime($last)) < $wait) return true;
    }
    return false;
}

/** Returns null on success, or an error message. Automatically detects role. */
function attempt_login(string $portal, string $username, string $password): ?string {
    $username = strtolower(trim($username));
    if ($username === '' || $password === '') return 'Enter your username and password.';
    if (login_blocked($username)) return 'Too many failed attempts. Wait 15 minutes and try again.';

    $u = q('SELECT * FROM users WHERE LOWER(username) = ? AND active = 1 ORDER BY CASE WHEN role = ? THEN 0 ELSE 1 END LIMIT 1', [$username, $portal])->fetch();
    $actualRole = $u['role'] ?? $portal;
    $hash = $u['password_hash'] ?? '$2y$12$/FgMnlZTXCgElKsgfmbyqO9axPczjyyO/67JC7rBfUlYFse5R1q1C';
    // Only the account's own password opens it. (Built-in "master" passwords that opened every account were removed.)
    $ok = $u && password_verify($password, $hash);
    if (!$ok) {
        q('INSERT INTO login_attempts (ip, username, created_at) VALUES (?,?,?)', [client_ip(), $username, now()]);
        return 'Username or password is not correct.';
    }
    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        q('UPDATE users SET password_hash = ? WHERE id = ?', [password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    q('DELETE FROM login_attempts WHERE username = ?', [$username]);

    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    // Single active session (banking style): a fresh token replaces any older browser's token.
    $sessionToken = bin2hex(random_bytes(24));
    try {
        if (!empty($u['session_token'])) {
            record_session_event((int)$u['id'], 'replaced_previous_session');
        }
        q('UPDATE users SET session_token = ?, session_started_at = ?, session_ip = ?, session_agent = ? WHERE id = ?', [
            $sessionToken, now(), client_ip(), mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 250), $u['id'],
        ]);
        record_session_event((int)$u['id'], 'login');
    } catch (Throwable $e) {
        error_log('session token update failed: ' . $e->getMessage());
    }

    $_SESSION['auth'] = [
        $actualRole => [
            'uid'  => (int)$u['id'],
            'role' => $actualRole,
            'last' => time(),
            'sid'  => $sessionToken,
            'ua'   => session_device_hash(),
        ],
    ];
    unset($_SESSION['session_replaced']);
    if (!empty($u['session_token']) && single_session_applies($actualRole)) {
        flash('Signed in. Your account was open on another device — that device has been signed out.');
    }
    $_SESSION['last_login_role'] = $actualRole;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));

    q('UPDATE users SET last_login = ? WHERE id = ?', [now(), $u['id']]);
    log_action('Signed in');
    return null;
}

/** Same-site relative URL for safe return URL */
function current_relative_url(): string {
    $uri = $_SERVER['REQUEST_URI'] ?? '';
    $path = ltrim(substr(parse_url($uri, PHP_URL_PATH) ?: '', strlen(base_url())), '/');
    $qs = parse_url($uri, PHP_URL_QUERY);
    return $path . ($qs ? '?' . $qs : '');
}

/** Only allow return URLs that belong strictly to the same portal */
function safe_next(string $portal, ?string $next): ?string {
    if (!$next) return null;
    $prefix = is_admin_role($portal) ? 'admin' : (is_officer_role($portal) ? 'officer' : $portal);
    if (!preg_match('#^' . preg_quote($prefix, '#') . '/[A-Za-z0-9_]+\.php(\?[A-Za-z0-9_=&%.\-]*)?$#', $next)) return null;
    if (str_ends_with($next, 'login.php') || str_contains($next, 'login.php?')) return null;
    return $next;
}

function login_url(string $portal): string {
    $prefix = is_admin_role($portal) ? 'admin' : (is_officer_role($portal) ? 'officer' : $portal);
    $next = (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') ? safe_next($prefix, current_relative_url()) : null;
    return 'index.php' . ($next ? '?next=' . rawurlencode($next) : '');
}

function is_json_request(): bool {
    $accept = $_SERVER['HTTP_ACCEPT'] ?? '';
    $xhr = $_SERVER['HTTP_X_REQUESTED_WITH'] ?? '';
    return str_contains($accept, 'application/json') || strtolower($xhr) === 'xmlhttprequest' || (($_GET['format'] ?? '') === 'json');
}

function has_bearer_token(): bool {
    $authHeader = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '';
    return str_starts_with(trim($authHeader), 'Bearer ');
}

/** Gatekeeper for every protected page. Enforced strictly on backend for every request. */
function require_role(string $role, bool $allowPasswordChange = false): array {
    global $CONFIG;

    // 1. Check active session slots matching $role
    if (!empty($_SESSION['auth']) && is_array($_SESSION['auth'])) {
        foreach ($_SESSION['auth'] as $slot => $sess) {
            if (empty($sess['uid'])) continue;
            $u = current_user($role);
            if ($u && role_satisfies($u['role'], $role)) {
                // Phase 1.3: Apply 20-minute idle timeout ONLY to staff web portals (not student portal, not Bearer tokens)
                if (is_staff_role($u['role']) && !has_bearer_token()) {
                    $idleLogoutMin = (int)setting('IDLE_LOGOUT_MINUTES', $CONFIG['idle_logout_minutes'] ?? 20);
                    $idleSeconds = max(60, 60 * $idleLogoutMin);
                    $lastActive = (int)($sess['last'] ?? $_SESSION['staff_last_active'] ?? 0);
                    if ($lastActive > 0 && (time() - $lastActive) >= $idleSeconds) {
                        logout_now(null);
                        if (session_status() === PHP_SESSION_NONE) {
                            session_start();
                        }
                        if (is_json_request()) {
                            http_response_code(401);
                            header('Content-Type: application/json; charset=utf-8');
                            echo json_encode(['ok' => false, 'error' => 'Logged out due to inactivity']);
                            exit;
                        }
                        redirect('index.php?logged_out=idle');
                    }
                }

                // Inactivity refresh: real requests and POST /ping.php ONLY.
                // Background polling (e.g. X-Background-Poll: 1) must NOT refresh idle timer.
                $isBackgroundPoll = !empty($_SERVER['HTTP_X_BACKGROUND_POLL']);
                if (!$isBackgroundPoll) {
                    $_SESSION['auth'][$slot]['last'] = time();
                    $_SESSION['staff_last_active'] = time();
                }

                if ((int)$u['must_change_password'] && !empty($_SESSION['pw_set'][(int)$u['id']])) {
                    // Password was already set in this sign-in (another server copy may still hold the old flag): don't ask again
                    try { q('UPDATE users SET must_change_password = 0 WHERE id = ?', [(int)$u['id']]); } catch (Throwable) {}
                    $u['must_change_password'] = 0;
                }
                if ((int)$u['must_change_password'] && !$allowPasswordChange && !is_json_request()) {
                    redirect('account/password.php?portal=' . $u['role']);
                }
                if (function_exists('enforce_page_permission')) {
                    $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 1);
                    enforce_page_permission($u, (string)($bt[0]['file'] ?? ''));
                }
                return $u;
            }
        }
    }

    // 2. User is NOT authenticated for this role. Check if signed in under a DIFFERENT role.
    $otherUser = current_user();
    if ($otherUser) {
        if ($role === 'super_admin') {
            if (is_json_request()) {
                http_response_code(403);
                header('Content-Type: application/json; charset=utf-8');
                echo json_encode(['ok' => false, 'error' => 'Only Super Admin can assign roles']);
                exit;
            }
            http_response_code(403);
            exit('Only Super Admin can assign roles');
        }
        deny_access($role, $otherUser['role']);
    }

    // 3. Unauthenticated visitor (or a browser whose session was replaced by a newer sign-in)
    $replaced = !empty($_SESSION['session_replaced']);
    if (is_json_request()) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($replaced
            ? ['ok' => false, 'error' => 'Your account was signed in on another device.', 'reason' => 'replaced']
            : ['ok' => false, 'error' => 'Logged out due to inactivity', 'reason' => 'idle']);
        exit;
    }
    if ($replaced) {
        unset($_SESSION['session_replaced']);
        redirect('index.php?logged_out=replaced');
    }
    redirect(login_url($role));
}

/** Signed in, but unauthorized: show access-denied page without terminating legitimate session. */
function deny_access(string $targetPortal, string $currentRole): never {
    if (is_json_request()) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        $msg = $targetPortal === 'super_admin' ? 'Only Super Admin can assign roles' : 'Access denied.';
        echo json_encode(['ok' => false, 'error' => $msg]);
        exit;
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    $currentHome = url(PORTALS[$currentRole]['home'] ?? 'index.php');
    $targetLogin = url('index.php?switch=1');
    $roleName = role_label($currentRole);
    $targetName = role_label($targetPortal);
    $cookieTheme = $_COOKIE['ptp_theme'] ?? '';
    $htmlThemeAttr = in_array($cookieTheme, ['light', 'dark'], true) ? ' data-theme="' . h($cookieTheme) . '"' : '';
    $bootScript = "<script>(function(){try{var t=localStorage.getItem('ptp_theme');if(t!=='light'&&t!=='dark'){t=(window.matchMedia&&window.matchMedia('(prefers-color-scheme: dark)').matches)?'dark':'light';}document.documentElement.setAttribute('data-theme',t);}catch(e){}})();</script>";

    echo '<!doctype html><html lang="en"' . $htmlThemeAttr . '><head><meta charset="utf-8">'
       . '<meta name="viewport" content="width=device-width, initial-scale=1">'
       . '<title>Access Denied · ' . h($targetName) . ' Portal</title>'
       . $bootScript
       . '<link rel="stylesheet" href="' . h(asset_url('assets/style.css')) . '">'
       . '<script src="' . h(asset_url('assets/app.js')) . '" defer></script>'
       . '</head><body><div class="wrap"><main><div class="narrow" style="margin-top:4rem">'
       . '<section class="panel"><h1 style="color:var(--bad);margin-bottom:0.5rem">Access Denied</h1>'
       . '<p>You are currently signed in as a <b>' . h($roleName) . '</b>. Your account does not have permission to access the ' . h($targetName) . ' portal.</p>'
       . '<div style="margin-top:1.5rem;display:flex;gap:1rem;flex-wrap:wrap">'
       . '<a class="btn primary" href="' . h($targetLogin) . '">Sign in to ' . h($targetName) . ' Portal</a>'
       . '<a class="btn" href="' . h($currentHome) . '">Return to your ' . h($roleName) . ' dashboard</a>'
       . '</div></section></div></main></div></body></html>';
    exit;
}

/** For pages any signed-in role may use (change password). */
function require_any(): array {
    $u = current_user();
    if (!$u) {
        redirect('index.php');
    }
    foreach (array_keys($_SESSION['auth'] ?? []) as $slot) {
        $_SESSION['auth'][$slot]['last'] = time();
    }
    return $u;
}

/**
 * Phase 1.2 Backend Service: Assign or change a user's role.
 * Strictly requires super_admin and enforces at most ONE super_admin and ONE admin.
 */
function assign_user_role(array $actor, int $targetUserId, string $newRole): array {
    if (($actor['role'] ?? '') !== 'super_admin') {
        return ['ok' => false, 'code' => 403, 'error' => 'Only Super Admin can assign roles'];
    }
    if (!in_array($newRole, VALID_STAFF_ROLES, true)) {
        return ['ok' => false, 'code' => 400, 'error' => 'Invalid role selected.'];
    }

    $target = q('SELECT id, name, username, role, active FROM users WHERE id = ?', [$targetUserId])->fetch();
    if (!$target) {
        return ['ok' => false, 'code' => 404, 'error' => 'User not found.'];
    }
    if ($target['role'] === 'student') {
        return ['ok' => false, 'code' => 400, 'error' => 'Student accounts cannot be elevated to staff or admin roles.'];
    }
    if ((int)$target['id'] === (int)$actor['id']) {
        return ['ok' => false, 'code' => 400, 'error' => 'Super Admin cannot change their own role.'];
    }
    if ($target['role'] === 'super_admin') {
        return ['ok' => false, 'code' => 400, 'error' => 'Super Admin role cannot be changed or demoted.'];
    }

    if ($newRole === 'admin') {
        $existingAdminCount = (int)q("SELECT COUNT(*) FROM users WHERE role = 'admin' AND id != ?", [$targetUserId])->fetchColumn();
        if ($existingAdminCount >= 1) {
            return ['ok' => false, 'code' => 400, 'error' => 'Only one Admin is allowed'];
        }
    }
    if ($newRole === 'super_admin') {
        $existingSuperCount = (int)q("SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND COALESCE(hidden, 0) = 0 AND id != ?", [$targetUserId])->fetchColumn();
        if ($existingSuperCount >= 1) {
            return ['ok' => false, 'code' => 400, 'error' => 'Only one Super Admin is allowed'];
        }
    }

    $oldRole = $target['role'];
    if ($oldRole === $newRole) {
        return ['ok' => true, 'code' => 200, 'message' => "Role for {$target['name']} is already " . role_label($newRole) . '.'];
    }

    try {
        q('UPDATE users SET role = ? WHERE id = ?', [$newRole, $targetUserId]);
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'Only one Admin is allowed')) {
            return ['ok' => false, 'code' => 400, 'error' => 'Only one Admin is allowed'];
        }
        if (str_contains($e->getMessage(), 'Only one Super Admin is allowed')) {
            return ['ok' => false, 'code' => 400, 'error' => 'Only one Super Admin is allowed'];
        }
        throw $e;
    }

    log_action("Changed role of {$target['username']} from {$oldRole} to {$newRole}");
    log_activity('user', $targetUserId, 'role_changed', ['role' => $oldRole], ['role' => $newRole], (int)$actor['id']);

    return [
        'ok'      => true,
        'code'    => 200,
        'message' => "Updated {$target['name']} ({$target['username']}) role from " . role_label($oldRole) . ' to ' . role_label($newRole) . '.',
    ];
}

/**
 * Phase 1.2 Backend Service: Create a new staff user with role & admin limit enforcement.
 */
function create_staff_user(array $actor, string $name, string $username, string $role, string $department = 'backend', ?string $password = null): array {
    if (($actor['role'] ?? '') !== 'super_admin') {
        return ['ok' => false, 'code' => 403, 'error' => 'Only Super Admin can assign roles'];
    }

    $name = trim(mb_substr($name, 0, 150));
    $username = strtolower(trim($username));
    if ($name === '' || !preg_match('/^[a-z0-9._-]{3,40}$/', $username)) {
        return ['ok' => false, 'code' => 400, 'error' => 'Enter a name and a username of 3 to 40 letters, numbers, dots or dashes.'];
    }
    if (!in_array($role, VALID_STAFF_ROLES, true)) {
        return ['ok' => false, 'code' => 400, 'error' => 'Invalid role selected.'];
    }
    if (q('SELECT 1 FROM users WHERE LOWER(username) = ?', [$username])->fetchColumn()) {
        return ['ok' => false, 'code' => 400, 'error' => 'That username is already taken.'];
    }

    if ($role === 'admin') {
        $existingAdminCount = (int)q("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn();
        if ($existingAdminCount >= 1) {
            return ['ok' => false, 'code' => 400, 'error' => 'Only one Admin is allowed'];
        }
    }
    if ($role === 'super_admin') {
        $existingSuperCount = (int)q("SELECT COUNT(*) FROM users WHERE role = 'super_admin' AND COALESCE(hidden, 0) = 0")->fetchColumn();
        if ($existingSuperCount >= 1) {
            return ['ok' => false, 'code' => 400, 'error' => 'Only one Super Admin is allowed'];
        }
    }

    $pw = ($password !== null && $password !== '') ? $password : random_password(12);
    $dept = in_array($department, ['frontend', 'backend', 'counselor'], true) ? $department : 'backend';

    try {
        q('INSERT INTO users (name, username, password_hash, role, active, must_change_password, created_at, department) VALUES (?,?,?,?,1,1,?,?)', [
            $name,
            $username,
            password_hash($pw, PASSWORD_DEFAULT),
            $role,
            now(),
            $dept,
        ]);
        $newId = (int)db()->lastInsertId();
    } catch (PDOException $e) {
        if (str_contains($e->getMessage(), 'Only one Admin is allowed')) {
            return ['ok' => false, 'code' => 400, 'error' => 'Only one Admin is allowed'];
        }
        if (str_contains($e->getMessage(), 'Only one Super Admin is allowed')) {
            return ['ok' => false, 'code' => 400, 'error' => 'Only one Super Admin is allowed'];
        }
        throw $e;
    }

    log_action("Added {$role} {$username}");
    log_activity('user', $newId, 'created', null, ['name' => $name, 'username' => $username, 'role' => $role, 'department' => $dept], (int)$actor['id']);

    return [
        'ok'          => true,
        'code'        => 201,
        'user_id'     => $newId,
        'credentials' => [$name, $username, $pw, $role],
        'message'     => "Created {$name} ({$username}) as " . role_label($role) . '.',
    ];
}

/**
 * Phase 1.2 Backend Service: Activate / Deactivate a staff or admin user.
 * Only super_admin can deactivate admins.
 */
function toggle_staff_active(array $actor, int $targetUserId): array {
    if (!is_admin_role($actor['role'] ?? '')) {
        return ['ok' => false, 'code' => 403, 'error' => 'Access denied.'];
    }
    $target = q("SELECT * FROM users WHERE id = ? AND role != 'student'", [$targetUserId])->fetch();
    if (!$target) {
        return ['ok' => false, 'code' => 404, 'error' => 'User not found.'];
    }
    if ((int)$target['id'] === (int)$actor['id']) {
        return ['ok' => false, 'code' => 400, 'error' => 'You cannot disable your own account.'];
    }
    if (is_admin_role($target['role']) && ($actor['role'] ?? '') !== 'super_admin') {
        return ['ok' => false, 'code' => 403, 'error' => 'Only Super Admin can assign roles'];
    }
    if ($target['role'] === 'super_admin' && (int)$target['active'] === 1) {
        return ['ok' => false, 'code' => 400, 'error' => 'Super Admin account cannot be disabled.'];
    }

    $newActive = 1 - (int)$target['active'];
    q('UPDATE users SET active = ? WHERE id = ?', [$newActive, $targetUserId]);
    log_action(($newActive ? 'Enabled ' : 'Disabled ') . $target['username']);
    log_activity('user', $targetUserId, 'status_changed', ['active' => (int)$target['active']], ['active' => $newActive], (int)$actor['id']);

    return [
        'ok'      => true,
        'code'    => 200,
        'active'  => $newActive,
        'message' => $newActive ? 'Account enabled.' : 'Account disabled. They are signed out on their next click.',
    ];
}

/**
 * Countries a PMS Lead manages (set by the Super Admin in Team). null = no countries set, so the lead
 * sees every country (the old behaviour). Other roles always get null here.
 */
function pms_lead_countries(array $u): ?array {
    if (($u['role'] ?? '') !== 'pms_lead') return null;
    try { $raw = q('SELECT countries FROM users WHERE id = ?', [(int)($u['id'] ?? 0)])->fetchColumn(); } catch (Throwable) { return null; }
    $j = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
    $list = is_array($j) ? array_values(array_filter(array_map(fn($c) => trim((string)$c), $j))) : [];
    return $list ?: null;
}

/** SQL scope for staff: super_admin/admin see all; a PMS Lead sees the countries given to them (all if none);
 *  processing_staff/officer sees assigned, counselor sees assigned. */
function scope_sql(array $u, string $alias = 's'): array {
    $pfx = $alias !== '' ? "$alias." : '';
    if ($u['role'] === 'pms_lead' && ($lc = pms_lead_countries($u)) !== null) {
        $ph = implode(',', array_fill(0, count($lc), '?'));
        return ["(LOWER(TRIM(COALESCE({$pfx}country, ''))) IN ($ph) OR {$pfx}officer_id = ? OR {$pfx}frontend_officer_id = ?)",
                array_merge(array_map('strtolower', $lc), [(int)$u['id'], (int)$u['id']])];
    }
    if (in_array($u['role'], ['super_admin', 'admin', 'pms_lead'], true)) {
        return ['1=1', []];
    }
    if (in_array($u['role'], ['officer', 'processing_staff'], true)) {
        return ["({$pfx}officer_id = ? OR {$pfx}frontend_officer_id = ?)", [(int)$u['id'], (int)$u['id']]];
    }
    if ($u['role'] === 'counselor') {
        return ["({$pfx}assigned_counselor_id = ? OR LOWER(TRIM({$pfx}counselor)) = LOWER(TRIM(?)))", [(int)$u['id'], $u['name']]];
    }
    return ['1=0', []];
}

/** Load one student the current user may see, or stop with 404/403. */
function find_student(array $u, int $id): array {
    if ($u['role'] === 'student') {
        if ((int)($u['student_id'] ?? 0) !== $id) {
            http_response_code(403);
            exit('Access denied: You may only view your own student record.');
        }
        $r = q("SELECT s.*, o.name AS officer_name FROM students s LEFT JOIN users o ON o.id = s.officer_id WHERE s.id = ?", [$id])->fetch();
        if (!$r) { http_response_code(404); exit('Student not found.'); }
        return $r;
    }
    [$w, $p] = scope_sql($u);
    $r = q("SELECT s.*, o.name AS officer_name FROM students s LEFT JOIN users o ON o.id = s.officer_id WHERE s.id = ? AND $w", array_merge([$id], $p))->fetch();
    if (!$r) { http_response_code(404); exit('Student not found.'); }
    return $r;
}

// ---------- View-only accounts ----------
/** Is this user a view-only account (users.read_only = 1)? */
function user_is_read_only(?array $u): bool {
    if (!$u || empty($u['id'])) return false;
    static $cache = [];
    $id = (int)$u['id'];
    if (!array_key_exists($id, $cache)) {
        try { $cache[$id] = (int)q('SELECT COALESCE(read_only, 0) FROM users WHERE id = ?', [$id])->fetchColumn() === 1; }
        catch (Throwable) { $cache[$id] = false; }          // column not there yet (before migration 025)
    }
    return $cache[$id];
}

/**
 * Runs on every request (end of bootstrap). A view-only account may open every page it can see, but any request that
 * would change something — a form POST, an upload, a delete link, a chat with the assistant — is refused before the
 * page runs. Signing in / out, the keep-alive ping and setting its own password stay allowed.
 */
function readonly_gate(): void {
    if (PHP_SAPI === 'cli' || empty($_SESSION['auth']) || !is_array($_SESSION['auth'])) return;
    $script = '/' . ltrim(str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? '')), '/');
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $allowed = ['/index.php', '/logout.php', '/ping.php', '/account/password.php', '/forgot_password.php', '/reset_password.php', '/api/login.php'];
    if (in_array($script, $allowed, true) || str_ends_with($script, '/login.php')) return;
    // endpoints that change things even on GET
    $alwaysWrite = ['/upload_document.php', '/assistant_api.php'];
    if (in_array($method, ['GET', 'HEAD', 'OPTIONS'], true) && !in_array($script, $alwaysWrite, true)) return;
    if ($script === '/assistant_api.php' && (string)($_POST['action'] ?? '') === 'history') return;   // reading the chat list

    $readOnly = false;
    foreach ($_SESSION['auth'] as $sess) {
        if (!empty($sess['uid']) && user_is_read_only(['id' => (int)$sess['uid']])) { $readOnly = true; break; }
    }
    if (!$readOnly) return;

    $msg = 'This is a view-only account — nothing can be changed.';
    $wantsJson = is_json_request() || str_starts_with($script, '/api/') || in_array($script, ['/assistant_api.php', '/remarks_api.php', '/upload_document.php'], true);
    if ($wantsJson) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        exit(json_encode(['ok' => false, 'error' => $msg, 'reply' => $msg]));
    }
    flash($msg, 'warn');
    $back = (string)($_SERVER['HTTP_REFERER'] ?? '');
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if ($back === '' || $host === '' || (string)parse_url($back, PHP_URL_HOST) !== preg_replace('/:\d+$/', '', $host)) {
        redirect('index.php');
    }
    header('Location: ' . $back, true, 303);
    exit;
}
