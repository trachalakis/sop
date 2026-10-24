#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Grants /admin/api/staff, /admin/api/roles and /admin/api/permissions to the roles that may open the
 * legacy /admin/users page.
 * Idempotent: re-running only merges roles. --dry-run runs every step, prints the result and rolls back.
 * If no permission row matches /admin/users (the page is webmaster-only, and webmaster bypasses the checks),
 * nothing is inserted and the script exits 0.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$pagePaths = ['/admin/users'];
$apiPaths = ['admin/api/staff', 'admin/api/roles', 'admin/api/permissions'];

$splitRoles = fn(string $csv): array => array_values(array_filter(array_map('trim', explode(',', $csv))));

$permissionRows = $pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC);
$roles = [];
foreach ($pagePaths as $path) {
    $pathRoles = [];
    foreach ($permissionRows as $row) {
        // Same matching rule as the Authorization middleware: the stored path is an unanchored regex.
        $regex = '/' . str_replace('/', '\/', $row['path']) . '/';
        if (@preg_match($regex, $path) === 1) {
            $pathRoles = array_merge($pathRoles, $splitRoles((string) $row['allowed_roles']));
        }
    }
    $pathRoles = array_values(array_unique($pathRoles));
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
