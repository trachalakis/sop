<?php

declare(strict_types=1);

namespace Application\Actions\ShoppingListsApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeImmutable;
use DateTimeInterface;

/**
 * What the Shopping Lists app's two actions share: which day's list is "the" list right now.
 *
 * The rule (spec 2026-11-04 §Builder-check 4, formalising the legacy `getTargetDate()`): before 12:00 in Athens the
 * list being written is TODAY's, from 12:00 it is TOMORROW's - the afternoon is when tomorrow's order is placed.
 * It is derived here, on the server, from an Athens clock and nowhere else: the page and the save both call
 * {@see self::activeDate()}, so a client whose idea of the date has gone stale is told so (409) instead of
 * writing into yesterday's list. Nothing sets PHP's default zone (CLAUDE.md), so every instant goes through
 * {@see HoursSupport::athens()}.
 */
final class ShoppingListSupport
{
    /** The Athens hour from which the active list is tomorrow's. Spelled nowhere else. */
    public const ROLLOVER_HOUR = 12;

    /** First key of the two-int advisory lock a save takes; the second key is 0. Nothing else locks on it. */
    public const LOCK_NAMESPACE = 20261104;

    /** A typed quantity above this is a typo (spec §5), refused by the save with a 422. */
    public const MAX_QUANTITY = 9999.0;

    public static function now(): DateTimeImmutable
    {
        return HoursSupport::now();
    }

    /** The active list's date as an Athens midnight. */
    public static function activeDate(DateTimeInterface $now): DateTimeImmutable
    {
        $athens = HoursSupport::athens($now);
        $day = (int) $athens->format('G') < self::ROLLOVER_HOUR ? $athens : $athens->modify('+1 day');

        return new DateTimeImmutable($day->format('Y-m-d') . ' 00:00:00', HoursSupport::zone());
    }

    /** 'today' when the active list is today's (Athens), else 'tomorrow'. */
    public static function relative(DateTimeInterface $now): string
    {
        $today = HoursSupport::athens($now)->format('Y-m-d');

        return self::activeDate($now)->format('Y-m-d') === $today ? 'today' : 'tomorrow';
    }
}
