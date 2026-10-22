<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class GetMenu
{
    public function __construct(private MenusRepository $menus, private MenuSectionsRepository $sections, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $menu = $this->menus->find((int) ($args['id'] ?? 0));
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }
        $this->sections->primeForMenu($menu);
        return JsonResponse::ok($response, ['menu' => MenuSerializer::detail($menu, $this->support->languages())]);
    }
}
