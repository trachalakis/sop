<?php

declare(strict_types=1);

namespace Domain\Enums;

use Domain\Entities\Printer;

/**
 * What a printer is for, as the Printers page groups it (spec 2026-10-30-printers-page-design 1.1).
 *
 * A LABEL, and it writes nothing else. It never writes `is_receipt_printer` or `is_utility_printer`, and nothing may
 * derive either boolean from it. Both booleans are read outside the Printers page: the shopping-lists app picks its
 * printer with `is_utility_printer` (ShoppingListsApp\UpdateShoppingList.php:57-58), and the live printer `Pass` is the
 * one it finds. The migration has to map both (receipt=f, utility=f) and (f, t) onto `kitchen`, so no pair of booleans
 * round-trips a role; a save that wrote them from `role` would silently leave the shopping list with no printer, or
 * turn `Bar` into a utility printer, and nothing on screen would change.
 *
 * `bill` is the one role with teeth, because `is_receipt_printer` genuinely backs it: `bill` iff the printer is a
 * receipt printer, in both directions. Printer::getRole() enforces it, by reading the boolean; forPrinter() delegates to it.
 */
enum PrinterRole: string
{
    case kitchen = 'kitchen';
    case bar = 'bar';
    case bill = 'bill';

    /**
     * The role this printer reports: Printer::getRole(), which enforces `bill` iff `is_receipt_printer` itself. Kept as
     * the named entry point for callers that hold a printer and want a role.
     */
    public static function forPrinter(Printer $printer): self
    {
        return $printer->getRole();
    }
}
