<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\MenuCopyService;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CopySection
{
    public function __construct(private MenuSectionsRepository $sections, private MenusRepository $menus, private MenuCopyService $copy, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = $this->sections->find((int) ($args['id'] ?? 0));
        if ($section === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        $ids = is_array($body) ? IdList::parse($body['targetMenuIds'] ?? null) : null;
        if ($ids === null || $ids === []) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν λίστα μενού προορισμού');
        }
        $targets = $this->menus->findBy(['id' => $ids]);
        if (count($targets) !== count($ids)) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['targetMenuIds' => 'Άγνωστο μενού προορισμού']);
        }
        foreach ($targets as $target) {
            if ($target->getId() === $section->getMenu()->getId()) {
                return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['targetMenuIds' => 'Δεν γίνεται αντιγραφή στο ίδιο μενού']);
            }
        }
        $result = $this->copy->copySection($section, $targets, filter_var($body['overwrite'] ?? false, FILTER_VALIDATE_BOOLEAN));
        $this->support->flush();
        return JsonResponse::ok($response, $result);
    }
}
