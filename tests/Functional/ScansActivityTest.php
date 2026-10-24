<?php

declare(strict_types=1);

namespace Tests\Functional;

use DateTimeImmutable;
use Domain\Repositories\ScansRepository;
use Tests\Support\DatabaseTestCase;

final class ScansActivityTest extends DatabaseTestCase
{
    private function email(): string
    {
        return 'activity-' . bin2hex(random_bytes(4)) . '@example.test';
    }

    public function test_activity_reports_the_latest_scan_and_whether_it_is_open(): void
    {
        $closedOnly = StaffEntitiesTest::makeUser($this->em, 'Closed Only', $this->email());
        StaffEntitiesTest::makeScan($this->em, $closedOnly, '2026-10-01 09:00:00', '2026-10-01 17:00:00');
        StaffEntitiesTest::makeScan($this->em, $closedOnly, '2026-10-03 10:00:00', '2026-10-03 18:00:00');

        $onShift = StaffEntitiesTest::makeUser($this->em, 'On Shift', $this->email());
        StaffEntitiesTest::makeScan($this->em, $onShift, '2026-10-02 09:00:00', '2026-10-02 17:00:00');
        StaffEntitiesTest::makeScan($this->em, $onShift, '2026-10-20 09:00:00', null);

        $never = StaffEntitiesTest::makeUser($this->em, 'Never Scanned', $this->email());

        $activity = $this->container->get(ScansRepository::class)->activityByUser();

        $this->assertArrayNotHasKey($never->getId(), $activity);

        $closed = $activity[$closedOnly->getId()];
        $this->assertInstanceOf(DateTimeImmutable::class, $closed['at']);
        $this->assertSame((new DateTimeImmutable('2026-10-03 10:00:00'))->getTimestamp(), $closed['at']->getTimestamp());
        $this->assertFalse($closed['onShift']);

        $open = $activity[$onShift->getId()];
        $this->assertSame((new DateTimeImmutable('2026-10-20 09:00:00'))->getTimestamp(), $open['at']->getTimestamp());
        $this->assertTrue($open['onShift']);
    }

    public function test_an_older_open_scan_does_not_make_a_person_on_shift(): void
    {
        // Stale data: an unclosed scan followed by a later closed one. The latest scan decides.
        $user = StaffEntitiesTest::makeUser($this->em, 'Stale Open', $this->email());
        StaffEntitiesTest::makeScan($this->em, $user, '2026-10-01 09:00:00', null);
        StaffEntitiesTest::makeScan($this->em, $user, '2026-10-05 09:00:00', '2026-10-05 17:00:00');

        $activity = $this->container->get(ScansRepository::class)->activityByUser();

        $this->assertFalse($activity[$user->getId()]['onShift']);
        $this->assertSame((new DateTimeImmutable('2026-10-05 09:00:00'))->getTimestamp(), $activity[$user->getId()]['at']->getTimestamp());
    }
}
