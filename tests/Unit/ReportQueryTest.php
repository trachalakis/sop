<?php

declare(strict_types=1);

namespace Tests\Unit;

use Application\Actions\Admin\Api\Reports\ReportQuery;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * What the reports query string means. Pure: the parser never touches the database, so every case here is a
 * literal in and a literal out, against a fixed Tuesday afternoon.
 */
final class ReportQueryTest extends TestCase
{
    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-02-17 14:30:00', new DateTimeZone('Europe/Athens'));
    }

    private function parse(array $query): array
    {
        return ReportQuery::parse($query, $this->now());
    }

    public function test_an_empty_query_is_the_overview_of_today(): void
    {
        $parsed = $this->parse([]);

        $this->assertSame('today', $parsed['period']->period);
        $this->assertSame('overview', $parsed['view']);
        $this->assertNull($parsed['menuId']);
        $this->assertNull($parsed['waiterId']);
        $this->assertSame([], $parsed['errors']);
    }

    /** A stale bookmark can carry any of these three; a page should sanitise them rather than refuse. */
    public function test_period_view_and_menu_are_sanitised_not_refused(): void
    {
        foreach (['rubbish', '', 'TODAY', ['week']] as $period) {
            $parsed = $this->parse(['period' => $period, 'view' => 'rubbish', 'menu' => 'rubbish']);
            $this->assertSame('today', $parsed['period']->period, var_export($period, true));
            $this->assertSame('overview', $parsed['view']);
            $this->assertNull($parsed['menuId']);
            $this->assertSame([], $parsed['errors']);
        }
        // A menu id that cannot be an int4 is "no menu", not a 500 waiting at the SQL.
        foreach (['3000000000', '0', '-4', '1.5', ['7']] as $menu) {
            $this->assertNull($this->parse(['menu' => $menu])['menuId'], var_export($menu, true));
            $this->assertSame([], $this->parse(['menu' => $menu])['errors']);
        }
    }

    public function test_the_valid_values_are_kept(): void
    {
        $parsed = $this->parse(['period' => 'week', 'view' => 'waiters', 'menu' => '12', 'waiter' => '34']);

        $this->assertSame('week', $parsed['period']->period);
        $this->assertSame('waiters', $parsed['view']);
        $this->assertSame(12, $parsed['menuId']);
        $this->assertSame(34, $parsed['waiterId']);
        $this->assertSame([], $parsed['errors']);
    }

    public function test_a_custom_range_is_built_from_from_and_to(): void
    {
        $parsed = $this->parse(['period' => 'custom', 'from' => '2026-02-10', 'to' => '2026-02-12']);

        $this->assertSame('custom', $parsed['period']->period);
        $this->assertSame('2026-02-10 05:00', $parsed['period']->start->format('Y-m-d H:i'));
        $this->assertSame('2026-02-13 02:00', $parsed['period']->end->format('Y-m-d H:i'));
        $this->assertSame([], $parsed['errors']);
    }

    /**
     * @return array<string, array{array, string}> the query and the one field that must be named
     */
    public static function badDates(): array
    {
        return [
            'from is not a date' => [['period' => 'custom', 'from' => 'yesterday', 'to' => '2026-02-12'], 'from'],
            'to is not a date' => [['period' => 'custom', 'from' => '2026-02-10', 'to' => 'soon'], 'to'],
            'from is not a real day' => [['period' => 'custom', 'from' => '2026-02-30', 'to' => '2026-03-02'], 'from'],
            'to is not a real day' => [['period' => 'custom', 'from' => '2026-02-10', 'to' => '2026-13-01'], 'to'],
            'from is missing on a custom range' => [['period' => 'custom', 'to' => '2026-02-12'], 'from'],
            'to is missing on a custom range' => [['period' => 'custom', 'from' => '2026-02-10'], 'to'],
            'the range ends before it starts' => [['period' => 'custom', 'from' => '2026-02-12', 'to' => '2026-02-10'], 'to'],
            'from is an array' => [['period' => 'custom', 'from' => ['2026-02-10'], 'to' => '2026-02-12'], 'from'],
            'a garbage from is refused even when the period would ignore it' => [['period' => 'today', 'from' => 'x'], 'from'],
            'a garbage to is refused even when the period would ignore it' => [['period' => 'week', 'to' => '2026-2-1'], 'to'],
        ];
    }

    #[DataProvider('badDates')]
    public function test_a_bad_date_names_its_own_field_and_only_that_one(array $query, string $field): void
    {
        $errors = $this->parse($query)['errors'];

        $this->assertSame([$field], array_keys($errors));
        $this->assertNotSame('', $errors[$field]);
    }

    /** Said by the parser's own checks, not by the catch-all behind them: a missing date reads as missing. */
    public function test_a_missing_date_is_reported_as_missing_and_not_as_malformed(): void
    {
        $missingFrom = $this->parse(['period' => 'custom', 'to' => '2026-02-12'])['errors'];
        $missingTo = $this->parse(['period' => 'custom', 'from' => '2026-02-10'])['errors'];

        $this->assertSame(ReportQuery::FROM_REQUIRED, $missingFrom['from']);
        $this->assertSame(ReportQuery::TO_REQUIRED, $missingTo['to']);
        $this->assertSame(ReportQuery::FROM_INVALID, $this->parse(['period' => 'custom', 'from' => 'x', 'to' => '2026-02-12'])['errors']['from']);
        $this->assertSame(ReportQuery::TO_INVALID, $this->parse(['period' => 'custom', 'from' => '2026-02-10', 'to' => 'x'])['errors']['to']);
        $this->assertSame(ReportQuery::RANGE_REVERSED, $this->parse(['period' => 'custom', 'from' => '2026-02-12', 'to' => '2026-02-10'])['errors']['to']);
    }

    public function test_a_period_is_always_built_even_when_the_query_is_refused(): void
    {
        $parsed = $this->parse(['period' => 'custom', 'from' => 'x', 'to' => 'y']);

        $this->assertSame(['from', 'to'], array_keys($parsed['errors']));
        $this->assertSame('today', $parsed['period']->period);
    }

    public function test_dates_that_the_period_ignores_are_fine_when_they_are_dates(): void
    {
        $parsed = $this->parse(['period' => 'month', 'from' => '2026-01-01', 'to' => '2026-01-31']);

        $this->assertSame([], $parsed['errors']);
        $this->assertSame('month', $parsed['period']->period);
        // And an empty one, which is what a form that carries the key and no value sends.
        $this->assertSame([], $this->parse(['period' => 'today', 'from' => '', 'to' => ''])['errors']);
    }

    /** @return array<string, array{mixed}> */
    public static function badWaiters(): array
    {
        return [
            'words' => ['nobody'], 'zero' => ['0'], 'negative' => ['-3'], 'decimal' => ['2.5'],
            'int4 overflow' => ['3000000000'], 'past PHP_INT_MAX' => ['99999999999999999999'], 'an array' => [['4']],
        ];
    }

    #[DataProvider('badWaiters')]
    public function test_a_waiter_that_is_not_a_usable_id_is_refused_by_name(mixed $waiter): void
    {
        $parsed = $this->parse(['waiter' => $waiter]);

        $this->assertSame(['waiter'], array_keys($parsed['errors']));
        $this->assertNull($parsed['waiterId']);
    }

    public function test_an_empty_waiter_is_no_waiter(): void
    {
        $parsed = $this->parse(['waiter' => '']);

        $this->assertSame([], $parsed['errors']);
        $this->assertNull($parsed['waiterId']);
    }

    public function test_several_bad_keys_are_all_reported_at_once(): void
    {
        $errors = $this->parse(['period' => 'custom', 'from' => 'x', 'to' => '2026-02-10', 'waiter' => 'x'])['errors'];

        $this->assertSame(['from', 'waiter'], array_keys($errors));
    }

    /**
     * `waiter` is validated before the custom range is, so it is *found* first; the page lists it last. Errors are
     * reported in page order whatever order they were found in.
     */
    public function test_errors_are_reported_in_page_order_not_in_the_order_they_were_found(): void
    {
        $this->assertSame(
            ['from', 'to', 'waiter'],
            array_keys($this->parse(['period' => 'custom', 'waiter' => 'abc'])['errors'])
        );
        $this->assertSame(
            ['to', 'waiter'],
            array_keys($this->parse(['period' => 'custom', 'from' => '2026-02-10', 'to' => '2026-02-01', 'waiter' => 'abc'])['errors'])
        );
    }
}
