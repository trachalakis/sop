<?php

declare(strict_types=1);

namespace Application\Serializers;

use DateTimeImmutable;
use Domain\Entities\Language;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Services\PrinterHealth;

/**
 * A printer as the Printers page shows it (spec 2026-10-30-printers-page-design 1.2). `PrinterRefSerializer` keeps
 * answering the id+name shape the menus payload needs, and is left alone.
 *
 * It forms NO second opinion about health. `health` and `lastSeenAt` are both `PrinterHealth`'s answers, so the
 * badge and the timestamp under it cannot disagree, and the four states stay four: a page that collapsed
 * `neverSeen` into `notSeen` would tell the owner that all four of this install's printers are offline, which
 * claims they were once online. Every health column on every one of them is NULL.
 */
final class PrinterSerializer
{
    /**
     * The *Prints* line of a `bill` printer, in place of its categories.
     *
     * What a receipt printer (`is_receipt_printer`) prints is bills, whatever menu items happen to route to it (the
     * live `Receipts` printer has one such route), so a category list here would be an answer the owner cannot act
     * on.
     */
    public const BILL_ROUTE_LABEL = 'Λογαριασμοί, αποδείξεις, παραστατικά';

    /** How a published timestamp is spelled. The zone comes from `$now`; see `lastSeenAt` below. */
    public const TIME_FORMAT = 'Y-m-d H:i:s';

    /**
     * @param DateTimeImmutable $now the instant the health is judged against, built by the caller in the zone the
     *        page shows its timestamps in -- nothing sets PHP's default zone (CLAUDE.md), and a bare `new
     *        DateTimeImmutable()` would make "last seen" read hours out on a host whose php.ini differs.
     * @param MenuSection[] $routes the categories routed to this printer, from `SectionRouting::sectionsForPrinter()`.
     *        Routing has one reader and this is not it: the inverse lookup applies the rule that an item with no
     *        printers of its own takes its section's, so a printer a category names only through its section is
     *        listed too.
     * @param array{pending: int, failed: int, retryable: int} $queued from `PrintJobsRepository::countFor()`
     * @param ?Language $default the language a category is named in, null on an empty languages table
     */
    public static function toArray(
        Printer $printer,
        DateTimeImmutable $now,
        array $routes,
        array $queued,
        ?Language $default
    ): array {
        return [
            'id' => $printer->getId(),
            'name' => $printer->getName(),
            'health' => PrinterHealth::of($printer, $now),
            // The fact under the judgement, where the chip above is an opinion. Shown in `$now`'s zone, which is
            // the zone the caller judged health in: the column is `timestamptz` and comes back in whatever zone
            // the database session runs in, so without the conversion the page would publish UTC wall clock.
            'lastSeenAt' => PrinterHealth::lastContact($printer)
                ?->setTimezone($now->getTimezone())
                ->format(self::TIME_FORMAT),
            // The device's own words for both, or null. The page never invents a reason: the server does not probe
            // the address, so "not reachable at 192.168.1.23" is a claim we do not have (spec 1.2).
            'lastStatus' => $printer->getLastStatus(),
            'lastError' => $printer->getLastError(),
            'isActive' => $printer->getIsActive(),
            // Bills and receipts: the one printer attribute that changes what comes out of the device, because
            // `receipt-canvas.js` branches on it for which entries print, whether prices print and the total.
            'isReceiptPrinter' => $printer->getIsReceiptPrinter(),
            // The shopping list's printer, which is a real flag another app reads and independent of
            // `isReceiptPrinter`: `ShoppingListsApp\UpdateShoppingList` and `Admin\Predict` both filter on it, and the
            // drawer is the only editor it has since the legacy form was retired (spec 1.1).
            'isUtilityPrinter' => $printer->getIsUtilityPrinter(),
            'printerType' => $printer->getPrinterType(),
            // The transport's address, which is all the schema records: `printer_type` is the transport and not
            // the physical link, so the card says Connection and not the design's Network / USB / Bluetooth.
            'printerAddress' => $printer->getPrinterAddress(),
            'routeNames' => self::routeNames($printer, $routes, $default),
            // How many categories really route here, beside the names rather than inside them.
            //
            // `routeNames` cannot answer this: for a receipt printer it is the fixed bill line and not a category at
            // all, so counting it over-claims and skipping it under-claims -- and the under-claim landed in the
            // removal dialog, which told the owner "no category prints here" about the live `Receipts` printer that
            // routes section 21 and then cleared that route silently. A destructive confirmation must not misstate
            // the cost in either direction, so the number is the length of the same list the names come from.
            'routeCount' => count($routes),
            'queued' => $queued,
        ];
    }

    /**
     * What this printer prints: the fixed bill line for a receipt printer, else the names of the categories routed
     * to it, in the order the inverse lookup gave them — by section position and then id, which is the order the
     * owner arranged the menu in rather than the order the join happened to return.
     *
     * @param MenuSection[] $routes
     * @return list<string>
     */
    private static function routeNames(Printer $printer, array $routes, ?Language $default): array
    {
        if ($printer->getIsReceiptPrinter()) {
            return [self::BILL_ROUTE_LABEL];
        }

        $names = [];
        foreach ($routes as $section) {
            $names[] = self::sectionName($section, $default);
        }

        return $names;
    }

    /**
     * A category's name in the default language, which is where the Menus page makes a name mandatory. One named
     * in some other language only is listed under that name rather than dropped -- a route the owner cannot see is
     * worse than one labelled in the wrong language -- and one named nowhere by its id, never as an empty chip
     * that connects to nothing.
     *
     * The fallbacks are reachable without being live shapes: `menu_section_translations.name` is NOT NULL and
     * every live section is named, but a language added after a section was written has an EMPTY name for it until
     * someone types one, and the empty string is what the Menus page saves meanwhile. A NULL in that column could
     * not be read as one, because the property is typed `string` and Doctrine leaves such a property uninitialised
     * rather than null (the shape `PrintJob::hasCreatedAt()` exists for).
     *
     * Emptiness is judged on the TRIMMED name while the raw one is returned. A name of nothing but spaces is as
     * blank as an empty one, and the printer card is still answered with the owner's own text.
     */
    public static function sectionName(MenuSection $section, ?Language $default): string
    {
        $name = $default === null ? null : $section->getTranslationFor($default)?->getName();
        if ($name !== null && trim($name) !== '') {
            return $name;
        }

        foreach ($section->getTranslations() as $translation) {
            if (trim($translation->getName()) !== '') {
                return $translation->getName();
            }
        }

        return '#' . $section->getId();
    }
}
