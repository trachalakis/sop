#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Adds menu_item_translations.description and fills it from the item's custom_fields:
 * print_menu_description_<code>, else print_description_<code>, where <code> is the first two
 * letters of the language locale. custom_fields are left untouched.
 * Idempotent: skips when the column exists. --dry-run prints counts only.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$exists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_name = 'menu_item_translations' AND column_name = 'description'")->fetchColumn();
if ($exists) {
    die("Column 'menu_item_translations.description' already exists. Nothing to do.\n");
}

$fillSql = "
    UPDATE menu_item_translations t
    SET description = NULLIF(TRIM(COALESCE(
        NULLIF(mi.custom_fields::jsonb ->> ('print_menu_description_' || LEFT(l.locale, 2)), ''),
        mi.custom_fields::jsonb ->> ('print_description_' || LEFT(l.locale, 2))
    )), '')
    FROM menu_items mi, languages l
    WHERE t.menu_item_id = mi.id AND t.language_id = l.id
      AND mi.custom_fields IS NOT NULL AND jsonb_typeof(mi.custom_fields::jsonb) = 'object'
";

$candidates = (int) $pdo->query("
    SELECT COUNT(*) FROM menu_item_translations t
    JOIN menu_items mi ON mi.id = t.menu_item_id JOIN languages l ON l.id = t.language_id
    WHERE mi.custom_fields IS NOT NULL AND jsonb_typeof(mi.custom_fields::jsonb) = 'object'
      AND COALESCE(NULLIF(mi.custom_fields::jsonb ->> ('print_menu_description_' || LEFT(l.locale, 2)), ''), mi.custom_fields::jsonb ->> ('print_description_' || LEFT(l.locale, 2))) IS NOT NULL
")->fetchColumn();
printf("Would add the column and fill %d translation rows.\n", $candidates);

if ($dryRun) {
    exit(0);
}

$pdo->beginTransaction();
try {
    $pdo->exec("ALTER TABLE menu_item_translations ADD COLUMN description TEXT NULL");
    $filled = $pdo->exec($fillSql);
    $pdo->commit();
    printf("Added the column; %d rows updated. Migration completed successfully.\n", $filled);
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
