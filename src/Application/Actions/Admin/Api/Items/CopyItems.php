<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Entities\MenuItem;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\MenusRepository;
use Domain\Services\MenuCopyService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CopyItems
{
    public function __construct(private MenuItemsRepository $items, private MenusRepository $menus, private MenuCopyService $copy, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['ids'] ?? null) : null;
        $targetIds = is_array($body) ? IdList::parse($body['targetMenuIds'] ?? null) : null;
        if ($ids === null || $ids === [] || $targetIds === null || $targetIds === []) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστες ids και targetMenuIds');
        }
        $items = $this->items->findBy(['id' => $ids]);
        if (count($items) !== count($ids)) {
            return JsonResponse::error($response, 404, 'not_found', 'Κάποιο προϊόν δεν βρέθηκε');
        }
        $skippedInactive = count(array_filter($items, fn(MenuItem $i) => !$i->getIsActive()));
        $items = array_values(array_filter($items, fn(MenuItem $i) => $i->getIsActive()));
        if ($items === []) {
            return JsonResponse::ok($response, ['copied' => 0, 'skipped' => $skippedInactive]);
        }
        $menuIds = array_unique(array_map(fn(MenuItem $i) => $i->getMenuSection()->getMenu()->getId(), $items));
        if (count($menuIds) !== 1) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['ids' => 'Τα προϊόντα πρέπει να ανήκουν στο ίδιο μενού']);
        }
        $targets = $this->menus->findBy(['id' => $targetIds]);
        if (count($targets) !== count($targetIds)) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['targetMenuIds' => 'Άγνωστο μενού προορισμού']);
        }
        foreach ($targets as $target) {
            if ($target->getId() === reset($menuIds)) {
                return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['targetMenuIds' => 'Δεν γίνεται αντιγραφή στο ίδιο μενού']);
            }
        }
        $result = $this->copy->copyItems($items, $targets, filter_var($body['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $this->support->flush();
        $result['skipped'] += $skippedInactive;
        return JsonResponse::ok($response, $result);
    }
}
