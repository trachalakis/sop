<?php

declare(strict_types=1);

use Application\Services\Translator;

/*
 * Keeps po_strings in step with the labels written in the Twig templates: every quoted string that the `|_` filter is
 * applied to directly is a label.
 *
 * TRANSACTION RULE: this function never opens, commits or rolls back a transaction. The caller owns it (the script
 * wraps the call; the tests rely on DatabaseTestCase's own transaction).
 *
 * A label is never deleted. One no longer found in any template is only marked inactive, so a translation typed for a
 * string that later returns survives.
 */

/**
 * @param list<string> $templateRoots directories searched recursively for *.twig
 * @return array{
 *     labels: list<string>,
 *     inserted: list<string>,
 *     reactivated: list<string>,
 *     deactivated: list<string>,
 *     unchanged: int,
 *     nonLiteral: list<string>,
 *     files: array<string, int>
 * }
 *
 * labels: every distinct label found, normalised by Translator::normalise() (the key Translator looks it up by) and
 * sorted by bytes. unchanged: how many of those were already stored and active. A stored row is matched to a label by
 * its normalised text, so a row with stray whitespace is reactivated rather than duplicated. deactivated lists stored
 * text as it is; a row that is already inactive is not reported again.
 * nonLiteral: "path:line" of every `|_` whose operand is not a bare quoted string. Such a label could never be found
 * or translated, so the function writes NOTHING at all while this is non-empty and the caller must refuse.
 * files: path => number of `|_` occurrences in it (only files that have any).
 * Writes only when $apply is true. Must be called inside a transaction owned by the caller.
 */
function sync_po_strings(PDO $pdo, array $templateRoots, bool $apply): array
{
    if (!$pdo->inTransaction()) {
        throw new RuntimeException('sync_po_strings() must run inside a transaction opened by the caller.');
    }

    $found = [];       // label => true; array keys, so the comparison is byte-exact
    $nonLiteral = [];
    $files = [];
    foreach (po_string_sync_template_files($templateRoots) as $file) {
        $source = file_get_contents($file);
        if ($source === false) {
            throw new RuntimeException("Cannot read {$file}.");
        }
        $count = po_string_sync_scan($source, $file, $found, $nonLiteral);
        if ($count > 0) {
            $files[$file] = $count;
        }
    }

    $labels = array_map('strval', array_keys($found)); // numeric-looking labels come back from array_keys as int
    sort($labels, SORT_STRING);                         // bytes, never a locale-aware collation

    $report = [
        'labels' => $labels,
        'inserted' => [],
        'reactivated' => [],
        'deactivated' => [],
        'unchanged' => 0,
        'nonLiteral' => $nonLiteral,
        'files' => $files,
    ];

    $rowsByLabel = []; // normalised stored label => list<array{id: int, active: bool}>
    $storedText = [];  // id => label exactly as stored
    foreach ($pdo->query('SELECT id, label, is_active FROM po_strings ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = Translator::normalise((string) $row['label']);
        $rowsByLabel[$key][] = ['id' => (int) $row['id'], 'active' => (bool) $row['is_active']];
        $storedText[(int) $row['id']] = (string) $row['label'];
    }

    $reactivateIds = [];
    foreach ($labels as $label) {
        $rows = $rowsByLabel[$label] ?? [];
        if ($rows === []) {
            $report['inserted'][] = $label;
        } elseif (array_filter($rows, fn(array $r) => $r['active']) !== []) {
            $report['unchanged']++;
        } else {
            $report['reactivated'][] = $label;
            foreach ($rows as $r) {
                $reactivateIds[] = $r['id'];
            }
        }
    }

    $deactivateIds = [];
    foreach ($rowsByLabel as $key => $rows) {
        if (isset($found[$key])) {
            continue;
        }
        foreach ($rows as $r) {
            if ($r['active']) {
                $deactivateIds[] = $r['id'];
                $report['deactivated'][] = $storedText[$r['id']];
            }
        }
    }
    sort($report['deactivated'], SORT_STRING);

    if (!$apply || $nonLiteral !== []) {
        return $report;
    }

    $insert = $pdo->prepare('INSERT INTO po_strings (label, is_active) VALUES (?, true)');
    foreach ($report['inserted'] as $label) {
        $insert->execute([$label]);
    }
    $setActive = $pdo->prepare('UPDATE po_strings SET is_active = ? WHERE id = ?');
    foreach ($reactivateIds as $id) {
        $setActive->execute([1, $id]);
    }
    foreach ($deactivateIds as $id) {
        $setActive->execute([0, $id]);
    }

    return $report;
}

/** @return list<string> every .twig file under the roots, in a stable order */
function po_string_sync_template_files(array $roots): array
{
    $files = [];
    foreach ($roots as $root) {
        if (!is_dir($root)) {
            // A mistyped root would find no labels and deactivate the whole catalogue.
            throw new RuntimeException("Template root is not a directory: {$root}");
        }
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $entry) {
            if ($entry->isFile() && str_ends_with($entry->getFilename(), '.twig')) {
                $files[] = $entry->getPathname();
            }
        }
    }
    sort($files, SORT_STRING);

    return array_values(array_unique($files));
}

/**
 * Reads the Twig tags of one template ({{ }} and {% %}; {# #} comments are skipped, and so is everything outside a
 * tag, where an apostrophe in HTML text must not start a string) and lexes each tag body just far enough to see its
 * string literals and the `|_` filters.
 *
 * THE RULE: a `|_` is a literal label only when the token IMMEDIATELY before the pipe is a complete quoted string.
 * Nothing else about the line matters, so `nav.link(a, 'menus', '/admin/menus', 'Μενού'|_, false)` yields only
 * 'Μενού', and `cond ? x.name : 'Διαχειριστής'|_` yields 'Διαχειριστής'. Anything else in front of the pipe (a name,
 * a `)` or `]`, another filter, a number) cannot be translated, and so is a nonLiteral entry: that includes a
 * parenthesised expression such as `(a ? b : 'Χ')|_`, even though every branch of it is a literal; put the filter on
 * each literal instead. A double-quoted string with `#{...}` interpolation is not a literal either.
 *
 * @param array<string, true> $found
 * @param list<string> $nonLiteral
 * @return int the number of `|_` occurrences in this file
 */
function po_string_sync_scan(string $source, string $file, array &$found, array &$nonLiteral): int
{
    $length = strlen($source);
    $position = 0;
    $occurrences = 0;
    $lineOf = fn(int $offset): int => substr_count($source, "\n", 0, $offset) + 1;

    while (preg_match('/\{[{%#]/', $source, $m, PREG_OFFSET_CAPTURE, $position) === 1) {
        $start = $m[0][1];
        $kind = $source[$start + 1];

        if ($kind === '#') {
            $end = strpos($source, '#}', $start + 2);
            if ($end === false) {
                throw new RuntimeException("{$file}:{$lineOf($start)}: unterminated Twig comment.");
            }
            $position = $end + 2;
            continue;
        }

        $closer = $kind === '{' ? '}}' : '%}';
        $i = $start + 2;
        $depth = 0;
        $previous = null; // null, or [value, interpolated] when the last token was a quoted string
        $closed = false;

        while ($i < $length) {
            if ($depth === 0 && substr($source, $i, 2) === $closer) {
                $position = $i + 2;
                $closed = true;
                break;
            }
            $c = $source[$i];

            if ($c === "'" || $c === '"') {
                $j = $i + 1;
                while ($j < $length && $source[$j] !== $c) {
                    $j += $source[$j] === '\\' ? 2 : 1;
                }
                if ($j >= $length) {
                    throw new RuntimeException("{$file}:{$lineOf($i)}: unterminated string.");
                }
                $raw = substr($source, $i + 1, $j - $i - 1);
                $interpolated = $c === '"' && preg_match('/(?<!\\\\)#\{/', $raw) === 1;
                $previous = [stripcslashes($raw), $interpolated]; // what Twig's own lexer does to a string
                $i = $j + 1;
                continue;
            }

            if (ctype_space($c)) {
                $i++;
                continue;
            }

            if ($c === '|') {
                $j = $i + 1;
                while ($j < $length && ctype_space($source[$j])) {
                    $j++;
                }
                $isFilter = ($source[$j] ?? '') === '_' && preg_match('/[A-Za-z0-9_]/', $source[$j + 1] ?? '') !== 1;
                if ($isFilter) {
                    $occurrences++;
                    if ($previous !== null && !$previous[1]) {
                        $label = Translator::normalise($previous[0]);
                        if ($label !== '') {
                            $found[$label] = true;
                        }
                    } else {
                        $nonLiteral[] = "{$file}:{$lineOf($i)}";
                    }
                    $i = $j + 1;
                } else {
                    $i = $j;
                }
                $previous = null;
                continue;
            }

            if ($c === '{') {
                $depth++;
            } elseif ($c === '}' && $depth > 0) {
                $depth--;
            }
            $previous = null;
            $i++;
        }

        if (!$closed) {
            throw new RuntimeException("{$file}:{$lineOf($start)}: unterminated Twig tag.");
        }
    }

    return $occurrences;
}
