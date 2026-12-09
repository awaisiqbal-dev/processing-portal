<?php
declare(strict_types=1);
// Admin → OCR → one student (page body: app/pages/ocr_student.php).
require __DIR__ . '/../app/bootstrap.php';
require APP . '/layout.php';
$u = require_role('admin');
require APP . '/pages/ocr_student.php';
