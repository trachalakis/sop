#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Recipes page: recipes.kind, the menu-item -> recipe link (menu_items.recipe_id replaces
 * recipes.menu_item_id, so one recipe can serve several menu items), supplies.base_unit and
 * supplies.base_quantity, and the conversion of the existing recipes and ingredients to g/ml/pc.
 *
 * Idempotent. One transaction; --dry-run runs every step, prints the real row counts, then rolls back.
 * Dropping recipes.menu_item_id is irreversible, so the copy is verified first and the run aborts
 * (rolling back) if any link was not moved.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$columnExists = function (string $table, string $column) use ($pdo): bool {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM information_schema.columns WHERE table_name = ? AND column_name = ?');
    $stmt->execute([$table, $column]);
    return (int) $stmt->fetchColumn() > 0;
};

$pdo->beginTransaction();
try {
    $step = function (string $description, string $sql) use ($pdo): int {
        $count = (int) $pdo->exec($sql);
        echo "Done: $description ($count rows).\n";
        return $count;
    };

    // Link inversion; the recipe normalisation below only belongs to this first pass.
    $firstPass = $columnExists('recipes', 'menu_item_id');

    if (!$columnExists('recipes', 'kind')) {
        $step("Add column 'recipes.kind'", "ALTER TABLE recipes ADD COLUMN IF NOT EXISTS kind VARCHAR(16) NOT NULL DEFAULT 'dish'");
    }
    if (!$columnExists('menu_items', 'recipe_id')) {
        $step("Add column 'menu_items.recipe_id'", 'ALTER TABLE menu_items ADD COLUMN IF NOT EXISTS recipe_id INT NULL REFERENCES recipes(id) ON DELETE SET NULL');
    }

    if ($firstPass) {
        $expected = (int) $pdo->query('SELECT COUNT(*) FROM recipes WHERE menu_item_id IS NOT NULL')->fetchColumn();
        $moved = $step(
            'Copy recipes.menu_item_id into menu_items.recipe_id',
            'UPDATE menu_items mi SET recipe_id = r.id FROM recipes r WHERE r.menu_item_id = mi.id'
        );
        $linked = (int) $pdo->query(
            'SELECT COUNT(*) FROM recipes r WHERE r.menu_item_id IS NOT NULL '
            . 'AND EXISTS (SELECT 1 FROM menu_items mi WHERE mi.id = r.menu_item_id AND mi.recipe_id = r.id)'
        )->fetchColumn();
        if ($moved !== $expected || $linked !== $expected) {
            throw new RuntimeException("Link copy mismatch: $expected recipe links, $moved rows updated, $linked verified. Not dropping recipes.menu_item_id.");
        }

        $step(
            "Mark recipes without a menu item as kind 'prep'",
            "UPDATE recipes SET kind = 'prep' WHERE NOT EXISTS (SELECT 1 FROM menu_items mi WHERE mi.recipe_id = recipes.id)"
        );
        $step("Drop column 'recipes.menu_item_id'", 'ALTER TABLE recipes DROP COLUMN menu_item_id');
    }

    if (!$columnExists('supplies', 'base_unit')) {
        $step("Add column 'supplies.base_unit'", 'ALTER TABLE supplies ADD COLUMN IF NOT EXISTS base_unit VARCHAR(8) NULL');
    }
    if (!$columnExists('supplies', 'base_quantity')) {
        $step("Add column 'supplies.base_quantity'", 'ALTER TABLE supplies ADD COLUMN IF NOT EXISTS base_quantity NUMERIC(12,3) NULL');
    }
    foreach ([['kg', 'g', 1000], ['liters', 'ml', 1000], ['item', 'pc', 1]] as [$priceUnit, $baseUnit, $baseQuantity]) {
        $step(
            "Base unit $baseUnit x $baseQuantity for supplies priced per $priceUnit",
            "UPDATE supplies SET base_unit = '$baseUnit', base_quantity = $baseQuantity "
            . "WHERE price_unit = '$priceUnit' AND base_unit IS NULL AND base_quantity IS NULL"
        );
    }

    if ($firstPass) {
        $step(
            "Normalise dishes to yield_unit 'portion', yield at least 1",
            "UPDATE recipes SET yield_unit = 'portion', yield = GREATEST(yield, 1) WHERE kind = 'dish'"
        );
        $step(
            "Convert kg preparations to grams",
            "UPDATE recipes SET yield_unit = 'g', yield = yield * 1000 WHERE kind = 'prep' AND yield_unit = 'kg'"
        );
    }
    $step("Convert ingredients in kg to g", "UPDATE ingredients SET quantity = quantity * 1000, unit = 'g' WHERE unit = 'kg'");
    $step("Convert ingredients in liters to ml", "UPDATE ingredients SET quantity = quantity * 1000, unit = 'ml' WHERE unit = 'liters'");

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing was written.\n";
        exit(0);
    }
    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
