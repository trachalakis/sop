<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Actions\Admin\Api\Supplies\Input\SupplyInput;
use Application\Http\JsonResponse;
use Application\Serializers\SupplySerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\Supply;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateSupply
{
    private const DUPLICATE = 'Υπάρχει ήδη προμήθεια με αυτό το όνομα';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = SupplyInput::parse($body, true);
        if ($parsed['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $parsed['errors']);
        }
        $data = $parsed['data'];
        if ($this->support->supplies()->findOneBy(['name' => $data['name']]) !== null) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }

        $supply = new Supply();
        $supply->setCustomFields([]);
        $errors = SupplyInput::apply($supply, $data, $this->support, true);
        if ($errors !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $this->support->em()->persist($supply);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }
        return JsonResponse::ok($response, ['supply' => SupplySerializer::toArray($supply, null)], 201);
    }
}
