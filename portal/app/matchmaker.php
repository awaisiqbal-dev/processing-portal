<?php
declare(strict_types=1);

/**
 * Match Maker — which universities / programmes in the catalogue fit a student.
 *
 * The rules come from "ScholarshipHive Match Maker V1" (Python, phases 1 – 4.5.7.4: normalize.py, eligibility.py,
 * intelligence.py, automatic_rules.py, premium_match.py, catalogue457.py) and are carried over here so the Match
 * Maker runs inside the portal, on the portal's own data, behind the portal's own logins:
 *
 *   student    students (the sheet values) + student_match_profiles (OCR'd documents, migration 031). A profile value
 *              wins over the sheet value; every value shows where it came from.
 *   catalogue  ur_universities + ur_programs (the Admissions Reader catalogue; Italy updated by migration 032)
 *
 * Read only: matching never changes a student or a programme, never calls the internet or an AI.
 * Conservative, as in the original: a saved requirement the student clearly misses (CGPA below the minimum, IELTS below
 * the only IELTS option) removes the programme; anything unclear stays visible as "check" — never a silent "eligible".
 * "Ready" needs public ownership, an open recorded window, a safe portal link and every check passed.
 * Pagination / grouping is only display — no top-N cut.
 */

require_once __DIR__ . '/match_profile.php';

const MM_TZ_OFFSET = '+05:00';

// ===================================================================== small helpers
function mm_clean(mixed $v): string { return $v === null ? '' : trim((string)$v); }
function mm_today(): string { return (new DateTimeImmutable('now', new DateTimeZone('Asia/Karachi')))->format('Y-m-d'); }
function mm_level(?string $v): string {
    $v = strtoupper(mm_clean($v));
    return match ($v) { 'MS', 'MASTER', 'MASTERS', 'MASTER (CONTINUING)', 'MASTER (FOLLOW-UP)', 'MSC', 'MA', 'MPHIL' => 'MASTER',
                        'BS', 'BACHELOR', 'BACHELORS', 'BSC', 'BA' => 'BACHELOR', 'PHD' => 'PHD', default => mp_level_of($v) ?? $v };
}
function mm_country(?string $v): string { $v = mb_strtolower(mm_clean($v)); return ['czechia' => 'czech republic'][$v] ?? $v; }
/** http(s) link without user/password, else null. */
function mm_link(mixed $v): ?string {
    $s = mm_clean($v);
    if ($s === '') return null;
    $p = parse_url($s);
    if (!$p || !in_array(strtolower($p['scheme'] ?? ''), ['http', 'https'], true) || empty($p['host']) || isset($p['user']) || isset($p['pass'])) return null;
    return $s;
}

// ===================================================================== normalisation (normalize.py)
function mm_res(string $state, array $kw = []): array { return ['state' => $state] + $kw; }

/** Admission date: YYYY-MM-DD, "15 November 2026", "15 Nov 2026"; anything else stays for review. */
function mm_date(mixed $v): array {
    $s = mm_clean($v);
    if ($s === '' || in_array(strtoupper($s), ['-', 'UPDATE SOON', 'N/A'], true)) return mm_res('missing');
    foreach (['Y-m-d', 'Y-m-d H:i:s', 'j F Y', 'j M Y', 'd F Y', 'd M Y'] as $f) {
        $d = DateTimeImmutable::createFromFormat('!' . $f, $s);
        if ($d && $d->format($f) === $s) return mm_res('parsed', ['date' => $d->format('Y-m-d')]);
    }
    return mm_res('review');
}

/**
 * A requirement's CGPA rule. Understands the forms in the catalogue: "NO CGPA REQUIREMENT", "MINIMUM CGPA 3.3 FOR PAKISTAN",
 * "Min 3.3 CGPA+ IELTS", "3.4 CGPA & 2+2 NOT ACCEPTED", "Min 3.3/4 CGPA", "CGPA 70%", "Min 75/100", "MINIMUM 2.8 CGPA REQUIRED".
 * More than one different threshold, a range ("70%–85%") or "different requirements" → review (which one applies is not known).
 */
function mm_gpa_requirement(mixed $v): array {
    $s = mm_clean($v); $u = strtoupper($s);
    if ($s === '' || in_array($u, ['-', 'N/A', 'UPDATE SOON', 'NOT SPECIFIC', 'NOT INDICATED'], true)) return mm_res('missing');
    if (preg_match('/\bNO CGPA\b/', $u) && !preg_match('/\d\.\d|\d{2}\s*%/', $u)) return mm_res('no_stated_minimum');
    if (preg_match('/DIFFERENT (CGPA )?REQUIREMENT|DIFFERENT FOR EACH|BY COUNTRY/', $u)) return mm_res('review', ['why' => 'different requirements per programme or country']);
    if (preg_match('/\d{2}\s*%?\s*(–|-|to)\s*\d{2}\s*%/u', $s)) return mm_res('review', ['why' => 'a range of percentages']);
    $four = []; $pct = [];
    if (preg_match_all('/(?<![\d.])([1-4](?:\.\d{1,2})?)\s*(?:\/\s*4(?:\.0)?)?\s*\+?\s*(?:CGPA|GPA)/i', $s, $m)) foreach ($m[1] as $x) $four[] = (float)$x;
    if (preg_match_all('/C?GPA\s*(?:OF\s*|IS\s*|:\s*)?([1-4](?:\.\d{1,2})?)(?![\d%])(?!\s*\/\s*100)/i', $s, $m)) foreach ($m[1] as $x) $four[] = (float)$x;
    if (preg_match_all('/(?<![\d.])([4-9]\d(?:\.\d)?)\s*(?:%|\/\s*100)/', $s, $m)) foreach ($m[1] as $x) $pct[] = (float)$x;
    if (preg_match('/^(?:MIN(?:IMUM)?\s+)?([1-4](?:\.\d{1,2})?)$/i', $s, $m)) $four[] = (float)$m[1];
    $four = array_values(array_unique($four)); $pct = array_values(array_unique($pct));
    $notes = [];
    if (preg_match('/PAKISTAN/', $u)) $notes[] = 'rule written for Pakistani degrees';
    if (preg_match('/2\s*\+\s*2/', $u)) $notes[] = '2+2 degrees: read the condition';
    if (count($four) + count($pct) > 1) return mm_res('review', ['why' => 'more than one threshold (' . implode(', ', array_merge($four, array_map(fn($p) => $p . '%', $pct))) . ')', 'notes' => $notes]);
    if (count($four) === 1) return mm_res('parsed', ['value' => $four[0], 'scale' => '4.0', 'notes' => $notes]);
    if (count($pct) === 1) return mm_res('parsed', ['value' => $pct[0], 'scale' => 'percent', 'notes' => $notes]);
    return mm_res('review', ['why' => 'no number found']);
}

/** The student's grades: ['4.0' => [value, state, from], 'percent' => [...]] — never converted between scales. */
function mm_student_grades(array $s): array {
    $out = [];
    $p = $s['_profile'] ?? null;
    $src = $p ? (json_decode((string)($p['sources'] ?? ''), true) ?: []) : [];
    if ($p && $p['cgpa'] !== null && (float)$p['cgpa'] > 0) {
        $c = (float)$p['cgpa']; $sc = $p['cgpa_scale'] !== null ? (float)$p['cgpa_scale'] : null;
        $from = (string)($src['cgpa']['from'] ?? 'profile');
        if ($sc !== null && abs($sc - 4) < 0.01 && $c <= 4) $out['4.0'] = ['value' => $c, 'state' => 'parsed', 'from' => $from];
        elseif ($sc === null && $c > 1 && $c <= 4) $out['4.0'] = ['value' => $c, 'state' => 'inferred', 'from' => $from];
        elseif (($sc === null || abs($sc - 100) < 0.01) && $c > 4 && $c <= 100) $out['percent'] = ['value' => $c, 'state' => 'parsed', 'from' => $from];
        elseif ($sc !== null && $sc > 4 && $c <= $sc) $out['other'] = ['value' => $c, 'scale' => $sc, 'from' => $from];
    }
    if ($p && !isset($out['percent']) && $p['percentage'] !== null && (float)$p['percentage'] > 0 && (float)$p['percentage'] <= 100) {
        // the profile only keeps a real percentage (written on a document, or a CGPA written as 0.75 / 78)
        $out['percent'] = ['value' => (float)$p['percentage'], 'state' => 'parsed', 'from' => (string)($src['percentage']['from'] ?? $src['cgpa']['from'] ?? 'profile')];
    }
    if (!isset($out['4.0']) && !isset($out['percent'])) {
        $g = mm_clean($s['gpa'] ?? '');
        if (preg_match('/^(\d+(?:\.\d+)?)\s*(%|\/\s*4(?:\.0)?|\/\s*100)?$/', $g, $m)) {
            $n = (float)$m[1]; $unit = str_replace(' ', '', $m[2] ?? '');
            if (($unit === '%' || $unit === '/100') && $n <= 100) $out['percent'] = ['value' => $n, 'state' => 'parsed', 'from' => 'Student sheet'];
            elseif (str_starts_with($unit, '/4') && $n <= 4) $out['4.0'] = ['value' => $n, 'state' => 'parsed', 'from' => 'Student sheet'];
            elseif ($unit === '' && $n > 1 && $n <= 4) $out['4.0'] = ['value' => $n, 'state' => 'inferred', 'from' => 'Student sheet'];
            elseif ($unit === '' && $n > 4 && $n <= 100) $out['percent'] = ['value' => $n, 'state' => 'inferred', 'from' => 'Student sheet'];
        }
    }
    return $out;
}

/** The student's English: ['kind' => IELTS|PTE|TOEFL|MOI|…, 'score' => n, 'cefr' => 'B2', 'moi' => bool, 'from' => …] */
function mm_student_english(array $s): array {
    $p = $s['_profile'] ?? null;
    $src = $p ? (json_decode((string)($p['sources'] ?? ''), true) ?: []) : [];
    $e = ['kind' => null, 'score' => null, 'cefr' => null, 'moi' => false, 'from' => null];
    if ($p) {
        $e['kind'] = $p['english_test'] ? strtoupper((string)$p['english_test']) : null;
        $e['score'] = $p['english_overall'] !== null ? (float)$p['english_overall'] : null;
        $e['cefr'] = $p['english_cefr'] ?: null;
        $e['moi'] = (int)($p['moi'] ?? 0) === 1 || $e['kind'] === 'MOI';
        $e['from'] = $src['english_overall']['from'] ?? $src['english_test']['from'] ?? $src['moi']['from'] ?? null;
    }
    if (!$e['kind'] && !$e['moi']) {
        $ie = strtoupper(mm_clean($s['ielts_score'] ?? ''));
        if ($ie === 'MOI' || preg_match('/\bMOI\b/', $ie)) { $e['moi'] = true; $e['kind'] = 'MOI'; $e['from'] = 'Student sheet'; }
        elseif (preg_match('/^(\d(?:\.\d)?)$/', $ie, $m) && (float)$m[1] > 0 && (float)$m[1] <= 9 && fmod((float)$m[1] * 2, 1) == 0) { $e['kind'] = 'IELTS'; $e['score'] = (float)$m[1]; $e['from'] = 'Student sheet'; }
        if ($e['kind'] === 'IELTS' && $e['score'] !== null) $e['cefr'] = mp_cefr('IELTS', $e['score']);
    }
    return $e;
}

/** Accepted English options in a requirement: [['IELTS', 6.5], ['MOI', null], ['CEFR', 'B2'], ['LETTER', null], …] */
function mm_english_options(mixed $v): array {
    $s = strtoupper(mm_clean($v));
    if ($s === '' || in_array($s, ['-', 'N/A', 'UPDATE SOON'], true)) return [];
    $o = [];
    if (preg_match('/NO ENGLISH (PROFICIENCY )?REQUIRE|ENGLISH (PROFICIENCY )?NOT REQUIRED/', $s)) return [['NONE', null]];
    if (preg_match_all('/IELTS\s*[:\-]?\s*(\d(?:\.\d)?)/', $s, $m)) foreach ($m[1] as $x) if ((float)$x > 0 && (float)$x <= 9) $o[] = ['IELTS', (float)$x];
    elseif (str_contains($s, 'IELTS')) $o[] = ['IELTS', null];
    if (preg_match('/TOEFL(?:\s*IBT)?\s*[:\-]?\s*(\d{2,3})/', $s, $m)) $o[] = ['TOEFL', (int)$m[1]]; elseif (str_contains($s, 'TOEFL')) $o[] = ['TOEFL', null];
    if (preg_match('/PTE\s*[:\->]*\s*(\d{2})/', $s, $m)) $o[] = ['PTE', (int)$m[1]]; elseif (str_contains($s, 'PTE')) $o[] = ['PTE', null];
    if (preg_match('/\bMOI\b|MEDIUM OF INSTRUCTION/', $s)) $o[] = ['MOI', null];
    if (preg_match('/\b([ABC][12])\b/', $s, $m)) $o[] = ['CEFR', $m[1]];
    if (preg_match('/ENGLISH PROFICIENCY|PROFICIENCY LETTER/', $s)) $o[] = ['LETTER', null];
    return $o;
}

// ===================================================================== academic relevance (intelligence.py)
const MM_PATTERNS = [
    'genetics' => '/genetic|genomic/i', 'biology' => '/biolog|biotech|microbiol|life sciences|biomedic|zoolog|botan/i',
    'bioinformatics' => '/bioinformatics|computational biology/i', 'chemistry' => '/chemistr|biochem/i',
    'computing' => '/computer science|\bbscs\b|\bbs ?cs\b|\bcs\b|\bbsit\b|\bbs ?it\b|informatics|software|information technology|artificial intelligence|data science|data analytics|cyber|computing|machine learning|\bict\b/i',
    'business' => '/\bbba\b|\bmba\b|business|finance|accounting|economics|management|commerce|marketing|banking/i',
    'physics' => '/physics|astronom|astrophysic/i', 'math' => '/mathematic|statistic|\bmaths\b/i',
    'architecture' => '/architect|urban planning|landscape/i', 'civil' => '/civil engineering|construction|building/i',
    'mechanical' => '/mechanical|mechatronic|automotive|aerospace/i', 'electrical' => '/electrical|electronic|telecommunication/i',
    'health' => '/pharmac|pharm-?d|medicine|\bmedical|nursing|physiotherap|\bdpt\b|nutrition|public health|dietetic/i',
    'social' => '/sociolog|political science|politic|international relations|international studies|social work|psycholog|anthropolog|development studies|public admin/i',
    'humanities' => '/history|literature|linguistic|philosoph|\benglish\b|language|humanities|archaeolog|classics|heritage/i',
    'agriculture' => '/agricult|horticultur|veterinar|\bdvm\b|food science|food tech|animal science|forest|agri-?food|\bfood\b/i',
    'environment' => '/environment|ecolog|climate|natural resources/i',
    'media' => '/mass comm|media|journalism|communication studies|communication sciences/i',
    'design' => '/design|fine art|fashion|textile/i', 'education' => '/\beducation\b|\bb\.?\s?ed\b|teaching/i',
    'law' => '/\blaw\b|\bllb\b|\bllm\b|legal/i', 'earth' => '/geolog|geoscience|earth science|geophysic|mining|petroleum/i',
    'engineering' => '/engineering/i',
];
const MM_RELATED = [['genetics', 'biology'], ['genetics', 'bioinformatics'], ['biology', 'bioinformatics'], ['biology', 'chemistry'], ['biology', 'health'],
    ['biology', 'agriculture'], ['computing', 'math'], ['computing', 'bioinformatics'], ['computing', 'electrical'], ['physics', 'math'], ['physics', 'electrical'],
    ['civil', 'architecture'], ['environment', 'biology'], ['environment', 'agriculture'], ['environment', 'civil'], ['environment', 'earth'], ['chemistry', 'health'],
    ['business', 'math'], ['social', 'humanities'], ['social', 'media'], ['design', 'architecture'], ['earth', 'civil'], ['social', 'law']];

function mm_tags(string $text): array {
    static $cache = [];
    if (isset($cache[$text])) return $cache[$text];
    $t = [];
    foreach (MM_PATTERNS as $k => $re) if (preg_match($re, $text)) $t[$k] = true;
    if (isset($t['bioinformatics'])) unset($t['computing'], $t['biology']);
    if (count($t) > 1) unset($t['engineering']);
    return $cache[$text] = array_keys($t);
}

/** [DIRECT|RELATED|LOW|UNKNOWN, reason] */
function mm_relevance(string $degree, string $programme, string $field, ?string $studentArea): array {
    $a = mm_tags($degree);
    $b = mm_tags($programme) ?: mm_tags($field);
    if ($a && $b) {
        if (array_intersect($a, $b)) return ['DIRECT', 'Shared subject (' . implode(', ', array_intersect($a, $b)) . '); transcript prerequisites still need checking'];
        foreach ($a as $x) foreach ($b as $y) foreach (MM_RELATED as [$p, $q]) if (($x === $p && $y === $q) || ($x === $q && $y === $p)) return ['RELATED', "Related discipline ($x → $y); cross-field prerequisites need checking"];
        return ['LOW', 'No known subject relationship; not a priority recommendation'];
    }
    // one side has no keyword: fall back to the catalogue's subject areas (profile + programme)
    $pa = $field !== '' ? $field : (mp_subject_of($programme) ?? '');
    if ($studentArea && $pa !== '' && strcasecmp($studentArea, $pa) === 0) return ['RELATED', "Same subject area ($pa); prerequisites need checking"];
    return ['UNKNOWN', 'Not enough subject information'];
}

// ===================================================================== one student × one programme
/**
 * Every check for one programme: ['checks' => [[check, state pass|review|fail, reason]], 'relevance' => …, 'eligibility' => …].
 * Same order and meaning as eligibility.evaluate + intelligence.evaluate + automatic_rules.apply.
 */
function mm_evaluate(array $s, array $p, string $today): array {
    $checks = [];
    $put = function (string $k, string $state, string $why) use (&$checks) { $checks[$k] = ['check' => $k, 'state' => $state, 'reason' => $why]; };

    // --- CGPA
    $req = mm_gpa_requirement($p['cgpa_required'] ?? null);
    if ($req['state'] === 'missing' && preg_match('/c?gpa|\d{2}\s*%|\/100/i', (string)($p['requirements_text'] ?? ''))) $req = mm_gpa_requirement($p['requirements_text']);
    $grades = $s['_grades'];
    if ($req['state'] === 'no_stated_minimum') $put('gpa', 'pass', 'No minimum CGPA stated in the catalogue');
    elseif ($req['state'] === 'missing') $put('gpa', 'pass', 'No minimum CGPA saved for this programme — confirm on the university page');
    elseif ($req['state'] === 'parsed') {
        $g = $grades[$req['scale']] ?? null;
        if ($g) {
            $ok = $g['value'] >= $req['value'];
            $unit = $req['scale'] === 'percent' ? '%' : '';
            $put('gpa', $ok ? 'pass' : 'fail', "Student {$g['value']}$unit vs minimum {$req['value']}$unit ({$req['scale']} scale)");
            if ($g['state'] === 'inferred') $put('gpa_scale', 'review', 'The student\'s grade scale was assumed (' . $req['scale'] . ') — confirm on the transcript');
        } else {
            $have = $grades ? implode(' / ', array_map(fn($k, $g) => $g['value'] . ($k === 'percent' ? '%' : ($k === '4.0' ? ' (4.0)' : ' /' . ($g['scale'] ?? '?'))), array_keys($grades), $grades)) : 'no grade saved';
            $put('gpa', 'review', "Minimum is {$req['value']}" . ($req['scale'] === 'percent' ? '%' : ' on 4.0') . " but the student has $have — different or missing scale, check the transcript");
        }
        foreach ($req['notes'] ?? [] as $n) $put('country-specific CGPA', 'review', ucfirst($n) . ' — confirm the call that applies');
    } else $put('gpa', 'review', 'CGPA rule needs reading: ' . ($req['why'] ?? 'unclear') . ' — "' . mb_substr(mm_clean($p['cgpa_required'] ?? $p['requirements_text']), 0, 140) . '"');
    // the same field written differently by two saved admission calls ("[row 2] … [row 22] …")
    foreach (['cgpa_required', 'english_required'] as $f) if (preg_match_all('/\[row\s+\d+\]/i', (string)($p[$f] ?? '')) > 1) {
        $put($f === 'cgpa_required' ? 'gpa' : 'english', 'review', 'Several saved admission calls with different requirements — check which one applies to this intake');
        $checks['_conflict'] = true;
    }

    // --- English
    $opts = mm_english_options($p['english_required'] ?? null);
    $e = $s['_english'];
    if (!isset($checks['english'])) {
        $kinds = array_column($opts, 0);
        $ielts = array_values(array_filter(array_map(fn($o) => $o[0] === 'IELTS' ? $o[1] : null, $opts), fn($x) => $x !== null));
        $cefrReq = null; foreach ($opts as $o) if ($o[0] === 'CEFR') $cefrReq = $o[1];
        if (!$opts) $put('english', 'review', 'English requirement not saved — confirm the accepted certificates');
        elseif (in_array('NONE', $kinds, true)) $put('english', 'pass', 'The programme says no English certificate is needed');
        elseif ($e['moi'] && in_array('MOI', $kinds, true)) $put('english', 'pass', 'Student has MOI and the programme accepts MOI');
        elseif ($e['moi'] && in_array('LETTER', $kinds, true) && count($opts) === 1) $put('english', 'pass', 'Student has an MOI letter and the university accepts an English proficiency letter');
        elseif ($e['kind'] === 'IELTS' && $e['score'] !== null && $ielts) {
            if ($e['score'] >= min($ielts)) $put('english', 'pass', "IELTS {$e['score']} meets the stated IELTS " . min($ielts));
            elseif (count($opts) > 1) $put('english', 'review', "IELTS {$e['score']} is below " . min($ielts) . ' — check the other accepted certificates');
            else $put('english', 'fail', "IELTS {$e['score']} is below the only stated IELTS " . min($ielts));
        } elseif ($cefrReq && $e['cefr'] && strcmp((string)$e['cefr'], $cefrReq) >= 0) $put('english', 'pass', "Student level {$e['cefr']} meets $cefrReq");
        elseif (in_array('LETTER', $kinds, true) && count($opts) === 1) $put('english', 'review', 'University accepts an English proficiency letter — confirm the student can get one (MOI letter from the university)');
        else $put('english', 'review', 'Accepted: ' . implode(', ', array_map(fn($o) => $o[0] === 'LETTER' ? 'proficiency letter' : $o[0] . ($o[1] !== null ? ' ' . $o[1] : ''), $opts)) . ' — student: ' . ($e['kind'] ? $e['kind'] . ($e['score'] !== null ? ' ' . $e['score'] : '') : 'nothing saved'));
    }

    // --- subject
    $degree = mm_clean($s['_degree']);
    [$level, $why] = mm_relevance($degree, mm_clean($p['name']), mm_clean($p['field'] ?? ''), $s['_area']);
    $put('academic relevance', 'review', $why);

    // --- intake, extra conditions (free text is never auto-passed)
    $put('intake', 'review', 'Programme intake is not saved as a structured value — confirm the intended intake' . (mm_clean($s['intake'] ?? '') !== '' ? ' (student: ' . mm_clean($s['intake']) . ')' : ''));
    $extra = trim(mm_clean($p['requirements_text'] ?? '') . ' ' . mm_clean($p['notes'] ?? ''));
    $put('additional', 'review', $extra !== '' ? 'Read the saved requirements: "' . mb_substr($extra, 0, 160) . (mb_strlen($extra) > 160 ? '…' : '') . '"' : 'Other admission conditions not verified');
    if (preg_match('/\b(test|exam|interview|tolc|cent-?s|sat|gmat|gre)\b/i', $extra)) $put('exam', 'review', 'An entrance test / interview is mentioned');

    $conflict = !empty($checks['_conflict']); unset($checks['_conflict']);
    $states = array_column($checks, 'state', 'check');
    $failed = false;
    foreach ($states as $k => $st) if ($st === 'fail' && !($k === 'gpa' && ($states['gpa_scale'] ?? '') === 'review')) $failed = true;
    $elig = $failed ? 'NOT_ELIGIBLE' : (in_array('review', $states, true) || in_array('fail', $states, true) ? 'NEEDS_REVIEW' : 'ELIGIBLE');
    if ($elig === 'NEEDS_REVIEW' && !$conflict && in_array($level, ['DIRECT', 'RELATED'], true) && ($states['gpa'] ?? '') === 'pass' && !in_array('fail', $states, true)) $elig = 'MAY_BE_ELIGIBLE';
    $score = ($level === 'DIRECT' ? 40 : ($level === 'RELATED' ? 28 : 0)) + (($states['gpa'] ?? '') === 'pass' ? 25 : 0) + (($states['english'] ?? '') === 'pass' ? 15 : 0);
    return ['checks' => array_values($checks), 'states' => $states, 'relevance' => $level, 'eligibility' => $elig, 'conflict' => $conflict, 'score' => $score];
}

/**
 * One programme for one student, or null when it does not fit (other level, private university, unrelated subject,
 * a requirement clearly missed, removed from the catalogue). Groups: ready, direct, related, check (CGPA to confirm), closed.
 */
function mm_classify(array $s, array $p, string $today): ?array {
    $lvl = mm_level($s['_level']);
    if (!in_array($lvl, ['MASTER', 'BACHELOR', 'PHD'], true) || $lvl !== mm_level($p['degree_level'])) return null;
    $st = strtoupper(mm_clean($p['status']));
    if ($st === 'REMOVED') return null;
    $own = mb_strtolower(mm_clean($p['university_type'] ?? ''));
    if (!in_array($own, ['', 'public', 'state'], true)) return null;
    $ev = mm_evaluate($s, $p, $today);
    if (!in_array($ev['relevance'], ['DIRECT', 'RELATED'], true) || $ev['eligibility'] === 'NOT_ELIGIBLE') return null;
    if (in_array('fail', $ev['states'], true)) return null;
    $op = mm_date($p['application_opening_date'])['date'] ?? null;
    $dl = mm_date($p['deadline'])['date'] ?? null;
    $closed = in_array($st, ['CLOSE', 'CLOSED'], true) || ($dl && $dl < $today);
    $upcoming = !$closed && $op && $op > $today;
    $window = $op && $dl && $op <= $today && $today <= $dl;
    $link = mm_link($p['apply_link'] ?? null) ?: mm_link($p['university_apply_link'] ?? null);   // programme page, else the university's application portal
    $ready = !$closed && !$upcoming && $own !== '' && $ev['eligibility'] === 'ELIGIBLE' && !$ev['conflict'] && $st === 'OPEN' && $window && $link
        && !in_array('review', $ev['states'], true);
    $checks = $ev['checks'];
    if ($own === '') $checks[] = ['check' => 'Public ownership', 'state' => 'review', 'reason' => 'University type (public / private) not saved — set it in the Admissions Reader'];
    if (!$window) $checks[] = ['check' => 'Admission window', 'state' => 'review', 'reason' => $closed ? 'Saved status / deadline: closed — watch for the next call' : ($upcoming ? "Opens $op (saved date)" : 'An open window is not established from the saved dates' . ($st === 'OPEN' ? ' (status says OPEN)' : ''))];
    if (!$link) $checks[] = ['check' => 'Application link', 'state' => 'review', 'reason' => 'No saved application portal link'];
    $gpaPass = ($ev['states']['gpa'] ?? '') === 'pass';
    $group = $closed ? 'closed' : ($ready ? 'ready' : (!$gpaPass ? 'check' : strtolower($ev['relevance'])));
    $fee = mm_clean($p['apply_fee'] ?? '') ?: trim(implode(' ', array_filter([$p['fee_amount'] ?? null, $p['fee_currency'] ?? null], fn($x) => $x !== null && $x !== '')));
    // side by side: what the student has  ↔  what the programme asks  (state: pass = same / meets, review = check)
    $why = array_column($ev['checks'], 'reason', 'check');
    $g = $s['_grades']; $e = $s['_english'];
    $gTxt = $g ? implode(' / ', array_map(fn($k, $x) => $x['value'] . ($k === 'percent' ? '%' : ($k === '4.0' ? ' / 4' : '')), array_keys($g), $g)) : 'not saved';
    $eTxt = $e['kind'] ? trim($e['kind'] . ' ' . ($e['score'] ?? '')) . ($e['moi'] && $e['kind'] !== 'MOI' ? ' + MOI' : '') : ($e['moi'] ? 'MOI' : 'not saved');
    $compare = [
        ['what' => 'Level', 'student' => mm_level($s['_level']), 'programme' => mm_level($p['degree_level']), 'state' => 'pass', 'note' => 'Same level'],
        ['what' => 'Subject', 'student' => (string)$s['_degree'], 'programme' => (string)$p['name'], 'state' => $ev['relevance'] === 'DIRECT' ? 'pass' : 'review', 'note' => $why['academic relevance'] ?? ''],
        ['what' => 'CGPA', 'student' => $gTxt, 'programme' => mm_clean($p['cgpa_required']) ?: 'not stated', 'state' => $ev['states']['gpa'] ?? 'review', 'note' => $why['gpa'] ?? ''],
        ['what' => 'English', 'student' => $eTxt, 'programme' => mm_clean($p['english_required']) ?: 'not stated', 'state' => $ev['states']['english'] ?? 'review', 'note' => $why['english'] ?? ''],
        ['what' => 'Admission', 'student' => 'Intake ' . (mm_clean($s['intake'] ?? '') ?: '—'), 'programme' => trim((mm_clean($p['status']) ?: 'status ?') . ' · opens ' . (mm_clean($p['application_opening_date']) ?: '?') . ' · deadline ' . (mm_clean($p['deadline']) ?: '?')),
         'state' => $window && !$closed ? 'pass' : 'review', 'note' => $closed ? 'Closed — next call' : ($upcoming ? 'Opens later' : ($window ? 'Open now (saved dates)' : 'Open window not confirmed'))],
    ];
    // fit 0–100: subject 40 / 28, CGPA 25, English 15, open now 10, apply link 10
    $fit = ($ev['relevance'] === 'DIRECT' ? 40 : 28) + (($ev['states']['gpa'] ?? '') === 'pass' ? 25 : 0) + (($ev['states']['english'] ?? '') === 'pass' ? 15 : 0)
         + ($window && !$closed ? 10 : 0) + ($link ? 10 : 0);
    return [
        'programme_id' => (int)$p['id'], 'university_id' => (int)$p['university_id'], 'university' => $p['university_name'], 'programme' => $p['name'],
        'city' => $p['city'] ?? null, 'ownership' => $p['university_type'] ?? null, 'degree_level' => $p['degree_level'], 'language' => $p['language'] ?? null,
        'opening' => $p['application_opening_date'], 'deadline' => $p['deadline'], 'status' => $p['status'], 'application_fee' => $fee ?: null,
        'cgpa_required' => $p['cgpa_required'], 'english_required' => $p['english_required'], 'requirements' => $p['requirements_text'], 'notes' => $p['notes'],
        'portal_name' => $p['portal_name'], 'portal_link' => $link, 'website' => mm_link($p['website'] ?? null), 'source_sheet' => $p['source_sheet'],
        'updated_at' => $p['updated_at'], 'last_read_at' => $p['last_read_at'] ?? null,
        'relevance' => $ev['relevance'], 'eligibility' => $ev['eligibility'], 'score' => $ev['score'], 'ready' => $ready, 'closed' => $closed, 'upcoming' => $upcoming,
        'group' => $group, 'checks' => $checks, 'compare' => $compare, 'fit' => $fit,
        'shortlist_status' => match ($group) { 'ready' => 'Recorded ready (verify current call)', 'closed' => 'Closed / next call watchlist', 'check' => 'CGPA to confirm',
            default => $upcoming ? 'Upcoming / verify requirements' : 'Academic candidate / verification required' },
    ];
}

// ===================================================================== data access
/** Country code(s) of the catalogue for a student's country name ('' = none). */
function mm_catalogue_code(?string $country): ?string {
    static $map = null;
    if ($map === null) { $map = []; try { foreach (q('SELECT code, name FROM ur_countries')->fetchAll() as $r) $map[mm_country($r['name'])] = $r['code']; } catch (Throwable) {} }
    return $map[mm_country($country)] ?? null;
}

/** All programmes of one catalogue country, with their university (cached per request). */
function mm_catalogue(string $code): array {
    static $cache = [];
    if (isset($cache[$code])) return $cache[$code];
    $uc = array_column(db()->query('PRAGMA table_info(ur_universities)')->fetchAll(), 'name');
    $extra = in_array('apply_link', $uc, true) ? ', u.apply_link AS university_apply_link, u.intakes AS university_intakes, u.status AS university_status' : '';
    return $cache[$code] = q("SELECT p.*, u.name AS university_name, u.type AS university_type, u.city, u.website$extra
        FROM ur_programs p JOIN ur_universities u ON u.id = p.university_id
        WHERE p.country_code = ? AND COALESCE(p.status, '') != 'REMOVED' ORDER BY u.name, p.name", [$code])->fetchAll();
}

/** A student row ready for matching: sheet values + profile + the values the rules use, each with where it came from. */
function mm_student(array $s): array {
    $p = mp_ready() ? mp_get((int)$s['id']) : null;
    $src = $p ? (json_decode((string)($p['sources'] ?? ''), true) ?: []) : [];
    $s['_profile'] = $p;
    $s['_level'] = ($s['_level_override'] ?? null) ?: (($p['target_level'] ?? null) ?: ($s['program_level'] ?? ''));
    $s['_degree'] = trim(implode(' ', array_filter([($p['degree_title'] ?? null) ?: ($s['last_degree'] ?? ''), $p['degree_major'] ?? null])));
    $s['_area'] = ($p['degree_field'] ?? null) ?: mp_subject_of((string)$s['_degree']);
    $s['_grades'] = mm_student_grades($s);
    $s['_english'] = mm_student_english($s);
    $s['_from'] = [
        'degree' => ($p['degree_title'] ?? null) ? ($src['degree_title']['from'] ?? 'profile') : 'Student sheet',
        'level' => !empty($s['_level_override']) ? 'chosen on this page (not saved)' : (($p['target_level'] ?? null) ? ($src['target_level']['from'] ?? 'profile') : 'Student sheet'),
    ];
    $s['display_name'] = mm_clean($s['name']) !== '' && !preg_match('/^Student\s*\d+$/i', (string)$s['name']) ? $s['name'] : (trim(mm_clean($s['first_name'] ?? '') . ' ' . mm_clean($s['last_name'] ?? '')) ?: ('Student #' . $s['id']));
    return $s;
}

/** Notes of the country (no-course subjects, package rules) that concern this student. */
function mm_notes(string $code, array $s): array {
    static $cache = [];
    if (!isset($cache[$code])) { try { $cache[$code] = q('SELECT kind, subject, note FROM ur_country_notes WHERE country_code = ? ORDER BY id', [$code])->fetchAll(); } catch (Throwable) { $cache[$code] = []; } }
    $rows = $cache[$code];
    $deg = ' ' . mb_strtolower((string)$s['_degree']) . ' ';
    $out = ['warnings' => [], 'package' => [], 'rules' => []];
    $words = fn(string $t) => array_filter(preg_split('/[^a-z0-9]+/', mb_strtolower($t)) ?: [], fn($w) => strlen($w) > 2 && !in_array($w, ['and', 'the', 'field', 'related', 'studies', 'study', 'technology', 'sciences', 'science'], true));
    $hit = function (?string $subject) use ($deg, $words): bool {
        if (!$subject || trim($deg) === '') return false;
        foreach (preg_split('/\s*\/\s*/', $subject) ?: [] as $part) { $w = $words($part); if ($w && count(array_filter($w, fn($x) => str_contains($deg, $x))) === count($w)) return true; }
        return false;
    };
    foreach ($rows as $r) {
        if ($r['kind'] === 'no_course' && $hit($r['subject'])) $out['warnings'][] = $r['subject'] . ': ' . $r['note'];
        elseif ($r['kind'] === 'no_option' && $hit($r['subject'])) $out['warnings'][] = $r['subject'] . ': ' . ($r['note'] ?: 'No option available');
        elseif (in_array($r['kind'], ['package', 'package_30_only', 'package_no_refund'], true) && $hit($r['subject'])) $out['package'][] = $r['subject'] . ' — ' . $r['note'];
        elseif ($r['kind'] === 'package_rule') $out['rules'][] = $r['note'];
    }
    return $out;
}

/** The full report for one student (as premium_match.report). */
function mm_report(array $student, ?string $today = null): array {
    $today ??= mm_today();
    $s = mm_student($student);
    $code = mm_catalogue_code($s['country'] ?? '');
    $groups = ['ready' => [], 'direct' => [], 'related' => [], 'check' => [], 'closed' => []];
    $rows = $code ? mm_catalogue($code) : [];
    $sameLevel = 0;
    foreach ($rows as $p) {
        if (mm_level($s['_level']) === mm_level($p['degree_level'])) $sameLevel++;
        $x = mm_classify($s, $p, $today);
        if ($x) $groups[$x['group']][] = $x;
    }
    foreach ($groups as &$g) usort($g, fn($a, $b) => [-$a['fit'], mm_date($a['deadline'])['date'] ?? '9999', $a['university'], $a['programme']] <=> [-$b['fit'], mm_date($b['deadline'])['date'] ?? '9999', $b['university'], $b['programme']]);
    unset($g);
    $usort = fn(array $l) => count(array_unique(array_column($l, 'university_id')));
    return [
        'student' => $s, 'country_code' => $code, 'as_of' => $today, 'groups' => $groups,
        'counts' => array_map('count', $groups), 'universities' => $usort(array_merge($groups['ready'], $groups['direct'], $groups['related'], $groups['check'])),
        'catalogue_count' => count($rows), 'same_level_count' => $sameLevel,
        'notes' => $code ? mm_notes($code, $s) : ['warnings' => [], 'package' => [], 'rules' => []],
        'missing' => mm_missing($s),
        'source' => 'Portal database only: the recorded requirements and dates in the Admissions Reader catalogue, not checked live on the university sites.',
    ];
}

/** What the Match Maker would need but does not have for this student. */
function mm_missing(array $s): array {
    $m = [];
    if (!in_array(mm_level($s['_level']), ['MASTER', 'BACHELOR', 'PHD'], true)) $m[] = 'Level (MS / BS)';
    if (trim((string)$s['_degree']) === '') $m[] = 'Last degree';
    if (!$s['_grades']) $m[] = 'CGPA / percentage';
    if (!$s['_english']['kind'] && !$s['_english']['moi']) $m[] = 'English test or MOI';
    return $m;
}

/** Students this person may see (scope_sql), optionally one country / a search. */
function mm_students(array $u, string $country = '', string $search = '', int $id = 0): array {
    [$w, $p] = scope_sql($u, 's');
    $sql = "SELECT s.* FROM students s WHERE $w AND LOWER(COALESCE(s.student_status, 'active')) NOT IN ('inactive', 'disabled')";
    if ($country !== '') { $sql .= ' AND LOWER(TRIM(COALESCE(s.country, \'\'))) = ?'; $p[] = mb_strtolower($country); }
    if ($search !== '') { $sql .= ' AND (LOWER(s.name) LIKE ? OR LOWER(COALESCE(s.last_degree, \'\')) LIKE ? OR CAST(s.id AS TEXT) = ?)'; $like = '%' . mb_strtolower($search) . '%'; array_push($p, $like, $like, $search); }
    if ($id) { $sql .= ' AND s.id = ?'; $p[] = $id; }
    return q($sql . ' ORDER BY s.country, s.name', $p)->fetchAll();
}

/**
 * Every student × catalogue (as catalogue457.bulk): counts per student. Matches are not kept in memory (400 students
 * give ~25 000 rows): pass $onMatch to receive each one (the exports write them straight out).
 */
function mm_bulk(array $students, ?string $today = null, ?callable $onMatch = null, bool $withClosed = true): array {
    $today ??= mm_today();
    $t0 = microtime(true);
    $per = []; $pairs = 0; $total = ['ready' => 0, 'direct' => 0, 'related' => 0, 'check' => 0, 'closed' => 0];
    foreach ($students as $st) {
        $r = mm_report($st, $today);
        $pairs += $r['same_level_count'];
        foreach ($r['counts'] as $k => $n) $total[$k] += $n;
        $s = $r['student'];
        $per[] = ['id' => (int)$st['id'], 'name' => $s['display_name'], 'country' => $st['country'], 'level' => mm_level($s['_level']), 'degree' => $s['_degree'],
                  'grades' => $s['_grades'], 'counts' => $r['counts'], 'universities' => $r['universities'], 'missing' => $r['missing'], 'code' => $r['country_code'],
                  'warnings' => $r['notes']['warnings'], 'officer' => $st['frontend_officer_name'] ?? null, 'serial' => $st['sheet_sr'] ?? null];
        if ($onMatch) foreach ($r['groups'] as $g => $list) {
            if ($g === 'closed' && !$withClosed) continue;
            foreach ($list as $x) $onMatch($x + ['student_id' => (int)$st['id'], 'student_name' => $s['display_name'], 'serial' => $st['sheet_sr'] ?? null, 'country' => $st['country']]);
        }
        unset($r, $s);
    }
    return ['as_of' => $today, 'students' => $per, 'totals' => $total, 'pairs' => $pairs, 'seconds' => round(microtime(true) - $t0, 2)];
}

// ===================================================================== exports
const MM_EXPORT_FIELDS = ['shortlist_status' => 'Shortlist status', 'fit' => 'Fit %', 'relevance' => 'Relevance', 'university' => 'University', 'programme' => 'Programme',
    'degree_level' => 'Level', 'status' => 'Status', 'opening' => 'Opening', 'deadline' => 'Deadline', 'application_fee' => 'Application fee',
    'cgpa_required' => 'CGPA required', 'english_required' => 'English', 'requirements' => 'Requirements', 'notes' => 'Notes', 'city' => 'City',
    'portal_name' => 'Portal', 'portal_link' => 'Apply link', 'checks_text' => 'What to check', 'source_sheet' => 'Source', 'updated_at' => 'Updated'];

function mm_checks_text(array $x): string {
    return implode(' | ', array_map(fn($c) => strtoupper($c['state']) . ' ' . $c['check'] . ': ' . $c['reason'], array_filter($x['checks'], fn($c) => $c['state'] !== 'pass')));
}
function mm_row(array $x, array $keys): array {
    $x['checks_text'] = mm_checks_text($x);
    return array_map(fn($k) => ($v = $x[$k] ?? '') === null ? '' : (is_bool($v) ? ($v ? 'yes' : 'no') : (string)$v), $keys);
}
/** CSV cell that a spreadsheet never runs as a formula. */
function mm_csv_safe(string $v): string { return preg_match('/^\s*[=+\-@]/', $v) ? "'" . $v : $v; }

function mm_group_label(string $g): string {
    return ['ready' => 'Recorded ready', 'direct' => 'Direct subject match', 'related' => 'Related subject', 'check' => 'CGPA to confirm', 'closed' => 'Closed — next call watchlist'][$g] ?? $g;
}

/** Excel sheets for one student's report. */
function mm_report_sheets(array $r): array {
    $s = $r['student']; $keys = array_keys(MM_EXPORT_FIELDS);
    $prof = [['Student #', (string)$s['id']], ['Name', $s['display_name']], ['Country', (string)$s['country']], ['Level', mm_level($s['_level'])],
        ['Last degree', (string)$s['_degree']], ['Subject area', (string)$s['_area']],
        ['CGPA', implode(' / ', array_map(fn($k, $g) => $g['value'] . ($k === 'percent' ? '%' : ' (' . $k . ')') . ' — ' . $g['from'], array_keys($s['_grades']), $s['_grades']))],
        ['English', ($s['_english']['kind'] ?? '') . ' ' . ($s['_english']['score'] ?? '') . ($s['_english']['moi'] ? ' (MOI)' : '')],
        ['As of', $r['as_of']], ['Source', $r['source']]];
    $sheets = [['name' => 'Student', 'title' => 'Match Maker — ' . $s['display_name'], 'subtitle' => $r['as_of'], 'headers' => ['Field', 'Value'], 'rows' => $prof, 'wrap' => [1]]];
    foreach ($r['groups'] as $g => $list) {
        $sheets[] = ['name' => mb_substr(mm_group_label($g), 0, 31), 'title' => mm_group_label($g), 'subtitle' => count($list) . ' programmes', 'headers' => array_values(MM_EXPORT_FIELDS),
            'rows' => array_map(fn($x) => mm_row($x, $keys), $list), 'freeze_cols' => 4, 'filter' => true, 'wrap' => [10, 11, 12, 16]];
    }
    return $sheets;
}

// ===================================================================== saved runs (migration 034)
function mm_runs_ready(): bool {
    static $ok = null;
    if ($ok === null) { try { q('SELECT 1 FROM mm_results LIMIT 1'); $ok = true; } catch (Throwable) { $ok = false; } }
    return $ok;
}

/**
 * Run the Match Maker and save the result: scope 'student' (value = student id), 'country' (value = country name) or 'all'.
 * Each student's previous saved result is replaced. Closed calls are counted, not saved (they are not a shortlist).
 */
function mm_run(array $u, string $scope, string $value = ''): array {
    if (!mm_runs_ready()) return ['ok' => false, 'error' => 'The Match Maker tables are not set up yet (migration 034).'];
    @set_time_limit(600);
    $students = match ($scope) {
        'student' => mm_students($u, '', '', (int)$value),
        'country' => mm_students($u, $value),
        default   => mm_students($u),
    };
    if (!$students) return ['ok' => false, 'error' => 'No student found for this choice.'];
    $t0 = microtime(true);
    $label = match ($scope) { 'student' => 'Student: ' . ($students[0]['name'] ?? $value), 'country' => 'Country: ' . $value, default => 'All students' };
    q('INSERT INTO mm_runs (scope, scope_value, label, students, matches, started_by, started_at) VALUES (?, ?, ?, ?, 0, ?, ?)', [$scope, $value, $label, count($students), (int)$u['id'], now()]);
    $runId = (int)db()->lastInsertId();
    $cols = ['run_id', 'student_id', 'programme_id', 'university_id', 'university', 'programme', 'grp', 'relevance', 'fit', 'status', 'deadline', 'apply_link', 'compare', 'checks', 'created_at'];
    $buf = []; $total = 0; $now = now();
    $flush = function () use (&$buf, $cols) {
        if (!$buf) return;
        $ph = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
        q('INSERT INTO mm_results (' . implode(', ', $cols) . ') VALUES ' . implode(', ', array_fill(0, count($buf), $ph)), array_merge(...$buf));
        $buf = [];
    };
    $pdo = db();
    $pdo->beginTransaction();
    try {
        foreach (array_chunk(array_map(fn($s) => (int)$s['id'], $students), 300) as $ids) q('DELETE FROM mm_results WHERE student_id IN (' . implode(',', $ids) . ')');
        foreach (array_chunk(array_map(fn($s) => (int)$s['id'], $students), 300) as $ids) q('DELETE FROM mm_student_runs WHERE student_id IN (' . implode(',', $ids) . ')');
        $sum = mm_bulk($students, null, function ($x) use (&$buf, &$total, $runId, $now, $flush) {
            $buf[] = [$runId, $x['student_id'], $x['programme_id'], $x['university_id'], $x['university'], $x['programme'], $x['group'], $x['relevance'], $x['fit'],
                      $x['status'], $x['deadline'], $x['portal_link'], json_encode($x['compare'], JSON_UNESCAPED_UNICODE), json_encode($x['checks'], JSON_UNESCAPED_UNICODE), $now];
            $total++;
            if (count($buf) >= 100) $flush();
        }, false);
        $flush();
        $ins = $pdo->prepare('INSERT INTO mm_student_runs (student_id, run_id, ready, direct, related, check_n, closed, universities, missing, warnings, ran_at) VALUES (?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($sum['students'] as $x) $ins->execute([$x['id'], $runId, $x['counts']['ready'], $x['counts']['direct'], $x['counts']['related'], $x['counts']['check'], $x['counts']['closed'],
            $x['universities'], implode(', ', $x['missing']), implode(' · ', $x['warnings']), $now]);
        q('UPDATE mm_runs SET matches = ?, finished_at = ?, seconds = ? WHERE id = ?', [$total, now(), round(microtime(true) - $t0, 1), $runId]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        try { q('UPDATE mm_runs SET finished_at = ?, label = ? WHERE id = ?', [now(), $label . ' — failed: ' . mb_substr($e->getMessage(), 0, 120), $runId]); } catch (Throwable) {}
        return ['ok' => false, 'error' => 'The run stopped: ' . $e->getMessage()];
    }
    log_action('Match Maker run — ' . $label . ': ' . count($students) . ' students, ' . $total . ' matches');
    return ['ok' => true, 'run' => $runId, 'students' => count($students), 'matches' => $total, 'seconds' => round(microtime(true) - $t0, 1), 'label' => $label];
}

/** A student's saved shortlist, grouped by university (best fit first). */
function mm_saved(int $sid): array {
    if (!mm_runs_ready()) return [];
    $rows = q('SELECT * FROM mm_results WHERE student_id = ? ORDER BY fit DESC, university, programme', [$sid])->fetchAll();
    $by = [];
    foreach ($rows as $r) {
        $r['compare'] = json_decode((string)$r['compare'], true) ?: [];
        $r['checks'] = json_decode((string)$r['checks'], true) ?: [];
        $by[$r['university']][] = $r;
    }
    return $by;
}
