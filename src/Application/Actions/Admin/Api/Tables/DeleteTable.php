<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Tables;

use Application\Http\JsonResponse;
use Doctrine\DBAL\Exception\ForeignKeyConstraintViolationException;
use Domain\Repositories\OrdersRepository;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class DeleteTable
{
    private const IN_USE = 'Το τραπέζι χρησιμοποιείται σε παραγγελίες και δεν μπορεί να διαγραφεί';

    public function __construct(
        private TablesRepository $tables,
        private OrdersRepository $orders
    ) {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $table = $this->tables->find((int) ($args['id'] ?? 0));
        if ($table === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το τραπέζι δεν βρέθηκε');
        }

        if ($this->orders->count(['table' => $table]) > 0) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }

        try {
            $this->tables->delete($table);
        } catch (ForeignKeyConstraintViolationException) {
            return JsonResponse::error($response, 409, 'conflict', self::IN_USE);
        }

        TableInput::clearCache();

        return JsonResponse::ok($response, null, 204);
    }
}
