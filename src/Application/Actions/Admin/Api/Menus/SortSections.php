<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SortSections
{
    public function __construct(private MenusRepository $menus, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $menu = $this->menus->find((int) ($args['id'] ?? 0));
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        if ($ids === null) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ακέραιων ids');
        }
        $byId = [];
        foreach (MenuSerializer::sortedSections($menu) as $section) {
            $byId[$section->getId()] = $section;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        foreach ($byId as $section) {
            $ordered[] = $section;
        }
        $position = 1;
        foreach ($ordered as $section) {
            $section->setPosition($position++);
        }
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
