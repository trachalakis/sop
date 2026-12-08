#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Waiter Orders app (2026-12-08), schema half. Spec docs/superpowers/specs/2026-12-08-waiter-orders-app-design.md.
 *
 *  - order_entries.is_held                BOOLEAN NOT NULL DEFAULT false   on the bill, held back from the kitchen
 *  - order_entry_groups.user_id           INT NULL -> users (SET NULL)     who sent the round
 *  - order_entry_groups.client_key        VARCHAR(36) NULL, UNIQUE         makes a re-sent round a no-op
 *  - order_entry_cancellations.user_id    INT NULL -> users (SET NULL)     who cancelled the unit
 *  - orders.bill_printed_at               TIMESTAMPTZ NULL                 "wants the bill" until paid or re-ordered
 *  - order_payments                       one row per payment taken on a table (amount, method, family, split
 *                                         share, cash tendered, who, when, and a void stamp)
 *
 * Additive only; nothing is backfilled and no existing row changes. Idempotent (IF NOT EXISTS throughout), so a
 * second run changes nothing. --dry-run runs every step, prints the summary and rolls back (Postgres DDL is
 * transactional).
 *
 * Runs BEFORE the code: the entities map every column above.
 *
 * It also REPORTS (and changes nothing about) the open table orders that already have ticked lines: the legacy
 * page paid by ticking lines, the new app by recorded amounts, so such an order would read as owed again.
 * Close every open table before deploying.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$hasColumn = function (string $table, string $column) use ($pdo): bool {
    $stmt = $pdo->prepare(
        'SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?'
    );
    $stmt->execute([$table, $column]);

    return (bool) $stmt->fetchColumn();
};
$hasTable = fn (string $table): bool => (bool) $pdo->query("SELECT to_regclass('{$table}') IS NOT NULL")->fetchColumn();

$columns = [
    ['order_entries', 'is_held', 'BOOLEAN NOT NULL DEFAULT false'],
    ['order_entry_groups', 'user_id', 'INTEGER NULL REFERENCES users (id) ON DELETE SET NULL'],
    ['order_entry_groups', 'client_key', 'VARCHAR(36) NULL'],
    ['order_entry_cancellations', 'user_id', 'INTEGER NULL REFERENCES users (id) ON DELETE SET NULL'],
    ['orders', 'bill_printed_at', 'TIMESTAMPTZ NULL'],
];

try {
    $pdo->beginTransaction();

    foreach ($columns as [$table, $column, $definition]) {
        $existed = $hasColumn($table, $column);
        $pdo->exec("ALTER TABLE {$table} ADD COLUMN IF NOT EXISTS {$column} {$definition}");
        printf(
            "%-28s %-16s %s\n",
            $table,
            $column,
            $existed ? 'already exists, kept' : ($dryRun ? 'would be added' : 'added')
        );
    }

    $pdo->exec(
        'CREATE UNIQUE INDEX IF NOT EXISTS order_entry_groups_client_key_unique ON order_entry_groups (client_key)'
    );

    $paymentsExisted = $hasTable('order_payments');
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS order_payments (
            id SERIAL PRIMARY KEY,
            order_id INTEGER NOT NULL REFERENCES orders (id) ON DELETE CASCADE,
            amount NUMERIC(10,2) NOT NULL,
            method VARCHAR(8) NOT NULL,
            family INTEGER NULL,
            share_index INTEGER NULL,
            share_count INTEGER NULL,
            share_base NUMERIC(10,2) NULL,
            tendered NUMERIC(10,2) NULL,
            user_id INTEGER NULL REFERENCES users (id) ON DELETE SET NULL,
            created_at TIMESTAMPTZ NOT NULL,
            voided_at TIMESTAMPTZ NULL,
            voided_by INTEGER NULL REFERENCES users (id) ON DELETE SET NULL,
            CONSTRAINT order_payments_method_check CHECK (method IN ('cash', 'card', 'other')),
            CONSTRAINT order_payments_amount_check CHECK (amount > 0)
        )"
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS order_payments_order_idx ON order_payments (order_id)');
    printf(
        "%-28s %-16s %s; %d rows\n",
        'order_payments',
        '(table)',
        $paymentsExisted ? 'already exists, kept' : ($dryRun ? 'would be created' : 'created'),
        (int) $pdo->query('SELECT count(*) FROM order_payments')->fetchColumn()
    );

    $open = (int) $pdo->query(
        "SELECT count(*) FROM orders WHERE status = 'OPEN' AND table_id IS NOT NULL AND cancelled_at IS NULL"
    )->fetchColumn();
    $ticked = (int) $pdo->query(
        "SELECT count(*) FROM orders o
          WHERE o.status = 'OPEN' AND o.table_id IS NOT NULL AND o.cancelled_at IS NULL
            AND EXISTS (SELECT 1 FROM order_entries e WHERE e.order_id = o.id AND e.is_paid)
            AND NOT EXISTS (SELECT 1 FROM order_payments p WHERE p.order_id = o.id)"
    )->fetchColumn();
    printf("\nOpen table orders right now: %d.\n", $open);
    if ($ticked > 0) {
        printf(
            "WARNING: %d of them have lines already ticked as paid by the old page and no recorded payment.\n"
            . "         The new app would show those lines as owed again. Close these tables before deploying.\n",
            $ticked
        );
    } else {
        echo "None of them has lines ticked as paid without a recorded payment.\n";
    }

    if ($dryRun) {
        $pdo->rollBack();
        echo "\nDry run: rolled back, nothing written.\n";
    } else {
        $pdo->commit();
        echo "\nMigration completed successfully.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
