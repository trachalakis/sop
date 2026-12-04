<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reports;

use Application\Services\ReportPeriod;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;

/**
 * The two questions of a reports query that only the database can answer, asked once for every action that takes
 * the query string (`ListReport` and the Reports page action) so that they cannot answer differently.
 *
 * Two ids are checked, and they are treated differently on purpose. A `waiter` that nobody has ever been is a
 * 422, because the figures would be attributed to a person. A `menu` that no menu has is sanitised to `null`,
 * "all menus", because it only narrows the figures; applying it would answer an all-zero report that looks real
 * (hand-off ruling 24).
 *
 * At most one statement, however many of the two were given: two `EXISTS` columns in one SELECT. None when neither
 * was.
 *
 * It is also the one place a request becomes a question: {@see self::ask()} builds "now" in Athens, parses the
 * query string and resolves it, so a caller cannot forget the zone (it was forgotten once, and commit 6e61137
 * existed to fix it) or the resolution. Nothing else calls `ReportQuery::parse()`.
 *
 * And it is where a `waiter` that means nothing is dropped. The key is **validated** on every view (a typo is a
 * 422 whatever the view), but only the per-waiter view *uses* it: the overview reports everybody, so on any other
 * view `waiterId` comes back null. The CSV export has no view of its own and takes the same question as the page
 * beside it, so a hand-typed `?view=overview&waiter=39` cannot make it export one person's orders under an
 * overview that reports everybody's. That is spec 1.3's agreement requirement kept in the layer all three
 * callers share, and not by the front end happening never to send the pair.
 */
final class ReportScope
{
    /** "Now" in the zone every reporting figure is computed in; nothing in the application sets PHP's default. */
    public static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone(ReportPeriod::TIMEZONE));
    }

    /**
     * A request's query string as a resolved question: parsed against `$now`, then vouched for by the database.
     * `$now` is the caller's only when it asks twice and must ask both times of the same instant.
     *
     * @param array<string, mixed> $params the raw query parameters
     * @return array{period: ReportPeriod, view: string, menuId: ?int, waiterId: ?int, errors: array<string, string>}
     */
    public static function ask(array $params, Connection $connection, ?DateTimeImmutable $now = null): array
    {
        return self::resolve(ReportQuery::parse($params, $now ?? self::now()), $connection);
    }

    /**
     * @param array{period: \Application\Services\ReportPeriod, view: string, menuId: ?int, waiterId: ?int, errors: array<string, string>} $query
     *        a `ReportQuery::parse()` result
     * @return array{period: \Application\Services\ReportPeriod, view: string, menuId: ?int, waiterId: ?int, errors: array<string, string>}
     *         the same, with an unknown menu turned into `null`, an unknown waiter added to `errors`, and any
     *         waiter dropped on a view that has none
     */
    public static function resolve(array $query, Connection $connection): array
    {
        // Known only to the database, and asked in one statement for whichever of the two was given. A well-formed
        // waiter id that nobody has ever used is a stale link or a typo, and the service would answer it with a
        // screenful of zeroes that reads like a waiter who sold nothing: refused. A well-formed menu id that no
        // menu has would answer the same zeroes under a filter nothing on screen can explain: it is "all menus".
        $known = self::known($connection, $query['waiterId'], $query['menuId']);
        if ($query['waiterId'] !== null && !isset($query['errors']['waiter']) && !$known['waiter']) {
            $query['errors']['waiter'] = ReportQuery::WAITER_UNKNOWN;
        }
        if ($query['menuId'] !== null && !$known['menu']) {
            $query['menuId'] = null;
        }
        // Checked above whatever the view, used only where there is a waiter to select (see the class note).
        if ($query['view'] !== 'waiters') {
            $query['waiterId'] = null;
        }

        return $query;
    }

    /**
     * Whether each id that was given is somebody's / some menu's; an id not given is not asked about and answers
     * true, so the caller needs no second branch.
     *
     * A waiter is somebody when they are a `users` row or an order that points at one that is gone:
     * `orders.user_id` has no foreign key and 14,812 orders point at a missing row, so a deleted waiter is still a
     * waiter -- listed, selectable, and published with an empty name -- and an existence check on `users` alone
     * would refuse exactly them.
     *
     * @return array{waiter: bool, menu: bool}
     */
    private static function known(Connection $connection, ?int $waiterId, ?int $menuId): array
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

        $row = $connection->fetchAssociative('SELECT ' . implode(', ', $columns), $params);

        return [
            'waiter' => $waiterId === null || (bool) $row['waiter'],
            'menu' => $menuId === null || (bool) $row['menu'],
        ];
    }
}
