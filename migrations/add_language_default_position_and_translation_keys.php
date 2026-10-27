#!/usr/bin/env php
<?php

declare(strict_types=1);

/*
 * Languages and the string store (2026-10-25).
 *
 * 1. languages.is_default boolean NOT NULL DEFAULT false, plus a partial unique index so at most one row is the default.
 * 2. languages.position integer NOT NULL DEFAULT 0, seeded by current name order (only when the column is created, so
 *    a re-run never overwrites an order set in the UI).
 * 3. Marks the default. Which row: --default-locale=xx_XX picks the row with exactly that locale; without it, the row
 *    whose ISO code (first two letters of locale) equals DEFAULT_LANGUAGE from app/.env (the setting this migration
 *    retires; 'el' when unset). Refuses to run - writes nothing, exits 1 - when no row matches, when several do
 *    (say pt_PT and pt_BR: pass --default-locale=pt_PT), or when the one row that matches is INACTIVE, rather than
 *    guessing. When a default is already marked (a re-run) it is left alone and neither the flag nor the env value
 *    is consulted.
 * 4. UNIQUE (locale) and UNIQUE (name) on languages, UNIQUE (label) on po_strings and UNIQUE (po_string_id,
 *    language_id) on po_string_translations, each preceded by a report of the duplicates that would block it; any
 *    duplicate aborts the migration.
 * 5. Foreign keys: po_string_translations, menu_item_translations and menu_section_translations to languages, ON
 *    DELETE RESTRICT (there were none, so a language delete used to orphan its translations), and
 *    po_string_translations.po_string_id to po_strings, ON DELETE CASCADE (what the mapping always claimed). Orphans
 *    that already exist would block a key; the missing ids are listed and abort the migration.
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

/** Prints the distinct missing parent ids behind a would-be foreign key, and returns the number of orphan rows. */
function reportOrphans(PDO $pdo, string $table, string $column, string $parent): int
{
    $rows = $pdo->query(
        "SELECT t.{$column} AS missing, count(*) AS n FROM {$table} t WHERE NOT EXISTS (SELECT 1 FROM {$parent} p WHERE p.id = t.{$column}) GROUP BY t.{$column} ORDER BY t.{$column}"
    )->fetchAll(PDO::FETCH_ASSOC);
    $total = 0;
    foreach ($rows as $row) {
        echo "  ORPHAN in {$table}: {$column}={$row['missing']} is not in {$parent} ({$row['n']} rows)\n";
        $total += (int) $row['n'];
    }
    return $total;
}

$defaultLocale = null;
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--default-locale=')) {
        $defaultLocale = trim(substr($arg, strlen('--default-locale=')));
    }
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
    $existing = $pdo->query('SELECT id, locale, is_active FROM languages WHERE is_default')->fetchAll(PDO::FETCH_ASSOC);
    if (count($existing) > 1) {
        fail('More than one language is already marked default.');
    }
    if (count($existing) === 1) {
        echo "Default already marked: {$existing[0]['locale']} (id {$existing[0]['id']}), left alone.\n";
        // Not a refusal: this run did not choose that row, and refusing here would block the indexes and foreign
        // keys below on the very install that needs them. Said out loud, because it is the state described next.
        if (!$existing[0]['is_active']) {
            echo "  WARNING: that default is INACTIVE. No menu item or section can be saved until it is activated or another active language is made the default.\n";
        }
    } else {
        if ($defaultLocale !== null) {
            $stmt = $pdo->prepare('SELECT id, locale, is_active FROM languages WHERE locale = ? ORDER BY id');
            $stmt->execute([$defaultLocale]);
            $what = "the locale '{$defaultLocale}' (--default-locale)";
        } else {
            $iso = trim((string) ($_ENV['DEFAULT_LANGUAGE'] ?? 'el'));
            $stmt = $pdo->prepare('SELECT id, locale, is_active FROM languages WHERE substr(locale, 1, 2) = ? ORDER BY id');
            $stmt->execute([$iso]);
            $what = "the ISO code '{$iso}' (DEFAULT_LANGUAGE in app/.env, 'el' when unset)";
        }
        $matches = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $hint = ' Set DEFAULT_LANGUAGE=<iso code> in app/.env for this one run, or pass --default-locale=<locale, e.g. el_GR>.';
        if (count($matches) === 0) {
            fail("No language has {$what}. Refusing to guess which language is the default; nothing was written." . $hint);
        }
        if (count($matches) > 1) {
            fail('' . count($matches) . " languages have {$what} (" . implode(', ', array_column($matches, 'locale')) . '). Refusing to guess which is the default; nothing was written.' . $hint);
        }
        // An inactive default is worse than no default: the Menus API requires a name in the default language and
        // rejects a body naming an inactive one, so there is no body that saves any menu item or section; and both
        // bill-printing screens preselect the default from the ACTIVE list, so every bill silently opens in the
        // first active language. This is the same refusal PUT /admin/api/languages/{id}/default gives (409
        // DEFAULT_INACTIVE), and this script is the only other writer of is_default.
        if (!$matches[0]['is_active']) {
            fail(
                "The only language with {$what} is INACTIVE: {$matches[0]['locale']} (id {$matches[0]['id']})."
                . ' An inactive default leaves no body that can save a menu item or section, and makes every bill'
                . ' open in the first active language instead. Nothing was written. Activate that language, or pass'
                . ' --default-locale=<locale> naming an active one.'
            );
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

    // 4: unique keys.
    foreach (['locale', 'name'] as $column) {
        $name = "languages_{$column}_uniq";
        if (constraintExists($pdo, 'languages', $name)) {
            echo "{$name} already exists.\n";
            continue;
        }
        $dupes = reportDuplicates($pdo, 'languages', [$column]);
        echo "languages duplicate {$column} values: {$dupes}.\n";
        if ($dupes > 0) {
            fail("Duplicate {$column} values block UNIQUE ({$column}).");
        }
        $pdo->exec("ALTER TABLE languages ADD CONSTRAINT {$name} UNIQUE ({$column})");
        echo "Created {$name}.\n";
    }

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

    // 5: foreign keys.
    $keys = [
        ['po_string_translations', 'language_id', 'languages', 'RESTRICT'],
        ['menu_item_translations', 'language_id', 'languages', 'RESTRICT'],
        ['menu_section_translations', 'language_id', 'languages', 'RESTRICT'],
        ['po_string_translations', 'po_string_id', 'po_strings', 'CASCADE'],
    ];
    foreach ($keys as [$table, $column, $parent, $onDelete]) {
        $name = $column === 'language_id' ? "{$table}_language_fk" : "{$table}_po_string_fk";
        if (constraintExists($pdo, $table, $name)) {
            echo "{$name} already exists.\n";
            continue;
        }
        $orphans = reportOrphans($pdo, $table, $column, $parent);
        echo "{$table}: {$orphans} row(s) with a missing {$column}.\n";
        if ($orphans > 0) {
            fail("{$table} has {$orphans} orphaned row(s) that block the foreign key on {$column}.");
        }
        $pdo->exec("ALTER TABLE {$table} ADD CONSTRAINT {$name} FOREIGN KEY ({$column}) REFERENCES {$parent} (id) ON DELETE {$onDelete}");
        echo "Created {$name} (ON DELETE {$onDelete}).\n";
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
