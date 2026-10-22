#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * add_option_groups.php wrapped every section's extras into one section group whose choices still carry
 * menu_section_id, so they were both order-time extras for every item of the section and API templates.
 * This copies each such group onto every non-archived item of the section as a real item group
 * (with item-owned extras), then detaches the section choices (menu_section_id = NULL) so they are
 * pure templates. Idempotent: does nothing when no section group has choices with menu_section_id.
 * --dry-run prints counts only.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$groups = $pdo->query("
    SELECT g.id, g.menu_section_id, g.title, g.is_required, g.max_choices,
           (SELECT COUNT(*) FROM extras e WHERE e.option_group_id = g.id) AS choices,
           (SELECT COUNT(*) FROM menu_items i WHERE i.menu_section_id = g.menu_section_id AND i.is_archived = FALSE) AS items
    FROM option_groups g
    WHERE g.menu_section_id IS NOT NULL
      AND EXISTS (SELECT 1 FROM extras e WHERE e.option_group_id = g.id AND e.menu_section_id IS NOT NULL)
    ORDER BY g.id
")->fetchAll(PDO::FETCH_ASSOC);

if ($groups === []) {
    echo "Nothing to convert.\n";
    exit(0);
}

if ($dryRun) {
    foreach ($groups as $g) {
        printf("Section %d, group '%s': %d choices, %d non-archived items.\n", $g['menu_section_id'], $g['title'], $g['choices'], $g['items']);
    }
    printf("Would convert %d section groups.\n", count($groups));
    exit(0);
}

$pdo->beginTransaction();

try {
    $selectItems = $pdo->prepare("SELECT id FROM menu_items WHERE menu_section_id = :section AND is_archived = FALSE ORDER BY id");
    $selectChoices = $pdo->prepare("SELECT name, price, position FROM extras WHERE option_group_id = :group ORDER BY position, id");
    $maxPosition = $pdo->prepare("SELECT COALESCE(MAX(position), 0) FROM option_groups WHERE menu_item_id = :item");
    $insertGroup = $pdo->prepare("INSERT INTO option_groups (title, is_required, max_choices, position, menu_item_id, menu_section_id) VALUES (:title, :required, :max, :pos, :item, NULL) RETURNING id");
    $insertExtra = $pdo->prepare("INSERT INTO extras (name, price, position, menu_item_id, menu_section_id, option_group_id) VALUES (:name, :price, :pos, :item, NULL, :group)");
    $detach = $pdo->prepare("UPDATE extras SET menu_section_id = NULL WHERE option_group_id = :group");

    $groupsCreated = 0;
    $extrasCreated = 0;
    $detached = 0;
    foreach ($groups as $g) {
        $selectChoices->execute(['group' => $g['id']]);
        $choices = $selectChoices->fetchAll(PDO::FETCH_ASSOC);
        $selectItems->execute(['section' => $g['menu_section_id']]);
        foreach ($selectItems->fetchAll(PDO::FETCH_COLUMN) as $itemId) {
            $maxPosition->execute(['item' => $itemId]);
            $insertGroup->bindValue('title', $g['title']);
            $insertGroup->bindValue('required', $g['is_required'], PDO::PARAM_BOOL);
            $insertGroup->bindValue('max', (int) $g['max_choices'], PDO::PARAM_INT);
            $insertGroup->bindValue('pos', (int) $maxPosition->fetchColumn() + 1, PDO::PARAM_INT);
            $insertGroup->bindValue('item', (int) $itemId, PDO::PARAM_INT);
            $insertGroup->execute();
            $newGroupId = (int) $insertGroup->fetchColumn();
            $groupsCreated++;
            foreach ($choices as $c) {
                $insertExtra->execute(['name' => $c['name'], 'price' => $c['price'], 'pos' => $c['position'], 'item' => $itemId, 'group' => $newGroupId]);
                $extrasCreated++;
            }
        }
        $detach->execute(['group' => $g['id']]);
        $detached += $detach->rowCount();
    }

    $pdo->commit();
    printf("Created %d item groups and %d item extras; detached %d section template choices. Migration completed successfully.\n", $groupsCreated, $extrasCreated, $detached);
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
