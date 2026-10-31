<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrinterRoutes;

use Application\Actions\Admin\Api\Printers\PrinterApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\CategoryRouting;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `PUT /admin/api/printer-routes/{sectionId}` with `{printerIds}`: route one category to exactly these printers
 * (spec 2026-10-30-printers-page-design 1.5).
 *
 * **The governed set it passes to `CategoryRouting` is the matrix's own columns, and that is the load-bearing line
 * in this file.** The service sets each non-archived item's printers to the selection plus every printer on that
 * item that is OUTSIDE the governed set, so the one live route to `Receipts` and every route to a parked printer
 * survive a matrix write -- while a column the matrix does show comes off when it is unchecked. Pass every printer
 * instead and the first click on a category destroys the routes the matrix never showed; pass none and no column
 * can be switched off. `menu_items_printers` has no foreign key on either column and 859 hand-made rows, so
 * nothing but this line protects them.
 *
 * It answers with the recomputed row and the counts, so the page redraws the cell from what the database now says
 * rather than from what it asked for and cannot drift.
 *
 * A `printerId` that is not a column is refused rather than written: the matrix may not set a printer it does not
 * show, or an editor would be able to add a `bill` route it then has no way to remove.
 *
 * **The body therefore carries `columnIds` as well as `printerIds`, and it is required.** It is the set of columns
 * the page drew, and the write is refused with 409 if it no longer matches the server's: the governed set is
 * computed at write time, so a grid drawn before a parked printer was reactivated governs more than it showed, and
 * the first click would delete that category's routes to a printer the client never mentioned.
 */
final class UpdateRoute
{
    /** What a `printerIds` that is not a list of the matrix's columns is answered with. */
    public const UNKNOWN_PRINTER = 'Άγνωστος εκτυπωτής';

    /** What a grid drawn before the printers changed is answered with: there is nothing to fix in the body. */
    public const STALE_COLUMNS = 'Οι εκτυπωτές άλλαξαν. Ανανεώστε τη σελίδα και δοκιμάστε ξανά';

    /** What a category with nothing to route is answered with. */
    public const NO_ITEMS = 'Η κατηγορία δεν έχει προϊόντα, οπότε δεν υπάρχει τίποτα να δρομολογηθεί';

    public function __construct(
        private PrinterApiSupport $support,
        private MenuSectionsRepository $sections
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sectionOrNull((string) ($args['sectionId'] ?? ''));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        if (!is_array($body['printerIds'] ?? null)) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['printerIds' => 'Επιλέξτε εκτυπωτές']);
        }
        $columns = RouteMatrix::columns($this->support->allByName());

        // `columnIds` is required, with no default. An omitted governed set would have to be read as either
        // "govern what the server shows now" -- the destructive reading the 409 below exists to refuse -- or
        // "govern only what was sent", which cannot switch a column off. Task 2 settled that an implicit governed
        // set is always one of those two, and silently.
        $drawn = is_array($body['columnIds'] ?? null) ? self::idsOf($body['columnIds']) : null;
        if ($drawn === null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['columnIds' => 'Λείπουν οι στήλες του πίνακα']);
        }

        // **The grid the client drew has to be the grid the server governs.** The governed set is computed here, at
        // write time, so without this it can be WIDER than the columns the page drew -- reactivate a parked
        // printer, which the same page can do, then click any cell on a grid drawn before that, and every route
        // this category had to the newly governed printer is deleted, without the client ever naming it. The 422
        // below guards only the other direction, a printer the matrix may not switch ON.
        if (self::ids($columns) !== $drawn) {
            return JsonResponse::error($response, 409, 'conflict', self::STALE_COLUMNS);
        }

        $wanted = self::resolve($body['printerIds'], $columns);
        if ($wanted === null) {
            return JsonResponse::error($response, 422, 'validation', self::UNKNOWN_PRINTER, ['printerIds' => self::UNKNOWN_PRINTER]);
        }

        // Nothing to route, so nothing is written: see CategoryRouting::writableCount(). 409 rather than 422
        // because the body is well formed and it is the category's state that refuses, as DeletePrinter answers a
        // printer with a queue.
        if (CategoryRouting::writableCount($section) === 0) {
            return JsonResponse::error($response, 409, 'conflict', self::NO_ITEMS);
        }

        // The write reads every item's printers to decide what to preserve, and MenuItem::$printers is lazy: one
        // query for the category instead of one per item.
        $this->sections->primePrintersForSection($section);
        $counts = $this->support->routing()->setForSection($section, $wanted, $columns);
        // CategoryRouting deliberately does not flush, so this is where the write reaches the database -- and
        // where APCu is cleared, after the commit. Without the clear the floor keeps the old routing for up to 12
        // hours, because every waiter app reads /admin/graph-ql?useCachedResults=true with a 43,200-second TTL.
        $this->support->flush();

        $states = CategoryRouting::statesOf([$section], $columns);

        return JsonResponse::ok(
            $response,
            RouteMatrix::row($section, $columns, $this->support->defaultLanguage(), $states[$section->getId()] ?? []) + $counts
        );
    }

    /**
     * The ids in a client-sent list, sorted and deduplicated so two orderings of one set compare equal, or null
     * when any entry is not a usable id -- which is a malformed body rather than a stale grid.
     *
     * @param array<mixed> $ids
     * @return int[]|null
     */
    private static function idsOf(array $ids): ?array
    {
        $out = [];
        foreach ($ids as $raw) {
            $id = RouteId::from($raw);
            if ($id === null) {
                return null;
            }
            $out[$id] = $id;
        }
        sort($out);

        return array_values($out);
    }

    /** @param Printer[] $printers @return int[] sorted, to compare against idsOf() */
    private static function ids(array $printers): array
    {
        $out = [];
        foreach ($printers as $printer) {
            $out[$printer->getId()] = $printer->getId();
        }
        sort($out);

        return array_values($out);
    }

    private function sectionOrNull(string $id): ?MenuSection
    {
        $resolved = RouteId::from($id);

        return $resolved === null ? null : $this->sections->find($resolved);
    }

    /**
     * The printers these ids name, or null when any of them is not one of the matrix's columns.
     *
     * All or nothing: a body half of which names a printer the matrix does not show is a client that disagrees
     * with the server about what the columns are, and applying the half it got right would leave the owner looking
     * at a category whose routing is neither what it was nor what they asked for.
     *
     * @param array<mixed> $ids as they arrived
     * @param Printer[] $columns
     * @return Printer[]|null
     */
    private static function resolve(array $ids, array $columns): ?array
    {
        $byId = [];
        foreach ($columns as $column) {
            $byId[$column->getId()] = $column;
        }

        $wanted = [];
        foreach ($ids as $raw) {
            $id = RouteId::from($raw);
            if ($id === null || !isset($byId[$id])) {
                return null;
            }
            $wanted[$id] = $byId[$id];
        }

        return array_values($wanted);
    }
}
