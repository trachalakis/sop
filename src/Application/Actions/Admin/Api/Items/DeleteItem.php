<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\OrderEntriesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteItem
{
    private const IN_USE = 'Το προϊόν υπάρχει σε παραγγελίες — αρχειοθετήστε το';

    public function __construct(private MenuItemsRepository $items, private OrderEntriesRepository $orderEntries, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $item = $this->items->find((int) ($args['id'] ?? 0));
        if ($item === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το προϊόν δεν βρέθηκε');
        }
        if ($this->orderEntries->count(['menuItem' => $item]) > 0) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }
        try {
            $item->getMenuSection()->getMenuItems()->removeElement($item);
            $this->support->em()->remove($item);
            $this->support->flush();
        } catch (ForeignKeyConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }
        return JsonResponse::ok($response, null, 204);
    }
}
