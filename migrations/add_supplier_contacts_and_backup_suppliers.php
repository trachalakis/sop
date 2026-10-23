#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Supplies page: supplier contact person, delivery days, note and e-mail, supplies.note, and the
 * supply_backup_suppliers join table. Idempotent; --dry-run writes nothing.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$columns = [
    ['suppliers', 'contact_person', 'VARCHAR(128) NULL'],
    ['suppliers', 'delivery_days', 'JSONB NULL'],
    ['suppliers', 'note', 'VARCHAR(255) NULL'],
    ['suppliers', 'email_address', 'VARCHAR(128) NULL'],
    ['supplies', 'note', 'VARCHAR(255) NULL'],
];

$columnExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_name = ? AND column_name = ?');
$tableExists = $pdo->prepare('SELECT COUNT(*) FROM information_schema.tables WHERE table_name = ?');

$statements = [];
foreach ($columns as [$table, $column, $definition]) {
    $columnExists->execute([$table, $column]);
    if ((int) $columnExists->fetchColumn() === 0) {
        $statements["Add column '$table.$column' $definition"] =
            "ALTER TABLE $table ADD COLUMN IF NOT EXISTS $column $definition";
    }
}
$tableExists->execute(['supply_backup_suppliers']);
if ((int) $tableExists->fetchColumn() === 0) {
    $statements["Create table 'supply_backup_suppliers'"] =
        'CREATE TABLE IF NOT EXISTS supply_backup_suppliers ('
        . 'supply_id INT NOT NULL REFERENCES supplies(id) ON DELETE CASCADE, '
        . 'supplier_id INT NOT NULL REFERENCES suppliers(id) ON DELETE CASCADE, '
        . 'PRIMARY KEY (supply_id, supplier_id))';
}

if ($statements === []) {
    die("Everything already exists. Nothing to do.\n");
}
if ($dryRun) {
    foreach (array_keys($statements) as $description) {
        echo "Would: $description.\n";
    }
    exit(0);
}

$pdo->beginTransaction();
try {
    foreach ($statements as $description => $sql) {
        $pdo->exec($sql);
        echo "Done: $description.\n";
    }
    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
