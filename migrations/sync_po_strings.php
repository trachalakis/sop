#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Keeps the po_strings catalogue in step with the labels written in the admin Twig templates (every quoted string the
 * `|_` filter is applied to). New labels are inserted active, labels that returned are reactivated, labels no longer
 * in any template are marked inactive (never deleted, so their translations survive).
 *
 * Exits 1, writing nothing, when a `|_` has an operand that is not a plain quoted string ({{ someVar|_ }}): such a
 * label could never be found here or translated, so it is named by file and line for a human to fix.
 * Idempotent. --dry-run runs the whole sync, prints the report and rolls back.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';
require_once __DIR__ . '/../vendor/autoload.php';
require_once __DIR__ . '/lib/po_string_sync.php';

$repoRoot = realpath(__DIR__ . '/..');
$relative = fn(string $path): string => str_starts_with($path, $repoRoot . '/') ? substr($path, strlen($repoRoot) + 1) : $path;

$pdo->beginTransaction();
try {
    $report = sync_po_strings($pdo, [$repoRoot . '/src/templates'], !$dryRun);

    if ($report['nonLiteral'] !== []) {
        $pdo->rollBack();
        foreach ($report['nonLiteral'] as $where) {
            fwrite(STDERR, "Refused: |_ applied to something other than a quoted string at {$relative($where)}. Nothing written.\n");
        }
        fwrite(STDERR, "Write the literal in the template (or on each branch of a ternary), then run this again.\n");
        exit(1);
    }

    $occurrences = array_sum($report['files']);
    echo count($report['labels']) . " distinct label(s) from {$occurrences} |_ occurrence(s) in " . count($report['files']) . " file(s):\n";
    foreach ($report['files'] as $file => $count) {
        echo sprintf("  %3d  %s\n", $count, $relative($file));
    }
    echo count($report['inserted']) . " inserted, " . count($report['reactivated']) . " reactivated, "
        . count($report['deactivated']) . " deactivated, {$report['unchanged']} unchanged.\n";
    foreach (['inserted', 'reactivated', 'deactivated'] as $kind) {
        if ($kind !== 'inserted' && $report[$kind] !== []) {
            echo ucfirst($kind) . ': [' . implode(' | ', $report[$kind]) . "]\n";
        }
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
