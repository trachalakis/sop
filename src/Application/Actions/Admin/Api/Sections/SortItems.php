<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuSerializer;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SortItems
{
    public function __construct(private MenuSectionsRepository $sections, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        if ($ids === null) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ακέραιων ids');
        }
        $byId = [];
        foreach (MenuSerializer::sortedItems($section) as $item) {
            $byId[$item->getId()] = $item;
        }
        $ordered = [];
        foreach ($ids as $id) {
            if (isset($byId[$id])) {
                $ordered[] = $byId[$id];
                unset($byId[$id]);
            }
        }
        foreach ($byId as $item) {
            $ordered[] = $item;
        }
        $position = 1;
        foreach ($ordered as $item) {
            $item->setPosition($position++);
        }
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
