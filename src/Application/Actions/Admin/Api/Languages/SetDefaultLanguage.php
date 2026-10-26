<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages;

use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class SetDefaultLanguage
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
        // Promoting the language that is already the default is a no-op, as resending any stored state is. The
        // guards below are about the change, and running them here would refuse the state the install is in.
        if ($language->getIsDefault()) {
            return JsonResponse::ok($response, $this->support->payload());
        }
        $refusal = LanguageGuards::refuseOnDefault($language, $this->support);
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }

        $em = $this->support->em();
        $connection = $em->getConnection();
        // Read before the writes: afterwards no row says who used to be the default, and its entity in the
        // identity map would otherwise answer the payload with a default that is no longer there.
        $previous = $this->support->languages()->findOneBy(['isDefault' => true]);

        // Two statements, in this order, in one transaction — never two setters and one flush. `is_default`
        // carries a PARTIAL unique index, which PostgreSQL cannot defer, so the row set to true before the old
        // one is cleared is a 23505; and Doctrine does not promise which of two pending UPDATEs it writes first,
        // so the obvious implementation fails whenever the identity map happens to hold the new row first.
        $connection->beginTransaction();
        try {
            $connection->executeStatement('UPDATE languages SET is_default = false WHERE is_default AND id <> ?', [$language->getId()]);
            $connection->executeStatement('UPDATE languages SET is_default = true WHERE id = ?', [$language->getId()]);
            $connection->commit();
        } catch (\Throwable $e) {
            // Only if there is still something to roll back: a commit() that throws has already ended the
            // transaction, and rolling back without one raises a NoActiveTransaction that would bury the real
            // error on its way out.
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $e;
        }

        // The two rows were changed behind the ORM's back; these are the only two that moved (the index sees to
        // that), so refreshing them is enough to keep the identity map honest for the payload below.
        $em->refresh($language);
        if ($previous !== null) {
            $em->refresh($previous);
        }
        $this->support->flush();

        return JsonResponse::ok($response, $this->support->payload());
    }
}
