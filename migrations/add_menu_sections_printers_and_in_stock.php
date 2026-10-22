#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Creates menu_sections_printers and adds menu_items.in_stock (default true).
 * Idempotent: each part is skipped when it already exists. --dry-run prints what would run.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$tableExists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'menu_sections_printers'")->fetchColumn();
$columnExists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'menu_items' AND column_name = 'in_stock'")->fetchColumn();

echo $tableExists ? "Table 'menu_sections_printers' already exists, skipping.\n" : "Would create table 'menu_sections_printers'.\n";
echo $columnExists ? "Column 'menu_items.in_stock' already exists, skipping.\n" : "Would add column 'menu_items.in_stock'.\n";

if ($dryRun || ($tableExists && $columnExists)) {
    exit(0);
}

$pdo->beginTransaction();
try {
    if (!$tableExists) {
        $pdo->exec("
            CREATE TABLE menu_sections_printers (
                menu_section_id INTEGER NOT NULL REFERENCES menu_sections(id) ON DELETE CASCADE,
                printer_id      INTEGER NOT NULL REFERENCES printers(id) ON DELETE CASCADE,
                PRIMARY KEY (menu_section_id, printer_id)
            )
        ");
        echo "Created table 'menu_sections_printers'.\n";
    }
    if (!$columnExists) {
        $pdo->exec("ALTER TABLE menu_items ADD COLUMN in_stock BOOLEAN NOT NULL DEFAULT TRUE");
        echo "Added column 'menu_items.in_stock'.\n";
    }
    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
