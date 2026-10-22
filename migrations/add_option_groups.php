#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Creates option_groups, adds extras.option_group_id / extras.position, and wraps every
 * item's and section's existing extras in one optional group "Έξτρα".
 * Idempotent: skips entirely when option_groups already exists. --dry-run prints counts only.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$exists = (bool) $pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_name = 'option_groups'")->fetchColumn();
if ($exists) {
    die("Table 'option_groups' already exists. Nothing to do.\n");
}

$itemsWithExtras = $pdo->query("SELECT menu_item_id, COUNT(*) AS n FROM extras WHERE menu_item_id IS NOT NULL GROUP BY menu_item_id ORDER BY menu_item_id")->fetchAll(PDO::FETCH_ASSOC);
$sectionsWithExtras = $pdo->query("SELECT menu_section_id, COUNT(*) AS n FROM extras WHERE menu_item_id IS NULL AND menu_section_id IS NOT NULL GROUP BY menu_section_id ORDER BY menu_section_id")->fetchAll(PDO::FETCH_ASSOC);

$itemExtras = array_sum(array_column($itemsWithExtras, 'n'));
$sectionExtras = array_sum(array_column($sectionsWithExtras, 'n'));
printf("Would create %d item groups (%d extras) and %d section groups (%d extras).\n", count($itemsWithExtras), $itemExtras, count($sectionsWithExtras), $sectionExtras);

if ($dryRun) {
    exit(0);
}

$pdo->beginTransaction();

try {
    $pdo->exec("
        CREATE TABLE option_groups (
            id              SERIAL PRIMARY KEY,
            title           VARCHAR(128) NOT NULL,
            is_required     BOOLEAN NOT NULL DEFAULT FALSE,
            max_choices     INTEGER NOT NULL DEFAULT 1,
            position        INTEGER NOT NULL DEFAULT 0,
            menu_item_id    INTEGER NULL REFERENCES menu_items(id) ON DELETE CASCADE,
            menu_section_id INTEGER NULL REFERENCES menu_sections(id) ON DELETE CASCADE,
            CONSTRAINT option_groups_one_owner CHECK ((menu_item_id IS NULL) <> (menu_section_id IS NULL))
        )
    ");
    $pdo->exec("CREATE INDEX option_groups_menu_item_idx ON option_groups (menu_item_id)");
    $pdo->exec("CREATE INDEX option_groups_menu_section_idx ON option_groups (menu_section_id)");
    $pdo->exec("ALTER TABLE extras ADD COLUMN option_group_id INTEGER NULL REFERENCES option_groups(id) ON DELETE CASCADE");
    $pdo->exec("ALTER TABLE extras ADD COLUMN position INTEGER NOT NULL DEFAULT 0");
    echo "Created option_groups and the two extras columns.\n";

    $insertGroup = $pdo->prepare("INSERT INTO option_groups (title, is_required, max_choices, position, menu_item_id, menu_section_id) VALUES ('Έξτρα', FALSE, :max, 0, :item, :section) RETURNING id");
    $selectExtras = $pdo->prepare("SELECT id FROM extras WHERE menu_item_id = :item ORDER BY id");
    $selectSectionExtras = $pdo->prepare("SELECT id FROM extras WHERE menu_item_id IS NULL AND menu_section_id = :section ORDER BY id");
    $attach = $pdo->prepare("UPDATE extras SET option_group_id = :group, position = :pos WHERE id = :id");

    $attached = 0;
    foreach ($itemsWithExtras as $row) {
        $insertGroup->execute(['max' => (int) $row['n'], 'item' => $row['menu_item_id'], 'section' => null]);
        $groupId = (int) $insertGroup->fetchColumn();
        $selectExtras->execute(['item' => $row['menu_item_id']]);
        $pos = 1;
        foreach ($selectExtras->fetchAll(PDO::FETCH_COLUMN) as $extraId) {
            $attach->execute(['group' => $groupId, 'pos' => $pos++, 'id' => $extraId]);
            $attached++;
        }
    }
    foreach ($sectionsWithExtras as $row) {
        $insertGroup->execute(['max' => (int) $row['n'], 'item' => null, 'section' => $row['menu_section_id']]);
        $groupId = (int) $insertGroup->fetchColumn();
        $selectSectionExtras->execute(['section' => $row['menu_section_id']]);
        $pos = 1;
        foreach ($selectSectionExtras->fetchAll(PDO::FETCH_COLUMN) as $extraId) {
            $attach->execute(['group' => $groupId, 'pos' => $pos++, 'id' => $extraId]);
            $attached++;
        }
    }

    $pdo->commit();
    printf("Created %d groups and attached %d extras. Migration completed successfully.\n", count($itemsWithExtras) + count($sectionsWithExtras), $attached);
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
