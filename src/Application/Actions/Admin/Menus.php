<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Serializers\LanguageSerializer;
use Application\Serializers\MenuSerializer;
use Application\Serializers\PrinterRefSerializer;
use Domain\Entities\Menu;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/** The Menus page: the menu list plus the selected menu's detail, embedded as Vue props. */
final class Menus
{
    public function __construct(
        private Twig $twig,
        private MenusRepository $menus,
        private MenuSectionsRepository $sections,
        private MenuApiSupport $support
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $all = $this->menus->findBy([], ['isActive' => 'desc', 'name' => 'asc']);
        $counts = $this->menus->countsByMenu();
        $languages = $this->support->languages();

        $requested = (int) ($request->getQueryParams()['menu'] ?? 0);
        $selected = null;
        foreach ($all as $menu) {
            if ($menu->getId() === $requested) {
                $selected = $menu;
            }
        }
        $selected ??= $all[0] ?? null;

        $detail = null;
        if ($selected !== null) {
            $this->sections->primeForMenu($selected);
            $detail = MenuSerializer::detail($selected, $languages);
        }

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'menus',
            'pageTitle' => 'Μενού',
            // Highlight the selected menu's own sidebar sub-link (its name is the link's identifier), not the
            // parent "Μενού"; the sidebar then re-syncs client-side as the page selects other menus.
            'activeNavLink' => $selected !== null ? $selected->getName() : 'menus',
            'props' => [
                'list' => [
                    'menus' => array_map(fn(Menu $m) => MenuSerializer::summary($m, $counts[$m->getId()] ?? null), $all),
                    'languages' => LanguageSerializer::collection($languages),
                    'printers' => PrinterRefSerializer::collection($this->support->activePrinters()),
                    'defaultLanguageId' => $this->support->defaultId(),
                    'vatRates' => $this->support->vatRates(),
                ],
                'menu' => $detail,
            ],
        ]);
    }
}
