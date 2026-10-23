#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Grants /admin/api/supplies, /admin/api/supply-groups and /admin/api/suppliers to the roles that may open
 * either legacy page, /admin/supplies or /admin/suppliers (the two pages were merged into /admin/supplies).
 * When /admin/suppliers allowed roles that /admin/supplies does not, the page path /admin/supplies is
 * granted to the union too, so those roles can reach the merged page instead of bouncing to /login.
 * Idempotent: re-running only merges roles. --dry-run prints what would change.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$pagePath = '/admin/supplies';
$legacyPaths = [$pagePath, '/admin/suppliers'];
$apiPaths = ['admin/api/supplies', 'admin/api/supply-groups', 'admin/api/suppliers'];

$splitRoles = fn(string $csv): array => array_values(array_filter(array_map('trim', explode(',', $csv))));

$permissionRows = $pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC);
$rolesByPath = [];
foreach ($legacyPaths as $path) {
    $rolesByPath[$path] = [];
    foreach ($permissionRows as $row) {
        // Same matching rule as the Authorization middleware: the stored path is an unanchored regex.
        $regex = '/' . str_replace('/', '\/', $row['path']) . '/';
        if (@preg_match($regex, $path) === 1) {
            $rolesByPath[$path] = array_merge($rolesByPath[$path], $splitRoles((string) $row['allowed_roles']));
        }
    }
    $rolesByPath[$path] = array_values(array_unique($rolesByPath[$path]));
    printf("Roles allowed on %s: %s\n", $path, $rolesByPath[$path] === [] ? '(none)' : implode(', ', $rolesByPath[$path]));
}
$roles = array_values(array_unique(array_merge(...array_values($rolesByPath))));

if ($roles === []) {
    echo "No permission row matches " . implode(' or ', $legacyPaths) . "; nothing granted (webmaster always has access).\n";
    exit(0);
}
$missingOnPage = array_values(array_diff($roles, $rolesByPath[$pagePath]));
printf("Union of both paths: %s\n", implode(', ', $roles));
if ($missingOnPage !== []) {
    printf("%s lacks %s, which would be granted on the page path as well.\n", $pagePath, implode(', ', $missingOnPage));
}
if ($dryRun) {
    foreach ($apiPaths as $apiPath) {
        echo "Would grant '{$apiPath}' to: " . implode(', ', $roles) . "\n";
    }
    exit(0);
}

$pdo->beginTransaction();
try {
    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $insert = $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)');
    $grant = function (string $path, array $grantRoles) use ($select, $update, $insert, $splitRoles): void {
        $select->execute(['path' => $path]);
        $row = $select->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $merged = array_values(array_unique(array_merge($splitRoles((string) $row['allowed_roles']), $grantRoles)));
            $update->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
            echo "Updated '{$path}' with roles: " . implode(', ', $merged) . "\n";
        } else {
            $insert->execute(['path' => $path, 'roles' => implode(',', $grantRoles)]);
            echo "Inserted '{$path}' with roles: " . implode(', ', $grantRoles) . "\n";
        }
    };
    foreach ($apiPaths as $apiPath) {
        $grant($apiPath, $roles);
    }
    if ($missingOnPage !== []) {
        $grant($pagePath, $missingOnPage);
    }
    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
