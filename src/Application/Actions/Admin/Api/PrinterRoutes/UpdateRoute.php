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
 */
final class UpdateRoute
{
    /** What a `printerIds` that is not a list of the matrix's columns is answered with. */
    public const UNKNOWN_PRINTER = 'Άγνωστος εκτυπωτής';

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
        $wanted = self::resolve($body['printerIds'], $columns);
        if ($wanted === null) {
            return JsonResponse::error($response, 422, 'validation', self::UNKNOWN_PRINTER, ['printerIds' => self::UNKNOWN_PRINTER]);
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
