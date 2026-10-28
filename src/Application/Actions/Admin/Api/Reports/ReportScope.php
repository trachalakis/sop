<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reports;

use Doctrine\DBAL\Connection;

/**
 * The two questions of a reports query that only the database can answer, asked once for every action that takes
 * the query string (`ListReport`, `ExportReport`) so that they cannot answer differently.
 *
 * Two ids are checked, and they are treated differently on purpose. A `waiter` that nobody has ever been is a
 * 422, because the figures would be attributed to a person. A `menu` that no menu has is sanitised to `null`,
 * "all menus", because it only narrows the figures; applying it would answer an all-zero report that looks real
 * (hand-off ruling 24).
 *
 * At most one statement, however many of the two were given: two `EXISTS` columns in one SELECT. None when neither
 * was.
 */
final class ReportScope
{
    /**
     * @param array{period: \Application\Services\ReportPeriod, view: string, menuId: ?int, waiterId: ?int, errors: array<string, string>} $query
     *        a `ReportQuery::parse()` result
     * @return array{period: \Application\Services\ReportPeriod, view: string, menuId: ?int, waiterId: ?int, errors: array<string, string>}
     *         the same, with an unknown menu turned into `null` and an unknown waiter added to `errors`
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
