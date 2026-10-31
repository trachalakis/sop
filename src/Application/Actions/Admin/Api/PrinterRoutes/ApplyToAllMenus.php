<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrinterRoutes;

use Application\Actions\Admin\Api\Printers\PrinterApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Language;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\CategoryRouting;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/printer-routes/apply-all` with `{menuId}`: the design's *"Use this routing on all menus (by
 * category name)"* (spec 2026-10-30-printers-page-design 1.5).
 *
 * **It copies only the cells that are a set.** An `all` cell goes in, a `none` cell goes out, and a `some` cell is
 * neither: it is a per-item pattern, and there is no set to copy. Because a write applies ONE set to a whole
 * category, a category with any partial cell is skipped whole rather than half-copied -- half of it would quietly
 * flatten the other half -- and the answer names it, so the owner is told what was left alone instead of
 * discovering it at the printer. The live data contains exactly this case: `Επιδόρπια` is `some` on `Bar` in one
 * menu and `none` in another, and `some` on `Pass` in that menu and `all` in the other.
 *
 * Matching is on the trimmed name in the default language, case-sensitively. Case-sensitive because a category's
 * name is the owner's own text rather than an identifier: two menus holding `Μπύρες` and `ΜΠΥΡΕΣ` are as likely to
 * be two different lists as one, and flattening them is the irreversible reading of an ambiguity.
 *
 * The source menu is excluded, so a menu with two categories of one name cannot copy them onto each other.
 * `menu_sections.menu_id` is NOT NULL and single-valued, so "outside this menu" is a total complement and no
 * section is both a source and a target.
 *
 * Every target it writes keeps its ungoverned routes, exactly as a single cell write does: the governed set is the
 * matrix's columns, so a `bill` or parked route on a target item survives being copied over.
 */
final class ApplyToAllMenus
{
    public function __construct(
        private PrinterApiSupport $support,
        private MenusRepository $menus,
        private MenuSectionsRepository $sections
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $menuId = RouteId::from($body['menuId'] ?? null);
        if ($menuId === null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['menuId' => 'Επιλέξτε μενού']);
        }
        $menu = $this->menus->find($menuId);
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }

        $columns = RouteMatrix::columns($this->support->allByName());
        $default = $this->support->defaultLanguage();
        $sources = $this->sections->routingRowsFor($menu);
        $targets = self::byName($this->sections->routingRowsOutside($menu), $default);
        $states = CategoryRouting::statesOf($sources, $columns);

        $written = 0;
        $items = 0;
        $skipped = [];
        foreach ($sources as $source) {
            $name = RouteMatrix::name($source, $default);
            $cells = $states[$source->getId()] ?? [];
            $matches = $targets[$name] ?? [];
            if ($matches === []) {
                // Nothing of this name anywhere else, so there is no write to make and nothing to report: a
                // `skipped` list padded with categories that have no counterpart would read as a list of
                // failures. A category with no usable name at all is in here too, since byName() keys nothing
                // under the empty string.
                continue;
            }
            if (in_array(CategoryRouting::STATE_SOME, $cells, true)) {
                $skipped[] = $name;
                continue;
            }
            if (!in_array(CategoryRouting::STATE_ALL, $cells, true) && !in_array(CategoryRouting::STATE_NONE, $cells, true)) {
                // Every cell is `empty`: a category with no non-archived items decides nothing for anybody, and
                // 12 live cells are in that state. It is not "route nowhere", so it is not copied as such.
                continue;
            }

            $wanted = self::selected($columns, $cells);
            foreach ($matches as $target) {
                $counts = $this->support->routing()->setForSection($target, $wanted, $columns);
                $written++;
                $items += $counts['items'];
            }
        }

        if ($written > 0) {
            // One flush for every target, so a failure halfway leaves no menu half-copied -- and the APCu clear
            // belongs with it: without the clear the floor keeps the old routing for up to 12 hours. When nothing
            // matched, nothing was written and the 43,200-second cache every waiter app reads is left alone,
            // rather than emptied so that all of them go back to the database for an answer that did not change.
            $this->support->flush();
        }

        return JsonResponse::ok($response, [
            'sections' => $written,
            'items' => $items,
            'skipped' => array_values(array_unique($skipped)),
        ]);
    }

    /**
     * The candidate targets grouped by the name they are matched on. A name can hold several: two menus can each
     * have a `Σαλάτες`, and so can one menu twice.
     *
     * @param MenuSection[] $sections
     * @return array<string, MenuSection[]>
     */
    private static function byName(array $sections, ?Language $default): array
    {
        $byName = [];
        foreach ($sections as $section) {
            $name = RouteMatrix::name($section, $default);
            if ($name !== '') {
                $byName[$name][] = $section;
            }
        }

        return $byName;
    }

    /**
     * The columns an unambiguous row says yes to: the `all` ones. A `none` column is simply absent from the set,
     * which is how the service is told to take it off every item.
     *
     * @param Printer[] $columns
     * @param array<int, string> $cells by printer id
     * @return Printer[]
     */
    private static function selected(array $columns, array $cells): array
    {
        $wanted = [];
        foreach ($columns as $column) {
            if (($cells[$column->getId()] ?? null) === CategoryRouting::STATE_ALL) {
                $wanted[] = $column;
            }
        }

        return $wanted;
    }
}
