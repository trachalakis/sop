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
 * `GET /admin/api/reports/export`: the period's orders as CSV, one row each -- time, table, waiter, adults, minors,
 * items, total -- for the same query string as `GET /admin/api/reports` (spec 1.4, parsed by `ReportQuery` and
 * vouched for by `ReportScope`, so the two cannot disagree about what a query means). The view is ignored: an
 * export has no views. A refused query is the same 422 JSON, never a CSV with an error in it.
 *
 * Cost: one statement for the rows however many orders there are, plus the one existence check when a waiter
 * and/or a menu was asked for. A period before the cutoff exports the header row and nothing else, with no
 * statement for the rows. The rows are written to the body as the database yields them; a whole-era range is
 * 47,756 orders and none of them is held in an array or hydrated.
 *
 * Authorization needs nothing of its own. A permission path is an unanchored regex over the request path, so the
 * `admin/api/reports` row the migration creates also matches `/admin/api/reports/export`: whoever may read the
 * report may export it, and no second row (or migration) exists to forget.
 *
 * The format, decided with Excel in mind:
 *  - UTF-8 **with a BOM**, because without one Excel reads Greek as Windows-1253 mojibake.
 *  - The delimiter is a comma, as RFC 4180 and `text/csv` have it, and money is written with a **point** and two
 *    decimals (`16.00`), so a field never contains the delimiter and nothing needs the decimal comma's quoting.
 *    The report is in 10-cent steps; two decimals is the shortest form that reads as money. Fields that do
 *    contain a comma, a quote or a line break (a waiter's name can) are quoted, with the quote doubled.
 *  - The time is `Y-m-d H:i` in Europe/Athens, the zone every figure in the report is computed in. It carries the
 *    date because a custom range, and a month, span days, and it is the calendar date: 01:30 after a Friday's
 *    service is Saturday's.
 *  - A waiter whose `users` row has been deleted is `#<id>`; an order nobody keyed is an empty cell. The payload
 *    keeps those apart as `''` and `null`, and in a spreadsheet two blank cells would be one thing.
 *  - A take-away order, which has no table, says `Take Out` as the legacy report does.
 *  - The header row is Greek, as every user-visible string is.
 */
final class ExportReport
{
    private const BOM = "\xEF\xBB\xBF";

    private const HEADER = ['Ώρα', 'Τραπέζι', 'Σερβιτόρος', 'Ενήλικες', 'Ανήλικοι', 'Είδη', 'Σύνολο'];

    private const TAKE_AWAY = 'Take Out';

    public function __construct(private ReportService $reports, private Connection $connection)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $query = ReportScope::resolve(ReportQuery::parse($request->getQueryParams(), new DateTimeImmutable()), $this->connection);
        if ($query['errors'] !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $query['errors']);
        }

        $body = $response->getBody();
        $body->write(self::BOM . self::line(self::HEADER));
        foreach ($this->reports->orderRows($query['period'], $query['menuId'], $query['waiterId']) as $row) {
            $body->write(self::line([
                $row['at']->format('Y-m-d H:i'),
                $row['table'] ?? self::TAKE_AWAY,
                self::waiter($row['waiter'], $row['waiterId']),
                (string) $row['adults'],
                (string) $row['minors'],
                (string) $row['items'],
                number_format($row['total'], 2, '.', ''),
            ]));
        }

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . self::filename($query['period']) . '"');
    }

    /** `''` is a waiter who was deleted, `null` is nobody: written `#<id>` and empty respectively. */
    private static function waiter(?string $name, ?int $id): string
    {
        return match (true) {
            $name === null => '',
            $name === '' => '#' . $id,
            default => $name,
        };
    }

    /**
     * `orders-2026-02-16_2026-02-17.csv`, or `orders-2026-02-16.csv` for a single day. The last day is the one the
     * window's end belongs to: a trading day opens at 05:00, so five hours before the end is always inside it
     * (a day's own end is 02:00 the next morning, which is not that morning's).
     */
    private static function filename(ReportPeriod $period): string
    {
        $first = $period->start->format('Y-m-d');
        $last = $period->end->modify('-5 hours')->format('Y-m-d');

        return 'orders-' . ($first === $last ? $first : $first . '_' . $last) . '.csv';
    }

    /** @param list<string> $fields */
    private static function line(array $fields): string
    {
        return implode(',', array_map(
            static fn(string $field): string => preg_match('/[",\r\n]/', $field) === 1
                ? '"' . str_replace('"', '""', $field) . '"'
                : $field,
            $fields
        )) . "\r\n";
    }
}
