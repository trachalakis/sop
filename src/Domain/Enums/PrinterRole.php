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
 * receipt printer, in both directions. forPrinter() is where that is enforced, by reading the boolean.
 */
enum PrinterRole: string
{
    case kitchen = 'kitchen';
    case bar = 'bar';
    case bill = 'bill';

    /**
     * The role this printer reports: `bill` whenever it is a receipt printer, whatever role is stored (the legacy
     * pages can change the boolean without touching `role`), otherwise the stored role. A stored `bill` on a printer
     * that is no longer a receipt printer therefore reports `kitchen`, so `bill` and the boolean agree both ways.
     */
    public static function forPrinter(Printer $printer): self
    {
        if ($printer->getIsReceiptPrinter()) {
            return self::bill;
        }

        $stored = $printer->getRole();

        return $stored === self::bill ? self::kitchen : $stored;
    }
}
