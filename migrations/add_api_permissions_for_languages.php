#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Grants /admin/api/languages and /admin/api/strings to the roles that may open /admin/languages, per CLAUDE.md:
 * the Vue section writes through those two paths, and the Authorization middleware checks each of them in its own
 * right, so a role that can open the page but holds no row for the API gets a 403 from every click on it.
 *
 * Unlike the staff migration this one mirrors nothing onto a new page path: the sidebar has always pointed at
 * /admin/languages and this task only changes what that route renders, so the page's own grant — whatever it is —
 * is already the right one.
 *
 * Idempotent: re-running only merges roles. --dry-run runs every step, prints the result and rolls back.
 *
 * On this install `user_permissions` holds nine rows and none of them matches an /admin/* page, so no role is
 * allowed on /admin/languages at all, the page is webmaster-only (webmaster bypasses every check), and the script
 * inserts nothing and exits 0. That is the expected outcome here, not a failure, and it is printed as such — the
 * script only has work to do once the owner grants the page to a non-webmaster role.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$pagePaths = ['/admin/languages'];
$apiPaths = ['admin/api/languages', 'admin/api/strings'];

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
        . "nothing inserted, nothing changed (webmaster always has access).\n";
    exit(0);
}

$pdo->beginTransaction();
try {
    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $insert = $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)');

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
