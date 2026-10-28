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
 *  - The delimiter is `;` and the decimal separator is `,` (`16,00`), and the two are one decision. This is not
 *    RFC 4180's comma and point, and it is deliberate: the BOM is there because the owner double-clicks the file
 *    in Excel and Greek without it is mojibake, and the same reasoning decides the delimiter. A Greek-locale
 *    Excel's list separator is `;`, so a comma file lands in a single column, which to the person opening it is
 *    the same broken export the BOM exists to prevent. The decimal separator follows **Excel's locale and not
 *    the delimiter**, which is why the pair must move together: `;` with a point decimal opens in columns but
 *    types the money as text in a Greek Excel, and the reverse pair lands in one column. There is no `sep=;`
 *    hint line, on purpose: it would make the file open in columns in any Excel locale, but the decimal
 *    separator still follows the locale, so it buys columns and loses numeric money -- half a fix that reads
 *    like a whole one. The report is in 10-cent steps; two decimals is the shortest form that reads as money.
 *    Fields that contain the delimiter, a quote or a line break (a waiter's name can) are quoted, with the quote
 *    doubled; a decimal comma needs no quoting, since the delimiter is not a comma.
 *  - The two free-text columns, the table and the waiter, are staff-entered, and a value beginning `=`, `+`, `-`
 *    or `@` is a formula to Excel, run for the owner opening their own export. Such a value is written with a
 *    leading `'`, which is **visible in the cell**: that is the accepted cost of the mitigation, and it is why
 *    the other five columns (numbers and a formatted date, none of which can start that way except a negative
 *    total, which is a number and must stay one) do not get it. It fires on nothing in today's data: 0 of 59
 *    table names and 0 of 57 user names begin with one of the four.
 *  - The time is `Y-m-d H:i` in Europe/Athens, the zone every figure in the report is computed in. It carries the
 *    date because a custom range, and a month, span days, and it is the calendar date: 01:30 after a Friday's
 *    service is Saturday's.
 *  - A waiter whose `users` row has been deleted is `#<id>`; an order nobody keyed is an empty cell. The payload
 *    keeps those apart as `''` and `null`, and in a spreadsheet two blank cells would be one thing.
 *  - A take-away order, which has no table, says `Take Out` as the legacy report does.
 *  - The header row is Greek, as every user-visible string is.
 *
 * Measured against the real data: a reportable-era export is 32,369 rows in 0.5 s at 5.6 MB, and its totals sum to
 * the overview's sales exactly (2,336,187.50).
 */
final class ExportReport
{
    private const BOM = "\xEF\xBB\xBF";

    private const HEADER = ['Ώρα', 'Τραπέζι', 'Σερβιτόρος', 'Ενήλικες', 'Ανήλικοι', 'Είδη', 'Σύνολο'];

    private const TAKE_AWAY = 'Take Out';

    /** The Greek-locale Excel list separator; see the format notes above for why it is not a comma. */
    private const DELIMITER = ';';

    /** The Greek-locale Excel decimal separator. It follows the locale, not the delimiter, so it moves with it. */
    private const DECIMAL = ',';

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
                self::text($row['table'] ?? self::TAKE_AWAY),
                self::text(self::waiter($row['waiter'], $row['waiterId'])),
                (string) $row['adults'],
                (string) $row['minors'],
                (string) $row['items'],
                number_format($row['total'], 2, self::DECIMAL, ''),
            ]));
        }

        return $response
            ->withHeader('Content-Type', 'text/csv; charset=utf-8')
            ->withHeader('Content-Disposition', 'attachment; filename="' . self::filename($query['period']) . '"');
    }

    /** A value Excel would run as a formula is written as text, with a visible leading quote. */
    private static function text(string $value): string
    {
        return $value !== '' && strpbrk($value[0], '=+-@') !== false ? "'" . $value : $value;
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
        return implode(self::DELIMITER, array_map(
            static fn(string $field): string => preg_match('/["' . self::DELIMITER . '\r\n]/', $field) === 1
                ? '"' . str_replace('"', '""', $field) . '"'
                : $field,
            $fields
        )) . "\r\n";
    }
}
