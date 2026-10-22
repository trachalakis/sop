#!/usr/bin/env php
<?php

declare(strict_types=1);

/* Adds menus.note (free text shown under the menu's tab). Idempotent; --dry-run writes nothing. */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$exists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'menus' AND column_name = 'note'")->fetchColumn();
if ($exists) {
    die("Column 'menus.note' already exists. Nothing to do.\n");
}
echo "Would add column 'menus.note' VARCHAR(255) NULL.\n";
if ($dryRun) {
    exit(0);
}
$pdo->beginTransaction();
try {
    $pdo->exec("ALTER TABLE menus ADD COLUMN note VARCHAR(255) NULL");
    $pdo->commit();
    echo "Added column 'menus.note'. Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
