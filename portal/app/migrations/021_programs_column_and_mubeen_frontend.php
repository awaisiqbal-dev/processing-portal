<?php
declare(strict_types=1);

/**
 * Migration 021
 *  1. University Programs: adding a program failed ("table university_programs has no column named created_at").
 *     The column is added.
 *  2. Mubeen Fatima (PMS Lead) works on the Front-End team: her team is set to Front End.
 *     Only the team changes; her students and her countries stay as they are.
 */
return function (PDO $pdo): void {
    $cols = array_column($pdo->query("PRAGMA table_info(university_programs)")->fetchAll(PDO::FETCH_ASSOC), 'name');
    if ($cols && !in_array('created_at', $cols, true)) {
        $pdo->exec("ALTER TABLE university_programs ADD COLUMN created_at TEXT NULL");
        echo "  -> university_programs.created_at added\n";
    } else {
        echo "  -> university_programs.created_at already there\n";
    }
    $st = $pdo->prepare("UPDATE users SET department = 'frontend' WHERE LOWER(username) = 'mubeen.fatima' AND role = 'pms_lead' AND COALESCE(department, '') != 'frontend'");
    $st->execute();
    echo "  -> Mubeen Fatima: " . ($st->rowCount() ? 'team set to Front End' : 'already Front End (or not found)') . "\n";
};
