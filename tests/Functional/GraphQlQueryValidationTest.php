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

    /** @return array<string, array{0: array{file: string, anchor: string, kind: string}}> */
    public static function everySite(): array
    {
        $cases = [];
        foreach (FloorQueries::LIVE + FloorQueries::DEAD as $name => $site) {
            $cases[$name] = [$site];
        }

        return $cases;
    }

    /** @return array<string, array{0: array{file: string, anchor: string, kind: string}}> */
    public static function routingSites(): array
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
     * is dead three ways over; this task removed the one the spec named.
     *
     * Pinned to the exact message so that whoever revives the page - fixing the action, the field and the script -
     * has this test fail and turn it into the clean case above, instead of a list of "known" errors growing silently.
     */
    public function test_catch_of_the_day_has_exactly_one_error_left_and_it_is_not_the_one_the_spec_named(): void
    {
        $errors = $this->errorsOf(FloorQueries::document(FloorQueries::CATCH_OF_THE_DAY));

        $this->assertSame(['Cannot query field "isPricePerKg" on type "MenuItem".'], $errors);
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

    #[DataProvider('routingSites')]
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
}
