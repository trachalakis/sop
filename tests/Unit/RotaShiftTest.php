<?php

declare(strict_types=1);

namespace Tests\Unit;

use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Role;
use Domain\Entities\RotaShift;
use Domain\Entities\User;
use PHPUnit\Framework\TestCase;

/**
 * The planned-shift row of the back-office Rota: a rota date, an optional person, a role and two instants. Length is
 * always derived from the instants (never stored), so a cross-midnight shift needs no special case.
 */
final class RotaShiftTest extends TestCase
{
    private function athens(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, new DateTimeZone('Europe/Athens'));
    }

    private function role(): Role
    {
        return new Role('waiter', 'Waiter');
    }

    public function test_minutes_of_a_same_day_shift(): void
    {
        $shift = new RotaShift(
            $this->athens('2026-11-09'),
            null,
            $this->role(),
            $this->athens('2026-11-09 18:30'),
            $this->athens('2026-11-09 23:00')
        );

        $this->assertSame(270, $shift->getMinutes());
    }

    public function test_minutes_of_a_cross_midnight_shift(): void
    {
        $shift = new RotaShift(
            $this->athens('2026-11-09'),
            null,
            $this->role(),
            $this->athens('2026-11-09 18:30'),
            $this->athens('2026-11-10 01:00')
        );

        $this->assertSame(390, $shift->getMinutes());
    }

    public function test_constructor_stores_and_getters_return_what_was_injected(): void
    {
        $role = $this->role();
        $user = (new \ReflectionClass(User::class))->newInstanceWithoutConstructor();
        $date = $this->athens('2026-11-09');
        $start = $this->athens('2026-11-09 18:30');
        $end = $this->athens('2026-11-09 23:00');

        $shift = new RotaShift($date, $user, $role, $start, $end);

        $this->assertSame($date, $shift->getDate());
        $this->assertSame($user, $shift->getUser());
        $this->assertSame($role, $shift->getRole());
        $this->assertSame($start, $shift->getStartAt());
        $this->assertSame($end, $shift->getEndAt());
    }

    public function test_an_open_shift_has_no_user_and_setters_replace_fields(): void
    {
        $shift = new RotaShift(
            $this->athens('2026-11-09'),
            null,
            $this->role(),
            $this->athens('2026-11-09 18:00'),
            $this->athens('2026-11-09 22:00')
        );
        $this->assertNull($shift->getUser());

        $other = new Role('bar', 'Bar');
        $shift->setRole($other);
        $shift->setStartAt($this->athens('2026-11-09 19:00'));
        $shift->setEndAt($this->athens('2026-11-09 22:30'));
        $shift->setUser(null);

        $this->assertSame($other, $shift->getRole());
        $this->assertSame(210, $shift->getMinutes());
        $this->assertNull($shift->getUser());
    }
}
