<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies;

use Application\Actions\Admin\Api\Supplies\Input\SupplierInput;
use Application\Http\JsonResponse;
use Application\Serializers\SupplierSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\Supplier;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateSupplier
{
    private const DUPLICATE = 'Υπάρχει ήδη προμηθευτής με αυτό το όνομα';

    public function __construct(private SupplyApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        ['data' => $data, 'errors' => $errors] = SupplierInput::parse($body, true);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        if ($this->support->suppliers()->findOneBy(['name' => $data['name']]) !== null) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }

        $supplier = new Supplier();
        SupplierInput::apply($supplier, $data);
        $this->support->em()->persist($supplier);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::DUPLICATE, ['name' => self::DUPLICATE]);
        }
        $stats = ['preferred' => 0, 'backup' => 0, 'invoices' => 0];
        return JsonResponse::ok($response, ['supplier' => SupplierSerializer::toArray($supplier, $stats)], 201);
    }
}
