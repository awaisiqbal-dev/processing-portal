<?php
declare(strict_types=1);

/**
 * Migration 022 — OCR of available documents.
 *  ocr_providers : the OCR services / API keys the admin adds (any provider, paid or free key), in priority order.
 *  document_ocr  : one row per document (core slot or "other" document): status, extracted text, .md / .docx files.
 *                  is_backfill = 1 for documents that were already in the portal before OCR started (read N students a day).
 * Nothing existing is changed.
 */
return function (PDO $pdo): void {
    $pdo->exec("CREATE TABLE IF NOT EXISTS ocr_providers (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        provider TEXT NOT NULL,
        label TEXT NOT NULL DEFAULT '',
        api_key TEXT NOT NULL DEFAULT '',
        model TEXT NOT NULL DEFAULT '',
        endpoint TEXT NOT NULL DEFAULT '',
        priority INTEGER NOT NULL DEFAULT 10,
        active INTEGER NOT NULL DEFAULT 1,
        exhausted_until TEXT NULL,
        last_error TEXT NULL,
        last_used_at TEXT NULL,
        pages_month TEXT NULL,
        pages_used INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL
    )");
    $pdo->exec("CREATE TABLE IF NOT EXISTS document_ocr (
        id INTEGER PRIMARY KEY AUTOINCREMENT,
        student_id INTEGER NOT NULL,
        doc_kind TEXT NOT NULL,
        doc_ref INTEGER NOT NULL,
        source_path TEXT NOT NULL DEFAULT '',
        status TEXT NOT NULL DEFAULT 'pending',
        method TEXT NULL,
        provider_id INTEGER NULL,
        provider_name TEXT NULL,
        pages INTEGER NOT NULL DEFAULT 0,
        chars INTEGER NOT NULL DEFAULT 0,
        text TEXT NULL,
        md_path TEXT NULL,
        docx_path TEXT NULL,
        error TEXT NULL,
        attempts INTEGER NOT NULL DEFAULT 0,
        next_try_at TEXT NULL,
        is_backfill INTEGER NOT NULL DEFAULT 0,
        created_at TEXT NOT NULL,
        updated_at TEXT NOT NULL,
        UNIQUE(student_id, doc_kind, doc_ref)
    )");
    $cols = array_column($pdo->query("PRAGMA table_info(document_ocr)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if (!in_array('is_backfill', $cols, true)) $pdo->exec("ALTER TABLE document_ocr ADD COLUMN is_backfill INTEGER NOT NULL DEFAULT 0");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_document_ocr_status ON document_ocr(status, next_try_at)");
    $pdo->exec("CREATE INDEX IF NOT EXISTS idx_document_ocr_student ON document_ocr(student_id, status)");
    echo "  -> ocr_providers and document_ocr ready\n";
};
