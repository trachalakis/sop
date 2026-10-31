<?php

declare(strict_types=1);

/*
 * "Which roles can already reach this path?" — the matching rule `Middleware\Authorization::process()` applies,
 * as a pure function over `user_permissions` rows, for the migrations that have to answer that question before
 * they grant anything.
 *
 * It is a `require`d closure rather than a class under `src/` because a migration gets a bare PDO and no
 * autoloader (migrations/lib/migration_bootstrap.php), so it cannot reach the middleware or anything beside it.
 * That makes this the SECOND implementation of one rule, which is the one part of a permissions migration that
 * can drift in silence: tests/Unit/PermissionRolesRuleTest.php therefore runs this closure and the middleware
 * itself over the same tables and asserts they decide the same thing, case for case.
 *
 * The rule, in two parts:
 *
 *  - A stored path is used as an **unanchored** regular expression against the path being asked about, with `/`
 *    escaped. So the stored `/admin/report` matches `/admin/reports` as well, and the stored `admin/api/reports`
 *    — which has no leading slash, as half the live rows do not — matches `/admin/api/reports/export`. This is
 *    why a migration must ask rather than compare strings: a role may already reach a path that has no row.
 *  - A stored path that is not a valid expression matches nothing instead of raising. The column is free text,
 *    and the middleware's own call warns and returns false on such a row, so the two agree by both ignoring it.
 *
 * `allowed_roles` is read as the comma-separated string the database holds (Doctrine's simple_array), with blanks
 * dropped: NULL and '' both mean no roles. `webmaster` is **not** filtered out here — it bypasses every check and
 * the permission matrix refuses to store it, so a caller about to write roles subtracts it, while a caller asking
 * who can reach a path wants the truth.
 *
 * @return callable(string, iterable<array{path: string, allowed_roles: ?string}>): list<string>
 */

return static function (string $path, iterable $rows): array {
    $allowed = [];
    foreach ($rows as $row) {
        $expression = '/' . str_replace('/', '\/', (string) $row['path']) . '/';
        if (@preg_match($expression, $path) !== 1) {
            continue;
        }
        foreach (explode(',', (string) ($row['allowed_roles'] ?? '')) as $role) {
            $role = trim($role);
            if ($role !== '') {
                $allowed[] = $role;
            }
        }
    }

    return array_values(array_unique($allowed));
};
