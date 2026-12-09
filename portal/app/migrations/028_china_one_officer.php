<?php
declare(strict_types=1);

/**
 * Migration 028 — China has one Processing Officer per student (no Front End / Back End).
 * A China student who has only a front-end officer gets that person as their Processing Officer; the front-end slot is
 * cleared. Students who already have their Processing Officer keep them. Written to each student's assignment history.
 */
return function (PDO $pdo): void {
    $rows = $pdo->query("SELECT id, officer_id, frontend_officer_id, frontend_officer_name FROM students
                         WHERE LOWER(TRIM(COALESCE(country, ''))) = 'china' AND (frontend_officer_id IS NOT NULL OR COALESCE(frontend_officer_name, '') != '')")->fetchAll(PDO::FETCH_ASSOC);
    $names = $pdo->query("SELECT id, name FROM users")->fetchAll(PDO::FETCH_KEY_PAIR);
    $now = gmdate('Y-m-d H:i:s');
    $hist = $pdo->prepare('INSERT INTO assignment_history (student_id, field, old_user_id, old_name, new_user_id, new_name, changed_by, note, changed_at) VALUES (?,?,?,?,?,?,NULL,?,?)');
    $note = 'China has one Processing Officer per student';
    $moved = 0;
    foreach ($rows as $s) {
        $fe = $s['frontend_officer_id'] ? (int)$s['frontend_officer_id'] : null;
        if (!$s['officer_id'] && $fe) {
            $pdo->prepare('UPDATE students SET officer_id = ? WHERE id = ?')->execute([$fe, $s['id']]);
            $hist->execute([$s['id'], 'officer_id', null, null, $fe, $names[$fe] ?? null, $note, $now]);
            $moved++;
        }
        $pdo->prepare('UPDATE students SET frontend_officer_id = NULL, frontend_officer_name = NULL WHERE id = ?')->execute([$s['id']]);
        $hist->execute([$s['id'], 'frontend_officer_id', $fe, $fe ? ($names[$fe] ?? null) : $s['frontend_officer_name'], null, null, $note, $now]);
    }
    echo '  -> China: ' . count($rows) . ' students had a front-end officer (' . $moved . " became their Processing Officer)\n";
};
