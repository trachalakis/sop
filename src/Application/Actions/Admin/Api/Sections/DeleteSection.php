<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteSection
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
        if ($section->getMenuItems()->count() > 0) {
            return JsonResponse::error($response, 409, 'conflict', 'Η κατηγορία έχει ακόμη προϊόντα');
        }
        $section->getMenu()->getMenuSections()->removeElement($section);
        $this->support->em()->remove($section);
        $this->support->flush();
        return JsonResponse::ok($response, null, 204);
    }
}
