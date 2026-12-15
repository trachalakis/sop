#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * The `manager` role (2026-12-15): an ordinary, grantable role that opens everything the owner does — no
 * permission row limits it — except the owner's own account, which the Staff page hides from everybody.
 *
 * The code reads the NAME (`Role::ALL_ACCESS`), so the role only has to exist to be granted from the Staff page.
 * Run it with the code deploy, in either order: without the row there is simply no manager to grant yet.
 *
 * What it does, in one transaction:
 *   - inserts the `roles` row `manager` / «Διαχειριστής» when there is none. Nobody is given the role.
 *   - removes the name `manager` from any `user_permissions.allowed_roles` list: the role bypasses every row, so a
 *     list naming it says nothing, and the permission matrix now refuses to store it.
 *
 * If a role named `manager` already exists it is left exactly as it is (label included) — but be aware that from
 * this deploy on everyone holding it opens everything; the script lists them so that is a decision, not a surprise.
 *
 * Idempotent. --dry-run runs every step, prints what it would do and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

const ROLE_NAME = 'manager';
const ROLE_LABEL = 'Διαχειριστής';

$pdo->beginTransaction();
try {
    $find = $pdo->prepare('SELECT id, label FROM roles WHERE name = :name FOR UPDATE');
    $find->execute(['name' => ROLE_NAME]);
    $existing = $find->fetch(PDO::FETCH_ASSOC);

    if ($existing === false) {
        $pdo->prepare('INSERT INTO roles (name, label) VALUES (:name, :label)')
            ->execute(['name' => ROLE_NAME, 'label' => ROLE_LABEL]);
        printf("Added the role `%s` ('%s'). Nobody holds it yet: grant it on the Staff page.\n", ROLE_NAME, ROLE_LABEL);
    } else {
        $holders = $pdo->prepare(
            'SELECT u.full_name, u.is_active FROM user_roles ur JOIN users u ON u.id = ur.user_id
             WHERE ur.role_id = :id ORDER BY u.full_name'
        );
        $holders->execute(['id' => $existing['id']]);
        $people = $holders->fetchAll(PDO::FETCH_ASSOC);
        printf(
            "A role `%s` already exists (id %d, '%s'): left as it is. People holding it, who now open everything: %d\n",
            ROLE_NAME,
            $existing['id'],
            $existing['label'],
            count($people)
        );
        foreach ($people as $person) {
            printf("  - %s%s\n", $person['full_name'], $person['is_active'] ? '' : ' (inactive)');
        }
    }

    $rows = $pdo->query('SELECT id, path, allowed_roles FROM user_permissions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $cleaned = 0;
    foreach ($rows as $row) {
        $names = array_values(array_filter(array_map('trim', explode(',', (string) $row['allowed_roles']))));
        if (!in_array(ROLE_NAME, $names, true)) {
            continue;
        }
        $kept = array_values(array_diff($names, [ROLE_NAME]));
        // NULL is what Doctrine's simple_array writes for an empty list.
        $update->execute(['roles' => $kept === [] ? null : implode(',', $kept), 'id' => $row['id']]);
        printf("Permission row %d (%s): removed `%s` from its list.\n", $row['id'], $row['path'], ROLE_NAME);
        $cleaned++;
    }
    printf("Permission rows that named `%s`: %d\n", ROLE_NAME, $cleaned);

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing was written.\n";
    } else {
        $pdo->commit();
        echo "Done.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Failed, nothing was written: ' . $e->getMessage() . "\n");
    exit(1);
}
