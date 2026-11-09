<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Role;
use Domain\Entities\RotaShift;
use Domain\Entities\User;
use Domain\Repositories\RotaShiftsRepository;
use Tests\Support\DatabaseTestCase;

/**
 * The Rota's persistence layer against the live DDEV database (rolled back per test). The fixture dates are in 2030,
 * far from any real rota row, and the person and role are whatever the install already holds.
 */
final class RotaShiftsRepositoryTest extends DatabaseTestCase
{
    private RotaShiftsRepository $repo;

    protected function setUp(): void
    {
        parent::setUp();
        $this->repo = $this->container->get(RotaShiftsRepository::class);
    }

    private function athens(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, new DateTimeZone('Europe/Athens'));
    }

    private function anyRole(): Role
    {
        $role = $this->em->getRepository(Role::class)->findOneBy([], ['id' => 'asc']);
        $this->assertNotNull($role, 'the install has no role');

        return $role;
    }

    private function anyActiveUser(): User
    {
        $user = $this->em->getRepository(User::class)->findOneBy(['isActive' => true], ['id' => 'asc']);
        $this->assertNotNull($user, 'the install has no active user');

        return $user;
    }

    public function test_for_date_returns_only_that_dates_shifts_ordered_by_start_with_user_and_role(): void
    {
        $role = $this->anyRole();
        $user = $this->anyActiveUser();
        $date = $this->athens('2030-03-04');

        // Persisted latest-first so the ordering is the query's doing, not insertion order.
        $assigned = new RotaShift($date, $user, $role, $this->athens('2030-03-04 19:00'), $this->athens('2030-03-05 01:00'));
        $open = new RotaShift($date, null, $role, $this->athens('2030-03-04 12:00'), $this->athens('2030-03-04 17:00'));
        $elsewhere = new RotaShift($this->athens('2030-03-05'), null, $role, $this->athens('2030-03-05 12:00'), $this->athens('2030-03-05 17:00'));
        $this->repo->persist($assigned);
        $this->repo->persist($open);
        $this->repo->persist($elsewhere);
        $openId = $open->getId();
        $assignedId = $assigned->getId();
        $this->em->clear();

        $shifts = $this->repo->forDate($date);

        $this->assertCount(2, $shifts);
        $this->assertSame([$openId, $assignedId], array_map(fn (RotaShift $s) => $s->getId(), $shifts));
        $this->assertNull($shifts[0]->getUser());
        $this->assertSame($role->getId(), $shifts[0]->getRole()->getId());
        $this->assertSame($user->getId(), $shifts[1]->getUser()?->getId());
        $this->assertSame($role->getId(), $shifts[1]->getRole()->getId());
        $this->assertSame('2030-03-04', $shifts[1]->getDate()->format('Y-m-d'));
        $this->assertSame(360, $shifts[1]->getMinutes());
        $this->assertSame(
            $this->athens('2030-03-04 19:00')->getTimestamp(),
            $shifts[1]->getStartAt()->getTimestamp()
        );
    }

    public function test_has_shifts_on_reflects_whether_the_date_is_populated(): void
    {
        $this->repo->persist(new RotaShift(
            $this->athens('2030-03-04'),
            null,
            $this->anyRole(),
            $this->athens('2030-03-04 12:00'),
            $this->athens('2030-03-04 17:00')
        ));

        $this->assertTrue($this->repo->hasShiftsOn($this->athens('2030-03-04')));
        $this->assertFalse($this->repo->hasShiftsOn($this->athens('2030-03-06')));
    }

    public function test_delete_removes_the_row(): void
    {
        $date = $this->athens('2030-03-07');
        $shift = new RotaShift($date, null, $this->anyRole(), $this->athens('2030-03-07 12:00'), $this->athens('2030-03-07 17:00'));
        $this->repo->persist($shift);
        $this->assertTrue($this->repo->hasShiftsOn($date));

        $this->repo->delete($shift);

        $this->assertFalse($this->repo->hasShiftsOn($date));
    }
}
