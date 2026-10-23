<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Actions\Admin\Api\Supplies\Input\SupplierInput;
use Application\Http\JsonResponse;
use Application\Serializers\SupplierSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateSupplier
{
    private const DUPLICATE = 'Υπάρχει ήδη προμηθευτής με αυτό το όνομα';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $supplier = $this->support->suppliers()->find((int) ($args['id'] ?? 0));
        if ($supplier === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Ο προμηθευτής δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        ['data' => $data, 'errors' => $errors] = SupplierInput::parse($body, false);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        if (isset($data['name'])) {
            $other = $this->support->suppliers()->findOneBy(['name' => $data['name']]);
            if ($other !== null && $other->getId() !== $supplier->getId()) {
                return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
            }
        }

        SupplierInput::apply($supplier, $data);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }
        $stats = $this->support->suppliers()->statsByPreferred()[$supplier->getId()] ?? ['preferred' => 0, 'backup' => 0, 'invoices' => 0];
        return JsonResponse::ok($response, ['supplier' => SupplierSerializer::toArray($supplier, $stats)]);
    }
}
