#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Shopping Lists app redesign (spec docs/superpowers/specs/2026-11-04-shopping-lists-app-redesign-design.md):
 * grants the `shopping_lists_manager` role the redesigned page and its JSON API with ONE `user_permissions` row,
 * path `shopping-lists-app`.
 *
 * Why one row, and why a new one: the Authorization middleware uses a stored path as an UNANCHORED regular
 * expression, so `shopping-lists-app` matches `/shopping-lists-app` (the page), `/shopping-lists-app/api/data` and
 * `/shopping-lists-app/api/list`. The existing rows `shopping-lists-app/update` and `shopping-lists-app/save` match
 * none of those -- neither the bare page nor anything under `/api/` -- so without this row the redesigned page
 * would be webmaster-only. (They are left in place: they are harmless, and `/update` still answers with a redirect.)
 *
 * Idempotent: if the path has a row, the role is merged in only when no row already lets it reach the path
 * (the same unanchored rule, via migrations/lib/permission_roles.php); a row is never blanked or duplicated.
 * --dry-run runs every step, prints what it would do and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$path = 'shopping-lists-app';
// The paths the section serves; all must end up reachable for the role.
$served = ['/shopping-lists-app', '/shopping-lists-app/api/data', '/shopping-lists-app/api/list'];
$role = 'shopping_lists_manager';

$splitRoles = fn(string $csv): array => array_values(array_filter(array_map('trim', explode(',', $csv))));
$rule = require __DIR__ . '/lib/permission_roles.php';

$pdo->beginTransaction();
try {
    $rows = $pdo->query('SELECT id, path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC);
    $missing = array_values(array_filter($served, fn(string $p): bool => !in_array($role, $rule($p, $rows), true)));

    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $select->execute(['path' => $path]);
    $row = $select->fetch(PDO::FETCH_ASSOC);

    if ($missing === []) {
        echo "'{$role}' can already reach every path of the Shopping Lists app: nothing to do.\n";
    } elseif ($row) {
        $merged = array_values(array_unique(array_merge($splitRoles((string) $row['allowed_roles']), [$role])));
        $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id')
            ->execute(['roles' => implode(',', $merged), 'id' => $row['id']]);
        echo "Updated '{$path}' with roles: " . implode(', ', $merged) . "\n";
    } else {
        $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)')
            ->execute(['path' => $path, 'roles' => $role]);
        echo "Inserted '{$path}' with role: {$role}\n";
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
