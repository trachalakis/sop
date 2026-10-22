<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Entities\OptionGroup;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\OptionGroupWriter;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class ApplyDefaultGroups
{
    public function __construct(private MenuSectionsRepository $sections, private OptionGroupWriter $groups, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $updated = 0;
        foreach ($section->getMenuItems() as $item) {
            if ($item->getIsArchived()) {
                continue;
            }
            $have = array_map(fn(OptionGroup $g) => mb_strtolower(trim($g->getTitle())), $item->getOptionGroups()->toArray());
            $missing = array_filter($section->getOptionGroups()->toArray(), fn(OptionGroup $g) => !in_array(mb_strtolower(trim($g->getTitle())), $have, true));
            if ($missing === []) {
                continue;
            }
            $this->groups->cloneGroupsTo($missing, $item);
            $updated++;
        }
        $this->support->flush();
        return JsonResponse::ok($response, ['updated' => $updated]);
    }
}
