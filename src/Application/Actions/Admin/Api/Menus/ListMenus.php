<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Http\JsonResponse;
use Application\Serializers\LanguageSerializer;
use Application\Serializers\MenuSerializer;
use Application\Serializers\PrinterRefSerializer;
use Domain\Entities\Menu;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ListMenus
{
    public function __construct(private MenusRepository $menus, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $menus = $this->menus->findBy([], ['isActive' => 'desc', 'name' => 'asc']);
        $counts = $this->menus->countsByMenu();
        return JsonResponse::ok($response, [
            'menus' => array_map(fn(Menu $m) => MenuSerializer::summary($m, $counts[$m->getId()] ?? null), $menus),
            'languages' => LanguageSerializer::collection($this->support->languages()),
            'printers' => PrinterRefSerializer::collection($this->support->activePrinters()),
            'defaultLanguageId' => $this->support->defaultId(),
            'vatRates' => $this->support->vatRates(),
        ]);
    }
}
