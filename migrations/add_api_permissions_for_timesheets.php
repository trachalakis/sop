#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Timesheets page, permissions: grants `/admin/timesheets` and `admin/api/timesheets` to the roles allowed on the
 * legacy per-employee scans page, `/admin/scans/user`, which the page replaced (spec
 * docs/superpowers/specs/2026-11-03-timesheets-page-design.md 1.1).
 *
 * The source and the page target are different paths this time: `/admin/scans/user` is now only a redirect to
 * `/admin/timesheets`, so whoever could read an employee's month there is who should read it on the page. The API
 * path is the one the Authorization middleware checks in its own right -- a role that can open the page would
 * otherwise get a 403 from every read and write the Vue section makes. One `admin/api/timesheets` row covers all of
 * the section's calls (the month read and the shift add / edit / delete): the match is an unanchored regex.
 *
 * The rule for the source is the middleware's own unanchored match, so a role granted on `/admin/scans` or on a
 * broader row is found through it. When NO row matches, there is nobody to copy roles from and both paths still get a
 * row each, with NO roles. Access is unchanged -- an empty list admits only `webmaster`, exactly as a missing row
 * does -- but the row is what makes the path a cell on the Staff page's permission matrix, which is built from the
 * rows that exist. A NULL is what Doctrine's simple_array writes for an empty list, so it is what is written here.
 *
 * There is nothing to remove: the retired route had no row of its own to orphan beyond the source, and the raw
 * `/admin/scans` list and its writes keep theirs.
 *
 * Idempotent: a path that already has a row is only ever merged into, never blanked and never duplicated, and a role
 * that can already reach a path through an unanchored regex row is not granted a second time. --dry-run runs every
 * step, prints what it would do and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$sourcePath = '/admin/scans/user';
// The page path first: the order the lines are printed in is the order the owner reads them.
$targetPaths = ['/admin/timesheets', 'admin/api/timesheets'];

$splitRoles = fn(string $csv): array => array_values(array_filter(array_map('trim', explode(',', $csv))));

$permissionRows = $pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC);
// The Authorization middleware's own matching rule, in the one place it is spelled for migrations, with a unit
// test that holds it to the middleware's answers: see migrations/lib/permission_roles.php.
$rule = require __DIR__ . '/lib/permission_roles.php';
$rolesAllowedOn = fn(string $path): array => $rule($path, $permissionRows);

// webmaster bypasses every check and is never stored in allowed_roles (the permission matrix refuses it there).
$roles = array_values(array_diff($rolesAllowedOn($sourcePath), ['webmaster']));
printf("Roles allowed on %s: %s\n", $sourcePath, $roles === [] ? '(none)' : implode(', ', $roles));

$pdo->beginTransaction();
try {
    if ($roles === []) {
        $nullable = $pdo->query(
            "SELECT is_nullable FROM information_schema.columns
             WHERE table_schema = current_schema() AND table_name = 'user_permissions' AND column_name = 'allowed_roles'"
        )->fetchColumn();
        if ($nullable !== 'YES') {
            throw new RuntimeException(
                'user_permissions.allowed_roles still forbids NULL, so a row with no roles cannot be stored: '
                . 'run migrations/allow_empty_permission_roles.php first'
            );
        }

        echo "No permission row matches {$sourcePath}, so there are no roles to copy and only the webmaster role "
            . "can open the Timesheets page.\n";
    }

    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $insert = $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)');

    $created = [];
    foreach ($targetPaths as $path) {
        $select->execute(['path' => $path]);
        $row = $select->fetch(PDO::FETCH_ASSOC);

        if ($row) {
            // Only the roles this path cannot already be reached with: an unanchored regex row may cover it.
            $missing = array_values(array_diff($roles, $rolesAllowedOn($path)));
            if ($missing === []) {
                echo "'{$path}' already has a row and needs no role added: left exactly as it is.\n";
                continue;
            }
            $merged = array_values(array_unique(array_merge($splitRoles((string) $row['allowed_roles']), $missing)));
            $update->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
            echo "Updated '{$path}' with roles: " . implode(', ', $merged) . "\n";
            continue;
        }

        $insert->execute(['path' => $path, 'roles' => $roles === [] ? null : implode(',', $roles)]);
        $created[] = $path;
        printf("Inserted '%s' with %s.\n", $path, $roles === [] ? 'no roles' : 'roles: ' . implode(', ', $roles));
    }

    if ($created !== [] && $roles === []) {
        echo "The Timesheets page is webmaster-only until a role is granted. Grant it on the Staff page's permission "
            . "matrix: " . implode(', ', $created) . " are cells there now (both are needed: the page path "
            . "and the API path are checked separately).\n";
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
