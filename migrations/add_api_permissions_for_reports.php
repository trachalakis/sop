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
 * allowed on the legacy page at all: it is webmaster-only (webmaster bypasses every check), the script inserts
 * nothing and exits 0. That is the expected outcome here, not a failure, and it is printed as such rather than
 * looking like a silent no-op: the new page is webmaster-only too, until the owner grants it on the Staff page.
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

if ($roles === []) {
    echo "No permission row matches " . implode(' or ', $pagePaths) . ", so only the webmaster role can open the page: "
        . "nothing inserted, nothing changed (webmaster always has access). "
        . "{$newPagePath} and " . implode(', ', $apiPaths) . " stay webmaster-only too; grant them on the Staff page "
        . "when another role should see the new Reports page.\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $insert = $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)');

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
    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing written.\n";
    } else {
        $pdo->commit();
        echo "Migration completed successfully.\n";
    }
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
