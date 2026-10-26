<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Items;

use Application\Actions\Admin\Api\Menus\Input\ItemInput;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuItemSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Entities\MenuItem;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\OptionGroupWriter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateItem
{
    public function __construct(private MenuSectionsRepository $sections, private ItemWriter $writer, private OptionGroupWriter $groups, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = ItemInput::parse($body, $this->support->localesById(), $this->support->defaultId(), true);
        $fieldErrors = $parsed['errors'] + $this->writer->validate($parsed['data']);
        if ($fieldErrors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $fieldErrors);
        }
        $data = $parsed['data'];
        unset($data['sectionId']);

        $item = new MenuItem();
        $item->setMenuSection($section);
        $item->setIsArchived(false);
        $item->setAvailableQuantity(null);
        $item->setCustomFields(null);
        $items = MenuSerializer::sortedItems($section);
        $item->setPosition($items === [] ? 1 : (int) end($items)->getPosition() + 1);
        $errors = $this->writer->apply($item, $data);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        if (!array_key_exists('optionGroups', $data)) {
            $this->groups->cloneGroupsTo($section->getOptionGroups(), $item);
        }
        $section->getMenuItems()->add($item);
        $this->support->em()->persist($item);
        $this->support->flush();
        return JsonResponse::ok($response, ['item' => MenuItemSerializer::toArray($item, $this->support->languages())], 201);
    }
}
