<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\JsonResponse;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * `DELETE /admin/api/printers/{id}`: remove a printer, once removing it loses nothing (spec
 * 2026-10-30-printers-page-design 1.4).
 *
 * **Refused with 409 while the printer has pending or failed jobs.** `print_jobs.printer` holds the NAME with no
 * foreign key, so nothing in the database refuses this and no screen would ever show what it cost: deleting
 * `Receipts` on this install today would strand 24 rows naming a printer that no longer exists. The owner clears the
 * queue first, and that is the only way through: the guard is on the `pending`/`failed` counts, which deactivating
 * does not change, so the message must not offer it as a second remedy. Parking the printer instead of deleting it
 * is the point of the Active flag, and a parked printer keeps its history -- but that is a different decision, not a
 * step towards this one. Completed jobs do not hold it: a completed job is a record of something that already printed.
 *
 * **When it does proceed it clears `menu_items_printers` in the same transaction**, because there is no foreign key
 * to do it either. A routing row that outlived its printer is invisible and permanent: nothing else would ever
 * remove it, and `getEffectivePrinters()` would keep handing the composer an id that loads nothing.
 * (`menu_sections_printers` has real foreign keys and cascades on its own.)
 *
 * The response says what it cost in both units, because they are different numbers: `clearedRoutes` counts
 * `menu_items_printers` ROWS -- one per item, 859 of them live across 65 categories -- and `orphanedCategories`
 * counts categories left with no printer at all. A dialog that read the row count as a number of categories would
 * tell the owner that 859 categories are affected. The design file's *"Categories routed here will fall back to X"* cannot be honoured — spec 0.2 excludes the
 * fallback printer entirely — so the dialog says that those categories' items will print NOWHERE until they are
 * re-routed, which is the truth.
 */
final class DeletePrinter
{
    public function __construct(
        private PrinterApiSupport $support,
        private ListPrinters $list
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $printer = $this->support->printerOr404((string) ($args['id'] ?? ''));
        if ($printer === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο εκτυπωτής δεν βρέθηκε');
        }

        $queued = $this->support->jobs()->countFor($printer->getName());
        if ($queued['pending'] > 0 || $queued['failed'] > 0) {
            return JsonResponse::error(
                $response,
                409,
                'conflict',
                sprintf(
                    // Only the one remedy that works. The sentence used to offer "or deactivate the printer", which
                    // does not lift this guard -- it is on the `pending`/`failed` counts, which deactivating does
                    // not change -- so an owner who followed the second half got the identical 409. Deactivating is
                    // an alternative to DELETING, not a way to get through it, and this is not the line to say so.
                    'Ο εκτυπωτής έχει %d εκκρεμείς και %d αποτυχημένες εκτυπώσεις — δείτε τις στις Εκτυπώσεις και καθαρίστε την ουρά πρώτα',
                    $queued['pending'],
                    $queued['failed']
                ),
                // The two numbers as well as the sentence: the drawer offers "open the queue" beside the message
                // and needs them separately. `fields` is the only slot the error body has for them.
                ['pending' => (string) $queued['pending'], 'failed' => (string) $queued['failed']]
            );
        }

        // Counted BEFORE the delete: afterwards no row says which categories were routed here.
        $orphaned = $this->orphanedCategories($printer);

        $connection = $this->support->em()->getConnection();
        $connection->beginTransaction();
        try {
            $cleared = (int) $connection->executeStatement(
                'DELETE FROM menu_items_printers WHERE station_id = ?',
                [$printer->getId()]
            );
            $this->support->em()->remove($printer);
            $this->support->em()->flush();
            $connection->commit();
        } catch (Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
        // After the commit, and through the shared flush, which is where APCu is cleared: a clear before the
        // commit would let a waiter app refill the 12-hour cache from state the commit has not made true yet, and
        // the floor would keep printing to a printer that is gone. Nothing is left to write, so this flush issues
        // no statement -- it is here because every printer write clears the cache in one place.
        $this->support->flush();

        return JsonResponse::ok($response, $this->list->payload() + [
            'clearedRoutes' => $cleared,
            'orphanedCategories' => $orphaned,
        ]);
    }

    /**
     * How many categories routed here are left with no printer at all once this one is gone.
     *
     * A different number from how many route here, and the one the removal dialog needs: a category that also
     * routes to another printer keeps printing. The categories come from `SectionRouting::sectionsForPrinter()`; what
     * each still prints to is read per item through `getEffectivePrinters()` - the item's own printers, or its
     * section's when it names none - because the item-only union would count a category whose section names this
     * printer and another, over items that inherit, as having no other printer. Only non-archived items count.
     */
    private function orphanedCategories(Printer $printer): int
    {
        $orphaned = 0;
        foreach ($this->support->routing()->sectionsForPrinter($printer) as $section) {
            /** @var MenuSection $section */
            $others = 0;
            foreach ($section->getMenuItems() as $item) {
                if ($item->getIsArchived()) {
                    continue;
                }
                foreach ($item->getEffectivePrinters() as $routed) {
                    if ($routed->getId() !== $printer->getId()) {
                        $others++;
                    }
                }
            }
            if ($others === 0) {
                $orphaned++;
            }
        }

        return $orphaned;
    }
}
