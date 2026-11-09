#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Drops `ecr_queue`, the fiscal cash-register (ECR) job queue. The subsystem is gone: nothing creates, reads or
 * acknowledges these rows any more (the `EcrJob` entity, its repository and the two `/api/ecr/*` endpoints were
 * removed). Run it AFTER the code deploy -- before then, order creation still inserts into the table.
 *
 * Irreversible: the rows are lost. The original table definition is in migrations/add_ecr_queue.php.
 *
 * Idempotent: DROP TABLE IF EXISTS, so a second run changes nothing. --dry-run runs the drop, prints the row count
 * and rolls back (Postgres DDL is transactional, so the table comes back with it).
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$exists = function () use ($pdo): bool {
    return (int) $pdo->query(
        "SELECT count(*) FROM information_schema.tables WHERE table_name = 'ecr_queue'"
    )->fetchColumn() > 0;
};

try {
    if (!$exists()) {
        echo "Table 'ecr_queue' does not exist, so this run drops nothing.\n";
        exit(0);
    }

    $rows = (int) $pdo->query('SELECT count(*) FROM ecr_queue')->fetchColumn();
    printf("Table 'ecr_queue' holds %d row(s); they are lost with it.\n", $rows);

    $pdo->beginTransaction();
    $pdo->exec('DROP TABLE IF EXISTS ecr_queue');
    echo "Dropped table 'ecr_queue'.\n";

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
