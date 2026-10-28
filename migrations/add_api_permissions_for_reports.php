#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Grants /admin/api/reports and /admin/reports to the roles that may open the legacy /admin/report page, per
 * CLAUDE.md: the Vue section reads through the API path, the sidebar points at the new page path, and the
 * Authorization middleware checks each of them in its own right, so a role that could open the old report would
 * otherwise get a 403 from the new one.
 *
 * Idempotent: re-running only merges roles, and a role that can already open /admin/reports (an unanchored regex
 * row such as `/admin/report` matches it too) is not given a second row. --dry-run runs every step, prints the
 * result and rolls back. `webmaster` is never copied: it bypasses the checks, and the permission matrix forbids it
 * in allowed_roles.
 *
 * On this install `user_permissions` holds nine rows and none of them matches /admin/report, so no role is
 * allowed on the legacy page at all: it is webmaster-only (webmaster bypasses every check). There is nobody to copy
 * roles from, but the new paths are still given a row each, with NO roles. Access is unchanged (an empty list
 * admits only `webmaster`, exactly as a missing row does), yet the row is what makes the path a cell on the Staff
 * page's permission matrix: that page builds the matrix from the rows that exist, and
 * `PUT /admin/api/permissions/{id}` 404s on a row that does not, so with no row there would be nothing to grant.
 * A NULL is what Doctrine's simple_array writes for an empty list, so it is what is written here. A row that
 * already exists is left exactly as it is: re-running never adds a second row and never blanks one with roles.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$pagePaths = ['/admin/report'];
$newPagePath = '/admin/reports';
$apiPaths = ['admin/api/reports'];

$splitRoles = fn(string $csv): array => array_values(array_filter(array_map('trim', explode(',', $csv))));

$permissionRows = $pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC);
// Same matching rule as the Authorization middleware: the stored path is an unanchored regex.
$rolesAllowedOn = function (string $path) use ($permissionRows, $splitRoles): array {
    $allowed = [];
    foreach ($permissionRows as $row) {
        $regex = '/' . str_replace('/', '\/', $row['path']) . '/';
        if (@preg_match($regex, $path) === 1) {
            $allowed = array_merge($allowed, $splitRoles((string) $row['allowed_roles']));
        }
    }
    return array_values(array_unique($allowed));
};

$roles = [];
foreach ($pagePaths as $path) {
    // webmaster bypasses every check and is never stored in allowed_roles (the permission matrix refuses it there).
    $pathRoles = array_values(array_diff($rolesAllowedOn($path), ['webmaster']));
    printf("Roles allowed on %s: %s\n", $path, $pathRoles === [] ? '(none)' : implode(', ', $pathRoles));
    $roles = array_values(array_unique(array_merge($roles, $pathRoles)));
}

$pdo->beginTransaction();
try {
    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $insert = $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)');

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

        echo "No permission row matches " . implode(' or ', $pagePaths) . ", so there are no roles to copy and only "
            . "the webmaster role can open the legacy page.\n";
        $created = [];
        foreach (array_merge([$newPagePath], $apiPaths) as $path) {
            $select->execute(['path' => $path]);
            if ($select->fetch(PDO::FETCH_ASSOC)) {
                echo "'{$path}' already has a row: left exactly as it is.\n";
                continue;
            }
            $insert->execute(['path' => $path, 'roles' => null]);
            $created[] = $path;
            echo "Inserted '{$path}' with no roles.\n";
        }
        if ($created !== []) {
            echo "The new Reports page is webmaster-only until a role is granted. Grant it on the Staff page's "
                . "permission matrix: " . implode(' and ', $created) . " are cells there now (both are needed: the "
                . "page path and the API path are checked separately).\n";
        }
    } else {
        // The page: only the roles that can open /admin/report and cannot yet open /admin/reports need a row.
        $missingOnPage = array_values(array_diff($roles, $rolesAllowedOn($newPagePath)));
        if ($missingOnPage === []) {
            echo "Every role allowed on " . implode(' or ', $pagePaths) . " can already open {$newPagePath}: page row left alone.\n";
        } else {
            $select->execute(['path' => $newPagePath]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $merged = array_values(array_unique(array_merge($splitRoles((string) $row['allowed_roles']), $missingOnPage)));
                $update->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
                echo "Updated '{$newPagePath}' with roles: " . implode(', ', $merged) . "\n";
            } else {
                $insert->execute(['path' => $newPagePath, 'roles' => implode(',', $missingOnPage)]);
                echo "Inserted '{$newPagePath}' with roles: " . implode(', ', $missingOnPage) . "\n";
            }
        }

        foreach ($apiPaths as $apiPath) {
            $select->execute(['path' => $apiPath]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if ($row) {
                $merged = array_values(array_unique(array_merge($splitRoles((string) $row['allowed_roles']), $roles)));
                $update->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
                echo "Updated '{$apiPath}' with roles: " . implode(', ', $merged) . "\n";
            } else {
                $insert->execute(['path' => $apiPath, 'roles' => implode(',', $roles)]);
                echo "Inserted '{$apiPath}' with roles: " . implode(', ', $roles) . "\n";
            }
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
