<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Order;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `PUT /orders-app/api/lines/{id}/family` `{family}` (1-99): re-charge a sent line to another family; the same family is a no-op. */
final class SetFamily
{
    public function __construct(private OrderWriter $writer, private EntityManager $em)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = LineSupport::body($request);
        if ($body === null) {
            return LineSupport::badBody($response);
        }
        $family = SetGuests::whole($body['family'] ?? null);
        if ($family === null || $family < 1 || $family > 99) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρη οικογένεια', ['family' => 'Η οικογένεια πρέπει να είναι από 1 έως 99']);
        }

        $lineId = (int) ($args['id'] ?? 0);
        $orderId = LineSupport::ownerOrderId($this->em, $lineId);
        if ($orderId === null) {
            return LineSupport::notFound($response);
        }

        $result = $this->writer->write($orderId, function (Order $order) use ($lineId, $family): array {
            $line = LineSupport::find($order, $lineId);
            if ($line === null) {
                return LineSupport::changed();
            }
            $line->setFamily($family);

            return [];
        });

        return $this->writer->respond($response, $result);
    }
}
