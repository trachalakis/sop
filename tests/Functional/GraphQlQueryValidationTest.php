<?php

declare(strict_types=1);

namespace Tests\Functional;

use Application\GraphQl\Types\AdminQueryType;
use GraphQL\Language\AST\FieldNode;
use GraphQL\Language\AST\NodeKind;
use GraphQL\Language\Parser;
use GraphQL\Language\Visitor;
use GraphQL\Type\Schema;
use GraphQL\Validator\DocumentValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\FloorQueries;

/**
 * Every GraphQL document spec 2026-11-01-routing-moves-to-menu-admin-design section 1.3 and 0.2 edit, validated
 * against the live schema, read out of the template that sends it.
 *
 * Why this exists: graphql-php rejects a document with ONE unknown field name as a whole. `catch_of_the_day.twig`
 * asked for `hasReceiptPrinter` (the field is `isReceiptPrinter`), so the response carried no `data` at all, the
 * screen lost `menuItems` along with `printers`, and `print()` fired on the next line - a blank sheet, with
 * nothing in any test or log to say why. A validator run over the text would have said so the day it was written.
 *
 * No database: validation never executes a resolver, so this is a plain TestCase.
 */
final class GraphQlQueryValidationTest extends TestCase
{
    private function schema(): Schema
    {
        return new Schema(['query' => new AdminQueryType()]);
    }

    /** @return string[] the validator's messages */
    private function errorsOf(string $document): array
    {
        return array_map(
            fn(\GraphQL\Error\Error $e) => $e->getMessage(),
            DocumentValidator::validate($this->schema(), Parser::parse($document))
        );
    }

    /** The six live and three dead routing queries: every document a floor template (or, for the take-away menu, a Vue source) sends per item. @return array<string, array{0: array{file: string, anchor: string, kind: string}}> */
    public static function everySite(): array
    {
        $cases = [];
        foreach (FloorQueries::LIVE + FloorQueries::DEAD as $name => $site) {
            $cases[$name] = [$site];
        }

        return $cases;
    }

    #[DataProvider('everySite')]
    public function test_the_document_a_template_sends_validates_against_the_live_schema(array $site): void
    {
        $this->assertSame([], $this->errorsOf(FloorQueries::document($site)), $site['file']);
    }

    /**
     * `catch_of_the_day.twig`, pinned at what is still wrong with it rather than at clean.
     *
     * Spec 0.2 found `hasReceiptPrinter` and the fix here is that one word. This test found a second unknown field the
     * spec did not know about: `isPricePerKg` is not on `MenuItem` (the column went with the move to `priceUnit`). So the
     * document still cannot validate, and it is recorded rather than fixed because fixing it is a decision about a
     * feature, not about routing: the page's own action (`OrdersApp\CatchOfTheDay`) calls
     * `findBy(['isPricePerKg' => true])`, which Doctrine refuses (`UnrecognizedField`), so `/orders-app/catch-of-the-day`
     * answers 500 before this document is ever sent, and its script still reads `printer.hasReceiptPrinter`. The screen
     * is dead three ways over (the action, the document's `isPricePerKg`, the script's `hasReceiptPrinter`); this task removed the one the spec named.
     *
     * Pinned to the exact message so that whoever revives the page - fixing the action, the field and the script -
     * has this test fail and turn it into the clean case above, instead of a list of "known" errors growing silently.
     */
    public function test_catch_of_the_day_has_exactly_one_error_left_and_it_is_not_the_one_the_spec_named(): void
    {
        $errors = $this->errorsOf(FloorQueries::document(FloorQueries::CATCH_OF_THE_DAY));

        $this->assertSame(['Cannot query field "isPricePerKg" on type "MenuItem".'], $errors);

        // The third defect is not in the document, so no validator sees it: the script still reads the printer's OLD field
        // name, which is always undefined, so even with the action and the field fixed the page would find no printer
        // address. A reviver must fix this read too (it is `isReceiptPrinter`); when they do, this assertion goes red and
        // the whole trap becomes the clean case.
        $this->assertStringContainsString('printer.hasReceiptPrinter', FloorQueries::source('orders_app/catch_of_the_day.twig'));
    }

    /**
     * The control that gives the test above its meaning: the validator is wired to the real schema, so the one word
     * that blanked a screen is reported by name. Without this, "no errors" could mean "validated nothing".
     */
    public function test_the_validator_rejects_the_field_that_blanked_catch_of_the_day(): void
    {
        $errors = $this->errorsOf('{ menuItems { id }, printers { id, hasReceiptPrinter } }');

        $this->assertCount(1, $errors);
        $this->assertStringContainsString('Cannot query field "hasReceiptPrinter" on type "Printer"', $errors[0]);
        $this->assertStringContainsString('isReceiptPrinter', $errors[0], 'and it says what the field is called');
    }

    #[DataProvider('everySite')]
    public function test_a_routing_document_asks_for_the_effective_list_under_the_name_the_composer_reads(array $site): void
    {
        $document = FloorQueries::document($site);

        // The parsed shape, because an alias is the whole contract: receipt-canvas.js and the two _.findIndex sites
        // read `menuItem.printers`, so the key on the wire has to stay `printers` while the value becomes the
        // effective list. Every item selection (`menuItem`, or `activeMenuItems` aliased to `menuItems`) must hold
        // exactly one field spelled `printers: effectivePrinters`, and none that asks for the item's own list.
        $itemSelections = 0;
        Visitor::visit(Parser::parse($document), [
            NodeKind::FIELD => function (FieldNode $field) use (&$itemSelections, $site) {
                if (!in_array($field->name->value, ['menuItem', 'activeMenuItems'], true) || $field->selectionSet === null) {
                    return;
                }
                $itemSelections++;
                $keys = [];
                foreach ($field->selectionSet->selections as $selection) {
                    if (!$selection instanceof FieldNode) {
                        continue;
                    }
                    if ($selection->name->value === 'printers') {
                        $this->fail($site['file'] . ' still asks for the item\'s own list under its own name');
                    }
                    $keys[] = ($selection->alias?->value ?? $selection->name->value) . '=' . $selection->name->value;
                }
                $this->assertSame(1, count(array_keys($keys, 'printers=effectivePrinters', true)), $site['file'] . ' item selection: ' . implode(', ', $keys));
            },
        ]);
        $this->assertSame(1, $itemSelections, $site['file'] . ' has one item selection');
        // Literal text as well, since the test above reads a parse and the template is text.
        $this->assertSame(1, substr_count($document, 'printers: effectivePrinters'), $site['file']);
    }

    /**
     * catch_of_the_day asks for the top-level printers list, which is NOT per item and must not be aliased: an
     * alias there would make a list of printers out of `effectivePrinters`, which the Query type has no such field
     * for. It is the neighbour that print_order_receipt.twig already spells correctly.
     */
    public function test_catch_of_the_day_asks_for_the_printers_list_and_not_an_alias_of_it(): void
    {
        $document = FloorQueries::document(FloorQueries::CATCH_OF_THE_DAY);

        $this->assertStringContainsString('isReceiptPrinter', $document);
        $this->assertStringNotContainsString('hasReceiptPrinter', $document);
        $this->assertStringNotContainsString('effectivePrinters', $document);
        $this->assertSame(1, preg_match_all('/(?<![\w:])printers\s*\{/', $document), 'one top-level printers selection');
        $this->assertStringNotContainsString('printers:', $document, 'and it carries no alias');
    }

    /**
     * The tenth-query guard. Nothing else fails when someone adds a NEW per-item `printers { ... }` read that skips the
     * alias: inheriting items would print nothing on that path while every other test here stays green, because they
     * all start from the nine sites FloorQueries lists (seven templates, plus menu.js and useTakeoutPrint.js). So this counts in the template FILES, not through the
     * extractor, and therefore also sees a query the extractor has never heard of.
     *
     * Two rules. `printers: effectivePrinters` occurs exactly as often as FloorQueries lists a site, per template file (seven in
     * all; the other two sites are Vue sources). And every other `printers {` is a TOP-LEVEL list of devices, which is named here, per file: a top-level list
     * has no item to inherit for, and must not be aliased.
     */
    public function test_every_printers_selection_in_a_template_is_aliased_or_a_known_top_level_list(): void
    {
        // Top-level `printers { ... }`: the list of devices the composer loops over. Not per item, never aliased.
        $topLevel = [
            'admin/view_order.twig' => 1,
            'orders_app/catch_of_the_day.twig' => 1,
            'orders_app/create_order.twig' => 1,
            'orders_app/print_order_receipt.twig' => 1,
            'orders_app/update_order.twig' => 1,
            'users_app/create_order.twig' => 1,
        ];
        $aliased = [];
        foreach (FloorQueries::LIVE + FloorQueries::DEAD as $site) {
            if (str_starts_with($site['file'], '../')) {
                continue; // a Vue source, not a template: counted by its own test below
            }
            $aliased[$site['file']] = ($aliased[$site['file']] ?? 0) + 1;
        }
        ksort($aliased);
        ksort($topLevel);

        $foundAliased = [];
        $foundOther = [];
        $root = realpath(__DIR__ . '/../../src/templates');
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $name = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
            $text = (string) file_get_contents($file->getPathname());
            if (($n = preg_match_all('/\bprinters:\s*effectivePrinters\b/', $text)) > 0) {
                $foundAliased[$name] = $n;
            }
            // Every `printers {` that is not the alias's `effectivePrinters {`: the word on its own, then a brace.
            if (($n = preg_match_all('/(?<![\w])printers\s*\{/', $text)) > 0) {
                $foundOther[$name] = $n;
            }
        }
        ksort($foundAliased);
        ksort($foundOther);

        $advice = ' A per-item `printers { ... }` that is not `printers: effectivePrinters { ... }` makes an item that inherits its '
            . 'category\'s printers print nowhere on that screen. If you added a query that routes paper: alias it, and add it to '
            . 'FloorQueries::LIVE so the other tests run it. If it is a top-level list of devices, name it in $topLevel here.';
        $this->assertSame($aliased, $foundAliased, 'the aliased reads in src/templates are not the ones FloorQueries lists.' . $advice);
        $this->assertSame(7, array_sum($foundAliased), 'seven template sites; the other two, the take-away menu and order reads, are Vue sources');
        $this->assertSame($topLevel, $foundOther, 'a `printers {` selection appeared (or vanished) that is not a known top-level list.' . $advice);
    }

    /**
     * The take-away new-order flow's menu query lives in `menu.js`, outside the template sweep above. It is still a
     * per-item routing read, so it is run by every FloorQueries test (it is in LIVE); this pins that it is there, that it
     * is aliased exactly once, and that it carries no top-level device list (the printing composable reads that itself).
     */
    public function test_the_take_away_menu_query_in_menu_js_is_a_live_aliased_site(): void
    {
        $this->assertArrayHasKey(FloorQueries::TAKE_OUT_MENU, FloorQueries::LIVE);
        $source = FloorQueries::source('../../frontend/src/users/sections/take-out/menu.js');
        $document = FloorQueries::document(FloorQueries::LIVE[FloorQueries::TAKE_OUT_MENU]);

        $this->assertSame(1, substr_count($document, 'printers: effectivePrinters'));
        $this->assertSame(0, preg_match_all('/(?<![\w:])printers\s*\{/', $document), 'no top-level printers list in the menu read');
        $this->assertSame(1, substr_count($source, 'menuSections(menu: "Take Out")'), 'the anchor is unique in the file');
        $this->assertStringContainsString('optionGroups', $document);
    }

    /**
     * The take-away editor and reprint read an order through `orderQuery` in `useTakeoutPrint.js` (it moved there from
     * `update_order.twig` when the editor became a Vue screen). It is an aliased per-item routing read, so it is in LIVE;
     * this pins that it is there, aliased exactly once, that it asks for the stored cancellations the editor shows, and
     * that the file's separate top-level device list is not part of the same document.
     */
    public function test_the_take_away_order_query_in_use_takeout_print_is_a_live_aliased_site(): void
    {
        $this->assertArrayHasKey(FloorQueries::TAKE_OUT_ORDER, FloorQueries::LIVE);
        $source = FloorQueries::source('../../frontend/src/users/sections/take-out/useTakeoutPrint.js');
        $document = FloorQueries::document(FloorQueries::LIVE[FloorQueries::TAKE_OUT_ORDER], 'Default', 12);

        $this->assertSame(1, substr_count($document, 'printers: effectivePrinters'));
        $this->assertSame(0, preg_match_all('/(?<![\w:])printers\s*\{/', $document), 'no top-level printers list in the order read');
        $this->assertSame(1, substr_count($source, 'order(id: ${id})'), 'the anchor is unique in the file');
        $this->assertStringContainsString('order(id: 12)', $document);
        $this->assertStringContainsString('orderEntryCancellations { id, createdAt, cancellationReason }', $document);
    }

    /** Failures of the reader read as "this template broke", not as a GraphQL syntax error from deep inside the parser. */
    public function test_a_template_the_reader_cannot_cut_cleanly_is_refused_by_name(): void
    {
        $site = ['file' => 'made/up.twig', 'anchor' => 'order (id: ${id})', 'kind' => 'order'];
        $escaped = 'axios(`{ order (id: ${id}) { id, note: "a \\` b" } }`)';
        $nested = 'axios(`{ order (id: ${id}) { id, x: "${ `${id}` }" } }`)';
        $unknown = 'axios(`{ order (id: ${id}) { id, x: "${other}" } }`)';
        $clean = 'axios(`{ order (id: ${id}) { id } }`)';

        $this->assertSame('{ order (id: 7) { id } }', FloorQueries::fromSource($clean, $site, 'M', 7));
        foreach (['escaped backtick' => $escaped, 'nested template literal' => $nested, 'unknown interpolation' => $unknown] as $what => $source) {
            try {
                FloorQueries::fromSource($source, $site);
                $this->fail($what . ' was accepted');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('made/up.twig', $e->getMessage(), $what);
            }
        }
    }
}
