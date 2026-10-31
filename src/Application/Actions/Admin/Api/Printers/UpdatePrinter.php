<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Application\Http\JsonResponse;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Throwable;

/**
 * `PUT /admin/api/printers/{id}`: save a printer, and move its queue when the name changes (spec
 * 2026-10-30-printers-page-design 1.4).
 *
 * **The rename is the dangerous half, and it has no database-level protection.** `print_jobs.printer` holds the
 * printer's NAME with no foreign key, so a rename that touched only the `printers` row would leave every queued and
 * failed job addressed to a printer that answers to nothing: `nextFor()` would never hand one out, `strandedFor()`
 * would never fail one, and no screen would list them. The name change and `renamePrinter()` therefore run in ONE
 * transaction, and the response carries `movedJobs` so the drawer can report the number instead of the owner
 * finding out from the kitchen.
 *
 * **Why two concurrent renames cannot interleave.** It is not the order of the two statements that makes this safe
 * -- they are in one transaction, so either order rolls back together. It is `printers_name_unique`: a second
 * rename that wants the name this one is freeing has to write that value into the index, which blocks on this
 * transaction's uncommitted row until it commits, and then either succeeds (the name really was freed) or raises
 * 23505 (it was not). So the two renames are serialized at the index, and the second one's queue move runs against
 * a committed name rather than a name that is in the middle of moving.
 *
 * The lookup below is therefore a form error and not the guard: it exists so the usual case answers 409 with a
 * field to mark rather than a 23505 from the driver. The catch on the write is what covers the race it cannot close.
 *
 * What the dialog must also say is physical and outside the database: the device's own SDP `ID` must equal the
 * printer's name for `/printers/sdp` to recognise it, so the owner has to reconfigure the device to the new value.
 * Nothing here can do that for them.
 */
final class UpdatePrinter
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
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        ['data' => $data, 'errors' => $errors] = PrinterInput::parse($body, false, $printer);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        // A body with no changeable key writes nothing AND clears nothing. The clear is not free: every waiter app
        // reads the floor through a 43,200-second APCu cache, so emptying it for a no-op sends every one of them
        // back to the database for an answer that did not change.
        if ($data === []) {
            return JsonResponse::ok($response, $this->list->payload() + ['printerId' => $printer->getId(), 'movedJobs' => 0]);
        }

        $old = $printer->getName();
        $new = $data['name'] ?? $old;
        if ($new !== $old) {
            // Excluding the row being saved: re-sending a printer's own name is not a collision, and a page that
            // refused it would make every save of an unchanged name an error.
            $taken = $this->support->printers()->findOneBy(['name' => $new]);
            if ($taken !== null && $taken->getId() !== $printer->getId()) {
                return JsonResponse::error($response, 409, 'conflict', PrinterInput::NAME_TAKEN, ['name' => PrinterInput::NAME_TAKEN]);
            }
        }

        PrinterInput::apply($printer, $data);

        $moved = 0;
        if ($new === $old) {
            $this->support->flush();
        } else {
            $connection = $this->support->em()->getConnection();
            $connection->beginTransaction();
            try {
                // The printer row first, then its queue: see the class docblock. Doctrine's own flush nests as a
                // savepoint inside this transaction (DBAL 4 has no other kind of nesting), so a unique violation
                // here rolls back to it and the catch below rolls the rest back.
                $this->support->em()->flush();
                $moved = $this->support->jobs()->renamePrinter($old, $new);
                $connection->commit();
            } catch (UniqueConstraintViolationException) {
                // A name taken on another screen between the lookup above and this write. `name` is the only
                // unique column this endpoint writes.
                $this->rollBack($connection);

                return JsonResponse::error($response, 409, 'conflict', PrinterInput::NAME_TAKEN, ['name' => PrinterInput::NAME_TAKEN]);
            } catch (Throwable $e) {
                $this->rollBack($connection);

                throw $e;
            }
            // Only now, and through the shared flush: it clears APCu, and the clear must follow the COMMIT. A
            // clear inside the transaction would let a waiter app read the window between the two and refill the
            // 12-hour cache from state the commit has not made true yet. The unit of work is already written, so
            // this flush issues nothing -- it is here because every printer write clears the cache in one place.
            $this->support->flush();
        }

        return JsonResponse::ok($response, $this->list->payload() + ['printerId' => $printer->getId(), 'movedJobs' => $moved]);
    }

    /**
     * Roll back, if there is still something to roll back: a commit() that threw has already ended the
     * transaction, and rolling back without one raises a NoActiveTransaction that would bury the real error.
     */
    private function rollBack(Connection $connection): void
    {
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }
    }
}
