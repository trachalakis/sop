<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Application\Serializers\TableSerializer;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Domain\Entities\Table;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateTable
{
    public function __construct(private TablesRepository $tables)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        $input = TableInput::parse($body + ['name' => $body['name'] ?? '']);
        if ($input['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $input['errors']);
        }

        if ($this->tables->existsWithName($input['name'])) {
            return JsonResponse::error($response, 409, 'conflict', TableInput::duplicateMessage(), ['name' => TableInput::duplicateMessage()]);
        }

        $table = new Table();
        $table->setName($input['name']);
        $table->setIsActive($input['isActive'] ?? true);
        $table->setPosition($this->tables->nextPosition());

        try {
            $this->tables->persist($table);
        } catch (UniqueConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', TableInput::duplicateMessage(), ['name' => TableInput::duplicateMessage()]);
        }

        TableInput::clearCache();

        return JsonResponse::ok($response, ['table' => TableSerializer::toArray($table)], 201);
    }
}
