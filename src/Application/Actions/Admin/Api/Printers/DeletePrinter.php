<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\JsonResponse;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityNotFoundException;
use Domain\Entities\MenuItem;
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
 * step towards this one. Completed jobs do not hold it: a completed job is a record of something that already printed. Nor do cancelled ones (the Discard button cancels, and the queue page's Cancel does): a cancelled job is neither `pending` nor `failed`, so the counts this guard reads already exclude it, and retention removes it after seven days.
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

        // One transaction from the lock to the delete. The printer row is locked FOR UPDATE BEFORE the guard counts: the
        // queue page's Move and Print again read their printer FOR SHARE and then commit a pending job addressed to it, so
        // a guard that counted first would see zero, wait on that share lock, and delete the printer under the job that
        // has just committed - pending for ever, on a name no device polls. With the lock taken first, whichever came
        // first wins cleanly: the Move commits and the guard counts it (409), or the delete commits and the Move's read
        // finds no printer (404).
        $connection = $this->support->em()->getConnection();
        $connection->beginTransaction();
        try {
            $this->support->em()->refresh($printer, LockMode::PESSIMISTIC_WRITE);

            $queued = $this->support->jobs()->countFor($printer->getName());
            if ($queued['pending'] > 0 || $queued['failed'] > 0) {
                $connection->rollBack();

                return JsonResponse::error(
                    $response,
                    409,
                    'conflict',
                    sprintf(
                        // Only the one remedy that works. The sentence used to offer "or deactivate the printer", which
                        // does not lift this guard -- it is on the `pending`/`failed` counts, which deactivating does
                        // not change -- so an owner who followed the second half got the identical 409. Deactivating is
                        // an alternative to DELETING, not a way to get through it, and this is not the line to say so.
                        'Ο εκτυπωτής έχει %d εκκρεμείς και %d αποτυχημένες εκτυπώσεις — δείτε τις στην Ουρά εκτύπωσης και καθαρίστε την ουρά πρώτα',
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

            $cleared = (int) $connection->executeStatement(
                'DELETE FROM menu_items_printers WHERE station_id = ?',
                [$printer->getId()]
            );
            $this->support->em()->remove($printer);
            $this->support->em()->flush();
            $connection->commit();
        } catch (EntityNotFoundException) {
            // Deleted by someone else between the lookup and the lock: nothing left to delete.
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            return JsonResponse::error($response, 404, 'not_found', 'Ο εκτυπωτής δεν βρέθηκε');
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
     * routes to another printer keeps printing. The categories come from `SectionRouting::sectionsForPrinter()`.
     *
     * What each still prints to is the effective list **as it will be after the delete**, not as it is now, and
     * that is the whole difficulty: the delete empties every item's own list of this printer, so an item that names
     * it today and nothing else will *inherit its section's* list tomorrow. Read through `getEffectivePrinters()`
     * before the delete, that item reports only this printer and the category is counted as stranded while it
     * still prints on the section's other printer - a wrong number in a toast that follows an irreversible action.
     * So the item's own list is taken minus this printer, and only when that leaves nothing does the section's list
     * (also minus this printer: its rows cascade) stand in. Only non-archived items count.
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
                $others += count(self::printersAfterRemoving($item, $printer));
            }
            if ($others === 0) {
                $orphaned++;
            }
        }

        return $orphaned;
    }

    /**
     * The printers this item will print on once `$gone` is deleted: its own list without it, else its section's
     * list without it - the rule of `MenuItem::getEffectivePrinters()` applied to the state after the delete.
     *
     * @return Printer[]
     */
    private static function printersAfterRemoving(MenuItem $item, Printer $gone): array
    {
        $without = fn (iterable $printers): array => array_values(array_filter(
            is_array($printers) ? $printers : iterator_to_array($printers, false),
            fn (Printer $p) => $p->getId() !== $gone->getId()
        ));
        $own = $without($item->getPrinters());

        return $own !== [] ? $own : $without($item->getMenuSection()->getPrinters());
    }
}
