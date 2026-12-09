<?php
declare(strict_types=1);

/**
 * Migration 034 — Match Maker runs (4 Dec 2026).
 * The Match Maker can be run for one student, one country or everybody; each run saves every student's shortlist:
 *   mm_runs          one row per run (who, what, when, how many)
 *   mm_results       one row per student × programme that fits (ready / direct / related / CGPA to confirm),
 *                    with the side-by-side comparison (student ↔ programme) and every check, as JSON
 *   mm_student_runs  per student: the counts of the last run and what is missing
 * A new run replaces the saved result of the students it covers. Nothing else is changed.
 */
return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS mm_runs (
        id INTEGER PRIMARY KEY AUTOINCREMENT, scope TEXT NOT NULL, scope_value TEXT NULL, label TEXT NULL,
        students INTEGER NOT NULL DEFAULT 0, matches INTEGER NOT NULL DEFAULT 0, seconds REAL NULL,
        started_by INTEGER NULL, started_at TEXT NOT NULL, finished_at TEXT NULL)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mm_results (
        id INTEGER PRIMARY KEY AUTOINCREMENT, run_id INTEGER NOT NULL, student_id INTEGER NOT NULL, programme_id INTEGER NOT NULL,
        university_id INTEGER NULL, university TEXT NULL, programme TEXT NULL, grp TEXT NOT NULL, relevance TEXT NULL, fit INTEGER NOT NULL DEFAULT 0,
        status TEXT NULL, deadline TEXT NULL, apply_link TEXT NULL, compare TEXT NULL, checks TEXT NULL, created_at TEXT NOT NULL)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mm_results_student ON mm_results(student_id, fit)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_mm_results_run ON mm_results(run_id)");
    $pdo->exec("CREATE TABLE IF NOT EXISTS mm_student_runs (
        student_id INTEGER PRIMARY KEY, run_id INTEGER NOT NULL, ready INTEGER NOT NULL DEFAULT 0, direct INTEGER NOT NULL DEFAULT 0,
        related INTEGER NOT NULL DEFAULT 0, check_n INTEGER NOT NULL DEFAULT 0, closed INTEGER NOT NULL DEFAULT 0, universities INTEGER NOT NULL DEFAULT 0,
        missing TEXT NULL, warnings TEXT NULL, ran_at TEXT NOT NULL)");
    echo "  -> Match Maker run tables ready (mm_runs, mm_results, mm_student_runs)\n";
};
