<?php
declare(strict_types=1);

/**
 * Migration 031 — Matchmaker profiles (3 Dec 2026).
 * One row per student with the data the Matchmaker compares against the university catalogue (ur_programs):
 * target country / level / intake, last degree (title, subject area in the catalogue's words, institution, year),
 * CGPA on the 4.0 scale and as a percentage, Intermediate / Matric %, English test and CEFR level, date of birth,
 * nationality, passport expiry, work experience — plus the text of all the student's documents.
 * Built from the OCR'd documents (and the student's sheet values when a document does not have it); see app/match_profile.php.
 * Only adds a new table; nothing existing is changed.
 */
return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS student_match_profiles (
        student_id INTEGER PRIMARY KEY,
        target_country TEXT NULL,
        target_level TEXT NULL,
        intake TEXT NULL,
        intake_month TEXT NULL,
        highest_level TEXT NULL,
        degree_title TEXT NULL,
        degree_field TEXT NULL,
        degree_major TEXT NULL,
        institution TEXT NULL,
        institution_country TEXT NULL,
        graduation_year INTEGER NULL,
        degree_years REAL NULL,
        cgpa REAL NULL,
        cgpa_scale REAL NULL,
        cgpa_4 REAL NULL,
        percentage REAL NULL,
        inter_percent REAL NULL,
        matric_percent REAL NULL,
        english_test TEXT NULL,
        english_overall REAL NULL,
        english_listening REAL NULL,
        english_reading REAL NULL,
        english_writing REAL NULL,
        english_speaking REAL NULL,
        english_cefr TEXT NULL,
        english_test_date TEXT NULL,
        moi INTEGER NULL,
        date_of_birth TEXT NULL,
        age INTEGER NULL,
        gender TEXT NULL,
        nationality TEXT NULL,
        passport_expiry TEXT NULL,
        work_experience_years REAL NULL,
        work_summary TEXT NULL,
        skills TEXT NULL,
        gap_years REAL NULL,
        missing TEXT NULL,
        sources TEXT NULL,
        staff_fields TEXT NULL,
        documents_read INTEGER NOT NULL DEFAULT 0,
        documents_text TEXT NULL,
        method TEXT NULL,
        built_at TEXT NULL,
        checked_by INTEGER NULL,
        checked_at TEXT NULL
    )");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_match_profiles_target ON student_match_profiles (target_country, target_level)");
    echo "  -> student_match_profiles ready (filled by the OCR worker)\n";
};
