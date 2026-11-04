#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Drops the work-schedule / shift-planner tables: `work_shifts` and `daily_role_slots`.
 *
 * The shift planner was deprecated and dropped on 2026-11-04 (the /admin/work-schedule page, its four write routes,
 * the WorkShift and DailyRoleSlot entities and their repositories). Nothing reads either table any more; the
 * payroll record is `scans`, which this does not touch. No other table has a foreign key into either one: the only
 * inbound reference is `work_shifts.daily_role_slot_id` -> `daily_role_slots`, which is why `work_shifts` goes first.
 *
 * IRREVERSIBLE: the rows are gone with the tables. The row counts are printed before the drop (this install held
 * 1 work_shifts row and 4 daily_role_slots rows), so the figures survive in this script's own output.
 *
 * Run AFTER the code that stops mapping the tables is deployed (the entities are deleted, so nothing queries them,
 * but dropping first would only be harmless by luck). Idempotent: `DROP TABLE IF EXISTS`; on a database without the
 * tables it says so and changes nothing. --dry-run runs every step, prints the counts and rolls back (Postgres DDL
 * is transactional, so the tables come back with it).
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

/** Does the table exist? */
$exists = function (string $table) use ($pdo): bool {
    $stmt = $pdo->prepare('SELECT count(*) FROM information_schema.tables WHERE table_schema = current_schema() AND table_name = ?');
    $stmt->execute([$table]);

    return (int) $stmt->fetchColumn() > 0;
};

try {
    $pdo->beginTransaction();

    // work_shifts first: it holds the foreign key to daily_role_slots.
    foreach (['work_shifts', 'daily_role_slots'] as $table) {
        if ($exists($table)) {
            $rows = (int) $pdo->query("SELECT count(*) FROM {$table}")->fetchColumn();
            printf("%s exists with %d row(s); dropping.\n", $table, $rows);
        } else {
            printf("%s is already gone, so this run drops nothing for it.\n", $table);
        }
        $pdo->exec("DROP TABLE IF EXISTS {$table}");
    }

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing written.\n";
    } else {
        $pdo->commit();
        echo "Migration completed successfully.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
