<?php

declare(strict_types=1);

namespace Tests\Functional;

use DI\ContainerBuilder;
use PHPUnit\Framework\Attributes\DataProvider;
use Application\Services\Translator;
use Domain\Entities\Language;
use Domain\Entities\PoStringTranslation;
use Domain\Services\DefaultLanguage;
use Slim\Views\Twig;
use Tests\Support\DatabaseTestCase;
use Tests\Support\QueryLog;

/*
 * The store starts empty and every miss returns the label, so a Translator that did nothing would pass the
 * "falls back" tests. Each of those therefore also resolves a control label in the same test: the fallback is
 * only meaningful when the loader demonstrably works beside it.
 */
final class TranslatorTest extends DatabaseTestCase
{
    private function suffix(): string
    {
        return bin2hex(random_bytes(3));
    }

    /** Makes a language and, when $default, the one marked default (clearing the seeded mark first). */
    private function language(string $locale, bool $default = false): Language
    {
        if ($default) {
            $this->em->getConnection()->executeStatement('UPDATE languages SET is_default = false');
            $this->em->clear();
        }
        $language = LanguageEntitiesTest::makeLanguage($this->em, $locale, 'Lang ' . $this->suffix());
        $language->setIsDefault($default);
        $this->em->flush();
        return $language;
    }

    private function translator(?QueryLog $log = null): Translator
    {
        $em = $log?->em() ?? $this->em;
        return new Translator(new DefaultLanguage($em->getRepository(Language::class)), $em);
    }

    private function label(string $text = 'Ετικέτα'): string
    {
        return $text . ' ' . $this->suffix();
    }

    public function test_a_translation_in_the_default_language_is_returned(): void
    {
        $el = $this->language('zz_ZZ', true);
        $label = $this->label();
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $label), $el, 'Label');
        $this->em->flush();

        $this->assertSame('Label', $this->translator()->translate($label));
    }

    public function test_a_translation_only_in_another_language_returns_the_label(): void
    {
        $default = $this->language('zz_ZZ', true);
        $other = $this->language('yy_YY');
        $control = $this->label('Control');
        $label = $this->label();
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $control), $default, 'Controlled');
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $label), $other, 'Elsewhere');
        $this->em->flush();

        $translator = $this->translator();
        $this->assertSame('Controlled', $translator->translate($control), 'the loader works');
        $this->assertSame($label, $translator->translate($label), 'another language\'s text must not leak');
    }

    public function test_a_label_absent_from_the_catalogue_returns_the_label(): void
    {
        $default = $this->language('zz_ZZ', true);
        $control = $this->label('Control');
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $control), $default, 'Controlled');
        $this->em->flush();
        $missing = $this->label('Άγνωστο');

        $translator = $this->translator();
        $this->assertSame('Controlled', $translator->translate($control));
        $this->assertSame($missing, $translator->translate($missing));
    }

    public function test_a_catalogued_label_with_no_translation_row_returns_the_label(): void
    {
        $default = $this->language('zz_ZZ', true);
        $control = $this->label('Control');
        $label = $this->label();
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $control), $default, 'Controlled');
        LanguageEntitiesTest::makeString($this->em, $label);
        $this->em->flush();

        $translator = $this->translator();
        $this->assertSame('Controlled', $translator->translate($control));
        $this->assertSame($label, $translator->translate($label));
    }

    public function test_an_inactive_string_still_resolves(): void
    {
        $default = $this->language('zz_ZZ', true);
        $label = $this->label();
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $label, false), $default, 'Still here');
        $this->em->flush();

        $this->assertSame('Still here', $this->translator()->translate($label));
    }

    public function test_whitespace_is_normalised_so_a_label_written_across_lines_resolves(): void
    {
        $default = $this->language('zz_ZZ', true);
        $suffix = $this->suffix();
        LanguageEntitiesTest::makeTranslation(
            $this->em,
            LanguageEntitiesTest::makeString($this->em, "Νέα παραγγελία $suffix"),
            $default,
            'New order'
        );
        $this->em->flush();

        $this->assertSame('New order', $this->translator()->translate("  Νέα\n        παραγγελία\t$suffix \n"));
    }

    /** @return array<string, array{string, string}> */
    public static function normalisationCases(): array
    {
        return [
            'already clean' => ['Αποθήκευση', 'Αποθήκευση'],
            'outer whitespace' => ["  Αποθήκευση \n", 'Αποθήκευση'],
            'newline and indentation' => ["Νέα\n            παραγγελία", 'Νέα παραγγελία'],
            'tabs and runs of spaces' => ["Α\t\t β   γ", 'Α β γ'],
            'empty' => ['', ''],
        ];
    }

    #[DataProvider('normalisationCases')]
    public function test_normalise_is_the_expression_the_filter_used_to_carry(string $in, string $out): void
    {
        $this->assertSame($out, Translator::normalise($in));
        // The one expression that was inline in app/dependencies.php, so a change to it fails here.
        $this->assertSame(trim(preg_replace('/\s+/', ' ', $in)), Translator::normalise($in));
    }

    public function test_the_whole_catalogue_costs_one_query(): void
    {
        $default = $this->language('zz_ZZ', true);
        $labels = [$this->label('Α'), $this->label('Β'), $this->label('Γ')];
        foreach ($labels as $i => $label) {
            LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $label), $default, "T$i");
        }
        $this->em->flush();

        $log = new QueryLog($this->em);
        $translator = $this->translator($log);
        $this->assertSame([], $log->sql, 'construction is free');

        foreach ($labels as $i => $label) {
            $this->assertSame("T$i", $translator->translate($label));
        }
        $after = count($log->sql);
        $catalogueReads = array_filter($log->sql, fn(string $sql) => str_contains($sql, 'po_string_translations'));
        $this->assertCount(1, $catalogueReads, "three translations, one catalogue read:\n" . $log->dump());
        // The only other statement is the lookup of which language is current.
        $this->assertLessThanOrEqual(2, $after, $log->dump());

        $translator->translate($labels[0]);
        $translator->translate('Δεν υπάρχει ' . $this->suffix());
        $this->assertCount($after, $log->sql, 'later calls, hits or misses, read nothing');
    }

    public function test_the_catalogue_is_read_as_scalars_never_as_entities(): void
    {
        $default = $this->language('zz_ZZ', true);
        $label = $this->label();
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $label), $default, 'Plain');
        $this->em->flush();

        $log = new QueryLog($this->em);
        $this->assertSame('Plain', $this->translator($log)->translate($label));

        $managed = array_keys($log->em()->getUnitOfWork()->getIdentityMap());
        $this->assertNotContains(PoStringTranslation::class, $managed);
        $this->assertNotContains(\Domain\Entities\PoString::class, $managed);
    }

    public function test_two_languages_sharing_an_iso_code_resolve_by_row_not_by_the_two_letter_code(): void
    {
        $pt = $this->language('pt_PT', true);
        $br = $this->language('pt_BR');
        $this->assertSame($pt->getIsoCode(), $br->getIsoCode(), 'the premise: one two-letter code, two rows');
        $label = $this->label('Ψωμί');
        $string = LanguageEntitiesTest::makeString($this->em, $label);
        LanguageEntitiesTest::makeTranslation($this->em, $string, $br, 'Pão (BR)');
        LanguageEntitiesTest::makeTranslation($this->em, $string, $pt, 'Pão (PT)');
        $this->em->flush();

        $this->assertSame('Pão (PT)', $this->translator()->translate($label));

        $pt->setIsDefault(false);
        $this->em->flush();
        $br->setIsDefault(true);
        $this->em->flush();
        $this->assertSame('Pão (BR)', $this->translator()->translate($label), 'moving the default moves the answer');
    }

    public function test_a_language_with_no_translation_of_its_own_gets_the_label_not_a_sibling_dialects(): void
    {
        $pt = $this->language('pt_PT', true);
        $br = $this->language('pt_BR');
        $label = $this->label('Ψωμί');
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $label), $br, 'Pão (BR)');
        $this->em->flush();

        $this->assertSame($label, $this->translator()->translate($label), 'pt_PT is default and has no text of its own');

        // Control: the same row does resolve once pt_BR is the current language, so the fallback above is a real miss.
        $pt->setIsDefault(false);
        $this->em->flush();
        $br->setIsDefault(true);
        $this->em->flush();
        $this->assertSame('Pão (BR)', $this->translator()->translate($label));
    }

    public function test_a_blank_translation_falls_back_to_the_label(): void
    {
        $default = $this->language('zz_ZZ', true);
        $control = $this->label('Control');
        $spaces = $this->label('Κενό');
        $empty = $this->label('Άδειο');
        foreach ([$control => 'Controlled', $spaces => "  \t ", $empty => ''] as $label => $text) {
            LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, $label), $default, $text);
        }
        $this->em->flush();

        $translator = $this->translator();
        $this->assertSame('Controlled', $translator->translate($control));
        $this->assertSame($spaces, $translator->translate($spaces), 'a whitespace-only translation is not usable');
        $this->assertSame($empty, $translator->translate($empty));
    }

    public function test_a_stored_label_that_was_never_normalised_is_still_reachable(): void
    {
        $default = $this->language('zz_ZZ', true);
        $suffix = $this->suffix();
        $raw = "Νέα   παραγγελία\n$suffix ";

        // Straight through the connection, the way PoStringSyncTest seeds a stray-whitespace row: PoString's
        // setter normalises on the way in, so no row written through the entity can be un-normalised any more.
        // This is the state only a pre-branch install - or a future direct writer - can produce, and the
        // normalise() call on the catalogue's key is the only thing that keeps such a row reachable.
        $db = $this->em->getConnection();
        $db->executeStatement('INSERT INTO po_strings (label, is_active) VALUES (?, true)', [$raw]);
        $id = (int) $db->fetchOne('SELECT id FROM po_strings WHERE label = ?', [$raw]);
        $this->assertSame($raw, (string) $db->fetchOne('SELECT label FROM po_strings WHERE id = ?', [$id]), 'premise: the stored label is NOT normalised');
        $db->executeStatement(
            'INSERT INTO po_string_translations (po_string_id, language_id, translation) VALUES (?, ?, ?)',
            [$id, $default->getId(), 'New order']
        );

        $this->assertSame('New order', $this->translator()->translate("Νέα παραγγελία $suffix"));
    }

    public function test_with_no_languages_at_all_the_label_comes_back(): void
    {
        // The three tables that reference languages, emptied inside the test's transaction (rolled back in tearDown).
        $db = $this->em->getConnection();
        foreach (['po_string_translations', 'menu_item_translations', 'menu_section_translations', 'languages'] as $table) {
            $db->executeStatement("DELETE FROM $table");
        }
        $this->em->clear();
        $this->assertSame('el', $this->container->get(DefaultLanguage::class)->code(), 'premise: nothing is current');

        $label = $this->label();
        $this->assertSame($label, $this->translator()->translate($label));
    }

    public function test_the_shell_renders_its_own_greek_when_nothing_is_translated(): void
    {
        // A current language that owns no translations: the empty store, by construction, whatever the ambient
        // store holds. Once real el_GR translations exist for these labels the ambient page legitimately changes.
        $this->language('zz_ZZ', true);
        $twig = $this->freshContainerWith($this->translator())->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);

        $html = $twig->fetch('admin/partials/bo_shell.twig', ['activeNavLink' => 'supplies']);

        foreach (['Προμήθειες', 'Αποσύνδεση', 'Μενού', 'Συνταγές'] as $greek) {
            $this->assertStringContainsString($greek, $html);
        }
    }

    public function test_the_shell_shows_a_translation_when_one_exists(): void
    {
        // The pair of the test above: proves that render goes through the store, so the Greek there is a miss.
        $default = $this->language('zz_ZZ', true);
        // migrations/sync_po_strings.php has catalogued this very label; clear it inside the test's transaction so
        // the fixture below does not collide with the unique index (rolled back in tearDown).
        $this->em->getConnection()->executeStatement("DELETE FROM po_strings WHERE label = 'Προμήθειες'");
        LanguageEntitiesTest::makeTranslation($this->em, LanguageEntitiesTest::makeString($this->em, 'Προμήθειες'), $default, 'Supplies');
        $this->em->flush();
        $twig = $this->freshContainerWith($this->translator())->get(Twig::class);
        $twig->offsetSet('siteName', 'Test Site');
        $twig->offsetSet('currentUser', null);
        $twig->offsetSet('menus', []);

        $html = $twig->fetch('admin/partials/bo_shell.twig', ['activeNavLink' => 'supplies']);

        $this->assertStringContainsString('Supplies', $html);
        $this->assertStringNotContainsString('Προμήθειες', $html);
        $this->assertStringContainsString('Αποσύνδεση', $html, 'an untranslated label beside it is still Greek');
    }

    private function freshContainerWith(Translator $translator): \Psr\Container\ContainerInterface
    {
        $builder = new ContainerBuilder();
        (require __DIR__ . '/../../app/settings.php')($builder);
        (require __DIR__ . '/../../app/dependencies.php')($builder);
        $container = $builder->build();
        $container->set(Translator::class, $translator);
        return $container;
    }

    public function test_the_twig_filter_resolves_through_the_translator(): void
    {
        $default = $this->language('zz_ZZ', true);
        $suffix = $this->suffix();
        LanguageEntitiesTest::makeTranslation(
            $this->em,
            LanguageEntitiesTest::makeString($this->em, "Νέα παραγγελία $suffix"),
            $default,
            'New order'
        );
        $this->em->flush();

        $twig = $this->freshContainerWith($this->translator())->get(Twig::class)->getEnvironment();
        $html = $twig->createTemplate("{{ 'Νέα\n   παραγγελία $suffix'|_ }}|{{ 'Δεν υπάρχει'|_ }}")->render();

        $this->assertSame('New order|Δεν υπάρχει', $html);
    }

    public function test_building_twig_and_rendering_without_the_filter_costs_no_query(): void
    {
        $this->language('zz_ZZ', true);
        $log = new QueryLog($this->em);
        $twig = $this->freshContainerWith($this->translator($log))->get(Twig::class)->getEnvironment();
        $this->assertSame('plain', $twig->createTemplate('plain')->render());
        $this->assertSame([], $log->sql, 'a page with no |_ never touches the string store');

        $twig->createTemplate("{{ 'Κάτι'|_ }}")->render();
        $this->assertNotSame([], $log->sql, 'control: the filter does reach the log-wrapped translator');
    }
}
