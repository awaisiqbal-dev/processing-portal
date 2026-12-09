<?php
declare(strict_types=1);

/**
 * Admissions Reader — the university requirements catalogue with a reader that keeps it up to date by itself.
 * Brought into the portal from the stand-alone "University Requirement Reader" (ReaderSH).
 *
 *  - Access is per country: Admin / Super Admin see every country; anyone else only the countries they were
 *    given in Team → person → Admissions Reader ("view" or "view + edit").
 *  - The reader opens each programme's apply / admissions page, checks the link works, reads the admission
 *    criteria (status, opening date, deadline, fee, CGPA, English) and saves what changed. Every change goes into
 *    the history — what it was, what it became, where it was read — and can be undone.
 *  - Programmes without a link, or whose link stopped working, get their page found automatically
 *    (AI, then a web search limited to the university's own website).
 *  - Reading is polite so sites don't block it: real-browser headers, a few seconds between pages of the same
 *    site, one visit per page per run, and a growing pause when a site says "too many requests".
 *  - A backup workbook of all universities, programmes and links is made every month.
 *  - Pages are read with safety checks (public web addresses only, size and time limits).
 */

const UR_CRITERIA = ['status' => 'Admission status', 'application_opening_date' => 'Applications open', 'deadline' => 'Deadline',
                     'apply_fee' => 'Application fee', 'cgpa_required' => 'CGPA required', 'english_required' => 'English requirement'];
const UR_EDIT_FIELDS = ['name', 'degree_level', 'field', 'language', 'application_opening_date', 'deadline', 'apply_link', 'portal_name',
                        'apply_fee', 'cgpa_required', 'status', 'english_required', 'requirements_text', 'notes'];
const UR_BATCH = 8;            // programmes read per background step
const UR_FETCH_TIMEOUT = 25;   // seconds per page (some university sites are slow from abroad)
const UR_MAX_BYTES = 2500000;  // stop reading a page after ~2.5 MB

// ---------------------------------------------------------------- access
function reader_is_admin(array $u): bool { return in_array($u['role'] ?? '', ['super_admin', 'admin'], true); }

/** code => name of the countries in the reader. */
function reader_countries(bool $activeOnly = true): array {
    try {
        $rows = q('SELECT code, name FROM ur_countries' . ($activeOnly ? ' WHERE active = 1' : '') . ' ORDER BY name')->fetchAll();
    } catch (Throwable) { return []; }
    return array_column($rows, 'name', 'code');
}

/** ['view' => [codes], 'manage' => [codes]] for this person. */
function reader_access(array $u): array {
    static $cache = [];
    $id = (int)($u['id'] ?? 0);
    if (isset($cache[$id])) return $cache[$id];
    if (reader_is_admin($u)) { $all = array_keys(reader_countries(false)); return $cache[$id] = ['view' => $all, 'manage' => $all]; }
    $view = []; $manage = [];
    try {
        foreach (q('SELECT country_code, can_manage FROM ur_access WHERE user_id = ?', [$id])->fetchAll() as $r) {
            $view[] = $r['country_code'];
            if ((int)$r['can_manage'] === 1) $manage[] = $r['country_code'];
        }
    } catch (Throwable) {}
    return $cache[$id] = ['view' => $view, 'manage' => $manage];
}
function reader_has_access(array $u): bool { return ($u['role'] ?? '') !== 'student' && reader_access($u)['view'] !== []; }
function reader_can_view(array $u, string $code): bool { return in_array($code, reader_access($u)['view'], true); }
function reader_can_manage(array $u, string $code): bool { return in_array($code, reader_access($u)['manage'], true); }
function reader_can_manage_any(array $u): bool { return reader_access($u)['manage'] !== []; }

/** SQL piece limiting a query to the countries this person may see. */
function reader_scope(array $u, string $col = 'country_code', string $level = 'view'): array {
    $codes = reader_access($u)[$level];
    if (!$codes) return ['0 = 1', []];
    return [$col . ' IN (' . implode(',', array_fill(0, count($codes), '?')) . ')', $codes];
}

/** Admin / Super Admin set who may use which country. $countries: code => 'view' | 'manage'. */
function reader_set_access(array $actor, int $userId, array $countries): array {
    if (!reader_is_admin($actor)) return ['ok' => false, 'error' => 'Only the Admin or Super Admin can give Admissions Reader access.'];
    $t = q("SELECT id, name, role FROM users WHERE id = ? AND role NOT IN ('student', 'super_admin', 'admin')", [$userId])->fetch();
    if (!$t) return ['ok' => false, 'error' => 'Admin and Super Admin already see every country.'];
    $valid = reader_countries(false);
    $before = q('SELECT country_code, can_manage FROM ur_access WHERE user_id = ?', [$userId])->fetchAll();
    q('DELETE FROM ur_access WHERE user_id = ?', [$userId]);
    $desc = [];
    foreach ($countries as $code => $level) {
        if (!isset($valid[$code]) || !in_array($level, ['view', 'manage'], true)) continue;
        q('INSERT INTO ur_access (user_id, country_code, can_manage, granted_by, created_at) VALUES (?,?,?,?,?)', [$userId, $code, $level === 'manage' ? 1 : 0, (int)$actor['id'], now()]);
        $desc[] = $valid[$code] . ($level === 'manage' ? ' (edit)' : '');
    }
    $was = array_map(fn($r) => $valid[$r['country_code']] ?? $r['country_code'], $before);
    if (function_exists('staff_log')) staff_log($userId, 'access', null, 'Admissions Reader: ' . ($desc ? implode(', ', $desc) : 'no access'), 0, null, (int)$actor['id']);
    return ['ok' => true, 'message' => $desc ? $t['name'] . ' can use the Admissions Reader for: ' . implode(', ', $desc) . '.' : 'Admissions Reader access removed for ' . $t['name'] . '.'];
}

// ---------------------------------------------------------------- reading web pages safely and politely
/** Only public http(s) addresses: no localhost, private, link-local or reserved networks. Returns [host, port, ip] or null. */
function reader_safe_target(string $url): ?array {
    $p = parse_url($url);
    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return null;
    $host = strtolower(trim($p['host'], '[]'));
    $port = (int)($p['port'] ?? (strtolower($p['scheme']) === 'https' ? 443 : 80));
    $local = getenv('READER_ALLOW_LOCAL') === '1';          // local testing only — never set this on the live server
    if (!in_array($port, [80, 443, 8080, 8443], true) && !$local) return null;
    $ips = filter_var($host, FILTER_VALIDATE_IP) ? [$host] : (gethostbynamel($host) ?: []);
    if (!$ips) return null;
    foreach ($ips as $ip) if (!$local && !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return null;
    return [$host, $port, $ips[0]];
}
function reader_host(string $url): string { return preg_replace('/^www\./', '', strtolower((string)parse_url($url, PHP_URL_HOST))); }

/** Real-browser header sets. One site always gets the same "browser"; a second try uses another one. */
function reader_browser(string $host, int $try = 0): array {
    $profiles = [
        ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
         ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8', 'Accept-Language: en-US,en;q=0.9',
          'sec-ch-ua: "Google Chrome";v="131", "Chromium";v="131", "Not_A Brand";v="24"', 'sec-ch-ua-mobile: ?0', 'sec-ch-ua-platform: "Windows"',
          'Sec-Fetch-Dest: document', 'Sec-Fetch-Mode: navigate', 'Sec-Fetch-Site: none', 'Sec-Fetch-User: ?1', 'Upgrade-Insecure-Requests: 1']],
        ['Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:133.0) Gecko/20100101 Firefox/133.0',
         ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language: en-US,en;q=0.5',
          'Sec-Fetch-Dest: document', 'Sec-Fetch-Mode: navigate', 'Sec-Fetch-Site: none', 'Sec-Fetch-User: ?1', 'Upgrade-Insecure-Requests: 1']],
        ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15',
         ['Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8', 'Accept-Language: en-GB,en;q=0.9',
          'Sec-Fetch-Dest: document', 'Sec-Fetch-Mode: navigate', 'Sec-Fetch-Site: none']],
    ];
    return $profiles[(crc32($host) + $try) % count($profiles)];
}

/**
 * Politeness per website: at most one page every few seconds from the same site, and a pause (growing each time)
 * when the site answers "too many requests" or shows a robot check. Returns seconds to wait (0 = go now).
 */
function reader_host_wait(string $host): float {
    $h = q('SELECT next_ok_at, blocked_until FROM ur_hosts WHERE host = ?', [$host])->fetch();
    if (!$h) return 0.0;
    return max(0.0, (float)$h['next_ok_at'] - microtime(true), (float)$h['blocked_until'] - microtime(true));
}
function reader_host_done(string $host, ?int $status, bool $blocked, ?int $retryAfter = null): void {
    $now = microtime(true);
    $h = q('SELECT strikes FROM ur_hosts WHERE host = ?', [$host])->fetch();
    $strikes = $blocked ? (int)($h['strikes'] ?? 0) + 1 : 0;
    $gap = getenv('READER_ALLOW_LOCAL') === '1' ? 0.2 : mt_rand(4000, 9000) / 1000;            // 4–9 s between pages of one site
    $until = $blocked ? $now + min(6 * 3600, max((int)$retryAfter, 600 * (2 ** min($strikes - 1, 5)))) : 0;  // 10 min, 20, 40 … up to 6 h
    q('INSERT INTO ur_hosts (host, next_ok_at, blocked_until, strikes, last_status, updated_at) VALUES (?,?,?,?,?,?)
       ON CONFLICT(host) DO UPDATE SET next_ok_at = excluded.next_ok_at, blocked_until = excluded.blocked_until, strikes = excluded.strikes, last_status = excluded.last_status, updated_at = excluded.updated_at',
      [$host, $now + $gap, $until, $strikes, $status, now()]);
}

/** Does this answer look like "slow down" or a robot check rather than a missing page? */
function reader_is_block(int $code, string $body): bool {
    if (in_array($code, [429, 503], true)) return true;
    if (in_array($code, [401, 403, 202], true) && preg_match('/cf-chl|challenge-platform|just a moment|attention required|captcha|are you a robot|verify you are human|access denied|request blocked|ddos protection|incapsula|perimeterx|akamai/i', substr($body, 0, 60000))) return true;
    return false;
}

/**
 * Fetch a page like a normal browser, politely. Returns
 *  ['status'=>int|null, 'alive'=>bool, 'blocked'=>bool, 'wait'=>seconds, 'html'=>string, 'url'=>final url, 'error'=>string]
 * 'wait' > 0 means the site asked us to slow down (or it is still resting) — try again later; the link is NOT broken.
 */
function reader_fetch(string $url, array $opt = []): array {
    $url = trim($url);
    $maxWait = (float)($opt['max_wait'] ?? 12);
    $referer = (string)($opt['referer'] ?? '');
    $post = $opt['post'] ?? null;
    $share = curl_share_init();
    curl_share_setopt($share, CURLSHOPT_SHARE, CURL_LOCK_DATA_COOKIE);   // cookies kept across redirects, like a browser
    $try = 0; $insecure = false; $retried = false;
    for ($hop = 0; $hop < 6; $hop++) {
        $t = reader_safe_target($url);
        if (!$t) return ['status' => null, 'alive' => false, 'blocked' => false, 'wait' => 0, 'html' => '', 'url' => $url, 'error' => 'not a public web address'];
        [$host, $port, $ip] = $t;
        $site = preg_replace('/^www\./', '', $host);
        $w = reader_host_wait($site);
        if ($w > 0) {
            if ($w > $maxWait) return ['status' => null, 'alive' => false, 'blocked' => true, 'wait' => $w, 'html' => '', 'url' => $url, 'error' => 'site is resting'];
            usleep((int)($w * 1e6));
        }
        [$ua, $headers] = reader_browser($site, $try);
        if ($referer !== '') { $headers[] = 'Referer: ' . $referer; $headers = array_map(fn($x) => $x === 'Sec-Fetch-Site: none' ? 'Sec-Fetch-Site: same-origin' : $x, $headers); }
        $buf = ''; $respHeaders = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => false, CURLOPT_FOLLOWLOCATION => false, CURLOPT_HEADER => false,
            CURLOPT_TIMEOUT => UR_FETCH_TIMEOUT, CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $ip],           // connect only to the address that was checked
            CURLOPT_ENCODING => '', CURLOPT_USERAGENT => $ua, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_SHARE => $share, CURLOPT_COOKIEFILE => '',
            CURLOPT_SSL_VERIFYPEER => !$insecure, CURLOPT_SSL_VERIFYHOST => $insecure ? 0 : 2,
            CURLOPT_HEADERFUNCTION => function ($c, $line) use (&$respHeaders) { if (str_contains($line, ':')) { [$k, $v] = explode(':', $line, 2); $respHeaders[strtolower(trim($k))] = trim($v); } return strlen($line); },
            CURLOPT_WRITEFUNCTION => function ($c, $chunk) use (&$buf) { $buf .= $chunk; return strlen($buf) > UR_MAX_BYTES ? 0 : strlen($chunk); },
        ]);
        if (defined('CURL_HTTP_VERSION_2TLS')) curl_setopt($ch, CURLOPT_HTTP_VERSION, CURL_HTTP_VERSION_2TLS);
        if ($post !== null) { curl_setopt($ch, CURLOPT_POST, true); curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($post) ? http_build_query($post) : (string)$post); }
        curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $next = (string)curl_getinfo($ch, CURLINFO_REDIRECT_URL);
        $errno = curl_errno($ch);
        $err = $errno && strlen($buf) <= UR_MAX_BYTES ? curl_error($ch) : '';
        curl_close($ch);
        if ($code === 0 && in_array($errno, [35, 51, 58, 60], true) && !$insecure) { $insecure = true; $hop--; continue; }   // old/odd certificate: read anyway (read-only)
        if ($code >= 300 && $code < 400 && $next !== '') { reader_host_done($site, $code, false); $url = $next; $post = null; continue; }
        if ($code === 0 && !$retried && in_array($errno, [6, 7, 28, 52, 56], true)) { $retried = true; $hop--; usleep(1500000); continue; }   // slow / dropped once: try again
        if ($err !== '' && $code === 0) { reader_host_done($site, null, false); return ['status' => null, 'alive' => false, 'blocked' => false, 'wait' => 0, 'html' => '', 'url' => $url, 'error' => $err]; }
        if (reader_is_block($code, $buf) || $code === 403) {
            if ($try === 0 && $code === 403) { $try = 1; reader_host_done($site, $code, false); $hop--; continue; }   // one more try looking like another browser
            if (reader_is_block($code, $buf) || $code === 403) {
                $ra = isset($respHeaders['retry-after']) && ctype_digit($respHeaders['retry-after']) ? (int)$respHeaders['retry-after'] : null;
                reader_host_done($site, $code, true, $ra);
                return ['status' => $code, 'alive' => false, 'blocked' => true, 'wait' => reader_host_wait($site), 'html' => '', 'url' => $url, 'error' => 'the site asked us to slow down (HTTP ' . $code . ')'];
            }
        }
        reader_host_done($site, $code, false);
        $alive = $code >= 200 && $code < 400;
        return ['status' => $code ?: null, 'alive' => $alive, 'blocked' => false, 'wait' => 0, 'html' => $alive ? $buf : '', 'url' => $url, 'error' => $alive ? '' : 'HTTP ' . $code];
    }
    return ['status' => null, 'alive' => false, 'blocked' => false, 'wait' => 0, 'html' => '', 'url' => $url, 'error' => 'too many redirects'];
}

function reader_text(string $html): string {
    $html = preg_replace('#<(script|style|noscript|svg)\b[^>]*>.*?</\1>#is', ' ', $html) ?? '';
    $text = html_entity_decode(strip_tags(preg_replace('#<(br|/p|/div|/li|/h\d|/tr)\b[^>]*>#i', "\n", $html) ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/[A-Za-z0-9]{24,}/', ' ', $text) ?? '';
    return trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', preg_replace('/\s*\n\s*/', "\n", $text) ?? '') ?? '');
}
function reader_title(string $html): string {
    return preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m) ? mb_substr(trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($m[1]), ENT_QUOTES, 'UTF-8'))), 0, 200) : '';
}
/** A few same-site links that look like admissions / requirements / fees pages. */
function reader_sublinks(string $html, string $base, int $limit = 4): array {
    $out = [];
    $bh = reader_host($base);
    if (!preg_match_all('#<a\b[^>]*href=["\']([^"\'\#]+)["\'][^>]*>(.*?)</a>#is', $html, $m, PREG_SET_ORDER)) return [];
    foreach ($m as [, $href, $label]) {
        $hint = '/admission|entry\s*requirement|requirement|how\s*to\s*apply|apply|tuition|fees?|deadline|eligibilit|english/i';
        if (!preg_match($hint, $href) && !preg_match($hint, strip_tags($label))) continue;
        $full = reader_abs_url(html_entity_decode(trim($href), ENT_QUOTES, 'UTF-8'), $base);
        if (!$full || reader_host($full) !== $bh || rtrim($full, '/') === rtrim($base, '/') || in_array($full, $out, true)) continue;
        $out[] = $full;
        if (count($out) >= $limit) break;
    }
    return $out;
}
function reader_abs_url(string $href, string $base): ?string {
    if (preg_match('#^https?://#i', $href)) return $href;
    if (str_starts_with($href, '//')) return (parse_url($base, PHP_URL_SCHEME) ?: 'https') . ':' . $href;
    if (preg_match('#^[a-z]+:#i', $href)) return null;          // mailto:, javascript: …
    $p = parse_url($base);
    if (!$p || empty($p['host'])) return null;
    $root = ($p['scheme'] ?? 'https') . '://' . $p['host'] . (isset($p['port']) ? ':' . $p['port'] : '');
    if (str_starts_with($href, '/')) return $root . $href;
    $dir = preg_replace('#/[^/]*$#', '/', $p['path'] ?? '/');
    return $root . $dir . $href;
}

// ---------------------------------------------------------------- reading the criteria
/** Pattern-based reader (works without any AI key). Same rules as the original reader. */
function reader_extract_regex(string $t): array {
    $out = array_fill_keys(array_keys(UR_CRITERIA), null);
    if ($t === '') return $out;
    if (preg_match('/(applications?\s+(?:are\s+)?closed|admissions?\s+closed|registration\s+closed|no\s+longer\s+accepting|applications?\s+have\s+closed|intake\s+closed)/i', $t)) $out['status'] = 'CLOSE';
    elseif (preg_match('/(applications?\s+(?:are\s+)?(?:now\s+)?open|admissions?\s+(?:are\s+)?open|intake\s+open|enrol(?:l)?ment\s+open|now\s+open|apply\s+now|open\s+for\s+applications?)/i', $t)) $out['status'] = 'OPEN';
    $eng = [];
    foreach (['IELTS' => '/ielts\D{0,45}?(\d(?:\.\d)?)/i', 'TOEFL' => '/toefl\D{0,45}?(\d{2,3})/i', 'Duolingo' => '/duolingo\D{0,45}?(\d{2,3})/i',
              'PTE' => '/\bpte\b\D{0,45}?(\d{2,3})/i', 'Cambridge' => '/(?:cambridge|c1\s+advanced|cae|cpe)\D{0,45}?(\d{2,3})/i'] as $name => $rx) {
        if (preg_match($rx, $t, $m)) $eng[] = $name . ' ' . $m[1];
    }
    if (!$eng && preg_match('/english\s+(?:language\s+)?(?:proficiency|requirement|test|certificate)/i', $t)) $eng[] = 'English proficiency required';
    if ($eng) $out['english_required'] = implode(', ', $eng);
    if (preg_match('/(?:minimum\s+)?(?:c?gpa|grade\s+point\s+average)\D{0,25}?(\d(?:\.\d{1,2})?)/i', $t, $m)) $out['cgpa_required'] = $m[1];
    elseif (preg_match('/(?:minimum|at\s+least|above|overall)\D{0,25}?(\d{2,3})\s?%/i', $t, $m)) $out['cgpa_required'] = $m[1] . '%';
    $cur = '(?:€|£|\$|₹|¥|eur|usd|gbp|chf|czk|sek|pln|aud|cad|inr|rs\.?)';
    if (preg_match('/(?:application|registration|admission|enrol(?:l)?ment)\s+fee\D{0,40}?(' . $cur . '\s?\d[\d.,]*|\d[\d.,]*\s?' . $cur . ')/iu', $t, $m)) $out['apply_fee'] = trim($m[1]);
    elseif (preg_match('/(?:no|free|without|waived|zero)\s+(?:application|registration|admission)\s+fee/i', $t)) $out['apply_fee'] = 'No application fee';
    $months = 'january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|sept|oct|nov|dec';
    $date = '/(?:\d{1,2}(?:st|nd|rd|th)?\s+(?:of\s+)?(?:' . $months . ')\w*\.?(?:\s+\d{4})?|(?:' . $months . ')\w*\.?\s+\d{1,2}(?:st|nd|rd|th)?(?:,?\s+\d{4})?|\d{1,2}[\/.\-]\d{1,2}[\/.\-]\d{2,4})/i';
    foreach (['deadline' => '/(?:application\s+)?(?:deadline|closing\s+date|last\s+date(?:\s+to\s+apply)?|apply\s+by|applications?\s+close|must\s+be\s+(?:submitted|received)\s+by)[^.\n\r]{0,80}/i',
              'application_opening_date' => '/(?:applications?\s+open|application\s+period|opens?\s+on|open\s+from|registration\s+opens?)[^.\n\r]{0,80}/i'] as $k => $rx) {
        if (preg_match_all($rx, $t, $mm)) foreach ($mm[0] as $snip) {
            $snip = trim(preg_replace('/\s+/', ' ', $snip));
            if (preg_match($date, $snip)) { $out[$k] = mb_substr($snip, 0, 140); break; }
        }
    }
    return $out;
}

/** Gemini keys saved for the Reader itself (Reader tab → AI key), one per line. */
function reader_keys(): array {
    $raw = (string)setting('READER_GEMINI_KEYS', '');
    return array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', $raw) ?: []), fn($k) => preg_match('/^[A-Za-z0-9_\-]{20,120}$/', $k))));
}
/** All keys the Reader may use: its own first, then the assistant's (Hivo) keys. */
function reader_all_keys(): array {
    if (!function_exists('assistant_keys')) require_once APP . '/assistant.php';
    $GLOBALS['ASSISTANT_KEYS_FIRST'] = reader_keys();
    $all = assistant_keys();
    $GLOBALS['ASSISTANT_KEYS_FIRST'] = null;
    return $all;
}

/** Ask Gemini (the Reader's keys, then the assistant's, with the free-model ladder) for JSON. Null when no key or no usable answer. */
function reader_ai_json(string $prompt, int $maxTokens = 800): ?array {
    if (!function_exists('assistant_keys')) require_once APP . '/assistant.php';
    $GLOBALS['ASSISTANT_KEYS_FIRST'] = reader_keys();
    try { return reader_ai_json_inner($prompt, $maxTokens); }
    finally { $GLOBALS['ASSISTANT_KEYS_FIRST'] = null; }
}
function reader_ai_json_inner(string $prompt, int $maxTokens): ?array {
    if (!assistant_keys()) return null;
    $body = ['contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]],
             'generationConfig' => assistant_gen_config(['temperature' => 0, 'maxOutputTokens' => $maxTokens, 'responseMimeType' => 'application/json'], 0)];
    [$ok, $res] = gemini_request($body, 20);
    if (!$ok) return null;
    $raw = '';
    foreach ($res['candidates'][0]['content']['parts'] ?? [] as $p) if (isset($p['text']) && empty($p['thought'])) $raw .= $p['text'];
    $raw = trim(preg_replace('/^```[a-z]*|```$/m', '', trim($raw)) ?? '');
    $j = json_decode($raw, true);
    if (!is_array($j) && preg_match('/\{.*\}/s', $raw, $m)) $j = json_decode($m[0], true);
    return is_array($j) ? $j : null;
}

function reader_extract_ai(string $text, string $program, string $university): ?array {
    $j = reader_ai_json("You read a university admissions web page and extract admission criteria for a specific programme. Return ONLY a JSON object with these keys:\n"
        . "  \"status\": \"OPEN\", \"CLOSE\" or \"UNKNOWN\" (are applications currently open?)\n"
        . "  \"application_opening_date\": when applications open (string) or null\n"
        . "  \"deadline\": application deadline for international / non-EU applicants (string) or null\n"
        . "  \"apply_fee\": application fee incl. currency (string) or null\n"
        . "  \"cgpa_required\": minimum CGPA/GPA requirement (string) or null\n"
        . "  \"english_required\": English test requirement e.g. IELTS/TOEFL scores (string) or null\n"
        . "Use null when the page does not clearly state a value. Do not invent values. Today is " . date('j F Y') . ".\n\n"
        . 'Programme: ' . mb_substr($program, 0, 200) . "\nUniversity: " . mb_substr($university, 0, 200) . "\n\nPAGE TEXT:\n" . mb_substr($text, 0, 12000));
    if ($j === null) return null;
    $out = [];
    foreach (array_keys(UR_CRITERIA) as $k) {
        $v = $j[$k] ?? null;
        if (is_array($v)) $v = json_encode($v, JSON_UNESCAPED_UNICODE);
        $v = $v === null ? null : trim((string)$v);
        if ($v !== null && $k !== 'status' && in_array(strtolower($v), ['', 'null', 'none', 'n/a', 'unknown'], true)) $v = null;
        $out[$k] = $v === null ? null : mb_substr($v, 0, 400);
    }
    if ($out['status']) { $s = strtoupper($out['status']); $out['status'] = str_contains($s, 'OPEN') ? 'OPEN' : (str_contains($s, 'CLOS') ? 'CLOSE' : 'UNKNOWN'); }
    return $out;
}
function reader_has_criteria(?array $c): bool {
    if (!$c) return false;
    foreach (UR_CRITERIA as $k => $_) { $v = trim((string)($c[$k] ?? '')); if ($v !== '' && !($k === 'status' && strtoupper($v) === 'UNKNOWN')) return true; }
    return false;
}

// ---------------------------------------------------------------- finding links by itself
/** "unipd.it" from "www.unipd.it" / "apply.unipd.it" (keeps 3 parts for co.uk, ac.at, edu.pl …). */
function reader_root_domain(string $host): string {
    $parts = explode('.', strtolower(preg_replace('/^www\./', '', $host)));
    $n = count($parts);
    if ($n <= 2) return implode('.', $parts);
    $keep = in_array($parts[$n - 2], ['co', 'ac', 'edu', 'gov', 'org', 'com', 'net'], true) ? 3 : 2;
    return implode('.', array_slice($parts, -$keep));
}
/** The university's own domain: its website, else the most common domain of its saved links. */
function reader_uni_domain(array $uni): string {
    if (!empty($uni['website']) && ($h = parse_url((string)$uni['website'], PHP_URL_HOST))) return reader_root_domain($h);
    $hosts = [];
    foreach (q('SELECT url FROM ur_links WHERE university_id = ? AND (is_alive IS NULL OR is_alive = 1) LIMIT 200', [(int)$uni['id']])->fetchAll() as $l) {
        if ($h = parse_url((string)$l['url'], PHP_URL_HOST)) { $d = reader_root_domain($h); $hosts[$d] = ($hosts[$d] ?? 0) + 1; }
    }
    arsort($hosts);
    return (string)(array_key_first($hosts) ?? '');
}
/** Keyless web search (DuckDuckGo). Returns result URLs. */
function reader_web_search(string $query, int $limit = 8): array {
    $out = [];
    foreach (['https://html.duckduckgo.com/html/', 'https://lite.duckduckgo.com/lite/'] as $engine) {
        $f = reader_fetch($engine, ['post' => ['q' => $query], 'max_wait' => 15]);
        if (!$f['alive']) continue;
        if (preg_match_all('/href="([^"]+)"/i', $f['html'], $m)) foreach ($m[1] as $h) {
            $h = html_entity_decode($h, ENT_QUOTES, 'UTF-8');
            if (str_contains($h, 'uddg=')) { parse_str((string)parse_url((str_starts_with($h, '//') ? 'https:' : '') . $h, PHP_URL_QUERY), $qs); $h = (string)($qs['uddg'] ?? ''); }
            if (!preg_match('#^https?://#i', $h) || preg_match('#duckduckgo\.|google\.|bing\.|w3\.org#i', $h) || in_array($h, $out, true)) continue;
            $out[] = $h;
            if (count($out) >= $limit) break 2;
        }
        if ($out) break;
    }
    return $out;
}
/**
 * Ask Gemini to look the programme up WITH Google Search (grounding) and return the official page.
 * Returns candidate URLs (what it answered + the pages Google showed it). Empty when no key / not available.
 */
function reader_ai_search_links(array $p, array $uni, string $domain, string $country, string $level): array {
    if (!function_exists('assistant_keys')) require_once APP . '/assistant.php';
    $GLOBALS['ASSISTANT_KEYS_FIRST'] = reader_keys();
    try {
        if (!assistant_keys()) return [];
        $prompt = "Search the web and find the official page on the university's own website where international students read the admission requirements "
            . "or apply for this programme. Answer with the URL(s) only, best first, one per line. Only pages on the university's own website"
            . ($domain ? " ($domain)" : '') . " — no ranking, portal or agency sites.\n\nProgramme: " . $p['name'] . " ($level)\nUniversity: " . $uni['name'] . "\nCountry: " . $country;
        $body = ['contents' => [['role' => 'user', 'parts' => [['text' => $prompt]]]], 'tools' => [['google_search' => new stdClass()]],
                 'generationConfig' => assistant_gen_config(['temperature' => 0, 'maxOutputTokens' => 400], 0)];
        $res = gemini_request($body, 30);
        if (!$res[0]) return [];
        $cand = $text = [];
        foreach ($res[1]['candidates'][0]['content']['parts'] ?? [] as $part) if (isset($part['text']) && empty($part['thought'])) $text[] = $part['text'];
        if (preg_match_all('#https?://[^\s<>"\')\]]+#i', implode("\n", $text), $m)) foreach ($m[0] as $u) $cand[] = rtrim($u, '.,;:');
        foreach ($res[1]['candidates'][0]['groundingMetadata']['groundingChunks'] ?? [] as $ch) if (!empty($ch['web']['uri'])) $cand[] = (string)$ch['web']['uri'];
        return array_values(array_unique($cand));
    } catch (Throwable) { return []; }
    finally { $GLOBALS['ASSISTANT_KEYS_FIRST'] = null; }
}

/**
 * Find the official admissions / apply page of a programme:
 *   1. Gemini with Google Search (when a Gemini key is set — this is what finds most links),
 *   2. Gemini from its own knowledge,
 *   3. a keyless web search (DuckDuckGo — often blocks servers, so it rarely helps on its own).
 * Only a page on the university's own domain that really opens is accepted.
 */
function reader_discover_link(array $p, array $uni): ?string {
    $domain = reader_uni_domain($uni);
    $country = (string)(q('SELECT name FROM ur_countries WHERE code = ?', [$p['country_code']])->fetchColumn() ?: '');
    $level = ($p['degree_level'] ?? '') === 'BACHELOR' ? "Bachelor's" : "Master's";
    $candidates = reader_ai_search_links($p, $uni, $domain, $country, $level);
    if (!$candidates) {
        $j = reader_ai_json("Give the official web page where international students read the admission requirements or apply for this programme. Return ONLY JSON: {\"url\": \"https://...\"} or {\"url\": null} if you are not sure. "
            . "The URL must be on the university's own website" . ($domain ? " ($domain)" : '') . ". No ranking or agency sites.\n\nProgramme: " . $p['name'] . " ($level)\nUniversity: " . $uni['name'] . "\nCountry: " . $country, 200);
        if (!empty($j['url']) && is_string($j['url'])) $candidates[] = trim($j['url']);
        $q = trim($uni['name'] . ' ' . $p['name'] . ' ' . $level . ' admission requirements apply' . ($domain ? ' site:' . $domain : ' ' . $country));
        foreach (reader_web_search($q) as $u) $candidates[] = $u;
    }
    $agg = '/mastersportal|bachelorsportal|studyportals|findamasters|topuniversities|timeshighereducation|wikipedia|linkedin|facebook|instagram|youtube|twitter|x\.com|reddit|quora|shiksha|leverage|yocket|universityliving|educations\.com|study\.eu/i';
    $tried = 0;
    foreach (array_values(array_unique($candidates)) as $c) {
        if (!preg_match('#^https?://#i', $c) || preg_match($agg, $c)) continue;
        $redirect = str_contains((string)parse_url($c, PHP_URL_HOST), 'vertexaisearch.cloud.google.com');   // Google's link to the real page
        if (!$redirect && $domain && reader_root_domain((string)parse_url($c, PHP_URL_HOST)) !== $domain) continue;
        if (++$tried > 6) break;
        $f = reader_fetch($c, ['max_wait' => 15]);
        if (!$f['alive']) continue;
        $final = (string)$f['url'];
        if (preg_match($agg, $final) || ($domain && reader_root_domain((string)parse_url($final, PHP_URL_HOST)) !== $domain)) continue;
        if ($redirect && !$domain && str_contains((string)parse_url($final, PHP_URL_HOST), 'google.')) continue;
        return $final;
    }
    return null;
}

// ---------------------------------------------------------------- history (every change is kept: before → after)
/** Save what the reader finds straight away (true) or keep it for approval in "Review changes" (false, the default). */
function reader_auto_apply(): bool { return setting('reader_auto_apply', '0') === '1'; }
function reader_norm(?string $v): string { return mb_strtolower(trim(preg_replace('/\s+/', ' ', (string)$v) ?? '')); }

/** Record (and normally save) one change. Returns the change id. */
function reader_record(array $p, string $field, ?string $old, ?string $new, array $o = []): int {
    $kind = $o['kind'] ?? 'CRITERIA';
    $apply = $o['apply'] ?? null;                       // true = save now, false = only log, null = depends on the setting
    $status = $o['status'] ?? null;
    if ($status === null) {
        if ($apply === false) $status = 'INFO';
        else { $apply = $apply ?? reader_auto_apply(); $status = $apply ? 'APPLIED' : 'PENDING'; }
    }
    if ($status === 'APPLIED' && (isset(UR_CRITERIA[$field]) || $field === 'apply_link')) {
        q('UPDATE ur_programs SET ' . $field . ' = ?, updated_at = ? WHERE id = ?', [$new, now(), (int)$p['id']]);
        q("UPDATE ur_changes SET status = 'SUPERSEDED', reviewed_at = ? WHERE program_id = ? AND field = ? AND status = 'PENDING'", [now(), (int)$p['id'], $field]);
    }
    q('INSERT INTO ur_changes (run_id, program_id, country_code, field, old_value, new_value, read_value, source_url, status, kind, link_id, note, reviewed_by, reviewed_at, detected_at)
       VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)',
      [$o['run'] ?? null, (int)$p['id'], $p['country_code'], $field, $old, $new, $o['read'] ?? $new, $o['source'] ?? null, $status, $kind, $o['link'] ?? null,
       isset($o['note']) ? mb_substr((string)$o['note'], 0, 300) : null, $o['by'] ?? null, isset($o['by']) ? now() : null, now()]);
    return (int)db()->lastInsertId();
}

/** The link the reader opens for a programme: its APPLY / admissions link, else the programme's apply link. */
function reader_program_link(array $p): ?array {
    $l = q("SELECT * FROM ur_links WHERE program_id = ? ORDER BY CASE link_type WHEN 'APPLY' THEN 0 WHEN 'ADMISSION' THEN 1 ELSE 2 END, id LIMIT 1", [(int)$p['id']])->fetch();
    if ($l) return $l;
    $url = trim((string)($p['apply_link'] ?? ''));
    if ($url === '' || !preg_match('#^https?://#i', $url)) return null;
    q('INSERT INTO ur_links (program_id, university_id, url, link_type, label, created_at) VALUES (?,?,?,?,?,?)', [(int)$p['id'], (int)$p['university_id'], $url, 'APPLY', 'Apply link', now()]);
    return q('SELECT * FROM ur_links WHERE id = ?', [(int)db()->lastInsertId()])->fetch() ?: null;
}
/** Website a programme's reading depends on (for politeness when picking what to read next). */
function reader_program_host(int $programId): string {
    $url = (string)(q("SELECT url FROM ur_links WHERE program_id = ? ORDER BY CASE link_type WHEN 'APPLY' THEN 0 ELSE 1 END, id LIMIT 1", [$programId])->fetchColumn()
        ?: q('SELECT apply_link FROM ur_programs WHERE id = ?', [$programId])->fetchColumn() ?: '');
    return $url !== '' ? reader_host($url) : '';
}

/** Open a link (once per run — many programmes share one page) and read the criteria on it. */
function reader_read_url(string $url, array $p, ?int $runId): array {
    if ($runId) {
        $c = q('SELECT data FROM ur_page_cache WHERE run_id = ? AND url = ?', [$runId, $url])->fetchColumn();
        if ($c && is_array($d = json_decode((string)$c, true))) return $d + ['cached' => true];
    }
    $f = reader_fetch($url);
    $res = ['status' => $f['status'], 'alive' => $f['alive'], 'blocked' => $f['blocked'], 'wait' => $f['wait'], 'error' => $f['error'], 'url' => $f['url'], 'crit' => null, 'ai' => false, 'source' => $f['url'], 'title' => ''];
    if ($f['blocked']) return $res;                                  // not cached: try again later
    if ($f['alive']) {
        $text = reader_text($f['html']);
        $crit = reader_extract_ai($text, (string)$p['name'], (string)$p['university']);
        if ($crit !== null) $res['ai'] = true; else $crit = reader_extract_regex($text);
        if (!reader_has_criteria($crit)) {              // nothing on the landing page: look at its admissions / fees sub-pages
            foreach (reader_sublinks($f['html'], $f['url']) as $sub) {
                $f2 = reader_fetch($sub, ['referer' => $f['url']]);
                if (!$f2['alive']) continue;
                $t2 = reader_text($f2['html']);
                $more = ($res['ai'] ? reader_extract_ai($t2, (string)$p['name'], (string)$p['university']) : null) ?? reader_extract_regex($t2);
                foreach (UR_CRITERIA as $k => $_) if (empty($crit[$k]) && !empty($more[$k])) $crit[$k] = $more[$k];
                if (reader_has_criteria($crit)) { $res['source'] = $f2['url']; break; }
            }
        }
        $res['crit'] = $crit; $res['title'] = reader_title($f['html']);
    }
    if ($runId) q('INSERT OR REPLACE INTO ur_page_cache (run_id, url, data, created_at) VALUES (?,?,?,?)', [$runId, $url, json_encode($res, JSON_UNESCAPED_UNICODE), now()]);
    return $res;
}

/**
 * Read one programme: check its link works, find a link when it has none (or the old one is gone), read the
 * criteria and save what changed — each change goes into the history (before → after) and can be undone.
 * Returns ['ok', 'alive' => true|false|null, 'blocked', 'wait', 'changes', 'found', 'ai', 'url', 'note'].
 */
function reader_read_program(int $programId, ?int $runId = null, bool $discover = true): array {
    $p = q('SELECT p.*, u.name AS university FROM ur_programs p JOIN ur_universities u ON u.id = p.university_id WHERE p.id = ?', [$programId])->fetch();
    if (!$p) return ['ok' => false, 'note' => 'Programme not found.'];
    $uni = q('SELECT * FROM ur_universities WHERE id = ?', [(int)$p['university_id']])->fetch();
    $found = 0;
    $link = reader_program_link($p);
    if (!$link) {
        $url = $discover ? reader_discover_link($p, $uni) : null;
        if (!$url) {
            q('UPDATE ur_programs SET last_read_at = ? WHERE id = ?', [now(), $programId]);
            $asked = q("SELECT 1 FROM ur_changes WHERE program_id = ? AND kind = 'LINK_NEEDED' AND detected_at > ?", [$programId, date('Y-m-d H:i:s', time() - 30 * 86400)])->fetchColumn();
            if ($discover && !$asked) reader_record($p, 'apply_link', '', null, ['kind' => 'LINK_NEEDED', 'apply' => false, 'run' => $runId, 'note' => reader_all_keys() ? 'No link saved and none could be found on the university website — please add one.' : 'No link saved. Add a Gemini key (Reader tab) so the reader can search for it, or add the link by hand.']);
            return ['ok' => true, 'alive' => null, 'changes' => 0, 'found' => 0, 'ai' => false, 'url' => null, 'note' => 'No apply / admissions link, and none could be found automatically.'];
        }
        q('INSERT INTO ur_links (program_id, university_id, url, link_type, label, is_auto, created_at) VALUES (?,?,?,?,?,1,?)', [$programId, (int)$p['university_id'], $url, 'APPLY', 'Found automatically', now()]);
        $link = q('SELECT * FROM ur_links WHERE id = ?', [(int)db()->lastInsertId()])->fetch();
        reader_record($p, 'apply_link', (string)$p['apply_link'], $url, ['kind' => 'LINK_FOUND', 'run' => $runId, 'link' => (int)$link['id'], 'source' => $url, 'note' => 'Found automatically']);
        $p['apply_link'] = $url; $found++;
    }

    $r = reader_read_url((string)$link['url'], $p, $runId);
    if ($r['blocked']) {
        q('UPDATE ur_links SET last_error = ? WHERE id = ?', [$r['error'], (int)$link['id']]);
        return ['ok' => true, 'alive' => null, 'blocked' => true, 'wait' => max(30, (float)$r['wait']), 'changes' => 0, 'found' => $found, 'ai' => false, 'url' => $link['url'], 'note' => 'The website asked us to slow down — will try again later.'];
    }
    // link health + history when it goes down / comes back
    $wasAlive = $link['is_alive'] === null ? null : (int)$link['is_alive'] === 1;
    $fails = $r['alive'] ? 0 : (int)$link['fail_count'] + 1;
    q('UPDATE ur_links SET http_status = ?, is_alive = ?, fail_count = ?, last_error = ?, last_checked_at = ?, broken_since = ? WHERE id = ?',
      [$r['status'], $r['alive'] ? 1 : 0, $fails, $r['alive'] ? null : $r['error'], now(), $r['alive'] ? null : ($link['broken_since'] ?: now()), (int)$link['id']]);
    // "stopped working" only after two failed checks in a row (a slow site or a short outage is not a broken link)
    if (!$r['alive'] && $fails === 2) reader_record($p, 'link', 'Working', 'Not opening (' . ($r['error'] ?: 'no answer') . ')', ['kind' => 'LINK_DOWN', 'apply' => false, 'run' => $runId, 'link' => (int)$link['id'], 'source' => $link['url']]);
    if ($r['alive'] && (int)$link['fail_count'] >= 2) reader_record($p, 'link', 'Not opening', 'Working again', ['kind' => 'LINK_RESTORED', 'apply' => false, 'run' => $runId, 'link' => (int)$link['id'], 'source' => $link['url']]);

    if (!$r['alive']) {
        // gone for good (twice in a row, or 404/410)? look for the programme's new page
        if ($discover && ($fails >= 2 || in_array((int)$r['status'], [404, 410], true))) {
            $url = reader_discover_link($p, $uni);
            if ($url && rtrim($url, '/') !== rtrim((string)$link['url'], '/')) {
                q('UPDATE ur_links SET url = ?, is_auto = 1, label = ?, is_alive = NULL, fail_count = 0, broken_since = NULL, last_error = NULL WHERE id = ?', [$url, 'Found automatically', (int)$link['id']]);
                reader_record($p, 'apply_link', (string)$link['url'], $url, ['kind' => 'LINK_FOUND', 'run' => $runId, 'link' => (int)$link['id'], 'source' => $url, 'note' => 'Old link stopped working; new page found automatically']);
                $found++;
                $r2 = reader_read_program($programId, $runId, false);
                return ['found' => $found + (int)($r2['found'] ?? 0)] + $r2;
            }
        }
        q('UPDATE ur_programs SET last_read_at = ? WHERE id = ?', [now(), $programId]);
        return ['ok' => true, 'alive' => false, 'changes' => 0, 'found' => $found, 'ai' => false, 'url' => $link['url'], 'note' => 'The page did not open (' . ($r['error'] ?: 'no answer') . ').'];
    }

    $n = 0;
    $crit = $r['crit'] ?? [];
    foreach (UR_CRITERIA as $field => $_) {
        $new = trim((string)($crit[$field] ?? ''));
        if ($new === '' || ($field === 'status' && strtoupper($new) === 'UNKNOWN')) continue;
        $old = trim((string)($p[$field] ?? ''));
        if (reader_norm($old) === reader_norm($new)) continue;
        // The page still says what it said last time (someone corrected / undid it since, or it is waiting): leave it.
        // Only a NEW text on the page counts as a change.
        $seen = q("SELECT 1 FROM ur_changes WHERE program_id = ? AND field = ? AND COALESCE(read_value, new_value, '') = ?", [$programId, $field, $new])->fetchColumn();
        if ($seen) continue;
        reader_record($p, $field, $old, $new, ['run' => $runId, 'source' => $r['source'], 'link' => (int)$link['id'], 'note' => $r['ai'] ? 'Read with AI' : 'Read with patterns']);
        $n++;
    }
    q('UPDATE ur_programs SET last_read_at = ? WHERE id = ?', [now(), $programId]);
    return ['ok' => true, 'alive' => true, 'changes' => $n, 'found' => $found, 'ai' => (bool)$r['ai'], 'read' => $crit, 'url' => $r['source'], 'note' => $r['title']];
}

// ---------------------------------------------------------------- runs (many programmes, read in the background)
/** Queue a reading run. $codes: country codes (empty = all), or $programIds for specific programmes. */
function reader_start_run(?array $actor, array $codes, array $programIds = [], string $scope = '', bool $discover = true): array {
    $all = array_keys(reader_countries());
    $codes = $codes ? array_values(array_intersect($codes, $all)) : $all;
    if ($actor && !reader_is_admin($actor)) $codes = array_values(array_intersect($codes, reader_access($actor)['manage']));
    if (!$codes && !$programIds) return ['ok' => false, 'error' => 'Choose a country you can edit.'];
    if ($programIds) {
        $ids = array_map('intval', $programIds);
        $rows = q('SELECT id, country_code FROM ur_programs WHERE id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids)->fetchAll();
        if ($actor) $rows = array_filter($rows, fn($r) => reader_can_manage($actor, $r['country_code']));
        $ids = array_column($rows, 'id');
    } else {
        $ids = array_column(q('SELECT id FROM ur_programs WHERE country_code IN (' . implode(',', array_fill(0, count($codes), '?')) . ') ORDER BY COALESCE(last_read_at, \'\') ASC, id', $codes)->fetchAll(), 'id');
    }
    if (!$ids) return ['ok' => false, 'error' => 'No programmes to read.'];
    q("INSERT INTO ur_runs (countries, scope, status, total, discover, started_by, started_at) VALUES (?,?,'QUEUED',?,?,?,?)",
      [$programIds ? 'SELECTED' : (count($codes) === count($all) ? 'ALL' : implode(',', $codes)), $scope ?: null, count($ids), $discover ? 1 : 0, $actor ? (int)$actor['id'] : null, now()]);
    $runId = (int)db()->lastInsertId();
    $pdo = db(); $pdo->beginTransaction();
    try { foreach ($ids as $pid) q('INSERT OR IGNORE INTO ur_queue (run_id, program_id) VALUES (?,?)', [$runId, (int)$pid]); $pdo->commit(); }
    catch (Throwable $e) { $pdo->rollBack(); throw $e; }
    return ['ok' => true, 'run_id' => $runId, 'total' => count($ids)];
}

/**
 * Read the next queued programmes (oldest run first). Picks programmes whose website is ready, so one university
 * is never hit many times in a row; a site that asks us to slow down is skipped for a while and retried later.
 */
function reader_process(int $max = UR_BATCH, float $seconds = 50.0): array {
    $start = microtime(true); $done = 0;
    while ($done < $max && (microtime(true) - $start) < $seconds) {
        $run = q("SELECT * FROM ur_runs WHERE status IN ('QUEUED','RUNNING') ORDER BY id LIMIT 1")->fetch();
        if (!$run) break;
        $rid = (int)$run['id'];
        $left = (int)q("SELECT COUNT(*) FROM ur_queue WHERE run_id = ? AND state = 'todo'", [$rid])->fetchColumn();
        if ($left === 0) {
            $c = q("SELECT COUNT(*) FROM ur_changes WHERE run_id = ? AND kind = 'CRITERIA'", [$rid])->fetchColumn();
            q("UPDATE ur_runs SET status = 'DONE', finished_at = ?, changes_found = ?, message = ? WHERE id = ?", [now(), (int)$c, 'Finished', $rid]);
            q('DELETE FROM ur_page_cache WHERE run_id = ?', [$rid]);
            continue;
        }
        if ($run['status'] === 'QUEUED') q("UPDATE ur_runs SET status = 'RUNNING' WHERE id = ?", [$rid]);
        $item = null; $soonest = INF;
        foreach (q("SELECT program_id FROM ur_queue WHERE run_id = ? AND state = 'todo' AND (not_before IS NULL OR not_before <= ?) LIMIT 40", [$rid, now()])->fetchAll() as $c) {
            $host = reader_program_host((int)$c['program_id']);
            $w = $host === '' ? 0.0 : reader_host_wait($host);
            if ($w <= 0) { $item = (int)$c['program_id']; break; }
            $soonest = min($soonest, $w);
        }
        if ($item === null) {
            if ($soonest !== INF && $soonest <= 10 && (microtime(true) - $start + $soonest) < $seconds) { usleep((int)($soonest * 1e6)); continue; }
            break;                                                    // every waiting site is resting: next round (cron) continues
        }
        q("UPDATE ur_queue SET state = 'busy', attempts = attempts + 1 WHERE run_id = ? AND program_id = ?", [$rid, $item]);
        try { $r = reader_read_program($item, $rid, (int)$run['discover'] === 1); }
        catch (Throwable $e) { $r = ['ok' => false, 'note' => mb_substr($e->getMessage(), 0, 200)]; }
        if (!empty($r['blocked'])) {
            $att = (int)q('SELECT attempts FROM ur_queue WHERE run_id = ? AND program_id = ?', [$rid, $item])->fetchColumn();
            if ($att < 4) { q("UPDATE ur_queue SET state = 'todo', not_before = ?, note = ? WHERE run_id = ? AND program_id = ?", [date('Y-m-d H:i:s', time() + (int)$r['wait']), $r['note'], $rid, $item]); continue; }
            $r['note'] = 'The website kept asking us to slow down; skipped this time.';
            q('UPDATE ur_runs SET links_blocked = links_blocked + 1 WHERE id = ?', [$rid]);
        }
        q("UPDATE ur_queue SET state = 'done', note = ? WHERE run_id = ? AND program_id = ?", [mb_substr((string)($r['note'] ?? ''), 0, 200), $rid, $item]);
        q('UPDATE ur_runs SET done = done + 1, links_alive = links_alive + ?, links_broken = links_broken + ?, changes_found = changes_found + ?, links_found = links_found + ?, used_ai = MAX(used_ai, ?) WHERE id = ?',
          [($r['alive'] ?? null) === true ? 1 : 0, ($r['alive'] ?? null) === false ? 1 : 0, (int)($r['changes'] ?? 0), (int)($r['found'] ?? 0), !empty($r['ai']) ? 1 : 0, $rid]);
        $done++;
    }
    return ['read' => $done];
}
function reader_stop_run(array $actor, int $runId): void {
    if (!reader_can_manage_any($actor)) return;
    q("UPDATE ur_queue SET state = 'skipped' WHERE run_id = ? AND state = 'todo'", [$runId]);
    q("UPDATE ur_runs SET status = 'STOPPED', finished_at = ?, message = ? WHERE id = ? AND status IN ('QUEUED','RUNNING')", [now(), 'Stopped by ' . $actor['name'], $runId]);
    q('DELETE FROM ur_page_cache WHERE run_id = ?', [$runId]);
}

// ---------------------------------------------------------------- schedule (automatic reading)
function reader_schedule(): array {
    $s = json_decode((string)setting('reader_schedule', ''), true);
    return (is_array($s) ? $s : []) + ['enabled' => false, 'frequency' => 'weekly', 'at' => '02:00', 'dow' => 1, 'countries' => [], 'last' => null];
}
function reader_save_schedule(array $s): void { set_setting('reader_schedule', json_encode($s)); }
/** Is an automatic run due now? (Asia/Karachi time) */
function reader_schedule_due(): bool {
    $s = reader_schedule();
    if (empty($s['enabled'])) return false;
    $now = time();
    [$h, $m] = array_map('intval', explode(':', (string)($s['at'] ?: '02:00')) + [1 => 0]);
    $slot = mktime($h, $m, 0, (int)date('n'), (int)date('j'), (int)date('Y'));
    if ($s['frequency'] === 'weekly') {
        $back = ((int)date('w') - (int)$s['dow'] + 7) % 7;
        $slot -= $back * 86400;
    }
    if ($slot > $now) $slot -= $s['frequency'] === 'weekly' ? 7 * 86400 : 86400;
    return !$s['last'] || strtotime((string)$s['last']) < $slot;
}

// ---------------------------------------------------------------- reviewing / undoing changes
/** Approve or reject a change that waits for approval (only when automatic saving is switched off). */
function reader_review_change(array $actor, int $id, bool $approve, ?string $value = null): array {
    $c = q('SELECT * FROM ur_changes WHERE id = ?', [$id])->fetch();
    if (!$c || $c['status'] !== 'PENDING') return ['ok' => false, 'error' => 'This change was already handled.'];
    if (!reader_can_manage($actor, $c['country_code'])) return ['ok' => false, 'error' => 'You cannot edit this country.'];
    if ($approve) {
        if (!isset(UR_CRITERIA[$c['field']]) && $c['field'] !== 'apply_link') return ['ok' => false, 'error' => 'Unknown field.'];
        $v = $value !== null && trim($value) !== '' ? trim(mb_substr($value, 0, 600)) : (string)$c['new_value'];
        if ($c['field'] === 'status') $v = strtoupper($v) === 'OPEN' ? 'OPEN' : (str_starts_with(strtoupper($v), 'CLOS') ? 'CLOSE' : $v);
        $cur = q('SELECT ' . $c['field'] . ' FROM ur_programs WHERE id = ?', [(int)$c['program_id']])->fetchColumn();
        q('UPDATE ur_programs SET ' . $c['field'] . ' = ?, updated_at = ? WHERE id = ?', [$v, now(), (int)$c['program_id']]);
        q("UPDATE ur_changes SET status = 'SUPERSEDED', reviewed_by = ?, reviewed_at = ? WHERE program_id = ? AND field = ? AND status = 'PENDING' AND id != ?", [(int)$actor['id'], now(), (int)$c['program_id'], $c['field'], $id]);
        q("UPDATE ur_changes SET status = 'APPROVED', old_value = ?, new_value = ?, reviewed_by = ?, reviewed_at = ? WHERE id = ?", [$cur, $v, (int)$actor['id'], now(), $id]);
    } else {
        q("UPDATE ur_changes SET status = 'REJECTED', reviewed_by = ?, reviewed_at = ? WHERE id = ?", [(int)$actor['id'], now(), $id]);
    }
    return ['ok' => true];
}

/** Put the value back to what it was before a change (the history keeps both). */
function reader_undo_change(array $actor, int $id): array {
    $c = q('SELECT * FROM ur_changes WHERE id = ?', [$id])->fetch();
    if (!$c || !in_array($c['status'], ['APPLIED', 'APPROVED', 'SAVED'], true)) return ['ok' => false, 'error' => 'This change cannot be undone.'];
    if (!reader_can_manage($actor, $c['country_code'])) return ['ok' => false, 'error' => 'You cannot edit this country.'];
    if (!isset(UR_CRITERIA[$c['field']]) && $c['field'] !== 'apply_link') return ['ok' => false, 'error' => 'This change cannot be undone.'];
    $cur = q('SELECT ' . $c['field'] . ' FROM ur_programs WHERE id = ?', [(int)$c['program_id']])->fetchColumn();
    if (reader_norm((string)$cur) !== reader_norm((string)$c['new_value'])) return ['ok' => false, 'error' => 'This value was changed again later — undo the newest change first.'];
    $back = $c['old_value'] === '' ? null : $c['old_value'];
    q('UPDATE ur_programs SET ' . $c['field'] . ' = ?, updated_at = ? WHERE id = ?', [$back, now(), (int)$c['program_id']]);
    if ($c['field'] === 'apply_link' && $c['link_id']) {
        if ($back) q('UPDATE ur_links SET url = ?, is_auto = 0, label = ?, is_alive = NULL, fail_count = 0 WHERE id = ?', [$back, 'Apply link', (int)$c['link_id']]);
        else q('DELETE FROM ur_links WHERE id = ?', [(int)$c['link_id']]);
    }
    q("UPDATE ur_changes SET status = 'UNDONE', reviewed_by = ?, reviewed_at = ? WHERE id = ?", [(int)$actor['id'], now(), $id]);
    log_action('Admissions Reader: undid change #' . $id);
    return ['ok' => true];
}

// ---------------------------------------------------------------- monthly backup of all universities, programmes and links
function reader_backup_dir(): string {
    $db = getenv('PORTAL_SQLITE') ?: (APP . '/portal.sqlite');
    $dir = rtrim(dirname($db), '/\\') . '/reader_backups';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir;
}
/** Build the backup workbook (Universities, Programmes, Links, this month's changes) and keep it on the server. */
function reader_backup_make(?array $actor = null): array {
    require_once APP . '/xlsx_styled.php';
    $unis = q('SELECT u.*, c.name AS country FROM ur_universities u LEFT JOIN ur_countries c ON c.code = u.country_code ORDER BY c.name, u.name')->fetchAll();
    $progs = q("SELECT p.*, u.name AS university, c.name AS country FROM ur_programs p JOIN ur_universities u ON u.id = p.university_id LEFT JOIN ur_countries c ON c.code = p.country_code ORDER BY c.name, u.name, p.degree_level, p.name")->fetchAll();
    $links = q("SELECT l.*, u.name AS university, c.name AS country, p.name AS program FROM ur_links l JOIN ur_universities u ON u.id = l.university_id LEFT JOIN ur_countries c ON c.code = u.country_code LEFT JOIN ur_programs p ON p.id = l.program_id ORDER BY c.name, u.name, p.name")->fetchAll();
    $hist = q("SELECT ch.*, p.name AS program, u.name AS university, us.name AS by_name FROM ur_changes ch JOIN ur_programs p ON p.id = ch.program_id JOIN ur_universities u ON u.id = p.university_id LEFT JOIN users us ON us.id = ch.reviewed_by WHERE ch.detected_at >= ? ORDER BY ch.id", [date('Y-m-01', strtotime('first day of last month'))])->fetchAll();
    $when = date('j M Y, H:i');
    $sub = fn(int $n, string $what) => 'ScholarshipHive Edutancy · ' . $n . ' ' . $what . ' · backup of ' . $when;
    $bin = xlsx_styled_build([
        ['name' => 'Programmes', 'title' => 'Admissions Reader — programmes', 'subtitle' => $sub(count($progs), 'programmes'),
         'headers' => ['Country', 'University', 'Programme', 'Level', 'Field', 'Language', 'Status', 'Applications open', 'Deadline', 'Application fee', 'CGPA required', 'English', 'Apply link', 'Portal', 'Requirements', 'Notes', 'Last read', 'Last updated'],
         'rows' => array_map(fn($r) => [$r['country'], $r['university'], $r['name'], $r['degree_level'] === 'BACHELOR' ? "Bachelor's" : "Master's", $r['field'], $r['language'], $r['status'] ?: 'Not known', $r['application_opening_date'], $r['deadline'], $r['apply_fee'], $r['cgpa_required'], $r['english_required'], $r['apply_link'], $r['portal_name'], $r['requirements_text'], $r['notes'], $r['last_read_at'], $r['updated_at']], $progs),
         'freeze_cols' => 3, 'wrap' => [2, 14, 15], 'text_cols' => array_fill(0, 18, true)],
        ['name' => 'Links', 'title' => 'Admissions Reader — links', 'subtitle' => $sub(count($links), 'links'),
         'headers' => ['Country', 'University', 'Programme', 'Type', 'Link', 'Works?', 'HTTP', 'Last checked', 'Not working since', 'Found automatically', 'Last problem'],
         'rows' => array_map(fn($l) => [$l['country'], $l['university'], $l['program'], $l['link_type'], $l['url'], $l['is_alive'] === null ? 'Not checked' : ((int)$l['is_alive'] ? 'Yes' : 'No'), $l['http_status'], $l['last_checked_at'], $l['broken_since'], (int)$l['is_auto'] ? 'Yes' : '', $l['last_error']], $links),
         'freeze_cols' => 3, 'text_cols' => array_fill(0, 11, true)],
        ['name' => 'Universities', 'title' => 'Admissions Reader — universities', 'subtitle' => $sub(count($unis), 'universities'),
         'headers' => ['Country', 'University', 'City', 'Type', 'Website', 'Contact'],
         'rows' => array_map(fn($u) => [$u['country'], $u['name'], $u['city'], $u['type'], $u['website'], $u['contact']], $unis), 'freeze_cols' => 2, 'text_cols' => array_fill(0, 6, true)],
        ['name' => 'Changes', 'title' => 'Admissions Reader — changes since ' . date('j M Y', strtotime('first day of last month')), 'subtitle' => $sub(count($hist), 'changes'),
         'headers' => ['When', 'University', 'Programme', 'What', 'Before', 'After', 'How', 'Result', 'Page'],
         'rows' => array_map(fn($c) => [$c['detected_at'], $c['university'], $c['program'], reader_field_label($c['field'], $c['kind']), $c['old_value'], $c['new_value'], $c['by_name'] ?: ($c['kind'] === 'MANUAL' ? 'Manual' : 'Reader'), reader_status_label($c['status']), $c['source_url']], $hist),
         'freeze_cols' => 1, 'wrap' => [4, 5], 'text_cols' => array_fill(0, 9, true)],
    ]);
    if ($bin === '') return ['ok' => false, 'error' => 'Excel could not be created on this server.'];
    $file = 'admissions-reader-backup-' . date('Y-m-d-His') . '.xlsx';
    $dir = reader_backup_dir();
    if (@file_put_contents($dir . '/' . $file, $bin) === false) return ['ok' => false, 'error' => 'The backup folder is not writable.'];
    q('INSERT INTO ur_backups (file, month, universities, programs, links, size, created_by, created_at) VALUES (?,?,?,?,?,?,?,?)',
      [$file, date('Y-m'), count($unis), count($progs), count($links), strlen($bin), $actor ? (int)$actor['id'] : null, now()]);
    // keep the last 24 backups (two years of monthly backups)
    foreach (q('SELECT id, file FROM ur_backups ORDER BY id DESC LIMIT -1 OFFSET 24')->fetchAll() as $old) { @unlink($dir . '/' . basename($old['file'])); q('DELETE FROM ur_backups WHERE id = ?', [(int)$old['id']]); }
    set_setting('reader_backup_month', date('Y-m'));
    return ['ok' => true, 'file' => $file, 'programs' => count($progs), 'links' => count($links)];
}
/** Monthly: the first time the worker runs in a new month. */
function reader_backup_due(): bool { return setting('reader_backup_month', '') !== date('Y-m'); }

function reader_field_label(string $field, string $kind = 'CRITERIA'): string {
    return match ($kind) {
        'LINK_DOWN' => 'Link stopped working', 'LINK_RESTORED' => 'Link works again', 'LINK_FOUND' => 'Apply link (found automatically)', 'LINK_NEEDED' => 'Apply link missing',
        default => UR_CRITERIA[$field] ?? ['apply_link' => 'Apply link', 'link' => 'Link'][$field] ?? ucfirst(str_replace('_', ' ', $field)),
    };
}
function reader_status_label(string $s): string {
    return ['APPLIED' => 'Saved automatically', 'PENDING' => 'Waiting for approval', 'APPROVED' => 'Approved', 'REJECTED' => 'Rejected', 'SUPERSEDED' => 'Replaced by a newer change',
            'UNDONE' => 'Undone', 'SAVED' => 'Saved by hand', 'INFO' => 'Noted'][$s] ?? ucfirst(strtolower($s));
}

// ---------------------------------------------------------------- editing the catalogue
function reader_save_program(array $actor, ?int $id, array $in): array {
    $uniId = (int)($in['university_id'] ?? 0);
    $existing = $id ? q('SELECT * FROM ur_programs WHERE id = ?', [$id])->fetch() : null;
    if ($id && !$existing) return ['ok' => false, 'error' => 'Programme not found.'];
    $uni = q('SELECT * FROM ur_universities WHERE id = ?', [$existing ? (int)$existing['university_id'] : $uniId])->fetch();
    if (!$uni || !reader_can_manage($actor, $uni['country_code'])) return ['ok' => false, 'error' => 'You cannot edit this country.'];
    $d = [];
    foreach (UR_EDIT_FIELDS as $f) if (array_key_exists($f, $in)) $d[$f] = trim(mb_substr((string)$in[$f], 0, $f === 'notes' || $f === 'requirements_text' ? 4000 : 600)) ?: null;
    if (isset($d['degree_level'])) $d['degree_level'] = $d['degree_level'] === 'BACHELOR' ? 'BACHELOR' : 'MASTER';
    if (array_key_exists('status', $d) && $d['status'] !== null) $d['status'] = in_array($d['status'], ['OPEN', 'CLOSE'], true) ? $d['status'] : null;
    if (!empty($d['apply_link']) && !preg_match('#^https?://#i', $d['apply_link'])) return ['ok' => false, 'error' => 'The apply link must start with http:// or https://'];
    if (!$id && empty($d['name'])) return ['ok' => false, 'error' => 'Programme name is required.'];
    if ($id) {
        if (!$d) return ['ok' => true, 'id' => $id];
        q('UPDATE ur_programs SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($d))) . ', updated_at = ? WHERE id = ?', array_merge(array_values($d), [now(), $id]));
        foreach (array_merge(array_keys(UR_CRITERIA), ['apply_link']) as $k) {          // hand edits go into the history too
            if (array_key_exists($k, $d) && reader_norm((string)$existing[$k]) !== reader_norm((string)$d[$k])) {
                reader_record($existing, $k, (string)$existing[$k], $d[$k], ['kind' => 'MANUAL', 'status' => 'SAVED', 'by' => (int)$actor['id'], 'read' => null]);
            }
        }
        if (array_key_exists('apply_link', $d) && $d['apply_link'] !== $existing['apply_link']) {
            q("DELETE FROM ur_links WHERE program_id = ? AND link_type = 'APPLY'", [$id]);   // the reader re-creates it from the new link
        }
    } else {
        $d += ['degree_level' => 'MASTER'];
        q('INSERT INTO ur_programs (university_id, country_code, ' . implode(', ', array_keys($d)) . ", origin, created_at, updated_at) VALUES (?, ?, " . implode(', ', array_fill(0, count($d), '?')) . ", 'manual', ?, ?)",
          array_merge([(int)$uni['id'], $uni['country_code']], array_values($d), [now(), now()]));
        $id = (int)db()->lastInsertId();
    }
    log_action('Admissions Reader: saved programme #' . $id . ' (' . ($d['name'] ?? $existing['name'] ?? '') . ')');
    return ['ok' => true, 'id' => $id];
}
function reader_save_university(array $actor, ?int $id, array $in): array {
    $code = strtoupper(trim((string)($in['country_code'] ?? '')));
    $existing = $id ? q('SELECT * FROM ur_universities WHERE id = ?', [$id])->fetch() : null;
    if ($existing) $code = $existing['country_code'];
    if (!reader_can_manage($actor, $code)) return ['ok' => false, 'error' => 'You cannot edit this country.'];
    $d = [];
    foreach (['name', 'city', 'type', 'website', 'contact'] as $f) if (array_key_exists($f, $in)) $d[$f] = trim(mb_substr((string)$in[$f], 0, 500)) ?: null;
    if (!empty($d['website']) && !preg_match('#^https?://#i', $d['website'])) return ['ok' => false, 'error' => 'The website must start with http:// or https://'];
    if (!$id && empty($d['name'])) return ['ok' => false, 'error' => 'University name is required.'];
    if ($id) q('UPDATE ur_universities SET ' . implode(', ', array_map(fn($k) => "$k = ?", array_keys($d))) . ', updated_at = ? WHERE id = ?', array_merge(array_values($d), [now(), $id]));
    else { q('INSERT INTO ur_universities (country_code, ' . implode(', ', array_keys($d)) . ", origin, created_at, updated_at) VALUES (?, " . implode(', ', array_fill(0, count($d), '?')) . ", 'manual', ?, ?)", array_merge([$code], array_values($d), [now(), now()])); $id = (int)db()->lastInsertId(); }
    log_action('Admissions Reader: saved university #' . $id);
    return ['ok' => true, 'id' => $id];
}
function reader_delete_program(array $actor, int $id): array {
    $p = q('SELECT * FROM ur_programs WHERE id = ?', [$id])->fetch();
    if (!$p || !reader_can_manage($actor, $p['country_code'])) return ['ok' => false, 'error' => 'You cannot edit this country.'];
    q('DELETE FROM ur_links WHERE program_id = ?', [$id]);
    q("DELETE FROM ur_changes WHERE program_id = ? AND status = 'PENDING'", [$id]);
    q('DELETE FROM ur_programs WHERE id = ?', [$id]);
    log_action('Admissions Reader: deleted programme "' . $p['name'] . '"');
    return ['ok' => true];
}

// ---------------------------------------------------------------- searching (pages, Excel and the assistant)
/** Programmes matching the filters, limited to what this person may see. */
function reader_search(array $u, array $f, int $limit = 50, int $offset = 0, bool $count = false) {
    [$w, $p] = reader_scope($u, 'p.country_code');
    $where = [$w];
    if (!empty($f['country'])) { $where[] = 'p.country_code = ?'; $p[] = strtoupper((string)$f['country']); }
    if (!empty($f['degree']) && in_array($f['degree'], ['MASTER', 'BACHELOR'], true)) { $where[] = 'p.degree_level = ?'; $p[] = $f['degree']; }
    if (!empty($f['status'])) {
        if ($f['status'] === 'UNKNOWN') $where[] = "(p.status IS NULL OR p.status = '' OR p.status NOT IN ('OPEN','CLOSE'))";
        elseif (in_array($f['status'], ['OPEN', 'CLOSE'], true)) { $where[] = 'p.status = ?'; $p[] = $f['status']; }
    }
    if (!empty($f['uni'])) { $where[] = 'p.university_id = ?'; $p[] = (int)$f['uni']; }
    if (!empty($f['field'])) { $where[] = 'p.field = ?'; $p[] = (string)$f['field']; }
    if (!empty($f['english']) && $f['english'] === 'without') { $where[] = "(LOWER(COALESCE(p.english_required,'')) LIKE '%without%' OR LOWER(COALESCE(p.english_required,'')) LIKE '%not required%' OR LOWER(COALESCE(p.english_required,'')) LIKE '%moi%')"; }
    if (!empty($f['broken'])) $where[] = 'EXISTS (SELECT 1 FROM ur_links l WHERE l.program_id = p.id AND l.is_alive = 0)';
    if (!empty($f['q'])) {
        foreach (array_slice(preg_split('/\s+/', trim((string)$f['q'])) ?: [], 0, 5) as $word) {
            $where[] = '(LOWER(p.name) LIKE ? OR LOWER(u.name) LIKE ? OR LOWER(COALESCE(p.field,\'\')) LIKE ? OR LOWER(COALESCE(u.city,\'\')) LIKE ?)';
            $like = '%' . mb_strtolower($word) . '%'; array_push($p, $like, $like, $like, $like);
        }
    }
    $sqlWhere = implode(' AND ', $where);
    if ($count) return (int)q("SELECT COUNT(*) FROM ur_programs p JOIN ur_universities u ON u.id = p.university_id WHERE $sqlWhere", $p)->fetchColumn();
    $order = match ($f['sort'] ?? '') {
        'deadline' => "CASE WHEN p.deadline GLOB '[0-9][0-9][0-9][0-9]-*' THEN p.deadline ELSE '9999' END, u.name",
        'name' => 'p.name COLLATE NOCASE',
        default => "CASE p.status WHEN 'OPEN' THEN 0 WHEN 'CLOSE' THEN 2 ELSE 1 END, u.name COLLATE NOCASE, p.name COLLATE NOCASE",
    };
    return q("SELECT p.*, u.name AS university, u.city, u.website, c.name AS country,
                     (SELECT l.is_alive FROM ur_links l WHERE l.program_id = p.id ORDER BY CASE l.link_type WHEN 'APPLY' THEN 0 ELSE 1 END LIMIT 1) AS link_alive,
                     (SELECT COUNT(*) FROM ur_changes ch WHERE ch.program_id = p.id AND ch.status = 'PENDING') AS pending
              FROM ur_programs p JOIN ur_universities u ON u.id = p.university_id LEFT JOIN ur_countries c ON c.code = p.country_code
              WHERE $sqlWhere ORDER BY $order LIMIT " . (int)$limit . ' OFFSET ' . (int)$offset, $p)->fetchAll();
}

/** Numbers per country for the cards. */
function reader_country_stats(array $u): array {
    [$w, $p] = reader_scope($u, 'c.code');
    $rows = q("SELECT c.code, c.name,
                 (SELECT COUNT(*) FROM ur_universities x WHERE x.country_code = c.code) AS universities,
                 (SELECT COUNT(*) FROM ur_programs x WHERE x.country_code = c.code AND x.degree_level = 'MASTER') AS masters,
                 (SELECT COUNT(*) FROM ur_programs x WHERE x.country_code = c.code AND x.degree_level = 'BACHELOR') AS bachelors,
                 (SELECT COUNT(*) FROM ur_programs x WHERE x.country_code = c.code AND x.status = 'OPEN') AS open,
                 (SELECT COUNT(*) FROM ur_programs x WHERE x.country_code = c.code AND x.status = 'CLOSE') AS closed,
                 (SELECT COUNT(*) FROM ur_changes x WHERE x.country_code = c.code AND x.status = 'PENDING') AS pending,
                 (SELECT COUNT(*) FROM ur_changes x WHERE x.country_code = c.code AND x.status = 'APPLIED' AND x.detected_at > '" . date('Y-m-d H:i:s', time() - 7 * 86400) . "') AS updated_week,
                 (SELECT COUNT(*) FROM ur_links l JOIN ur_universities x ON x.id = l.university_id WHERE x.country_code = c.code AND l.is_alive = 0) AS broken
               FROM ur_countries c WHERE c.active = 1 AND $w ORDER BY c.name", $p)->fetchAll();
    return $rows;
}

// ---------------------------------------------------------------- AI key check (Reader tab)
/** Try the Reader's AI once. Returns [ok, message]. */
function reader_ai_test(): array {
    if (!function_exists('assistant_keys')) require_once APP . '/assistant.php';
    if (!reader_all_keys()) return [false, 'No Gemini key is set yet.'];
    $GLOBALS['ASSISTANT_KEYS_FIRST'] = reader_keys();
    try {
        $body = ['contents' => [['role' => 'user', 'parts' => [['text' => 'Reply with exactly this JSON: {"ok": true}']]]],
                 'generationConfig' => assistant_gen_config(['temperature' => 0, 'maxOutputTokens' => 50, 'responseMimeType' => 'application/json'], 0)];
        $res = gemini_request($body, 20);
    } finally { $GLOBALS['ASSISTANT_KEYS_FIRST'] = null; }
    if ($res[0]) return [true, 'AI reading works' . (!empty($GLOBALS['ASSISTANT_LAST_MODEL']) ? ' (model ' . $GLOBALS['ASSISTANT_LAST_MODEL'] . ')' : '') . '.'];
    return [false, 'Google did not accept the request: ' . mb_substr((string)$res[1], 0, 200)];
}

/** Pending changes this person may review, optionally for one country / university. */
function reader_pending_ids(array $u, string $country = '', int $uni = 0): array {
    [$w, $p] = reader_scope($u, 'ch.country_code', 'manage');
    if ($country !== '') { $w .= ' AND ch.country_code = ?'; $p[] = $country; }
    if ($uni > 0) { $w .= ' AND pr.university_id = ?'; $p[] = $uni; }
    return array_map('intval', array_column(q("SELECT ch.id FROM ur_changes ch JOIN ur_programs pr ON pr.id = ch.program_id WHERE ch.status = 'PENDING' AND $w ORDER BY ch.id DESC", $p)->fetchAll(), 'id'));
}
