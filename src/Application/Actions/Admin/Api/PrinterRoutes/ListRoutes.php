<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrinterRoutes;

use Application\Actions\Admin\Api\Printers\PrinterApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Menu;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/printer-routes?menu=`: the routing matrix for one menu -- the menus to choose from, the printers
 * that are its columns, and a row per category with one cell each (spec 2026-10-30-printers-page-design 1.5).
 *
 * **An unusable `?menu=` opens on the first menu instead of refusing.** The menus list a client would need in
 * order to correct its address is inside the payload a refusal would withhold, so a stale bookmark would leave the
 * matrix tab with nothing to show and no way back. It is the same argument the Reports page settled the same way,
 * and the answer carries `menuId` so the page can put the menu it really got into the URL.
 *
 * Cost is four statements and does not grow with the columns: the three the repository primes with, plus the
 * menus. The grid is then read in one batched pass over the menu's items rather than a `stateFor()` call per cell
 * -- live that is 144 cells, and the per-cell reader re-filters a category's items on every call.
 */
final class ListRoutes
{
    public function __construct(
        private PrinterApiSupport $support,
        private MenusRepository $menus,
        private MenuSectionsRepository $sections
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $menu = $request->getQueryParams()['menu'] ?? null;

        return JsonResponse::ok($response, $this->payload(is_string($menu) ? $menu : null));
    }

    /**
     * @param ?string $menu the `?menu=` parameter as it arrived
     * @return array{menus: list<array{id: int, name: string}>, menuId: ?int, printers: list<array>, rows: list<array>}
     */
    public function payload(?string $menu = null): array
    {
        // The same order the Menus page offers them in: active first, then by name.
        $menus = $this->menus->findBy([], ['isActive' => 'desc', 'name' => 'asc']);
        $selected = self::select($menus, $menu);

        // Asked for every printer and filtered here, so that "active and not a bill printer" is one expression in
        // one place -- the same expression the write paths pass to CategoryRouting as the set they govern.
        $columns = RouteMatrix::columns($this->support->allByName());
        $default = $this->support->defaultLanguage();

        return [
            'menus' => array_map(fn (Menu $m) => ['id' => $m->getId(), 'name' => $m->getName()], $menus),
            'menuId' => $selected?->getId(),
            'printers' => RouteMatrix::printers($columns, $this->support->now()),
            'rows' => $selected === null
                ? []
                : RouteMatrix::rows($this->sections->routingRowsFor($selected), $columns, $default),
        ];
    }

    /**
     * The menu this payload is about: the one `?menu=` names, else the first on offer, else none at all when the
     * install has no menus.
     *
     * Resolved against the list that was just loaded rather than with a lookup of its own, so the selection is
     * always one of the menus the page is being offered, and an id past `int4` -- which would make PostgreSQL
     * raise 22003 on a bound lookup -- is simply not one of them.
     *
     * @param Menu[] $menus
     */
    private static function select(array $menus, ?string $menu): ?Menu
    {
        $wanted = RouteId::from($menu);
        if ($wanted !== null) {
            foreach ($menus as $candidate) {
                if ($candidate->getId() === $wanted) {
                    return $candidate;
                }
            }
        }

        return $menus[0] ?? null;
    }
}
