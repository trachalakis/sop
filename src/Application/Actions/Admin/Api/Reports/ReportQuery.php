<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Reports;

use Application\Http\RouteId;
use Application\Services\ReportPeriod;
use DateTimeImmutable;
use InvalidArgumentException;

/**
 * What a reports query string means. Pure: it never touches the database and never reads the clock (the caller
 * passes "now"), so the whole of it is testable with literals.
 *
 * Two kinds of key, which spec 1.4 keeps apart:
 *
 *  - `period`, `view` and `menu` are **sanitised**. A stale bookmark can carry a period that was renamed, a view
 *    that never existed or a menu that was deleted, and the page should open on something rather than refuse it
 *    (the Languages page settled the same question the same way).
 *  - `from`, `to` and `waiter` are **validated**: a present, non-empty value that is not usable is an error naming
 *    that key, never a silent fallback. A key present with no value (`waiter=`) is what a form sends for "not
 *    chosen" and counts as absent.
 *
 * `from`/`to` are checked whenever they are present, whatever the period: a garbage date is a caller's bug even
 * where `ReportPeriod` would ignore it. They are *required* only for `custom`.
 *
 * Whether `waiter` is somebody, and whether `menu` is a menu, are the action's questions (they need the database:
 * an unknown waiter is refused, an unknown menu becomes null); whether either can be an id at all is this one's.
 * Every id goes through `RouteId`, so an `int4` overflow is an error here and not a SQLSTATE 22003.
 */
final class ReportQuery
{
    public const VIEWS = ['overview', 'waiters'];

    public const FROM_INVALID = 'Η ημερομηνία έναρξης πρέπει να είναι της μορφής ΕΕΕΕ-ΜΜ-ΗΗ';
    public const TO_INVALID = 'Η ημερομηνία λήξης πρέπει να είναι της μορφής ΕΕΕΕ-ΜΜ-ΗΗ';
    public const FROM_REQUIRED = 'Δώστε ημερομηνία έναρξης';
    public const TO_REQUIRED = 'Δώστε ημερομηνία λήξης';
    public const RANGE_REVERSED = 'Η λήξη δεν μπορεί να είναι πριν από την έναρξη';
    public const WAITER_INVALID = 'Μη έγκυρος σερβιτόρος';
    public const WAITER_UNKNOWN = 'Δεν υπάρχει σερβιτόρος με αυτό το αναγνωριστικό';

    /**
     * @param array<string, mixed> $query the raw query parameters
     * @return array{period: ReportPeriod, view: string, menuId: ?int, waiterId: ?int, errors: array<string, string>}
     *         `period` is always a period (today's when the query is refused), so a caller never holds a null;
     *         it must not be used when `errors` is not empty.
     */
    public static function parse(array $query, DateTimeImmutable $now): array
    {
        $errors = [];

        $periodName = ReportPeriod::sanitise(is_string($query['period'] ?? null) ? $query['period'] : null);
        $view = is_string($query['view'] ?? null) && in_array($query['view'], self::VIEWS, true)
            ? $query['view']
            : 'overview';
        $menuId = RouteId::from($query['menu'] ?? null);

        $from = self::date($query, 'from', self::FROM_INVALID, $errors);
        $to = self::date($query, 'to', self::TO_INVALID, $errors);

        $waiterId = null;
        if (self::present($query, 'waiter')) {
            $waiterId = RouteId::from($query['waiter']);
            if ($waiterId === null) {
                $errors['waiter'] = self::WAITER_INVALID;
            }
        }

        if ($periodName === 'custom') {
            if ($from === null && !isset($errors['from'])) {
                $errors['from'] = self::FROM_REQUIRED;
            }
            if ($to === null && !isset($errors['to'])) {
                $errors['to'] = self::TO_REQUIRED;
            }
            if ($from !== null && $to !== null && $from > $to) {
                $errors['to'] = self::RANGE_REVERSED;
            }
        }

        // Errors are reported in the order the keys appear on the page, whatever order they were found in.
        $order = array_flip(['from', 'to', 'waiter']);
        uksort($errors, static fn(string $a, string $b): int => $order[$a] <=> $order[$b]);

        $period = self::period($periodName, $from, $to, $now, $errors);

        return [
            'period' => $period,
            'view' => $view,
            'menuId' => $menuId,
            'waiterId' => $waiterId,
            'errors' => $errors,
        ];
    }

    /** True when the key is there with something in it: `waiter=` is "nobody chosen". */
    private static function present(array $query, string $key): bool
    {
        return array_key_exists($key, $query) && $query[$key] !== '' && $query[$key] !== null;
    }

    /**
     * A present date as the string it was given, or null when absent or refused (the refusal is added to $errors).
     * Strictly `Y-m-d` and a real day: `2026-02-30` is not February.
     */
    private static function date(array $query, string $key, string $message, array &$errors): ?string
    {
        if (!self::present($query, $key)) {
            return null;
        }
        $value = $query[$key];
        if (!is_string($value) || preg_match('/^(\d{4})-(\d{2})-(\d{2})\z/', $value, $m) !== 1
            || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            $errors[$key] = $message;

            return null;
        }

        return $value;
    }

    /** @param array<string, string> $errors */
    private static function period(string $name, ?string $from, ?string $to, DateTimeImmutable $now, array &$errors): ReportPeriod
    {
        // A refused query still gets a period, so the return type holds; it is never published.
        if ($errors !== []) {
            return ReportPeriod::for('today', null, null, $now);
        }
        try {
            return ReportPeriod::for($name, $from, $to, $now);
        } catch (InvalidArgumentException) {
            // Backstop: the checks above mirror ReportPeriod's own, so this is unreachable today. If they ever
            // drift the range is refused rather than quietly answered for today, which is the silent fallback
            // the spec forbids.
            $errors['from'] = self::FROM_INVALID;

            return ReportPeriod::for('today', null, null, $now);
        }
    }
}
