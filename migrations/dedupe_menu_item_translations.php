#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Removes duplicate (parent, language) translation rows (keeping the lowest id) and adds a unique index,
 * for menu_item_translations and menu_section_translations. Refuses to run when duplicates differ in
 * their content unless --force is passed. Idempotent. --dry-run prints counts only.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$force = in_array('--force', $argv ?? [], true);

$targets = [
    ['table' => 'menu_item_translations', 'parent' => 'menu_item_id', 'columns' => ['name', 'description'], 'index' => 'menu_item_translations_item_language_uniq'],
    ['table' => 'menu_section_translations', 'parent' => 'menu_section_id', 'columns' => ['name'], 'index' => 'menu_section_translations_section_language_uniq'],
];

$plans = [];
foreach ($targets as $t) {
    $table = $t['table'];
    $parent = $t['parent'];
    $differs = implode(' OR ', array_map(fn(string $c) => "COUNT(DISTINCT $c) > 1 OR (COUNT($c) > 0 AND COUNT($c) < COUNT(*))", $t['columns']));
    $dupGroups = $pdo->query("SELECT $parent AS parent_id, language_id, ($differs) AS differs FROM $table GROUP BY $parent, language_id HAVING COUNT(*) > 1 ORDER BY $parent, language_id")->fetchAll(PDO::FETCH_ASSOC);
    $differing = array_values(array_filter($dupGroups, fn(array $r) => $r['differs']));
    $indexExists = (bool) $pdo->query("SELECT 1 FROM pg_indexes WHERE tablename = " . $pdo->quote($table) . " AND indexname = " . $pdo->quote($t['index']))->fetchColumn();
    $plans[] = $t + ['dupGroups' => $dupGroups, 'differing' => $differing, 'indexExists' => $indexExists];
    printf("%s: %d duplicate (%s, language_id) groups, %d with differing content, unique index %s.\n", $table, count($dupGroups), $parent, count($differing), $indexExists ? 'present' : 'missing');
}

$todo = array_filter($plans, fn(array $p) => $p['dupGroups'] !== [] || !$p['indexExists']);
if ($todo === []) {
    echo "Nothing to do.\n";
    exit(0);
}

if ($dryRun) {
    exit(0);
}

foreach ($plans as $p) {
    if ($p['differing'] !== [] && !$force) {
        printf("%s: duplicates with differing content found (re-run with --force to keep the lowest id). First pairs:\n", $p['table']);
        foreach (array_slice($p['differing'], 0, 10) as $row) {
            printf("  %s=%d language_id=%d\n", $p['parent'], $row['parent_id'], $row['language_id']);
        }
        exit(1);
    }
}

$pdo->beginTransaction();

try {
    foreach ($plans as $p) {
        $table = $p['table'];
        $parent = $p['parent'];
        $deleted = $pdo->exec("DELETE FROM $table t USING $table k WHERE t.$parent = k.$parent AND t.language_id = k.language_id AND t.id > k.id");
        $pdo->exec("CREATE UNIQUE INDEX IF NOT EXISTS {$p['index']} ON $table ($parent, language_id)");
        printf("%s: deleted %d rows, unique index ensured.\n", $table, $deleted);
    }
    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
