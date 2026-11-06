#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Take-away app redesign, permissions: one `/take-out/*` row that admits the `terminal` role (the till tablet) to the
 * page, its JSON API (`/take-out/api/...`) and the legacy endpoints that stay (`/take-out/create`, `/payment`, ...).
 *
 * The match is the Authorization middleware's unanchored regex, so this one row covers every path under /take-out and
 * the API needs no row of its own -- the same shape as the Reservations app's `/reservations-app/*`. No row matched
 * `/take-out` on this install before, so the app was webmaster-only; `terminal` is the only role granted here, by
 * decision (the owner's tablet), and `webmaster` bypasses every check and is never stored.
 *
 * Idempotent: a role that can already reach `/take-out/api/data` through any row is not added again, an existing row
 * is merged into and never blanked, and a second run changes nothing. --dry-run runs every step, prints what it
 * would do and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$path = '/take-out/*';
$grant = ['terminal'];
// A probe path under the API: the row must reach it, not only the bare page.
$probe = '/take-out/api/data';

$splitRoles = fn(string $csv): array => array_values(array_filter(array_map('trim', explode(',', $csv))));

$permissionRows = $pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC);
// The Authorization middleware's own matching rule, in the one place it is spelled for migrations.
$rule = require __DIR__ . '/lib/permission_roles.php';
$already = $rule($probe, $permissionRows);
printf("Roles allowed on %s: %s\n", $probe, $already === [] ? '(none)' : implode(', ', $already));

$pdo->beginTransaction();
try {
    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $select->execute(['path' => $path]);
    $row = $select->fetch(PDO::FETCH_ASSOC);

    if ($row) {
        $missing = array_values(array_diff($grant, $already));
        if ($missing === []) {
            echo "'{$path}' already has a row and needs no role added: left exactly as it is.\n";
        } else {
            $merged = array_values(array_unique(array_merge($splitRoles((string) $row['allowed_roles']), $missing)));
            $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id')
                ->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
            echo "Updated '{$path}' with roles: " . implode(', ', $merged) . "\n";
        }
    } else {
        $missing = array_values(array_diff($grant, $already));
        if ($missing === []) {
            echo "Every granted role can already reach {$probe} through another row: nothing to insert.\n";
        } else {
            $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)')
                ->execute(['path' => $path, 'roles' => implode(',', $grant)]);
            printf("Inserted '%s' with roles: %s.\n", $path, implode(', ', $grant));
        }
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
