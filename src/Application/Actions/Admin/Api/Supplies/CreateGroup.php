<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Http\JsonResponse;
use Application\Serializers\SupplyGroupSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\SupplyGroup;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateGroup
{
    private const DUPLICATE = 'Υπάρχει ήδη κατηγορία με αυτό το όνομα';
    private const INVALID_NAME = 'Δώστε ένα όνομα (έως 128 χαρακτήρες)';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        if ($name === '' || mb_strlen($name) > 128) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['name' => self::INVALID_NAME]);
        }
        if ($this->support->groups()->findOneBy(['name' => $name]) !== null) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }

        $position = (int) $this->support->em()->getConnection()->fetchOne('SELECT COALESCE(MAX(position), 0) FROM supply_groups') + 1;
        $group = new SupplyGroup();
        $group->setName($name);
        $group->setPosition($position);
        $this->support->em()->persist($group);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }
        return JsonResponse::ok($response, ['group' => SupplyGroupSerializer::toArray($group, 0)], 201);
    }
}
