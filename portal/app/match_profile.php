<?php
declare(strict_types=1);

/**
 * Matchmaker profile: one row per student in student_match_profiles (migration 031), in text and numbers — the data the
 * Matchmaker compares with the university catalogue (ur_programs: country, MASTER/BACHELOR, field, cgpa_required,
 * english_required, deadlines).
 *
 * Where each value comes from (first one that has it wins; every value keeps its source):
 *   1. staff        a value an officer corrected on OCR → student (never overwritten by a rebuild)
 *   2. passport     the machine-readable lines of the passport (check digits tested): date of birth, sex, nationality, expiry
 *   3. documents    AI reads the OCR'd documents of the student (the OCR / assistant keys) and fills the profile;
 *                   without AI, the "label: value" details of each document are used
 *   4. sheet        the student's sheet values (country, MS/BS, intake, last degree, GPA, IELTS) when no document has it
 * Then: CGPA → 4.0 scale and percentage, English → CEFR level, age, intake month, years since graduation,
 * and the subject in the catalogue's own words (Engineering, Informatics, Business & Economics …).
 * Nothing is ever invented: a value that is not on a document or in the sheet stays empty and is listed as missing.
 */

require_once __DIR__ . '/ocr.php';
require_once __DIR__ . '/ocr_fields.php';

/** key => [label, type (text | num | int | date), group] — the columns of student_match_profiles, in order. */
const MP_FIELDS = [
    'target_country'        => ['Target country', 'text', 'Target'],
    'target_level'          => ['Target level (MASTER / BACHELOR)', 'text', 'Target'],
    'intake'                => ['Intake', 'text', 'Target'],
    'intake_month'          => ['Intake (YYYY-MM)', 'text', 'Target'],
    'highest_level'         => ['Highest education', 'text', 'Last degree'],
    'degree_title'          => ['Degree', 'text', 'Last degree'],
    'degree_field'          => ['Subject area (catalogue)', 'text', 'Last degree'],
    'degree_major'          => ['Major / specialisation', 'text', 'Last degree'],
    'institution'           => ['University / institute', 'text', 'Last degree'],
    'institution_country'   => ['Country of the degree', 'text', 'Last degree'],
    'graduation_year'       => ['Year of graduation', 'int', 'Last degree'],
    'degree_years'          => ['Degree length (years)', 'num', 'Last degree'],
    'cgpa'                  => ['CGPA (as written)', 'num', 'Grades'],
    'cgpa_scale'            => ['CGPA out of', 'num', 'Grades'],
    'cgpa_4'                => ['CGPA on 4.0', 'num', 'Grades'],
    'percentage'            => ['Degree percentage', 'num', 'Grades'],
    'inter_percent'         => ['Intermediate %', 'num', 'Grades'],
    'matric_percent'        => ['Matric %', 'num', 'Grades'],
    'english_test'          => ['English test (IELTS / PTE / TOEFL / Duolingo / MOI)', 'text', 'English'],
    'english_overall'       => ['English overall score', 'num', 'English'],
    'english_listening'     => ['Listening', 'num', 'English'],
    'english_reading'       => ['Reading', 'num', 'English'],
    'english_writing'       => ['Writing', 'num', 'English'],
    'english_speaking'      => ['Speaking', 'num', 'English'],
    'english_cefr'          => ['CEFR level', 'text', 'English'],
    'english_test_date'     => ['Test date', 'date', 'English'],
    'moi'                   => ['Medium of instruction English (MOI letter)', 'int', 'English'],
    'date_of_birth'         => ['Date of birth', 'date', 'Personal'],
    'age'                   => ['Age', 'int', 'Personal'],
    'gender'                => ['Gender', 'text', 'Personal'],
    'nationality'           => ['Nationality', 'text', 'Personal'],
    'passport_expiry'       => ['Passport expiry', 'date', 'Personal'],
    'work_experience_years' => ['Work experience (years)', 'num', 'Experience'],
    'work_summary'          => ['Work experience', 'text', 'Experience'],
    'skills'                => ['Skills', 'text', 'Experience'],
    'gap_years'             => ['Years since graduation', 'num', 'Experience'],
];
/** Worked out from other values, not read. */
const MP_DERIVED = ['intake_month', 'cgpa_4', 'english_cefr', 'age', 'gap_years'];

/** Subject areas exactly as the university catalogue writes them (ur_programs.field). */
const MP_SUBJECTS = ['Engineering', 'Informatics', 'Business & Economics', 'Social Sciences', 'Architecture & Construction', 'Education',
    'Life Sciences', 'Humanities', 'Chemistry', 'Mathematics', 'Environment & Natural Resources', 'Arts & Design', 'Physics',
    'Earth Sciences & Mining', 'Agriculture', 'Sport & Health', 'Media & Communication', 'Law', 'Forestry'];

/** Subject keywords, checked in this order (so "software engineering" is Informatics and "biochemistry" is Life Sciences). */
const MP_SUBJECT_WORDS = [
    'Informatics' => '/\b(computer|software|bs ?cs|bscs|bs ?it|bsit|\bcs\b|\bit\b|information tech|data science|artificial intelligence|\bai\b|cyber|computing|informatics|\bics\b)/i',
    'Business & Economics' => '/\b(bba|mba|business|commerce|b\.? ?com|bcom|accounting|accountancy|finance|economics|marketing|management|banking|supply chain|human resource|\bhrm?\b)/i',
    'Life Sciences' => '/\b(biochem|biotech|biology|microbio|zoology|botany|genetic|molecular|pharm|mbbs|medical|medicine|nursing|bioinformatics|life science|fsc ?- ?medical|pre-?medical)/i',
    'Sport & Health' => '/\b(dpt|physiotherap|physical therapy|nutrition|public health|sport|health science|dietetic)/i',
    'Architecture & Construction' => '/\b(architect|construction|urban|town planning|city planning)/i',
    'Earth Sciences & Mining' => '/\b(geolog|mining|petroleum|earth science|geograph|geophysic)/i',
    'Environment & Natural Resources' => '/\b(environment)/i',
    'Engineering' => '/\b(engineer|electrical|mechanical|civil|electronic|telecom|mechatronic|chemical eng|industrial|automotive|aerospace|\bb\.? ?e\b|b\.? ?sc eng|\bbsc? ?eng)/i',
    'Chemistry' => '/\b(chemistry|chemical)/i',
    'Mathematics' => '/\b(math|statistic|actuarial)/i',
    'Physics' => '/\b(physics)/i',
    'Media & Communication' => '/\b(media|mass comm|journalism|communication)/i',
    'Social Sciences' => '/\b(psycholog|sociolog|political|international relation|social work|public admin|criminology|anthropolog|development studies|gender studies)/i',
    'Education' => '/\b(education|b\.? ?ed\b|m\.? ?ed\b|teaching)/i',
    'Law' => '/\b(llb|llm|\blaw\b|legal)/i',
    'Humanities' => '/\b(english|literature|linguistic|history|philosophy|islamic|urdu|language|arabic|persian|religio)/i',
    'Arts & Design' => '/\b(fine art|design|fashion|textile|graphic|music|film)/i',
    'Agriculture' => '/\b(agricult|agronom|horticult|food science|food tech|veterinar|dvm|animal science|soil)/i',
    'Forestry' => '/\b(forest)/i',
];

function mp_ready(): bool {
    static $ok = null;
    if ($ok === null) {
        try { q('SELECT 1 FROM student_match_profiles LIMIT 1'); $ok = true; } catch (Throwable) { $ok = false; }
    }
    return $ok;
}

/** Subject areas: the catalogue's list, plus any other field the catalogue uses now. */
function mp_subjects(): array {
    static $list = null;
    if ($list !== null) return $list;
    $list = MP_SUBJECTS;
    try { foreach (q("SELECT DISTINCT field FROM ur_programs WHERE COALESCE(field, '') != ''")->fetchAll(PDO::FETCH_COLUMN) as $f) if (!in_array($f, $list, true)) $list[] = (string)$f; } catch (Throwable) {}
    return $list;
}

function mp_subject_of(string $text): ?string {
    $t = ' ' . $text . ' ';
    foreach (mp_subjects() as $s) if (strcasecmp(trim($text), $s) === 0) return $s;
    foreach (MP_SUBJECT_WORDS as $s => $re) if (preg_match($re, $t)) return $s;
    return null;
}

/** MASTER / BACHELOR for the student's MS / BS. */
function mp_level_of(?string $v): ?string {
    $v = strtoupper(trim((string)$v));
    if ($v === '') return null;
    if (preg_match('/^(MS|MSC|MA|MPHIL|MASTER|MBA|M\.?S)/', $v) || str_contains($v, 'MASTER')) return 'MASTER';
    if (preg_match('/^(BS|BSC|BA|BACHELOR|B\.?S)/', $v) || str_contains($v, 'BACHELOR')) return 'BACHELOR';
    if (str_contains($v, 'PHD') || str_contains($v, 'DOCTOR')) return 'PHD';
    return null;
}

/** "Bachelor", "Master", "Intermediate" … from a degree name. */
function mp_education_level(string $title): ?string {
    $t = strtolower($title);
    return match (true) {
        (bool)preg_match('/\b(ph\.? ?d|doctor of philosophy)\b/', $t) => 'PhD',
        (bool)preg_match('/\b(m\.? ?phil|ms\b|m\.? ?sc|master|mba|m\.? ?a\b|m\.? ?com|llm|m\.? ?ed)/', $t) => 'Master',
        (bool)preg_match('/\b(bs\b|bs[a-z]|b\.? ?sc|bachelor|bba|b\.? ?a\b|b\.? ?com|bcom|b\.? ?e\b|llb|dpt|mbbs|pharm|b\.? ?ed|bds|dvm)/', $t) => 'Bachelor',
        (bool)preg_match('/\b(hnd|diploma|dae)\b/', $t) => 'Diploma',
        (bool)preg_match('/\b(f\.? ?sc|ics|i\.? ?com|f\.? ?a\b|intermediate|hssc|a.?level)/', $t) => 'Intermediate',
        (bool)preg_match('/\b(matric|ssc|o.?level)/', $t) => 'Matric',
        default => null,
    };
}

/** Typical length of a Pakistani degree, when the documents do not say it. */
function mp_degree_years(string $title): ?float {
    $t = strtolower($title);
    return match (true) {
        (bool)preg_match('/\b(mbbs|dpt|pharm|llb|dvm|bds|b\.? ?arch|barch)/', $t) => 5.0,
        (bool)preg_match('/\b(bs\b|bs[a-z]|bba|b\.? ?e\b|bachelor of (science|engineering|business))/', $t) => 4.0,
        (bool)preg_match('/\b(b\.? ?sc|b\.? ?a\b|b\.? ?com|bcom)\b/', $t) => 2.0,
        (bool)preg_match('/\b(m\.? ?phil|ms\b|mba)/', $t) => 2.0,
        default => null,
    };
}

function mp_num(mixed $v): ?float {
    if ($v === null || is_bool($v)) return null;
    if (is_int($v) || is_float($v)) return (float)$v;
    $s = str_replace(',', '.', trim((string)$v));
    if (!preg_match('/-?\d+(\.\d+)?/', $s, $m)) return null;
    return (float)$m[0];
}

/** Any written date → Y-m-d (Pakistani documents write day first). */
function mp_date(mixed $v): ?string {
    $s = trim((string)$v);
    if ($s === '') return null;
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})/', $s, $m)) return checkdate((int)$m[2], (int)$m[3], (int)$m[1]) ? sprintf('%04d-%02d-%02d', $m[1], $m[2], $m[3]) : null;
    if (preg_match('/^(\d{1,2})[\/.\-](\d{1,2})[\/.\-](\d{2,4})$/', $s, $m)) {
        $y = (int)$m[3]; if ($y < 100) $y += $y > (int)date('y') + 15 ? 1900 : 2000;
        return checkdate((int)$m[2], (int)$m[1], $y) ? sprintf('%04d-%02d-%02d', $y, $m[2], $m[1]) : null;
    }
    $t = strtotime(preg_replace('/(\d)(st|nd|rd|th)\b/i', '$1', $s) ?? $s);
    return $t ? date('Y-m-d', $t) : null;
}

/** "Sep 2027", "Fall 2026", "2027", "46631" (Excel) → YYYY-MM. */
function mp_intake_month(?string $v): ?string {
    $s = trim((string)$v);
    if ($s === '') return null;
    if (preg_match('/^\d{5}(\.0)?$/', $s)) return date('Y-m', (int)(((int)$s - 25569) * 86400));
    $season = ['fall' => '09', 'autumn' => '09', 'winter' => '02', 'spring' => '03', 'summer' => '06'];
    if (preg_match('/(\d{4})/', $s, $y)) {
        $sl = strtolower($s);
        foreach ($season as $k => $mm) if (str_contains($sl, $k)) return $y[1] . '-' . $mm;
        $t = strtotime('1 ' . preg_replace('/\d{4}/', '', $s) . ' ' . $y[1]);
        if ($t && preg_match('/[a-z]{3}/i', $s)) return date('Y-m', $t);
        return $y[1] . '-09';   // only a year: the usual September start
    }
    return null;
}

/** IELTS-type band or score → CEFR level (B1 / B2 / C1 / C2). */
function mp_cefr(?string $test, ?float $overall): ?string {
    if ($overall === null) return null;
    $t = strtoupper((string)$test);
    $bands = match (true) {
        str_contains($t, 'PTE')   => [[85, 'C2'], [76, 'C1'], [59, 'B2'], [43, 'B1'], [30, 'A2']],
        str_contains($t, 'TOEFL') => [[114, 'C2'], [95, 'C1'], [72, 'B2'], [42, 'B1']],
        str_contains($t, 'DUOLINGO') || str_contains($t, 'DET') => [[140, 'C2'], [120, 'C1'], [95, 'B2'], [65, 'B1']],
        default => $overall <= 9 ? [[8.5, 'C2'], [7.0, 'C1'], [5.5, 'B2'], [4.0, 'B1'], [3.0, 'A2']] : [],
    };
    foreach ($bands as [$min, $lvl]) if ($overall >= $min) return $lvl;
    return $bands ? 'A2' : null;
}

/** [cgpa_4, percentage] from what is known (mixed scales are common: 3.41, 0.75 = 75 %, 78 %). */
function mp_grade(?float $cgpa, ?float $scale, ?float $pct): array {
    $c4 = null;
    if ($cgpa !== null && $cgpa > 0) {
        if ($scale && $scale > 0) $c4 = $cgpa / $scale * 4;
        elseif ($cgpa <= 1) $pct ??= $cgpa * 100;
        elseif ($cgpa <= 4) $c4 = $cgpa;
        elseif ($cgpa <= 5) $c4 = $cgpa / 5 * 4;
        elseif ($cgpa <= 10) $c4 = $cgpa / 10 * 4;
        elseif ($cgpa <= 100) $pct ??= $cgpa;
    }
    if ($c4 === null && $pct !== null && $pct > 0 && $pct <= 100) $c4 = $pct / 25;   // straight-line conversion
    return [$c4 !== null ? round(min(4, $c4), 2) : null, $pct !== null ? round($pct, 1) : null];
}

/** "Obtained 850 / Total 1100" → 77.3 */
function mp_marks_percent(array $fields): ?float {
    $ob = null; $tot = null; $pct = null;
    foreach ($fields as $f) {
        $l = strtolower((string)$f['label']); $v = (string)$f['value'];
        if (preg_match('/percent|%age|^%/', $l) || preg_match('/^\s*\d{2}(\.\d+)?\s*%\s*$/', $v)) $pct ??= mp_num($v);
        if (preg_match('/obtain|marks secured|secured/', $l)) $ob ??= mp_num($v);
        if (preg_match('/total|maximum|out of/', $l)) $tot ??= mp_num($v);
        if ($ob === null && preg_match('/(\d{3,4})\s*\/\s*(\d{3,4})/', $v, $m) && (int)$m[2] >= (int)$m[1]) { $ob = (float)$m[1]; $tot = (float)$m[2]; }
    }
    if ($pct !== null && $pct > 0 && $pct <= 100) return round($pct, 1);
    if ($ob && $tot && $tot >= $ob) return round($ob / $tot * 100, 1);
    return null;
}

/** The student's OCR'd documents, with what kind each one is. */
function mp_documents(int $sid): array {
    $out = [];
    foreach (ocr_student_docs($sid) as $d) {
        if ($d['status'] !== 'done') continue;
        $type = strtolower(trim((string)($d['doc_type'] ?? '')) . ' ' . $d['label']);
        $kind = match (true) {
            $d['doc_kind'] === 'doc' && (int)$d['doc_ref'] === 0, str_contains($type, 'passport') => 'passport',
            $d['doc_kind'] === 'doc' && (int)$d['doc_ref'] === 2, str_contains($type, 'matric') => 'matric',
            $d['doc_kind'] === 'doc' && (int)$d['doc_ref'] === 3, str_contains($type, 'intermediate') => 'inter',
            $d['doc_kind'] === 'doc' && (int)$d['doc_ref'] === 4, str_contains($type, 'degree'), str_contains($type, 'transcript') => 'degree',
            $d['doc_kind'] === 'doc' && (int)$d['doc_ref'] === 5, str_contains($type, 'ielts'), str_contains($type, 'pte'), str_contains($type, 'toefl'), str_contains($type, 'duolingo') => 'english',
            $d['doc_kind'] === 'doc' && (int)$d['doc_ref'] === 6, str_contains($type, 'cv'), str_contains($type, 'resume') => 'cv',
            (bool)preg_match('/\bmoi\b|medium of instruction/', $type) => 'moi',
            (bool)preg_match('/experience|employment|job/', $type) => 'experience',
            default => 'other',
        };
        $d['mp_kind'] = $kind;
        $d['field_list'] = json_decode((string)($d['fields'] ?? ''), true) ?: [];
        $out[] = $d;
    }
    return $out;
}

/** Values from the documents' "label: value" details and the passport lines (no AI). */
function mp_from_documents(array $docs): array {
    $v = [];
    $put = function (string $k, mixed $val, string $from) use (&$v) {
        if ($val === null || $val === '' || isset($v[$k])) return;
        $v[$k] = ['value' => $val, 'from' => $from];
    };
    foreach ($docs as $d) {
        $from = $d['number'] . ' ' . $d['label'];
        $text = (string)$d['text'];
        foreach ($d['field_list'] as $f) {
            $l = strtolower(trim((string)$f['label'])); $val = trim((string)$f['value']);
            if ($val === '') continue;
            if (str_contains($l, '(mrz)')) {   // passport machine lines, check digits tested
                $src = $d['number'] . ' Passport (machine-readable lines)';
                if (str_starts_with($l, 'date of birth')) $put('date_of_birth', mp_date($val), $src);
                if (str_starts_with($l, 'date of expiry')) $put('passport_expiry', mp_date($val), $src);
                if (str_starts_with($l, 'nationality')) $put('nationality', $val === 'PAK' ? 'Pakistani' : $val, $src);
                if (str_starts_with($l, 'sex')) $put('gender', ['M' => 'Male', 'F' => 'Female'][$val] ?? null, $src);
                continue;
            }
            if (preg_match('/date of birth|\bdob\b|birth date/', $l)) $put('date_of_birth', mp_date($val), $from);
            if (preg_match('/nationality|citizenship/', $l)) $put('nationality', $val, $from);
            if (preg_match('/^(sex|gender)$/', $l)) $put('gender', ['m' => 'Male', 'f' => 'Female', 'male' => 'Male', 'female' => 'Female'][strtolower($val)] ?? null, $from);
            if ($d['mp_kind'] === 'passport' && preg_match('/expiry|expiration|valid until/', $l)) $put('passport_expiry', mp_date($val), $from);
            if (in_array($d['mp_kind'], ['degree', 'other'], true)) {
                if (preg_match('/\bc?gpa\b|cgpa|grade point/', $l) && ($n = mp_num($val)) !== null) {
                    $put('cgpa', $n, $from);
                    if (preg_match('/\/\s*(\d+(\.\d+)?)/', $val, $m)) $put('cgpa_scale', (float)$m[1], $from);
                    elseif (preg_match('/out of\s*(\d+(\.\d+)?)/i', $val, $m)) $put('cgpa_scale', (float)$m[1], $from);
                }
                if ($d['mp_kind'] === 'degree') {
                    if (preg_match('/^(degree|programme|program|degree title|name of degree|course|discipline)$/', $l)) $put('degree_title', $val, $from);
                    if (preg_match('/university|institute|college|awarding body/', $l) && !preg_match('/roll|reg/', $l)) $put('institution', $val, $from);
                    if (preg_match('/major|specialization|specialisation|subject/', $l)) $put('degree_major', $val, $from);
                    if (preg_match('/year|session|passing|completion|date of (result|issue|declaration)|graduat/', $l) && preg_match('/(19|20)\d{2}/', $val, $m)) {
                        if (preg_match_all('/(19|20)\d{2}/', $val, $all)) $put('graduation_year', (int)max($all[0]), $from);
                    }
                }
            }
            if ($d['mp_kind'] === 'english') {
                if (preg_match('/overall|total score|band score/', $l)) $put('english_overall', mp_num($val), $from);
                foreach (['listening', 'reading', 'writing', 'speaking'] as $sk) if (str_contains($l, $sk)) $put('english_' . $sk, mp_num($val), $from);
                if (preg_match('/test date|date of test|date/', $l)) $put('english_test_date', mp_date($val), $from);
            }
        }
        if ($d['mp_kind'] === 'degree') {
            $put('percentage', mp_marks_percent($d['field_list']), $from);
            if (!isset($v['institution']) && preg_match('/^\s*([^\n]*\b(University|Institute|College)\b[^\n]*)$/mi', $text, $m) && mb_strlen(trim($m[1])) < 120) $put('institution', trim($m[1]), $from);
            if (!isset($v['degree_title']) && preg_match('/\b(Bachelor of [A-Za-z &()]+|Master of [A-Za-z &()]+|B\.?S\.?c?\.? (?:\(Hons\) )?(?:in )?[A-Z][A-Za-z &]+|BS [A-Z][A-Za-z &]+)/', $text, $m)) $put('degree_title', trim($m[1]), $from);
        }
        if ($d['mp_kind'] === 'inter') $put('inter_percent', mp_marks_percent($d['field_list']), $from);
        if ($d['mp_kind'] === 'matric') $put('matric_percent', mp_marks_percent($d['field_list']), $from);
        if ($d['mp_kind'] === 'english') {
            // from what the document itself says (the slot is called "IELTS / PTE result", so its name does not tell)
            $t = strtoupper($text . ' ' . ($d['doc_type'] ?? ''));
            $put('english_test', match (true) {
                (bool)preg_match('/\bIELTS\b/', $t) => 'IELTS',
                (bool)preg_match('/\bPTE\b|PEARSON/', $t) => 'PTE',
                (bool)preg_match('/\bTOEFL\b/', $t) => 'TOEFL',
                (bool)preg_match('/DUOLINGO/', $t) => 'Duolingo',
                default => null,
            }, $from);
        }
        if ($d['mp_kind'] === 'moi' || preg_match('/medium of instruction[^.]{0,80}english/i', $text)) $put('moi', 1, $from);
    }
    return $v;
}

/** Values from the student's sheet, used only where no document has them. */
function mp_from_sheet(array $s): array {
    $v = [];
    $put = function (string $k, mixed $val) use (&$v) { if ($val !== null && $val !== '') $v[$k] = ['value' => $val, 'from' => 'Student sheet']; };
    $put('target_country', trim((string)($s['country'] ?? '')) ?: null);
    $put('target_level', mp_level_of($s['program_level'] ?? null) ?? mp_level_of($s['applied_for'] ?? null));
    $put('intake', trim((string)($s['intake'] ?? '')) ?: null);
    $deg = trim((string)($s['last_degree'] ?? ''));
    if ($deg !== '' && !preg_match('/^(pending|n\/?a|-|none)$/i', $deg)) $put('degree_title', $deg);
    $gpa = trim((string)($s['gpa'] ?? ''));
    if ($gpa !== '' && ($n = mp_num($gpa)) !== null && $n > 0) {
        $put('cgpa', $n);
        if (preg_match('/\/\s*(\d+(\.\d+)?)/', $gpa, $m)) $put('cgpa_scale', (float)$m[1]);
    }
    $ie = trim((string)($s['ielts_score'] ?? ''));
    if ($ie !== '') {
        if (preg_match('/\bmoi\b/i', $ie)) { $put('moi', 1); $put('english_test', 'MOI'); }
        elseif (($n = mp_num($ie)) !== null && $n > 0 && $n <= 9) { $put('english_overall', $n); $put('english_test', preg_match('/pte/i', $ie) ? 'PTE' : 'IELTS'); }
        elseif ($n !== null && preg_match('/pte/i', $ie)) { $put('english_overall', $n); $put('english_test', 'PTE'); }
    }
    return $v;
}

/** Is an AI available (OCR keys or the assistant's Gemini keys)? */
function mp_ai_available(): bool {
    foreach (ocr_provider_rows(true) as $p) if (in_array($p['provider'], ['gemini', 'openai'], true)) return true;
    try { if (!function_exists('assistant_keys')) require_once __DIR__ . '/assistant.php'; return (bool)assistant_keys(); } catch (Throwable) { return false; }
}

/** AI reads all the student's documents at once and fills the profile. Returns [key => ['value', 'from']] or null. */
function mp_from_ai(array $docs, array $student): ?array {
    if (!$docs) return null;
    $keys = array_values(array_diff(array_keys(MP_FIELDS), MP_DERIVED, ['target_country', 'target_level', 'intake']));
    $prompt = "You prepare a student's academic profile for matching with university programmes. Below are the student's documents "
        . "(text read by OCR, and the details already taken out), numbered like [04]. Fill these keys ONLY from what the documents say: "
        . implode(', ', $keys) . ". "
        . "Rules: never invent, guess or round a value; if the documents do not show it, use null. Numbers as numbers (cgpa 3.21, cgpa_scale 4, "
        . "percentage 78.5, english_overall 6.5, degree_years 4, work_experience_years 2.5). Dates as YYYY-MM-DD. "
        . "highest_level: one of PhD, Master, Bachelor, Diploma, Intermediate. degree_title: the highest completed degree as written (e.g. 'BS Computer Science'). "
        . "degree_field: the subject area of that degree, exactly one of: " . implode(' | ', mp_subjects()) . ". "
        . "inter_percent / matric_percent: marks obtained divided by total marks × 100 on the Intermediate / Matric certificate. "
        . "english_test: IELTS, PTE, TOEFL, Duolingo, MOI or null; moi: 1 when a letter says the medium of instruction was English. "
        . "work_summary: one short line per job (role, employer, years) from the CV; skills: short comma-separated list from the CV. "
        . "Return ONLY JSON: {\"<key>\": {\"value\": ..., \"source\": \"[nn] document name\"}, ...} with every key.";
    $budget = max(700, intdiv(12500, max(1, count($docs))));
    $text = "Target (from the portal): " . trim(($student['country'] ?? '') . ' · ' . ($student['program_level'] ?? '')) . "\n\n";
    foreach ($docs as $d) {
        $text .= "=== [" . $d['number'] . "] " . $d['label'] . ($d['doc_type'] ? ' (' . $d['doc_type'] . ')' : '') . " ===\n";
        if ($d['field_list']) $text .= "Details: " . implode('; ', array_map(fn($f) => $f['label'] . ': ' . $f['value'], array_slice($d['field_list'], 0, 60))) . "\n";
        $text .= "Text: " . mb_substr(trim((string)$d['text']), 0, $budget) . "\n\n";
    }
    $ai = ocr_ai_json($prompt, $text);
    if (!is_array($ai)) return null;
    $out = [];
    foreach ($keys as $k) {
        $e = $ai[$k] ?? null;
        $val = is_array($e) ? ($e['value'] ?? null) : $e;
        if ($val === null || $val === '' || (is_string($val) && preg_match('/^(null|n\/a|unknown|not (found|available|stated))$/i', trim($val)))) continue;
        if (is_array($val)) $val = implode(', ', array_map(fn($x) => is_scalar($x) ? (string)$x : json_encode($x), $val));
        $src = is_array($e) ? trim((string)($e['source'] ?? '')) : '';
        $out[$k] = ['value' => $val, 'from' => ($src !== '' ? $src : 'documents') . ' · read by ' . ($ai['_by'] ?? 'AI')];
    }
    return $out;
}

/** Turns a raw value into what the column holds. */
function mp_clean(string $k, mixed $val): mixed {
    if ($val === null || $val === '') return null;
    $type = MP_FIELDS[$k][1] ?? 'text';
    if ($type === 'num') { $n = mp_num($val); return $n; }
    if ($type === 'int') { $n = mp_num($val); return $n === null ? null : (int)round($n); }
    if ($type === 'date') return mp_date($val);
    $s = trim(is_scalar($val) ? (string)$val : json_encode($val));
    if ($k === 'degree_field') return mp_subject_of($s);
    if ($k === 'target_level') return mp_level_of($s) ?? strtoupper($s);
    return mb_substr($s, 0, $k === 'work_summary' || $k === 'skills' ? 1500 : 300);
}

/** Builds (or rebuilds) one student's profile and saves it. Staff-corrected values are kept. Returns the row. */
function mp_build(int $sid, bool $useAi = true): ?array {
    if (!mp_ready()) return null;
    $s = q('SELECT * FROM students WHERE id = ?', [$sid])->fetch();
    if (!$s) return null;
    $old = q('SELECT * FROM student_match_profiles WHERE student_id = ?', [$sid])->fetch() ?: null;
    $staff = $old ? (json_decode((string)($old['staff_fields'] ?? ''), true) ?: []) : [];
    $oldSources = $old ? (json_decode((string)($old['sources'] ?? ''), true) ?: []) : [];

    $docs = mp_documents($sid);
    $fromDocs = mp_from_documents($docs);
    $fromAi = ($useAi && $docs) ? mp_from_ai($docs, $s) : null;
    $fromSheet = mp_from_sheet($s);
    $mrz = array_filter($fromDocs, fn($e) => str_contains($e['from'], 'machine-readable'));

    // AI not reachable right now: keep what AI read last time (the worker redoes it when AI is back)
    $prevAi = [];
    if ($fromAi === null && $old) {
        foreach ($oldSources as $k => $e) if (is_array($e) && str_contains((string)($e['from'] ?? ''), 'read by') && $old[$k] !== null) $prevAi[$k] = ['value' => $old[$k], 'from' => $e['from']];
    }
    $vals = []; $src = [];
    foreach (array_keys(MP_FIELDS) as $k) {
        if (in_array($k, MP_DERIVED, true)) continue;
        if (in_array($k, $staff, true) && $old) { $vals[$k] = $old[$k]; $src[$k] = $oldSources[$k] ?? ['value' => $old[$k], 'from' => 'corrected by staff']; continue; }
        foreach ([$mrz, $fromAi ?? [], $prevAi, $fromDocs, $fromSheet] as $layer) {
            if (!isset($layer[$k])) continue;
            $c = mp_clean($k, $layer[$k]['value']);
            if ($c === null) continue;
            $vals[$k] = $c; $src[$k] = ['value' => is_scalar($layer[$k]['value']) ? (string)$layer[$k]['value'] : json_encode($layer[$k]['value']), 'from' => $layer[$k]['from']];
            break;
        }
    }
    // the target always comes from the portal (that is where the student applies), unless staff changed it
    foreach (['target_country', 'target_level', 'intake'] as $k) if (!in_array($k, $staff, true) && isset($fromSheet[$k])) { $vals[$k] = mp_clean($k, $fromSheet[$k]['value']); $src[$k] = ['value' => (string)$fromSheet[$k]['value'], 'from' => 'Portal (student record)']; }

    $missing = mp_derive($vals, $src, $staff, $old);

    $texts = [];
    foreach ($docs as $d) $texts[] = '=== ' . $d['number'] . ' ' . $d['label'] . " ===\n" . trim((string)$d['text']);
    $method = $fromAi !== null ? 'documents + AI' : ($docs ? ($useAi && mp_ai_available() ? 'documents (AI did not answer)' : 'documents') : 'sheet only');

    $row = ['student_id' => $sid];
    foreach (array_keys(MP_FIELDS) as $k) $row[$k] = $vals[$k] ?? null;
    $row += [
        'missing' => json_encode($missing, JSON_UNESCAPED_UNICODE),
        'sources' => json_encode($src, JSON_UNESCAPED_UNICODE),
        'staff_fields' => json_encode(array_values($staff)),
        'documents_read' => count($docs),
        'documents_text' => $texts ? implode("\n\n", $texts) : null,
        'method' => $method,
        'built_at' => now(),
        'checked_by' => $old['checked_by'] ?? null,
        'checked_at' => $old['checked_at'] ?? null,
    ];
    mp_save_row($row, (bool)$old);
    return $row;
}

/** Fills what is worked out from other values (subject, level, CGPA on 4.0, CEFR, age …). Returns what is still missing. */
function mp_derive(array &$vals, array &$src, array $staff, ?array $old): array {
    $keep = fn(string $k) => in_array($k, $staff, true) && $old;   // staff set it themselves
    if (empty($vals['degree_field']) && !empty($vals['degree_title'])) {
        $f = mp_subject_of((string)$vals['degree_title'] . ' ' . ($vals['degree_major'] ?? ''));
        if ($f) { $vals['degree_field'] = $f; $src['degree_field'] = ['value' => (string)$vals['degree_title'], 'from' => 'worked out from the degree name']; }
    }
    if (empty($vals['highest_level']) && !empty($vals['degree_title'])) $vals['highest_level'] = mp_education_level((string)$vals['degree_title']);
    if (empty($vals['degree_years']) && !empty($vals['degree_title'])) $vals['degree_years'] = mp_degree_years((string)$vals['degree_title']);
    if (empty($vals['english_test']) && !empty($vals['moi'])) $vals['english_test'] = 'MOI';
    [$c4, $pct] = mp_grade(isset($vals['cgpa']) && $vals['cgpa'] !== null ? (float)$vals['cgpa'] : null, !empty($vals['cgpa_scale']) ? (float)$vals['cgpa_scale'] : null, isset($vals['percentage']) && $vals['percentage'] !== null ? (float)$vals['percentage'] : null);
    $vals['cgpa_4'] = $c4;
    if (empty($vals['percentage']) && $pct !== null) $vals['percentage'] = $pct;
    $vals['english_cefr'] = $keep('english_cefr') ? $old['english_cefr'] : mp_cefr($vals['english_test'] ?? null, isset($vals['english_overall']) && $vals['english_overall'] !== null ? (float)$vals['english_overall'] : null);
    $vals['intake_month'] = mp_intake_month($vals['intake'] ?? null);
    $vals['age'] = !empty($vals['date_of_birth']) && strtotime((string)$vals['date_of_birth']) ? (int)floor((time() - strtotime((string)$vals['date_of_birth'])) / (365.25 * 86400)) : null;
    $vals['gap_years'] = !empty($vals['graduation_year']) ? max(0, (int)date('Y') - (int)$vals['graduation_year']) : null;
    $missing = [];   // what the Matchmaker still needs
    foreach (['target_country' => 'target country', 'target_level' => 'level', 'degree_field' => 'subject of the last degree', 'cgpa_4' => 'CGPA / percentage', 'graduation_year' => 'year of graduation'] as $k => $lbl) if (empty($vals[$k])) $missing[] = $lbl;
    if (empty($vals['english_overall']) && empty($vals['moi'])) $missing[] = 'English test or MOI letter';
    return $missing;
}

function mp_save_row(array $row, bool $exists): void {
    $cols = array_keys($row);
    if ($exists) {
        $set = implode(', ', array_map(fn($c) => "$c = ?", array_diff($cols, ['student_id'])));
        $vals = array_values(array_diff_key($row, ['student_id' => 1]));
        q("UPDATE student_match_profiles SET $set WHERE student_id = ?", array_merge($vals, [$row['student_id']]));
    } else {
        q('INSERT INTO student_match_profiles (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')', array_values($row));
    }
}

function mp_get(int $sid): ?array {
    if (!mp_ready()) return null;
    return q('SELECT * FROM student_match_profiles WHERE student_id = ?', [$sid])->fetch() ?: null;
}

/** Staff correct values (kept on every rebuild) and/or confirm the profile. */
function mp_save_staff(array $actor, int $sid, array $in, bool $confirm): void {
    $row = mp_get($sid) ?? mp_build($sid, false);
    if (!$row) return;
    $staff = json_decode((string)($row['staff_fields'] ?? ''), true) ?: [];
    $src = json_decode((string)($row['sources'] ?? ''), true) ?: [];
    $changed = [];
    foreach ($in as $k => $v) {
        if (!isset(MP_FIELDS[$k]) || in_array($k, ['cgpa_4', 'age', 'gap_years', 'intake_month'], true)) continue;
        $new = mp_clean($k, trim((string)$v));
        if ((string)($row[$k] ?? '') === (string)($new ?? '')) continue;
        $changed[$k] = [$row[$k], $new];
        $row[$k] = $new;
        if (!in_array($k, $staff, true)) $staff[] = $k;
        $src[$k] = ['value' => (string)$new, 'from' => 'corrected by ' . $actor['name'] . ' · ' . date('Y-m-d')];
    }
    $vals = array_intersect_key($row, MP_FIELDS);
    foreach (['cgpa_4', 'english_cefr', 'age', 'gap_years', 'intake_month'] as $k) if (!in_array($k, $staff, true)) $vals[$k] = null;
    if (isset($changed['degree_title']) && !in_array('degree_field', $staff, true)) $vals['degree_field'] = null;   // work the subject out again
    $missing = mp_derive($vals, $src, $staff, $row);   // CGPA on 4.0, CEFR, age … with the corrected values
    $row = array_merge($row, $vals);
    $row['missing'] = json_encode($missing, JSON_UNESCAPED_UNICODE);
    $row['staff_fields'] = json_encode(array_values($staff));
    $row['sources'] = json_encode($src, JSON_UNESCAPED_UNICODE);
    if ($confirm) { $row['checked_by'] = (int)$actor['id']; $row['checked_at'] = now(); }
    mp_save_row(array_intersect_key($row, array_flip(mp_columns())), true);
    if ($changed || $confirm) log_activity('student', $sid, $confirm ? 'match_profile_checked' : 'match_profile_corrected', $changed ? ['changes' => $changed] : null, ['fields' => array_keys($changed)], (int)$actor['id']);
}

function mp_columns(): array {
    return array_merge(['student_id'], array_keys(MP_FIELDS), ['missing', 'sources', 'staff_fields', 'documents_read', 'documents_text', 'method', 'built_at', 'checked_by', 'checked_at']);
}

/**
 * Builds profiles that are missing or older than the student's documents / record. Students with read documents first.
 * With AI a few per run (one AI request per student); without AI many (no request).
 */
function mp_backfill(int $limit = 10): int {
    if (!mp_ready()) return 0;
    $ai = mp_ai_available();
    if (!$ai) $limit *= 10;
    $rows = q("SELECT s.id, COALESCE(s.updated_at, '') AS su, p.built_at, p.method, d.last_read, COALESCE(d.n, 0) AS n
               FROM students s
               LEFT JOIN student_match_profiles p ON p.student_id = s.id
               LEFT JOIN (SELECT student_id, MAX(updated_at) AS last_read, COUNT(*) AS n FROM document_ocr WHERE status = 'done' GROUP BY student_id) d ON d.student_id = s.id
               ORDER BY CASE WHEN p.built_at IS NULL THEN 0 ELSE 1 END, COALESCE(d.n, 0) DESC, s.id")->fetchAll();
    $n = 0;
    foreach ($rows as $r) {
        if ($n >= $limit) break;
        $built = (string)($r['built_at'] ?? '');
        // built without AI earlier (no key, or AI did not answer): read again with AI, at most every 6 hours
        $redoAi = $ai && (int)$r['n'] > 0 && !str_contains((string)($r['method'] ?? ''), '+ AI') && $built < date('Y-m-d H:i:s', time() - 6 * 3600);
        if ($built !== '' && $built >= (string)$r['su'] && $built >= (string)($r['last_read'] ?? '') && !$redoAi) continue;
        try { mp_build((int)$r['id'], $ai); } catch (Throwable $e) { error_log('match profile ' . $r['id'] . ': ' . $e->getMessage()); }
        $n++;
    }
    return $n;
}

function mp_stats(): array {
    if (!mp_ready()) return ['profiles' => 0, 'students' => 0, 'complete' => 0, 'checked' => 0];
    return [
        'profiles' => (int)q('SELECT COUNT(*) FROM student_match_profiles')->fetchColumn(),
        'students' => (int)q('SELECT COUNT(*) FROM students')->fetchColumn(),
        'complete' => (int)q("SELECT COUNT(*) FROM student_match_profiles WHERE COALESCE(missing, '[]') = '[]'")->fetchColumn(),
        'checked' => (int)q('SELECT COUNT(*) FROM student_match_profiles WHERE checked_at IS NOT NULL')->fetchColumn(),
    ];
}

/** One student's profile for the Matchmaker (JSON), grouped as on the screen. */
function mp_export_one(array $p, array $student, bool $withText = true): array {
    $g = [];
    foreach (MP_FIELDS as $k => [$lbl, $type, $group]) $g[strtolower(str_replace(' ', '_', $group))][$k] = $p[$k] === null ? null : ($type === 'num' ? (float)$p[$k] : ($type === 'int' ? (int)$p[$k] : $p[$k]));
    return ['student_id' => (int)$p['student_id'], 'name' => $student['name'] ?? null] + $g + [
        'missing_for_matching' => json_decode((string)$p['missing'], true) ?: [],
        'sources' => json_decode((string)$p['sources'], true) ?: [],
        'built' => ['method' => $p['method'], 'at' => $p['built_at'], 'documents_read' => (int)$p['documents_read'], 'checked_at' => $p['checked_at']],
    ] + ($withText ? ['documents_text' => $p['documents_text']] : []);
}

/** Excel: one row per student (Profiles) + the text of all documents (Documents text). */
function mp_excel_sheets(array $ids): array {
    $rows = []; $txt = [];
    $names = staff_name_map();
    foreach (array_chunk($ids, 300) as $chunk) {
        $ph = implode(',', array_fill(0, count($chunk), '?'));
        foreach (q("SELECT p.*, s.name FROM student_match_profiles p JOIN students s ON s.id = p.student_id WHERE p.student_id IN ($ph) ORDER BY p.target_country, s.name", $chunk) as $p) {
            $r = [(int)$p['student_id'], $p['name']];
            foreach (array_keys(MP_FIELDS) as $k) $r[] = $p[$k] === null ? '' : (MP_FIELDS[$k][1] === 'num' ? (float)$p[$k] : $p[$k]);
            $r[] = implode(', ', json_decode((string)$p['missing'], true) ?: []);
            $r[] = $p['method']; $r[] = $p['built_at']; $r[] = $p['checked_at'] ? ($names[(int)$p['checked_by']] ?? '') . ' ' . substr((string)$p['checked_at'], 0, 10) : '';
            $rows[] = $r;
            $txt[] = [(int)$p['student_id'], $p['name'], (string)$p['documents_text']];
        }
    }
    return [
        ['name' => 'Profiles', 'title' => 'Matchmaker profiles', 'subtitle' => count($rows) . ' students · ' . date('Y-m-d H:i'), 'freeze_cols' => 2, 'filter' => true, 'wrap' => [35, 36],
         'headers' => array_merge(['Student #', 'Name'], array_map(fn($f) => $f[0], array_values(MP_FIELDS)), ['Missing for matching', 'Built from', 'Built at', 'Checked by']), 'rows' => $rows],
        ['name' => 'Documents text', 'title' => 'Text of all documents', 'freeze_cols' => 2, 'wrap' => [2], 'headers' => ['Student #', 'Name', 'Text of all documents'], 'rows' => $txt],
    ];
}
