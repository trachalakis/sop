#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Waiter Orders app (2026-12-08), permissions: the `/orders-app/*` row is set to the `waiter` role ALONE. It held
 * `employee,terminal` for the legacy pages; the owner's rule for the new app is waiters only (`webmaster` bypasses
 * every check and is never stored). Spec docs/superpowers/specs/2026-12-08-waiter-orders-app-design.md.
 *
 * Unlike the other permission migrations this one REPLACES a row's roles rather than merging into them, because
 * its purpose is to take access away. The match is the Authorization middleware's unanchored regex, so the one row
 * covers the page and every `/orders-app/api/...` path.
 *
 * It prints the roles before and after, and warns if some OTHER row still lets a non-waiter role reach the app.
 * Idempotent: a second run finds the row already `waiter` and changes nothing. --dry-run rolls back.
 *
 * Run AFTER the code deploy: until the new app is live the legacy pages are what this path serves.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

$path = '/orders-app/*';
$roles = 'waiter';
$probe = '/orders-app/api/data';

// The Authorization middleware's own matching rule, in the one place it is spelled for migrations.
$rule = require __DIR__ . '/lib/permission_roles.php';
$allowedOn = fn (): array => $rule(
    $probe,
    $pdo->query('SELECT path, allowed_roles FROM user_permissions')->fetchAll(PDO::FETCH_ASSOC)
);
$show = fn (array $list): string => $list === [] ? '(none)' : implode(', ', $list);

$pdo->beginTransaction();
try {
    printf("Roles allowed on %s before: %s\n", $probe, $show($allowedOn()));

    $select = $pdo->prepare('SELECT id, allowed_roles FROM user_permissions WHERE path = :path');
    $select->execute(['path' => $path]);
    $row = $select->fetch(PDO::FETCH_ASSOC);

    if (!$row) {
        $pdo->prepare('INSERT INTO user_permissions (path, allowed_roles) VALUES (:path, :roles)')
            ->execute(['path' => $path, 'roles' => $roles]);
        printf("No '%s' row existed: inserted it with roles: %s.\n", $path, $roles);
    } elseif (trim((string) $row['allowed_roles']) === $roles) {
        printf("'%s' is already '%s': left exactly as it is.\n", $path, $roles);
    } else {
        $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id')
            ->execute(['roles' => $roles, 'id' => $row['id']]);
        printf("'%s' changed from '%s' to '%s'.\n", $path, $row['allowed_roles'], $roles);
    }

    $after = $allowedOn();
    printf("Roles allowed on %s after: %s\n", $probe, $show($after));
    $others = array_values(array_diff($after, [$roles]));
    if ($others !== []) {
        printf(
            "WARNING: another permission row still lets these roles reach the app: %s. Review it on the Staff page.\n",
            implode(', ', $others)
        );
    }

    $waiters = (int) $pdo->query(
        "SELECT count(DISTINCT u.id) FROM users u
           JOIN user_roles ur ON ur.user_id = u.id
           JOIN roles r ON r.id = ur.role_id
          WHERE r.name = 'waiter' AND u.is_active"
    )->fetchColumn();
    printf("Active users holding the waiter role: %d.\n", $waiters);
    if ($waiters === 0) {
        echo "WARNING: nobody active holds the waiter role, so only a webmaster can open the app until someone does.\n";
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
