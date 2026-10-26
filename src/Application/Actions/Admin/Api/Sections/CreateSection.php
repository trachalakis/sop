<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\Input\SectionInput;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuSectionSerializer;
use Application\Serializers\MenuSerializer;
use Domain\Entities\MenuSection;
use Domain\Repositories\MenusRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateSection
{
    public function __construct(private MenusRepository $menus, private SectionWriter $writer, private MenuApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $menu = $this->menus->find((int) ($args['id'] ?? 0));
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = SectionInput::parse($body, $this->support->localesById(), $this->support->defaultId(), true);
        $fieldErrors = $parsed['errors'] + $this->writer->validate($parsed['data']);
        if ($fieldErrors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $fieldErrors);
        }

        $section = new MenuSection();
        $section->setMenu($menu);
        $section->setIsActive(true);
        $section->setCustomFields(null);
        $sections = MenuSerializer::sortedSections($menu);
        $last = $sections === [] ? 0 : (int) end($sections)->getPosition();
        $section->setPosition($last + 1);
        $errors = $this->writer->apply($section, $parsed['data']);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $menu->getMenuSections()->add($section);
        $this->support->em()->persist($section);
        $this->support->flush();
        return JsonResponse::ok($response, ['section' => MenuSectionSerializer::toArray($section, $this->support->languages())], 201);
    }
}
