<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Repositories\MenuItemsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class BulkArchive
{
    public function __construct(private MenuItemsRepository $items, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        if ($ids === null || !is_array($body) || !array_key_exists('isArchived', $body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα ids και isArchived');
        }
        $isArchived = filter_var($body['isArchived'], FILTER_VALIDATE_BOOLEAN);
        foreach ($this->items->findBy(['id' => $ids]) as $item) {
            $item->setIsArchived($isArchived);
        }
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
