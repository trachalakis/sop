<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\ShoppingLists;

use Application\Http\JsonResponse;
use Application\Serializers\ShoppingListAdminSerializer;
use Application\Serializers\ShoppingListSerializer;
use DateTimeImmutable;
use DateTimeZone;
use Domain\Repositories\ShoppingListsRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /admin/api/shopping-lists?date=YYYY-MM-DD` — the back-office Shopping Lists page: ONE day's shopping list
 * (today by default), the way the Orders and Reservations pages show one day. {@see self::payload()} is the one
 * builder the page action and every day change answer, so first paint and the first fetch cannot disagree.
 *
 * A list belongs to its `date` (a calendar day — the buying app's "active day", which after 12:00 is already
 * tomorrow). So the days that can be opened run from the earliest list's day to today, or to the latest list's day
 * when the buying app has already started tomorrow's: `minDate` / `maxDate`, and the asked day is clamped into
 * them. A garbled or missing date opens today, never a 422. A day with no list answers `list: null`.
 */
final class ListData
{
    private const ZONE = 'Europe/Athens';

    public function __construct(private ShoppingListsRepository $lists)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        return JsonResponse::ok($response, $this->payloadFromQuery($request->getQueryParams()));
    }

    /** The one parser for the query, shared by the API and the page action. */
    public function payloadFromQuery(array $q): array
    {
        return $this->payload(isset($q['date']) && is_string($q['date']) ? $q['date'] : null);
    }

    /**
     * @return array{serverNow: string, date: string, dateLabel: string, today: string, minDate: string, maxDate: string, list: array<string, mixed>|null}
     */
    public function payload(?string $date = null, ?DateTimeImmutable $now = null): array
    {
        $now = ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone(self::ZONE));
        $today = $now->format('Y-m-d');

        $bounds = $this->lists->dateBounds();
        $min = $bounds['min'] !== null && $bounds['min'] < $today ? $bounds['min'] : $today;
        $max = $bounds['max'] !== null && $bounds['max'] > $today ? $bounds['max'] : $today;

        $day = self::parseDay($date) ?? $today;
        $day = max($min, min($max, $day));
        $asDate = new DateTimeImmutable($day);
        $list = $this->lists->findWithEntries($asDate);

        return [
            'serverNow' => $now->format(DATE_ATOM),
            'date' => $day,
            'dateLabel' => ShoppingListSerializer::dateLabel($asDate),
            'today' => $today,
            'minDate' => $min,
            'maxDate' => $max,
            'list' => $list === null ? null : ShoppingListAdminSerializer::detail($list),
        ];
    }

    /** A real calendar day as `YYYY-MM-DD`, or null. */
    private static function parseDay(?string $date): ?string
    {
        if ($date === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
            return null;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $date));

        return checkdate($m, $d, $y) ? $date : null;
    }
}
