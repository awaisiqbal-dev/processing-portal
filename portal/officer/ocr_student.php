<?php
declare(strict_types=1);
// Staff → a student's documents: details read by OCR next to the originals, to check them (page body: app/pages/ocr_student.php).
// Only students in the officer's own scope.
require __DIR__ . '/../app/bootstrap.php';
require APP . '/layout.php';
$u = require_role('officer');
require APP . '/pages/ocr_student.php';
