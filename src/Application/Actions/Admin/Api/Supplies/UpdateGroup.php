<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Http\JsonResponse;
use Application\Serializers\SupplyGroupSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateGroup
{
    private const DUPLICATE = 'Υπάρχει ήδη κατηγορία με αυτό το όνομα';
    private const INVALID_NAME = 'Δώστε ένα όνομα (έως 128 χαρακτήρες)';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $group = $this->support->groups()->find((int) ($args['id'] ?? 0));
        if ($group === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η κατηγορία δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        if ($name === '' || mb_strlen($name) > 128) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['name' => self::INVALID_NAME]);
        }
        $other = $this->support->groups()->findOneBy(['name' => $name]);
        if ($other !== null && $other->getId() !== $group->getId()) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }

        $group->setName($name);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }
        $count = $this->support->groups()->countsByGroup()[$group->getId()] ?? 0;
        return JsonResponse::ok($response, ['group' => SupplyGroupSerializer::toArray($group, $count)]);
    }
}
