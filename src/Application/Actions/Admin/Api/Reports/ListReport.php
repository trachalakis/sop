<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reports;

use Application\Http\JsonResponse;
use Application\Services\ReportPeriod;
use Application\Services\ReportService;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/reports`: one request, one payload -- `{period, filters, overview?, waiters?}` -- for the view
 * that was asked for. Everything it answers is `ReportService`'s; this class is the query string going in and the
 * two publishing rules coming out.
 *
 * Cost is fixed whatever the period holds: the overview is 7 statements, the per-waiter view 6, and a requested
 * waiter and/or menu adds exactly one more -- a single statement that checks every id given, as two `EXISTS`
 * columns when both are. So the overview with a menu or a waiter is 8, and the per-waiter view with a waiter 7.
 *
 * Two ids are checked against the database, and they are treated differently on purpose. A `waiter` that nobody
 * has ever been is a 422, because the figures would be attributed to a person. A `menu` that no menu has is
 * sanitised to `null`, "all menus", because it only narrows the figures; `filters.menu` then publishes `null` so
 * the screen can say so, where applying it would answer an all-zero report that looks real (hand-off ruling 24).
 *
 * Publishing rules (hand-off ruling 23):
 *  - The cancellation list is capped at the {@see self::CANCELLATION_CAP} most recent rows, because a whole-era
 *    range holds 3,001 of them, and `totalCount` says how many there really are so the screen can say "200 of
 *    3,001". The service keeps answering every row (its sum-to-headline property is pinned by a test), and the
 *    cap never touches `reasons`, `otherCount` or a KPI: the list is the one thing a person reads row by row,
 *    the rest is arithmetic over all of it.
 *  - Categories are not capped here: that would break their sum-to-headline property, so the cap is the screen's.
 */
final class ListReport
{
    /** The most cancellation rows the payload carries; the newest, since the service orders them `at DESC, id DESC`. */
    public const CANCELLATION_CAP = 200;

    public function __construct(private ReportService $reports, private Connection $connection)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $query = ReportQuery::parse($request->getQueryParams(), new DateTimeImmutable());
        $errors = $query['errors'];

        // Known only to the database, and asked in one statement for whichever of the two was given. A well-formed
        // waiter id that nobody has ever used is a stale link or a typo, and the service would answer it with a
        // screenful of zeroes that reads like a waiter who sold nothing: refused. A well-formed menu id that no
        // menu has would answer the same zeroes under a filter nothing on screen can explain: it is "all menus".
        $known = $this->known($query['waiterId'], $query['menuId']);
        if ($query['waiterId'] !== null && !isset($errors['waiter']) && !$known['waiter']) {
            $errors['waiter'] = ReportQuery::WAITER_UNKNOWN;
        }
        if ($query['menuId'] !== null && !$known['menu']) {
            $query['menuId'] = null;
        }

        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        return JsonResponse::ok($response, $this->payload($query, $request->getQueryParams()));
    }

    /**
     * @param array{period: ReportPeriod, view: string, menuId: ?int, waiterId: ?int, errors: array} $query
     * @param array<string, mixed> $raw the query parameters, for the dates the filters echo. Required, not
     *        defaulted: a caller that left it out would publish `filters.from`/`to` as null and lose a custom range
     *        on first paint with no error anywhere.
     */
    public function payload(array $query, array $raw): array
    {
        $period = $query['period'];
        $payload = [
            'period' => self::period($period),
            'filters' => [
                'view' => $query['view'],
                'menu' => $query['menuId'],
                'waiter' => $query['waiterId'],
                'from' => self::echoed($raw['from'] ?? null),
                'to' => self::echoed($raw['to'] ?? null),
            ],
        ];

        if ($query['view'] === 'waiters') {
            $view = $this->reports->waiters($period, $query['menuId'], $query['waiterId']);
            if ($view['selected'] !== null) {
                $view['selected']['cancellations'] = self::capped($view['selected']['cancellations']);
            }
            $payload['waiters'] = $view;
        } else {
            $overview = $this->reports->overview($period, $query['menuId']);
            $overview['cancellations'] = self::capped($overview['cancellations']);
            $payload['overview'] = $overview;
        }

        return $payload;
    }

    /**
     * Whether each id that was given is somebody's / some menu's, in one statement; an id not given is not asked
     * about and answers true, so the caller needs no second branch.
     *
     * A waiter is somebody when they are a `users` row or an order that points at one that is gone:
     * `orders.user_id` has no foreign key and 14,812 orders point at a missing row, so a deleted waiter is still a
     * waiter -- listed, selectable, and published with an empty name -- and an existence check on `users` alone
     * would refuse exactly them.
     *
     * @return array{waiter: bool, menu: bool}
     */
    private function known(?int $waiterId, ?int $menuId): array
    {
        $columns = [];
        $params = [];
        if ($waiterId !== null) {
            $columns[] = '(EXISTS (SELECT 1 FROM users WHERE id = :waiter) OR EXISTS (SELECT 1 FROM orders WHERE user_id = :waiter)) AS waiter';
            $params['waiter'] = $waiterId;
        }
        if ($menuId !== null) {
            $columns[] = 'EXISTS (SELECT 1 FROM menus WHERE id = :menu) AS menu';
            $params['menu'] = $menuId;
        }
        if ($columns === []) {
            return ['waiter' => true, 'menu' => true];
        }

        $row = $this->connection->fetchAssociative('SELECT ' . implode(', ', $columns), $params);

        return [
            'waiter' => $waiterId === null || (bool) $row['waiter'],
            'menu' => $menuId === null || (bool) $row['menu'],
        ];
    }

    /** @return array<string, mixed> */
    private static function period(ReportPeriod $period): array
    {
        $at = static fn(?DateTimeImmutable $d): ?string => $d?->format(DATE_ATOM);

        return [
            'period' => $period->period,
            'start' => $at($period->start),
            'end' => $at($period->end),
            'comparisonStart' => $at($period->comparisonStart),
            'comparisonEnd' => $at($period->comparisonEnd),
            'label' => $period->label,
            'comparisonLabel' => $period->comparisonLabel,
            'truncatedAt' => $at($period->truncatedAt),
            'reportable' => $period->reportable,
        ];
    }

    /** A validated date as it was given, or null: the parser has already refused anything else. */
    private static function echoed(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    /**
     * @param array{rows: array, reasons: array, otherCount: int} $cancellations
     * @return array{rows: array, reasons: array, otherCount: int, totalCount: int}
     */
    private static function capped(array $cancellations): array
    {
        $cancellations['totalCount'] = count($cancellations['rows']);
        $cancellations['rows'] = array_slice($cancellations['rows'], 0, self::CANCELLATION_CAP);

        return $cancellations;
    }
}
