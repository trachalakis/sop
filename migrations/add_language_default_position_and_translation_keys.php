#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Languages and the string store (2026-10-25).
 *
 * 1. languages.is_default boolean NOT NULL DEFAULT false, plus a partial unique index so at most one row is the default.
 * 2. languages.position integer NOT NULL DEFAULT 0, seeded by current name order (only when the column is created, so
 *    a re-run never overwrites an order set in the UI).
 * 3. Marks the default: the row whose ISO code (first two letters of locale) equals DEFAULT_LANGUAGE (env, 'el' when
 *    unset). Refuses to run - writes nothing, exits 1 - when no row matches, or when several do, rather than guessing.
 *    When a default is already marked (a re-run) it is left alone and the env value is not consulted.
 * 4. UNIQUE (label) on po_strings and UNIQUE (po_string_id, language_id) on po_string_translations, each preceded by a
 *    report of the duplicates that would block it; any duplicate aborts the migration.
 * 5. Foreign keys from po_string_translations, menu_item_translations and menu_section_translations to languages,
 *    ON DELETE RESTRICT. There were none before, so a language delete used to orphan its translations. Orphans that
 *    already exist would block the key; they are reported and abort the migration.
 *
 * Idempotent. --dry-run runs every step, prints the counts and rolls back (PostgreSQL DDL is transactional).
 * Any failure rolls back everything and exits 1.
 */

[$pdo, $dryRun] = require __DIR__ . '/lib/migration_bootstrap.php';

function fail(string $message): never
{
    throw new RuntimeException($message);
}

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM information_schema.columns WHERE table_schema = current_schema() AND table_name = ? AND column_name = ?');
    $stmt->execute([$table, $column]);
    return (bool) $stmt->fetchColumn();
}

function indexExists(PDO $pdo, string $name): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?');
    $stmt->execute([$name]);
    return (bool) $stmt->fetchColumn();
}

function constraintExists(PDO $pdo, string $table, string $name): bool
{
    $stmt = $pdo->prepare('SELECT 1 FROM pg_constraint WHERE conrelid = ?::regclass AND conname = ?');
    $stmt->execute([$table, $name]);
    return (bool) $stmt->fetchColumn();
}

/** @param string[] $columns */
function reportDuplicates(PDO $pdo, string $table, array $columns): int
{
    $list = implode(', ', $columns);
    $rows = $pdo->query("SELECT {$list}, count(*) AS n FROM {$table} GROUP BY {$list} HAVING count(*) > 1")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $row) {
        $values = implode(', ', array_map(fn(string $c) => "{$c}=" . $row[$c], $columns));
        echo "  DUPLICATE in {$table}: {$values} ({$row['n']} rows)\n";
    }
    return count($rows);
}

$pdo->beginTransaction();
try {
    // 1 + 2: columns.
    $hadPosition = columnExists($pdo, 'languages', 'position');
    $pdo->exec('ALTER TABLE languages ADD COLUMN IF NOT EXISTS is_default boolean NOT NULL DEFAULT false');
    $pdo->exec('ALTER TABLE languages ADD COLUMN IF NOT EXISTS position integer NOT NULL DEFAULT 0');
    echo "languages.is_default and languages.position are present.\n";

    if (!$hadPosition) {
        $seeded = $pdo->exec(
            'UPDATE languages l SET position = o.rn FROM (SELECT id, row_number() OVER (ORDER BY name, id) - 1 AS rn FROM languages) o WHERE o.id = l.id'
        );
        echo "{$seeded} language(s) given a position by name order.\n";
    } else {
        echo "languages.position already existed: positions left as they are.\n";
    }

    // 3: the default.
    $existing = $pdo->query('SELECT id, locale FROM languages WHERE is_default')->fetchAll(PDO::FETCH_ASSOC);
    if (count($existing) > 1) {
        fail('More than one language is already marked default.');
    }
    if (count($existing) === 1) {
        echo "Default already marked: {$existing[0]['locale']} (id {$existing[0]['id']}), left alone.\n";
    } else {
        $iso = trim((string) ($_ENV['DEFAULT_LANGUAGE'] ?? 'el'));
        $stmt = $pdo->prepare('SELECT id, locale FROM languages WHERE substr(locale, 1, 2) = ? ORDER BY id');
        $stmt->execute([$iso]);
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
        if (count($matches) === 0) {
            fail("No language has the ISO code '{$iso}' (the current default). Refusing to guess which language is the default; nothing was written.");
        }
        if (count($matches) > 1) {
            fail("{$iso} matches " . count($matches) . ' languages (' . implode(', ', array_column($matches, 'locale')) . '). Refusing to guess which is the default; nothing was written.');
        }
        // The partial unique index is created after this, so the single UPDATE can never trip it.
        $pdo->prepare('UPDATE languages SET is_default = true WHERE id = ?')->execute([$matches[0]['id']]);
        echo "Marked {$matches[0]['locale']} (id {$matches[0]['id']}) as the default.\n";
    }

    if (indexExists($pdo, 'languages_single_default_uniq')) {
        echo "languages_single_default_uniq already exists.\n";
    } else {
        $pdo->exec('CREATE UNIQUE INDEX languages_single_default_uniq ON languages (is_default) WHERE is_default');
        echo "Created languages_single_default_uniq.\n";
    }

    // 4: unique keys on the string store.
    echo 'po_strings rows: ' . $pdo->query('SELECT count(*) FROM po_strings')->fetchColumn() . ', po_string_translations rows: ' . $pdo->query('SELECT count(*) FROM po_string_translations')->fetchColumn() . ".\n";
    if (constraintExists($pdo, 'po_strings', 'po_strings_label_uniq')) {
        echo "po_strings_label_uniq already exists.\n";
    } else {
        $dupes = reportDuplicates($pdo, 'po_strings', ['label']);
        echo "po_strings duplicate labels: {$dupes}.\n";
        if ($dupes > 0) {
            fail('Duplicate labels block UNIQUE (label).');
        }
        $pdo->exec('ALTER TABLE po_strings ADD CONSTRAINT po_strings_label_uniq UNIQUE (label)');
        echo "Created po_strings_label_uniq.\n";
    }
    if (constraintExists($pdo, 'po_string_translations', 'po_string_translations_string_language_uniq')) {
        echo "po_string_translations_string_language_uniq already exists.\n";
    } else {
        $dupes = reportDuplicates($pdo, 'po_string_translations', ['po_string_id', 'language_id']);
        echo "po_string_translations duplicate (po_string_id, language_id) pairs: {$dupes}.\n";
        if ($dupes > 0) {
            fail('Duplicate pairs block UNIQUE (po_string_id, language_id).');
        }
        $pdo->exec('ALTER TABLE po_string_translations ADD CONSTRAINT po_string_translations_string_language_uniq UNIQUE (po_string_id, language_id)');
        echo "Created po_string_translations_string_language_uniq.\n";
    }

    // 5: foreign keys to languages.
    foreach (['po_string_translations', 'menu_item_translations', 'menu_section_translations'] as $table) {
        $name = "{$table}_language_fk";
        if (constraintExists($pdo, $table, $name)) {
            echo "{$name} already exists.\n";
            continue;
        }
        $orphans = (int) $pdo->query("SELECT count(*) FROM {$table} t WHERE NOT EXISTS (SELECT 1 FROM languages l WHERE l.id = t.language_id)")->fetchColumn();
        echo "{$table}: {$orphans} row(s) pointing at a missing language.\n";
        if ($orphans > 0) {
            fail("{$table} has {$orphans} orphaned row(s) that block the foreign key.");
        }
        $pdo->exec("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY (language_id) REFERENCES languages (id) ON DELETE RESTRICT");
        echo "Created {$name}.\n";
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
