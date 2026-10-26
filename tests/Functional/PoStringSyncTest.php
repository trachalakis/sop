<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\Services\Translator;
use PDO;
use RuntimeException;
use Tests\Support\DatabaseTestCase;

require_once __DIR__ . '/../../migrations/lib/po_string_sync.php';

/*
 * Drives sync_po_strings() over fixture directories of .twig files, inside DatabaseTestCase's own transaction.
 * The development database holds the real catalogue once the sync has been run for real, so setUp() empties
 * po_strings (cascading to its translations) inside this test's transaction; tearDown rolls it back.
 *
 * Nothing here asserts a constraint violation, so no test needs a savepoint.
 */
final class PoStringSyncTest extends DatabaseTestCase
{
    private PDO $pdo;
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pdo = $this->em->getConnection()->getNativeConnection();
        $this->pdo->exec('DELETE FROM po_strings');
        $this->root = sys_get_temp_dir() . '/po-sync-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0777, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->root);
        parent::tearDown();
    }

    private function removeTree(string $dir): void
    {
        foreach (glob($dir . '/{,.}*', GLOB_BRACE) ?: [] as $entry) {
            if (in_array(basename($entry), ['.', '..'], true)) {
                continue;
            }
            is_dir($entry) ? $this->removeTree($entry) : unlink($entry);
        }
        @rmdir($dir);
    }

    private function template(string $name, string $source): string
    {
        $path = $this->root . '/' . $name;
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $source);
        return $path;
    }

    private function sync(bool $apply = true): array
    {
        return sync_po_strings($this->pdo, [$this->root], $apply);
    }

    /** @return array<string, bool> label => is_active, byte-exact */
    private function stored(): array
    {
        $out = [];
        foreach ($this->pdo->query('SELECT label, is_active FROM po_strings ORDER BY label')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $out[(string) $row['label']] = (bool) $row['is_active'];
        }
        return $out;
    }

    private function stringId(string $label): int
    {
        $stmt = $this->pdo->prepare('SELECT id FROM po_strings WHERE label = ?');
        $stmt->execute([$label]);
        return (int) $stmt->fetchColumn();
    }

    public function test_a_new_label_is_inserted_active(): void
    {
        $this->template('a.twig', "<p>{{ 'Προμήθειες'|_ }}</p>");

        $report = $this->sync();

        $this->assertSame(['Προμήθειες'], $report['labels']);
        $this->assertSame(['Προμήθειες'], $report['inserted']);
        $this->assertSame([], $report['reactivated']);
        $this->assertSame([], $report['deactivated']);
        $this->assertSame(0, $report['unchanged']);
        $this->assertSame([], $report['nonLiteral']);
        $this->assertSame(['Προμήθειες' => true], $this->stored());
    }

    public function test_a_label_already_present_and_active_is_unchanged(): void
    {
        $this->template('a.twig', "{{ 'Τιμολόγια'|_ }} {{ 'Αναφορές'|_ }}");
        $this->pdo->exec("INSERT INTO po_strings (label, is_active) VALUES ('Τιμολόγια', true)");

        $report = $this->sync();

        $this->assertSame(['Αναφορές'], $report['inserted']);
        $this->assertSame(1, $report['unchanged']);
        $this->assertSame([], $report['reactivated']);
        $this->assertSame([], $report['deactivated']);
        $this->assertSame(['Αναφορές' => true, 'Τιμολόγια' => true], $this->stored());
    }

    public function test_a_second_run_changes_nothing(): void
    {
        $this->template('a.twig', "{{ 'Α'|_ }} {{ 'Β'|_ }} {{ 'Γ'|_ }}");
        $this->sync();

        $report = $this->sync();

        $this->assertSame([], $report['inserted']);
        $this->assertSame([], $report['reactivated']);
        $this->assertSame([], $report['deactivated']);
        $this->assertSame(3, $report['unchanged']);
    }

    public function test_a_label_no_longer_in_any_template_is_deactivated_not_deleted_and_keeps_its_translations(): void
    {
        $this->template('a.twig', "{{ 'Μένει'|_ }}");
        $gone = LanguageEntitiesTest::makeString($this->em, 'Φεύγει');
        $language = LanguageEntitiesTest::makeLanguage($this->em, 'zz_' . bin2hex(random_bytes(2)), 'Test language');
        LanguageEntitiesTest::makeTranslation($this->em, $gone, $language, 'Goes');
        $this->em->flush();

        $report = $this->sync();

        $this->assertSame(['Φεύγει'], $report['deactivated']);
        $this->assertSame(['Μένει' => true, 'Φεύγει' => false], $this->stored());
        $stmt = $this->pdo->prepare('SELECT translation FROM po_string_translations WHERE po_string_id = ?');
        $stmt->execute([$this->stringId('Φεύγει')]);
        $this->assertSame(['Goes'], $stmt->fetchAll(PDO::FETCH_COLUMN), 'the translation typed for a deactivated label must survive');
    }

    public function test_an_already_inactive_label_that_is_still_absent_is_not_reported_again(): void
    {
        $this->template('a.twig', "{{ 'Μένει'|_ }}");
        $this->pdo->exec("INSERT INTO po_strings (label, is_active) VALUES ('Παλιό', false)");

        $report = $this->sync();

        $this->assertSame([], $report['deactivated']);
        $this->assertEquals(['Μένει' => true, 'Παλιό' => false], $this->stored());
    }

    public function test_a_deactivated_label_that_returns_is_reactivated_with_its_translation_intact(): void
    {
        $this->template('a.twig', "{{ 'Επιστρέφει'|_ }}");
        $string = LanguageEntitiesTest::makeString($this->em, 'Επιστρέφει', false);
        $language = LanguageEntitiesTest::makeLanguage($this->em, 'zy_' . bin2hex(random_bytes(2)), 'Test language');
        LanguageEntitiesTest::makeTranslation($this->em, $string, $language, 'Returns');
        $this->em->flush();

        $report = $this->sync();

        $this->assertSame(['Επιστρέφει'], $report['reactivated']);
        $this->assertSame([], $report['inserted']);
        $this->assertSame(0, $report['unchanged']);
        $this->assertSame(['Επιστρέφει' => true], $this->stored());
        $stmt = $this->pdo->prepare('SELECT translation FROM po_string_translations WHERE po_string_id = ?');
        $stmt->execute([$this->stringId('Επιστρέφει')]);
        $this->assertSame(['Returns'], $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    public function test_a_variable_operand_lands_in_non_literal_with_file_and_line_and_nothing_is_written(): void
    {
        $path = $this->template('bad.twig', "<p>\n  {{ 'Καλό'|_ }}\n  {{ someVar|_ }}\n</p>");
        $this->pdo->exec("INSERT INTO po_strings (label, is_active) VALUES ('Παλιό', true)");

        $report = $this->sync(true);

        $this->assertSame([$path . ':3'], $report['nonLiteral']);
        $this->assertSame(['Παλιό' => true], $this->stored(), 'a refused run must not insert, deactivate or touch anything');
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('nonLiteralOperands')]
    public function test_every_operand_that_is_not_a_bare_literal_is_refused(string $expression): void
    {
        $path = $this->template('x.twig', "line one\n{{ {$expression} }}\n");

        $report = $this->sync(true);

        $this->assertSame([$path . ':2'], $report['nonLiteral'], $expression);
        $this->assertSame([], $report['labels'], 'a refused expression must not leak a label: ' . $expression);
        $this->assertSame([], $this->stored());
    }

    public static function nonLiteralOperands(): array
    {
        return [
            'variable' => ['someVar|_'],
            'attribute' => ['item.getName|_'],
            'subscript with a literal key' => ["labels['k']|_"],
            'nested ternary, all branches literal' => ["(a ? b : 'Χ')|_"],
            'parenthesised literal' => ["('Χ')|_"],
            'concatenation in parentheses' => ["('Χ' ~ suffix)|_"],
            'literal after another filter' => ["'Χ'|upper|_"],
            'interpolated double-quoted string' => ['"Γεια #{name}"|_'],
            'number' => ['5|_'],
        ];
    }

    public function test_the_three_real_bo_shell_shapes_extract_only_the_literal_that_carries_the_filter(): void
    {
        $this->template('shapes.twig', <<<'TWIG'
{{ nav.link(activeNavLink, 'menus', '/admin/menus', 'Μενού'|_, false, icons.menus) }}
<span>{{ currentUser ? currentUser.getFullName : 'Διαχειριστής'|_ }}</span>
<span>{{ currentUser and currentUser.getRoles|length ? currentUser.getRoles[0].getLabel : 'Διαχειριστής'|_ }}</span>
<button aria-label="{{ 'Αποσύνδεση'|_ }}" title="{{ "Αποσύνδεση"|_ }}">
{{ nav.link(activeNavLink, "printJobs", "/admin/print-jobs", "Εκτυπώσεις"|_, true) }}
TWIG);

        $report = $this->sync(false);

        $this->assertSame([], $report['nonLiteral']);
        // 'menus', '/admin/menus', 'printJobs' and the ternary's other branch must not appear.
        $this->assertSame(['Αποσύνδεση', 'Διαχειριστής', 'Εκτυπώσεις', 'Μενού'], $report['labels']);
    }

    public function test_the_filter_inside_a_macro_argument_is_extracted(): void
    {
        $this->template('macro.twig', "{% import 'm.twig' as m %}\n{{ m.field('name', 'Όνομα'|_, {'required': true}) }}\n{% set t = 'Σύνολο'|_ %}");

        $report = $this->sync(false);

        $this->assertSame([], $report['nonLiteral']);
        $this->assertSame(['Όνομα', 'Σύνολο'], $report['labels']);
    }

    public function test_strings_that_merely_look_like_the_filter_are_not_labels(): void
    {
        $this->template('quiet.twig', <<<'TWIG'
<p>Don't worry, it's a 'quoted' word and 'x'|_ in plain HTML text</p>
{# 'Σχόλιο'|_ #}
{{ 'a|_b' }} {{ "c |_" }} {{ 'x'|_foo }} {{ 'It\'s'|_ }} {{ 'Πραγματικό'|_ }}
TWIG);

        $report = $this->sync(false);

        $this->assertSame([], $report['nonLiteral']);
        $this->assertSame(["It's", 'Πραγματικό'], $report['labels']);
    }

    public function test_whitespace_is_normalised_the_way_translator_does(): void
    {
        $this->template('ws.twig', "{{ 'Χώρος  &\n    τραπέζια'|_ }}\n{{ ' Χώρος & τραπέζια '|_ }}");

        $report = $this->sync(true);

        $expected = Translator::normalise("Χώρος  &\n    τραπέζια");
        $this->assertSame('Χώρος & τραπέζια', $expected);
        $this->assertSame([$expected], $report['labels'], 'two spellings of one label are one label');
        $this->assertSame([$expected => true], $this->stored());
    }

    public function test_a_stored_label_with_stray_whitespace_is_matched_not_duplicated(): void
    {
        $this->template('a.twig', "{{ 'Χώρος & τραπέζια'|_ }}");
        $this->pdo->exec("INSERT INTO po_strings (label, is_active) VALUES ('Χώρος  &  τραπέζια', false)");

        $report = $this->sync(true);

        $this->assertSame(['Χώρος & τραπέζια'], $report['reactivated']);
        $this->assertSame([], $report['inserted']);
        $this->assertSame(1, (int) $this->pdo->query('SELECT count(*) FROM po_strings')->fetchColumn());
    }

    public function test_deduplication_is_by_bytes_never_by_loose_comparison(): void
    {
        // "10" == "1e1" and "7" == "007" under PHP's loose comparison; a locale-aware sort collapses Greek labels.
        $this->template('d.twig', "{{ '10'|_ }}{{ '1e1'|_ }}{{ '7'|_ }}{{ '007'|_ }}{{ 'α'|_ }}{{ 'Α'|_ }}{{ 'ά'|_ }}{{ '10'|_ }}");

        $report = $this->sync(true);

        $this->assertCount(7, $report['labels']);
        foreach ($report['labels'] as $label) {
            $this->assertIsString($label, 'numeric-looking labels must not come back as ints');
        }
        $this->assertSame(7, (int) $this->pdo->query('SELECT count(*) FROM po_strings')->fetchColumn());
    }

    public function test_dry_run_writes_nothing_and_returns_the_same_report(): void
    {
        $this->template('a.twig', "{{ 'Νέο'|_ }}{{ 'Υπάρχει'|_ }}{{ 'Επιστρέφει'|_ }}");
        $this->pdo->exec("INSERT INTO po_strings (label, is_active) VALUES ('Υπάρχει', true), ('Επιστρέφει', false), ('Παλιό', true)");
        $before = $this->stored();

        $dry = $this->sync(false);

        $this->assertSame($before, $this->stored(), 'a dry run must not write');
        $this->assertSame(['Νέο'], $dry['inserted']);
        $this->assertSame(['Επιστρέφει'], $dry['reactivated']);
        $this->assertSame(['Παλιό'], $dry['deactivated']);
        $this->assertSame(1, $dry['unchanged']);

        $real = $this->sync(true);

        $this->assertSame($dry, $real);
        $this->assertNotSame($before, $this->stored());
    }

    public function test_it_recurses_across_roots_and_reads_only_twig_files(): void
    {
        $this->template('sub/deep/a.twig', "{{ 'Βαθύ'|_ }}");
        $this->template('notes.txt', "{{ 'Αγνοείται'|_ }}");
        $this->template('b.html.twig', "{{ 'Διπλό'|_ }}");
        $other = sys_get_temp_dir() . '/po-sync-other-' . bin2hex(random_bytes(6));
        mkdir($other);
        file_put_contents($other . '/c.twig', "{{ 'Άλλη ρίζα'|_ }}");

        try {
            $report = sync_po_strings($this->pdo, [$this->root, $other], false);
        } finally {
            unlink($other . '/c.twig');
            rmdir($other);
        }

        $this->assertSame(['Άλλη ρίζα', 'Βαθύ', 'Διπλό'], $report['labels']);
    }

    public function test_a_root_that_is_not_a_directory_is_refused_rather_than_deactivating_everything(): void
    {
        $this->pdo->exec("INSERT INTO po_strings (label, is_active) VALUES ('Υπάρχει', true)");

        try {
            sync_po_strings($this->pdo, [$this->root . '/missing'], true);
            $this->fail('expected a RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('missing', $e->getMessage());
        }
        $this->assertSame(['Υπάρχει' => true], $this->stored());
    }

    public function test_it_does_not_touch_the_callers_transaction(): void
    {
        $this->template('a.twig', "{{ 'Α'|_ }}");

        $this->sync(true);

        $this->assertTrue($this->pdo->inTransaction(), 'the function must leave the caller\'s transaction open');
    }

    public function test_the_real_templates_are_all_literal(): void
    {
        $report = sync_po_strings($this->pdo, [__DIR__ . '/../../src/templates'], false);

        $this->assertSame([], $report['nonLiteral'], 'a non-literal |_ operand can never be translated');
    }
}
