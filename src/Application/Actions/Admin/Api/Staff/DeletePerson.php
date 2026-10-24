<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeletePerson
{
    public function __construct(private StaffApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $user = $this->support->users()->find(RouteId::of($args));
        if ($user === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το άτομο δεν βρέθηκε');
        }
        $refusal = StaffGuards::refuseOnDelete($user, $this->support->blockers($user), $this->support);
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }

        try {
            $this->support->em()->remove($user);
            $this->support->flush();
        } catch (ForeignKeyConstraintViolationException) {
            // A scan or token written between the count and the delete; the foreign keys on those two refuse it.
            return JsonResponse::error($response, 409, 'conflict', 'Το άτομο έχει καταχωρημένο ιστορικό — απενεργοποιήστε τον/την αντί να διαγραφεί');
        }
        return JsonResponse::ok($response, [
            'summary' => StaffApiSupport::summary($this->support->users()->findAll(), $this->support->activity()),
        ]);
    }
}
