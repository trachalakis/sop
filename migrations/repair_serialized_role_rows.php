#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Repairs the roles rows whose name/label are serialized PHP arrays: each user attached to one gets the roles it
 * names (creating a role that is reserved or named by a permission, dropping tokens nothing uses), then the
 * corrupt row is deleted. Refuses to run (exit 1) when a daily_role_slots row points at a corrupt role, or when a corrupt row would leave its users with no role.
 * Idempotent. --dry-run runs the whole repair, prints the report and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';
require_once __DIR__ . '/lib/serialized_role_repair.php';

$pdo->beginTransaction();
try {
    $report = repair_serialized_roles($pdo, !$dryRun);

    $pairs = 0;
    $users = 0;
    foreach ($report['rows'] as $row) {
        $kept = count($row['tokens']) - count($row['droppedTokens']);
        $skipped = $kept * count($row['userIds']) - $row['pairsCreated'];
        $pairs += $row['pairsCreated'];
        $users += count($row['userIds']);
        echo sprintf(
            "Role %d: tokens [%s], dropped [%s], %d user(s), %d pair(s) created, %d skipped as already held.\n",
            $row['roleId'], implode(',', $row['tokens']), implode(',', $row['droppedTokens']),
            count($row['userIds']), $row['pairsCreated'], $skipped
        );
    }
    if ($report['blockedBySlots'] !== [] || $report['blockedByRoleLoss'] !== []) {
        $pdo->rollBack();
        if ($report['blockedBySlots'] !== []) {
            fwrite(STDERR, "Blocked: daily_role_slots reference corrupt role id(s) [" . implode(',', $report['blockedBySlots']) . "]. Nothing written.\n");
        }
        foreach ($report['rows'] as $row) {
            if (in_array($row['roleId'], $report['blockedByRoleLoss'], true)) {
                fwrite(STDERR, sprintf(
                    "Blocked: role %d names no usable role, so deleting it would leave user(s) [%s] with no role at all. Deal with these rows by hand. Nothing written.\n",
                    $row['roleId'], implode(',', $row['userIds'])
                ));
            }
        }
        exit(1);
    }

    // After the block check: a blocked run is rolled back, and must not first claim that roles were created.
    echo count($report['rows']) . " corrupt role row(s), {$users} user attachment(s), {$pairs} user_roles pair(s) created.\n";
    echo count($report['rolesCreated']) . " role(s) created: [" . implode(',', $report['rolesCreated']) . "].\n";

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
