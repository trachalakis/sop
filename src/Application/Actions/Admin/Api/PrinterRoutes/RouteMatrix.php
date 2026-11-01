<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrinterRoutes;

use Application\Serializers\PrinterSerializer;
use DateTimeImmutable;
use Domain\Entities\Language;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;
use Domain\Services\CategoryRouting;
use Domain\Services\PrinterHealth;

/**
 * The shape of the routing matrix: which printers are its columns, what its rows are called, and how a row reads
 * (spec 2026-10-30-printers-page-design 1.5).
 *
 * It exists as one place rather than three because all three endpoints need the same columns. The columns are the
 * **governed set** every write passes to `CategoryRouting::setForSection()`, so a reader and a writer that computed
 * them separately would eventually disagree -- and the way they would disagree is that a write would govern
 * printers the matrix never showed, and drop the owner's routes to them.
 */
final class RouteMatrix
{
    /**
     * The matrix's columns: the **active, non-`bill`** printers, in the order they were given.
     *
     * A `bill` printer is excluded because what a receipt printer prints is bills whatever routes to it, so a
     * column for it would be an answer the owner cannot act on; an inactive one because the page parks a printer
     * rather than hiding it, and a parked device is not a routing choice. A **utility** printer IS a column:
     * `is_utility_printer` says which device the shopping list prints on, not whether a menu item may route there,
     * and 285 live items route to the utility printer `Pass` (spec 1.6).
     *
     * The role is read through `Printer::getRole()` and never off the `role` column: normalisation happens on
     * write, so a row written before `setRole()` existed can hold a raw value that disagrees with
     * `is_receipt_printer`. The entity is authoritative; the column is not.
     *
     * **A hole the next reader should know about.** The Menus drawer no longer edits printers, so this is now the
     * only screen that writes routing -- and because a write preserves every route outside these columns, there is
     * no longer any screen on which the owner can REMOVE a route to a `bill` or to a parked printer. The live
     * `Receipts` route and any route to an inactive device can be created (by reactivating the printer, routing,
     * and parking it again) but not deleted. Giving the matrix a column for them would make it able to route bills
     * by category, which §1.5 excludes; the way out is a per-item editor, and it is not this page.
     *
     * @param Printer[] $printers every printer, as the page lists them
     * @return list<Printer>
     */
    public static function columns(array $printers): array
    {
        $columns = [];
        foreach ($printers as $printer) {
            if ($printer->getIsActive() && $printer->getRole() !== PrinterRole::bill) {
                $columns[] = $printer;
            }
        }

        return $columns;
    }

    /**
     * A column as the page draws it: the id to write back, the name of the header, and the health the design's red
     * dot comes from -- `PrinterHealth`'s answer, so the dot and the card's badge cannot disagree.
     *
     * @param Printer[] $columns
     * @return list<array{id: int, name: string, health: string}>
     */
    public static function printers(array $columns, DateTimeImmutable $now): array
    {
        $out = [];
        foreach ($columns as $printer) {
            $out[] = [
                'id' => $printer->getId(),
                'name' => $printer->getName(),
                'health' => PrinterHealth::of($printer, $now),
            ];
        }

        return $out;
    }

    /**
     * The rows: one per category, named in the default language and trimmed, with one cell per column.
     *
     * The grid is read in a single batched pass rather than a `stateFor()` call per cell: the live matrix is 144
     * cells over 72 categories, and the per-cell reader re-filters a category's items every time it is asked.
     *
     * @param MenuSection[] $sections in the order the matrix draws them, from MenuSectionsRepository::routingRowsFor()
     * @param Printer[] $columns
     * @param ?Language $default the language a category is named in, null on an empty languages table
     * @return list<array{sectionId: int, name: string, itemCount: int, cells: list<array{printerId: int, state: string}>}>
     */
    public static function rows(array $sections, array $columns, ?Language $default): array
    {
        $grid = CategoryRouting::statesOf($sections, $columns);

        $rows = [];
        foreach ($sections as $section) {
            $rows[] = self::row($section, $columns, $default, $grid[$section->getId()] ?? []);
        }

        return $rows;
    }

    /**
     * One row, which is also what a write answers with: the page redraws the cell from the database's answer rather
     * than from what it asked for, so it cannot drift (spec 1.5).
     *
     * `itemCount` is the row's write set -- the section's non-archived items -- and it is here because the grid is
     * the only screen that can say what a click COSTS before it happens. Clicking an `all` cell deletes that
     * category's route on every one of them, up to 55 rows on the largest live category, and a confirmation that
     * could not name the number would be a confirmation worth ignoring. It is published per ROW rather than per
     * cell because a write applies one set to the whole category: the count is the row's.
     *
     * Spelled `itemCount` and not `items` because a write's answer is this row PLUS its counts
     * (`UpdateRoute`: `RouteMatrix::row(...) + $counts`), and `+` on two arrays keeps the left operand's value for a
     * shared key. The two numbers are equal by construction today, which is exactly why a collision here would
     * never be noticed -- **no test can catch it**, since a shadowing `items` would hold the same value, so this
     * name is the only defence -- and `items` already means "how many items this write touched".
     *
     * The client half has to keep it too, and that is pinned on the other side of the wire:
     * `RoutingMatrix.vue`'s `replace()` copies `itemCount` out of a write's answer, under the Vitest case *"still
     * knows the row's item count after a write to that row"*. Dropping it there left the SECOND destructive click
     * on a row confirming with no number, which nothing else on the page would have shown.
     *
     * @param Printer[] $columns
     * @param array<int, string> $states by printer id, from CategoryRouting::statesOf()
     * @return array{sectionId: int, name: string, itemCount: int, cells: list<array{printerId: int, state: string}>}
     */
    public static function row(MenuSection $section, array $columns, ?Language $default, array $states): array
    {
        $cells = [];
        foreach ($columns as $printer) {
            $cells[] = [
                'printerId' => $printer->getId(),
                'state' => $states[$printer->getId()] ?? CategoryRouting::STATE_EMPTY,
            ];
        }

        return [
            'sectionId' => $section->getId(),
            'name' => self::name($section, $default),
            'itemCount' => CategoryRouting::writableCount($section),
            'cells' => $cells,
        ];
    }

    /**
     * A row's label, and the string apply-all matches on: the default language's name, trimmed.
     *
     * The fallbacks -- the first non-empty translation, then `#<id>` -- are `PrinterSerializer::sectionName()`'s,
     * called rather than copied so the printer card's route list and the matrix's rows cannot name the same
     * category two different ways.
     */
    public static function name(MenuSection $section, ?Language $default): string
    {
        return trim(PrinterSerializer::sectionName($section, $default));
    }
}
