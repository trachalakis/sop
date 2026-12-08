<?php

declare(strict_types=1);

namespace Application\Actions\OrdersApp\Api;

use Application\Http\JsonResponse;
use Domain\Entities\Order;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/** `PUT /orders-app/api/orders/{id}/guests` `{adults, children}`: adults 0-99, children 0-99, at least one guest. */
final class SetGuests
{
    public const MAX = 99;

    public function __construct(private OrderWriter $writer)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        [$adults, $children, $errors] = self::parse($body);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρος αριθμός ατόμων', $errors);
        }

        $result = $this->writer->write((int) ($args['id'] ?? 0), function (Order $order) use ($adults, $children): array {
            $order->setAdults($adults);
            $order->setMinors($children);

            return [];
        });

        return $this->writer->respond($response, $result);
    }

    /**
     * @param array<mixed> $body
     * @return array{0: int, 1: int, 2: array<string, string>} adults, children, field errors
     */
    public static function parse(array $body): array
    {
        $errors = [];
        $values = [];
        foreach (['adults', 'children'] as $key) {
            $n = self::whole($body[$key] ?? null);
            if ($n === null || $n < 0 || $n > self::MAX) {
                $errors[$key] = 'Απαιτείται ακέραιος αριθμός από 0 έως ' . self::MAX;
                $n = 0;
            }
            $values[$key] = $n;
        }
        if ($errors === [] && $values['adults'] + $values['children'] < 1) {
            $errors['adults'] = 'Απαιτείται τουλάχιστον ένα άτομο';
        }

        return [$values['adults'], $values['children'], $errors];
    }

    public static function whole(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,9}$/D', $value) === 1) {
            return (int) $value;
        }

        return null;
    }
}
