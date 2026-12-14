<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reservations;

use Application\Http\JsonResponse;
use Domain\Repositories\ReservationsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/reservations/search?q=`: the back-office page's search over the WHOLE history -- every booking of
 * any day (past or future) and any status whose name or telephone number contains the query. Names ignore case and
 * Greek accents; a query made only of digits and number punctuation is also compared with the telephone numbers,
 * digits to digits, and needs at least {@see self::MIN_DIGITS} of them. Latest
 * booking first, at most {@see self::LIMIT} rows (`total` says how many matched). A query shorter than
 * {@see self::MIN_LENGTH} characters answers nothing rather than the whole table -- never a 422.
 * Rows are {@see ListData::row()}, the day list's own shape, so the page lists and opens them the same way.
 */
final class SearchReservations
{
    public const LIMIT = 50;
    public const MIN_LENGTH = 2;
    public const MIN_DIGITS = 3;

    public function __construct(private ReservationsRepository $reservations)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $q = $request->getQueryParams()['q'] ?? null;

        return JsonResponse::ok($response, $this->payload(is_string($q) ? $q : ''));
    }

    public function payload(string $q): array
    {
        // A NUL byte cannot be bound; nothing a person types contains one.
        $q = trim(str_replace("\0", '', mb_substr($q, 0, 100)));
        if (mb_strlen($q) < self::MIN_LENGTH) {
            return ['q' => $q, 'results' => [], 'total' => 0, 'limit' => self::LIMIT];
        }
        // Only a query that LOOKS like a number is compared with the telephone numbers; digits inside a name are text.
        $digits = preg_match('/\A[0-9 +().\/-]+\z/', $q) === 1 ? (preg_replace('/\D+/', '', $q) ?? '') : '';
        $found = $this->reservations->search($q, strlen($digits) >= self::MIN_DIGITS ? $digits : '', self::LIMIT);

        return [
            'q' => $q,
            'results' => array_map(ListData::row(...), $found['rows']),
            'total' => $found['total'],
            'limit' => self::LIMIT,
        ];
    }
}
