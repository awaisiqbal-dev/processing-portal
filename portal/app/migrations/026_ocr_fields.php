<?php
declare(strict_types=1);

/**
 * Migration 026 — OCR details: every read document also gets its labelled details (Name, Father Name, Passport No,
 * CNIC …) as a list, automatic checks (passport MRZ check digits, CNIC format, name match), and a "checked by staff"
 * mark after someone compared the details with the original.
 */
return function (PDO $pdo): void {
    $cols = array_column($pdo->query('PRAGMA table_info(document_ocr)')->fetchAll(PDO::FETCH_ASSOC), 'name');
    $add = [
        'doc_type'      => 'TEXT NULL',           // Passport, CNIC, Degree, Transcript …
        'fields'        => 'TEXT NULL',           // JSON [{label, value, edited?}] in document order
        'fields_status' => "TEXT NULL",           // '' = not done yet, done, none (no labelled details)
        'fields_method' => 'TEXT NULL',           // ai:<service> | text
        'checks'        => 'TEXT NULL',           // JSON [{ok: true|false|null, text}]
        'checked_by'    => 'INTEGER NULL',        // staff who compared with the original
        'checked_at'    => 'TEXT NULL',
        'checked_note'  => 'TEXT NULL',
    ];
    foreach ($add as $c => $def) if (!in_array($c, $cols, true)) $pdo->exec("ALTER TABLE document_ocr ADD COLUMN $c $def");
    echo "  -> document_ocr: details, checks and staff check added\n";
};
