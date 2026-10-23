#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Grants /admin/api/recipes, /admin/api/ingredients and /admin/api/menu-items to the roles that may open
 * the legacy /admin/recipes page. (/admin/api/menu-items has its own path because the link endpoint
 * writes a menu item, not a recipe.)
 * Idempotent: re-running only merges roles. --dry-run prints what would change.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$pagePaths = ['/admin/recipes'];
$apiPaths = ['admin/api/recipes', 'admin/api/ingredients', 'admin/api/menu-items'];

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
    echo "No permission row matches " . implode(' or ', $pagePaths) . "; nothing granted (webmaster always has access).\n";
    exit(0);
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
    $pdo->commit();
    echo "Migration completed successfully.\n";
} catch (PDOException $e) {
    $pdo->rollBack();
    fwrite(STDERR, "Migration failed, rolled back. Error: " . $e->getMessage() . "\n");
    exit(1);
}
