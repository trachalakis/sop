<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\ItemInput;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuItemSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Repositories\MenuItemsRepository;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateItem
{
    public function __construct(private MenuItemsRepository $items, private MenuSectionsRepository $sections, private ItemWriter $writer, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $item = $this->items->find((int) ($args['id'] ?? 0));
        if ($item === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το προϊόν δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = ItemInput::parse($body, $this->support->localesById(), $this->support->defaultId(), false);
        $data = $parsed['data'];
        $fieldErrors = $parsed['errors'] + $this->writer->validate($data);
        $target = null;
        if (array_key_exists('sectionId', $data)) {
            $target = $this->sections->find($data['sectionId']);
            if ($target === null || $target->getMenu()->getId() !== $item->getMenuSection()->getMenu()->getId()) {
                $fieldErrors['sectionId'] = 'Η κατηγορία πρέπει να ανήκει στο ίδιο μενού';
            }
            unset($data['sectionId']);
        }
        if ($fieldErrors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $fieldErrors);
        }
        if ($target !== null && $target->getId() !== $item->getMenuSection()->getId()) {
            $item->getMenuSection()->getMenuItems()->removeElement($item);
            $item->setMenuSection($target);
            $existing = MenuSerializer::sortedItems($target);
            $item->setPosition($existing === [] ? 1 : (int) end($existing)->getPosition() + 1);
            $target->getMenuItems()->add($item);
        }
        $errors = $this->writer->apply($item, $data);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $this->support->flush();
        return JsonResponse::ok($response, ['item' => MenuItemSerializer::toArray($item, $this->support->languages())]);
    }
}
