<?php

declare(strict_types=1);

namespace Application\Actions\ReservationsApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Serializers\ReservationSerializer;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\Table;
use Domain\Repositories\ReservationsRepository;
use Domain\Repositories\TablesRepository;
use Domain\Services\ReservationOverlap;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `GET /reservations-app/api/data?date=` (spec 2026-11-05): everything the Reservations screens draw for one
 * TRADING DAY, and the one builder every write answers too, so a read and a write cannot disagree.
 *
 * The day is the trading day, not the calendar date: `[05:00 that date, 05:00 the next date)` in Athens, so a 01:00
 * booking belongs to the night before. The 05:00 rule is {@see ReportPeriod}'s (`lastTradingDay()` is its public
 * door), not a second copy. `date` is the date of the 05:00 start. A missing, garbled or impossible `date` opens
 * today's trading day -- never a 422. Every "now" is built in Athens; one `$now` decides the day and `serverNow`.
 */
final class ListData
{
    private const DAY_OPENS_AT_HOUR = 5;

    public function __construct(
        private ReservationsRepository $reservations,
        private TablesRepository $tables,
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $date = $request->getQueryParams()['date'] ?? null;

        return JsonResponse::ok($response, $this->payload(is_string($date) ? $date : null));
    }

    public function payload(?string $date, ?DateTimeInterface $now = null): array
    {
        $now = HoursSupport::athens($now ?? new DateTimeImmutable('now', HoursSupport::zone()));

        $start = self::parseDay($date) ?? ReportPeriod::lastTradingDay($now);
        // Wall-clock next 05:00, not +24h: a DST change cannot fall inside 02:00-05:00, but the date arithmetic is the same either way.
        $end = $start->modify('+1 day')->setTime(self::DAY_OPENS_AT_HOUR, 0);

        $reservations = $this->reservations->reservationsForTradingDay($start, $end);
        $flags = ReservationOverlap::flag($reservations);

        $tables = [];
        /** @var Table $table */
        foreach ($this->tables->findBy(['isActive' => true], ['position' => 'asc', 'id' => 'asc']) as $table) {
            $tables[] = ['id' => $table->getId(), 'name' => $table->getName(), 'position' => $table->getPosition()];
        }

        return [
            'date' => $start->format('Y-m-d'),
            'serverNow' => $now->format('c'),
            'window' => ['start' => $start->format('c'), 'end' => $end->format('c')],
            'tables' => $tables,
            'reservations' => array_map(
                fn($r): array => ReservationSerializer::row($r, $flags[$r->getId()] ?? false),
                $reservations,
            ),
        ];
    }

    /** 05:00 Athens of a real `Y-m-d` date, or null (so 2026-02-31 and `abc` both open today). */
    private static function parseDay(?string $date): ?DateTimeImmutable
    {
        // The shape first: createFromFormat() throws on a NUL byte, and `$` alone would let a trailing newline through.
        if ($date === null || preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) !== 1) {
            return null;
        }
        $day = DateTimeImmutable::createFromFormat('!Y-m-d', $date, HoursSupport::zone());
        if ($day === false || $day->format('Y-m-d') !== $date) {
            return null;
        }

        return $day->setTime(self::DAY_OPENS_AT_HOUR, 0);
    }
}
