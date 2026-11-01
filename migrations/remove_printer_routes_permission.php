#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Routing moves to menu administration (spec docs/superpowers/specs/2026-11-01-routing-moves-to-menu-admin-design.md
 * 1.5): the Printers page's routing matrix and its three `/admin/api/printer-routes` routes are gone, so the
 * permission row `admin/api/printer-routes` that `add_api_permissions_for_printers.php` created for them guards
 * nothing. A row for a path no route answers is an orphan cell on the Staff page's permission matrix, offering a
 * grant that does nothing.
 *
 * Removes that ONE row. `/admin/printers` and `admin/api/printers` stay: the Printers page itself is not going
 * anywhere. The match is on the stored path exactly, never a LIKE, so no neighbouring row can be caught by it.
 *
 * Idempotent: with no such row it prints that there is nothing to remove and changes nothing. --dry-run runs every
 * step, prints what it would remove and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$path = 'admin/api/printer-routes';

$pdo->beginTransaction();
try {
    $select = $pdo->prepare('SELECT id, path, allowed_roles FROM user_permissions WHERE path = :path ORDER BY id');
    $select->execute(['path' => $path]);
    $rows = $select->fetchAll(PDO::FETCH_ASSOC);

    if ($rows === []) {
        echo "No permission row '{$path}': nothing to remove.\n";
    } else {
        foreach ($rows as $row) {
            printf(
                "Removing permission row #%d '%s' (roles: %s).\n",
                $row['id'],
                $row['path'],
                $row['allowed_roles'] === null || $row['allowed_roles'] === '' ? '(none)' : $row['allowed_roles']
            );
        }
        $delete = $pdo->prepare('DELETE FROM user_permissions WHERE path = :path');
        $delete->execute(['path' => $path]);
        printf("%d row(s) removed.\n", $delete->rowCount());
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
