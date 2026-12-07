<?php

declare(strict_types=1);

namespace Application\Services\Forecast;

use Application\Services\ReportPeriod;
use Application\Services\ReportSql;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * The Forecast page's reads (spec `2026-12-07-forecast-page-design`, "Backend"): raw SQL aggregates over the order
 * and reservation history, never a hydrated order.
 *
 * Every day key is an Athens trading day (05:00 rule, as {@see ReportPeriod::tradingDayOf()}); every order read drops
 * cancelled orders (`cancelled_at IS NULL`, the Reports rule) and money is {@see ReportSql}'s. History is floored at
 * {@see ReportPeriod::FORMAT_CHANGED_AT}: nothing earlier is ever returned.
 *
 * The series reads (`dailySeries`, `bookings`) cover a window; the figure reads (`dayFigures`, `itemFigures`) take a
 * short explicit list of days -- the selected day's base days and the day itself -- since they are the expensive ones.
 */
final class ForecastReads
{
    private const DAY_PATTERN = '/\A\d{4}-\d{2}-\d{2}\z/';

    public function __construct(private Connection $connection)
    {
    }

    /** The trading day of a `timestamptz` expression, in SQL. */
    private static function tradingDay(string $column): string
    {
        return "(({$column} AT TIME ZONE '" . ReportPeriod::TIMEZONE . "') - interval '5 hours')::date";
    }

    /**
     * Orders and covers per trading day in [from, to] (inclusive, 'Y-m-d'). Days without orders are absent.
     *
     * `orders` counts every non-cancelled order. `covers` is Σ adults + minors over the **table** orders that are not
     * drinks-only -- `Order::isDrinksOnly()` is "no entry whose menu item is not a drink", so an order with no entries
     * brings no covers either, as the entity says.
     *
     * @return array<string, array{covers:int, orders:int}>
     */
    public function dailySeries(string $from, string $to): array
    {
        [$start, $end] = self::window($from, $to);
        if ($start === null) {
            return [];
        }
        $day = self::tradingDay('o.created_at');
        $sql = "SELECT {$day} AS day,
                    count(*) AS orders,
                    COALESCE(sum(COALESCE(o.adults, 0) + COALESCE(o.minors, 0)) FILTER (
                        WHERE o.table_id IS NOT NULL AND EXISTS (
                            SELECT 1 FROM order_entries fe JOIN menu_items fm ON fm.id = fe.menu_item_id
                            WHERE fe.order_id = o.id AND fm.is_drink = false
                        )
                    ), 0) AS covers
                FROM orders o
                WHERE o.cancelled_at IS NULL
                  AND o.created_at >= CAST(:start AS timestamptz) AND o.created_at < CAST(:end AS timestamptz)
                GROUP BY 1
                ORDER BY 1";

        $out = [];
        foreach ($this->connection->fetchAllAssociative($sql, ['start' => $start, 'end' => $end]) as $row) {
            $out[(string) $row['day']] = ['covers' => (int) $row['covers'], 'orders' => (int) $row['orders']];
        }

        return $out;
    }

    /**
     * The reservations of each trading day in [from, to] (by the booking's `date_time`), not cancelled or no-show,
     * each with its covers (adults + minors) and its offset: the seconds from that trading day's 05:00 Athens start
     * to the booking's `created_at` (negative when it was made before the day began).
     *
     * @return array<string, list<array{covers:int, offset:int}>>
     */
    public function bookings(string $from, string $to): array
    {
        [$start, $end] = self::window($from, $to);
        if ($start === null) {
            return [];
        }
        $day = self::tradingDay('r.date_time');
        $zone = ReportPeriod::TIMEZONE;
        $sql = "SELECT day, covers,
                    floor(extract(epoch FROM created_at - ((day + time '05:00') AT TIME ZONE '{$zone}')))::bigint AS \"offset\"
                FROM (
                    SELECT {$day} AS day, r.adults + r.minors AS covers, r.created_at
                    FROM reservations r
                    WHERE lower(r.status) NOT IN ('cancelled', 'no_show')
                      AND r.date_time >= CAST(:start AS timestamptz) AND r.date_time < CAST(:end AS timestamptz)
                ) b
                ORDER BY day, created_at";

        $out = [];
        foreach ($this->connection->fetchAllAssociative($sql, ['start' => $start, 'end' => $end]) as $row) {
            $out[(string) $row['day']][] = ['covers' => (int) $row['covers'], 'offset' => (int) $row['offset']];
        }

        return $out;
    }

    /**
     * Sales and take-away sales (`table_id IS NULL`) of each listed day: Σ `ReportSql::orderTotal()` over the
     * day's non-cancelled orders, as Reports' Sales. A listed day with no orders is absent.
     *
     * @param list<string> $days 'Y-m-d'
     * @return array<string, array{sales:float, takeAway:float}>
     */
    public function dayFigures(array $days): array
    {
        $params = $this->dayParams($days);
        if ($params === null) {
            return [];
        }
        $total = ReportSql::orderTotal('o');
        $day = self::tradingDay('o.created_at');
        $sql = "SELECT day, COALESCE(sum(total), 0::double precision) AS sales,
                    COALESCE(sum(total) FILTER (WHERE takeaway), 0::double precision) AS take_away
                FROM (
                    SELECT {$day} AS day, o.table_id IS NULL AS takeaway, {$total} AS total
                    FROM orders o
                    WHERE o.cancelled_at IS NULL
                      AND o.created_at >= CAST(:start AS timestamptz) AND o.created_at < CAST(:end AS timestamptz)
                      AND {$day} = ANY(CAST(:days AS date[]))
                ) t
                GROUP BY day";

        $out = [];
        foreach ($this->connection->fetchAllAssociative($sql, $params) as $row) {
            $out[(string) $row['day']] = ['sales' => (float) $row['sales'], 'takeAway' => (float) $row['take_away']];
        }

        return $out;
    }

    /**
     * Per listed day and menu item: Σ quantity, Σ quantity × weight (grams; entries without a weight add 0) and the
     * line money (Σ `ReportSql::lineTotal()`), over the day's non-cancelled orders.
     *
     * @param list<string> $days 'Y-m-d'
     * @return array<string, array<int, array{quantity:int, grams:int, money:float}>>
     */
    public function itemFigures(array $days): array
    {
        $params = $this->dayParams($days);
        if ($params === null) {
            return [];
        }
        $line = ReportSql::lineTotal('e');
        $day = self::tradingDay('o.created_at');
        $sql = "SELECT {$day} AS day, e.menu_item_id AS item,
                    COALESCE(sum(e.quantity), 0) AS quantity,
                    COALESCE(sum(e.quantity * COALESCE(e.weight, 0)), 0) AS grams,
                    COALESCE(sum({$line}), 0::double precision) AS money
                FROM order_entries e
                JOIN orders o ON o.id = e.order_id
                WHERE o.cancelled_at IS NULL
                  AND o.created_at >= CAST(:start AS timestamptz) AND o.created_at < CAST(:end AS timestamptz)
                  AND {$day} = ANY(CAST(:days AS date[]))
                GROUP BY 1, 2";

        $out = [];
        foreach ($this->connection->fetchAllAssociative($sql, $params) as $row) {
            $out[(string) $row['day']][(int) $row['item']] = [
                'quantity' => (int) $row['quantity'],
                'grams' => (int) $row['grams'],
                'money' => (float) $row['money'],
            ];
        }

        return $out;
    }

    /**
     * Every **active** menu item with its current section and menu, named in the default language (the row flagged
     * default, else the first active by position -- `Domain\Services\DefaultLanguage`'s order -- falling back to the
     * next language that has a name). Ordered by menu, section position, section id, item position, item id.
     *
     * @return list<array{id:int, name:string, sectionId:int, sectionName:string, menuId:int, sectionPosition:int}>
     */
    public function catalogue(): array
    {
        $itemName = self::translatedName('menu_item_translations', 'menu_item_id', 'm.id');
        $sectionName = self::translatedName('menu_section_translations', 'menu_section_id', 's.id');
        $sql = "SELECT m.id, s.id AS section_id, s.menu_id, COALESCE(s.position, 0) AS section_position,
                    {$itemName} AS name, {$sectionName} AS section_name
                FROM menu_items m
                JOIN menu_sections s ON s.id = m.menu_section_id
                WHERE m.is_active = true
                ORDER BY s.menu_id, COALESCE(s.position, 0), s.id, COALESCE(m.position, 0), m.id";

        return array_map(static fn(array $row): array => [
            'id' => (int) $row['id'],
            'name' => (string) $row['name'],
            'sectionId' => (int) $row['section_id'],
            'sectionName' => (string) $row['section_name'],
            'menuId' => (int) $row['menu_id'],
            'sectionPosition' => (int) $row['section_position'],
        ], $this->connection->fetchAllAssociative($sql));
    }

    /** The default-language name of a row; the three arguments are this class's own literals. */
    private static function translatedName(string $table, string $foreignKey, string $id): string
    {
        return "(
                SELECT nt.name FROM {$table} nt
                JOIN languages nl ON nl.id = nt.language_id
                WHERE nt.{$foreignKey} = {$id}
                ORDER BY nl.is_default DESC, nl.is_active DESC, nl.position ASC, nl.id ASC
                LIMIT 1
            )";
    }

    /**
     * The instants bounding trading days [from, to]: from's 05:00 to the day after to's 05:00, with `from` floored
     * at the format change. [null, null] when the floored window is empty.
     *
     * @return array{0:?string, 1:?string}
     */
    private static function window(string $from, string $to): array
    {
        $from = max($from, ReportPeriod::FORMAT_CHANGED_AT);
        if ($from > $to) {
            return [null, null];
        }
        $zone = new DateTimeZone(ReportPeriod::TIMEZONE);
        $start = new DateTimeImmutable($from . ' 05:00:00', $zone);
        $end = (new DateTimeImmutable($to . ' 05:00:00', $zone))->modify('+1 day');

        return [$start->format('Y-m-d H:i:sP'), $end->format('Y-m-d H:i:sP')];
    }

    /** @param list<string> $days @return null|array{start:string, end:string, days:string} */
    private function dayParams(array $days): ?array
    {
        $days = array_values(array_unique(array_filter(
            $days,
            static fn($d): bool => is_string($d) && preg_match(self::DAY_PATTERN, $d) === 1
                && $d >= ReportPeriod::FORMAT_CHANGED_AT,
        )));
        if ($days === []) {
            return null;
        }
        sort($days);
        [$start, $end] = self::window($days[0], $days[count($days) - 1]);

        return ['start' => $start, 'end' => $end, 'days' => '{' . implode(',', $days) . '}'];
    }
}
