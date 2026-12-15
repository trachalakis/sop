#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * The `webmaster` role becomes `owner` (2026-12-15): a restaurant has an owner, not a webmaster.
 *
 * The role's NAME is what the code reads (the bypass in PermissionRule, the Staff page's "last active owner"
 * guards, the sign-in redirect), so this rename and the code that reads `owner` must go live together: run it
 * right after the code deploy. Between the two, nobody bypasses the permission rows and the back office is closed.
 * Anyone signed in at that moment holds the old name in their session and must sign out and in again.
 *
 * What it does, in one transaction:
 *   - renames the `roles` row `webmaster` to `owner`; its label becomes «Ιδιοκτήτης» only if it is still the
 *     seeded 'Webmaster' (a label somebody edited is left alone). The row keeps its id, so `user_roles` and
 *     every person holding the role are untouched.
 *   - removes the name `webmaster` from any `user_permissions.allowed_roles` list. The role bypasses every row
 *     and the permission matrix has always refused to store it, so this is normally zero rows.
 *
 * It refuses (exit 1, nothing written) when a role named `owner` already exists beside `webmaster`: which of the
 * two people-lists is meant is not something a script can decide.
 *
 * Idempotent: once there is no `webmaster` row it says so and changes nothing. --dry-run runs every step, prints
 * what it would do and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

const OLD_NAME = 'webmaster';
const NEW_NAME = 'owner';
const OLD_LABEL = 'Webmaster';
const NEW_LABEL = 'Ιδιοκτήτης';

$pdo->beginTransaction();
try {
    $find = $pdo->prepare('SELECT id, label FROM roles WHERE name = :name FOR UPDATE');

    $find->execute(['name' => OLD_NAME]);
    $old = $find->fetch(PDO::FETCH_ASSOC);
    $find->execute(['name' => NEW_NAME]);
    $new = $find->fetch(PDO::FETCH_ASSOC);

    if ($old !== false && $new !== false) {
        throw new RuntimeException(sprintf(
            'Both a `%s` role (id %d) and an `%s` role (id %d) exist. Merge or rename one of them by hand first.',
            OLD_NAME,
            $old['id'],
            NEW_NAME,
            $new['id']
        ));
    }

    if ($old === false) {
        echo $new !== false
            ? sprintf("No `%s` role exists and `%s` does (id %d): nothing to rename.\n", OLD_NAME, NEW_NAME, $new['id'])
            : sprintf("WARNING: neither a `%s` nor an `%s` role exists, so nobody bypasses the permission rows.\n", OLD_NAME, NEW_NAME);
    } else {
        $label = $old['label'] === OLD_LABEL ? NEW_LABEL : $old['label'];
        $pdo->prepare('UPDATE roles SET name = :name, label = :label WHERE id = :id')
            ->execute(['name' => NEW_NAME, 'label' => $label, 'id' => $old['id']]);
        printf(
            "Role %d: name `%s` -> `%s`, label '%s' -> '%s'.\n",
            $old['id'],
            OLD_NAME,
            NEW_NAME,
            $old['label'],
            $label
        );

        $holders = $pdo->prepare(
            'SELECT u.full_name, u.is_active FROM user_roles ur JOIN users u ON u.id = ur.user_id
             WHERE ur.role_id = :id ORDER BY u.full_name'
        );
        $holders->execute(['id' => $old['id']]);
        $people = $holders->fetchAll(PDO::FETCH_ASSOC);
        printf("People holding the role (unchanged): %d\n", count($people));
        foreach ($people as $person) {
            printf("  - %s%s\n", $person['full_name'], $person['is_active'] ? '' : ' (inactive)');
        }
    }

    // The name inside a permission list: never stored by the app, removed if somebody wrote it by hand.
    $rows = $pdo->query('SELECT id, path, allowed_roles FROM user_permissions ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
    $update = $pdo->prepare('UPDATE user_permissions SET allowed_roles = :roles WHERE id = :id');
    $cleaned = 0;
    foreach ($rows as $row) {
        $names = array_values(array_filter(array_map('trim', explode(',', (string) $row['allowed_roles']))));
        if (!in_array(OLD_NAME, $names, true)) {
            continue;
        }
        $kept = array_values(array_diff($names, [OLD_NAME]));
        // NULL is what Doctrine's simple_array writes for an empty list.
        $update->execute(['roles' => $kept === [] ? null : implode(',', $kept), 'id' => $row['id']]);
        printf("Permission row %d (%s): removed `%s` from its list.\n", $row['id'], $row['path'], OLD_NAME);
        $cleaned++;
    }
    printf("Permission rows that named `%s`: %d\n", OLD_NAME, $cleaned);

    if ($dryRun) {
        $pdo->rollBack();
        echo "Dry run: rolled back, nothing was written.\n";
    } else {
        $pdo->commit();
        echo "Done. Anyone signed in as the owner must sign out and in again.\n";
    }
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, 'Failed, nothing was written: ' . $e->getMessage() . "\n");
    exit(1);
}
