<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Application\Serializers\TableSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateTable
{
    public function __construct(private TablesRepository $tables)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $table = $this->tables->find((int) ($args['id'] ?? 0));
        if ($table === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το τραπέζι δεν βρέθηκε');
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        $input = TableInput::parse($body);
        if ($input['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $input['errors']);
        }

        if (isset($input['name'])) {
            if ($this->tables->existsWithName($input['name'], (int) $table->getId())) {
                return JsonResponse::error($response, 409, 'conflict', TableInput::duplicateMessage(), ['name' => TableInput::duplicateMessage()]);
            }
            $table->setName($input['name']);
        }
        if (isset($input['isActive'])) {
            $table->setIsActive($input['isActive']);
        }

        try {
            $this->tables->persist($table);
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', TableInput::duplicateMessage(), ['name' => TableInput::duplicateMessage()]);
        }

        TableInput::clearCache();

        return JsonResponse::ok($response, ['table' => TableSerializer::toArray($table)]);
    }
}
