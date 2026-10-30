<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Sections;

use Application\Actions\Admin\Api\Menus\Input\SectionInput;
use Application\Actions\Admin\Api\Menus\MenuApiSupport;
use Application\Http\JsonResponse;
use Application\Serializers\MenuSectionSerializer;
use Domain\Repositories\MenuSectionsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateSection
{
    public function __construct(private MenuSectionsRepository $sections, private SectionWriter $writer, private MenuApiSupport $support)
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
        $parsed = SectionInput::parse($body, $this->support->localesById(), $this->support->defaultId(), false);
        $fieldErrors = $parsed['errors'] + $this->writer->validate($parsed['data']);
        if ($fieldErrors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $fieldErrors);
        }
        $errors = $this->writer->apply($section, $parsed['data']);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $this->support->flush();
        // The serializer reads this section's routes from its items, and MenuItem::$printers is lazy: one query
        // here instead of one per item - 55 of them for the largest live section.
        $this->sections->primePrintersForSection($section);
        return JsonResponse::ok($response, ['section' => MenuSectionSerializer::toArray($section, $this->support->languages())]);
    }
}
