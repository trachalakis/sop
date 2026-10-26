<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteLanguage
{
    public function __construct(private LanguageApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $language = $this->support->languages()->find(RouteId::of($args));
        if ($language === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η γλώσσα δεν βρέθηκε');
        }
        $refusal = LanguageGuards::refuseOnDelete($language, $this->support);
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }

        try {
            $this->support->em()->remove($language);
            $this->support->flush();
        } catch (ForeignKeyConstraintViolationException) {
            // A translation typed on another screen between the count and the delete; the three `ON DELETE
            // RESTRICT` foreign keys are what makes that a refusal rather than a table of orphans.
            return JsonResponse::error($response, 409, 'conflict', 'Η γλώσσα έχει μεταφράσεις — απενεργοποιήστε την αντί να διαγραφεί');
        }

        return JsonResponse::ok($response, $this->support->payload());
    }
}
