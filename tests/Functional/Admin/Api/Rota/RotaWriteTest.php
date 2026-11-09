<?php

declare(strict_types=1);

namespace Tests\Functional\Admin\Api\Rota;

use Application\Actions\Admin\Api\Rota\CopyWeek;
use Application\Actions\Admin\Api\Rota\CreateShift;
use Application\Actions\Admin\Api\Rota\DeleteShift;
use Application\Actions\Admin\Api\Rota\RotaWriter;
use Application\Actions\Admin\Api\Rota\UpdateShift;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTimeImmutable;
use Domain\Entities\Role;
use Domain\Entities\RotaShift;
use Domain\Entities\User;
use Domain\Repositories\RotaShiftsRepository;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Tests\Support\DatabaseTestCase;

/**
 * The Rota writes (spec 2026-11-09-rota-design): create, edit, delete and copy-last-week, all through
 * {@see RotaWriter}. Seeded shifts sit on dates in 2031, far from any real rota row, so exact-set assertions are safe.
 *
 * Two invariants the READ serializer depends on are pinned here: no inverted or short shift is ever stored (it sums
 * `getMinutes()` unguarded), and every composed instant has seconds = 00 (so `doubledMinutes` stays exact).
 */
final class RotaWriteTest extends DatabaseTestCase
{
    private const NOW = '2026-11-09 12:00:00';
    private const DAY = '2031-05-06';        // a Tuesday
    private const LAST_WEEK = '2031-04-29';

    private function athens(string $local): DateTimeImmutable
    {
        return new DateTimeImmutable($local, HoursSupport::zone());
    }

    private function writer(): RotaWriter
    {
        return $this->container->make(RotaWriter::class, ['clock' => fn(): DateTimeImmutable => $this->athens(self::NOW)]);
    }

    private function role(string $name = 'waiter'): Role
    {
        $role = $this->em->getRepository(Role::class)->findOneBy(['name' => $name]);
        $this->assertNotNull($role, "the install has no $name role");

        return $role;
    }

    private function user(bool $active = true): User
    {
        $user = new User($active, 'rw-' . bin2hex(random_bytes(4)) . '@example.test', '1234', 'Rota Writer', 10.0, []);
        $user->setNotes(null);
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    private function seed(?User $user, string $day, string $start, string $end): RotaShift
    {
        $user = $user === null ? null : $this->em->getRepository(User::class)->find($user->getId());
        $role = $this->em->getRepository(Role::class)->find($this->role()->getId());
        $shift = new RotaShift($this->athens($day), $user, $role, $this->athens($start), $this->athens($end));
        $this->container->get(RotaShiftsRepository::class)->persist($shift);

        return $shift;
    }

    /** @return array{0: int, 1: array} */
    private function send(string $class, string $method, array $args, mixed $body): array
    {
        $this->em->clear();                      // a request starts with an empty unit of work
        $request = (new ServerRequestFactory())
            ->createServerRequest($method, '/admin/api/rota/shifts')
            ->withHeader('X-Requested-With', 'XMLHttpRequest');
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        $action = $this->container->make($class, ['writer' => $this->writer()]);
        $response = $action($request, new Response(), $args);

        return [$response->getStatusCode(), json_decode((string) $response->getBody(), true)];
    }

    private function body(array $over = []): array
    {
        return $over + [
            'date' => self::DAY,
            'userId' => null,
            'roleId' => $this->role()->getId(),
            'startAt' => self::DAY . 'T18:00:00',
            'endAt' => self::DAY . 'T23:00:00',
        ];
    }

    private function create(array $over = []): array
    {
        return $this->send(CreateShift::class, 'POST', [], $this->body($over));
    }

    /** @return array<string, mixed> the stored row, instants as Athens wall spellings */
    private function stored(int $id): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            "SELECT date::text AS date, user_id, role_id,
                    to_char(start_at AT TIME ZONE 'Europe/Athens', 'YYYY-MM-DD HH24:MI:SS') AS start_at,
                    to_char(end_at AT TIME ZONE 'Europe/Athens', 'YYYY-MM-DD HH24:MI:SS') AS end_at
             FROM rota_shifts WHERE id = ?",
            [$id]
        );
        $this->assertIsArray($row, "shift $id is stored");

        return $row;
    }

    private function rowsOn(string $day): int
    {
        return (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM rota_shifts WHERE date = ?', [$day]);
    }

    private function shiftIds(array $payload): array
    {
        return array_map(static fn(array $s): int => $s['id'], $payload['shifts']);
    }

    // ---------------------------------------------------------------- create

    public function test_create_a_normal_shift_appears_in_the_answered_payload(): void
    {
        $user = $this->user();
        [$status, $answer] = $this->create(['userId' => $user->getId()]);

        $this->assertSame(200, $status);
        $this->assertSame(self::DAY, $answer['date']['key']);
        $this->assertCount(1, $answer['shifts']);
        $id = $answer['shifts'][0]['id'];
        $this->assertSame(300, $answer['totals']['scheduledMinutes']);

        $row = $this->stored($id);
        $this->assertSame(self::DAY, $row['date']);
        $this->assertSame($user->getId(), (int) $row['user_id']);
        $this->assertSame(self::DAY . ' 18:00:00', $row['start_at']);
        $this->assertSame(self::DAY . ' 23:00:00', $row['end_at']);
    }

    public function test_create_without_a_user_is_an_open_shift(): void
    {
        [$status, $answer] = $this->create(['userId' => null]);

        $this->assertSame(200, $status);
        $this->assertSame(1, $answer['totals']['openCount']);
        $this->assertNull($this->stored($answer['shifts'][0]['id'])['user_id']);
    }

    public function test_create_a_cross_midnight_shift_stores_the_end_on_the_next_day_with_positive_minutes(): void
    {
        [$status, $answer] = $this->create(['startAt' => self::DAY . 'T18:30:00', 'endAt' => self::DAY . 'T01:00:00']);

        $this->assertSame(200, $status);
        $row = $this->stored($answer['shifts'][0]['id']);
        $this->assertSame(self::DAY . ' 18:30:00', $row['start_at']);
        $this->assertSame('2031-05-07 01:00:00', $row['end_at']);
        $this->assertSame(self::DAY, $row['date']);
        $this->assertSame(390, $answer['totals']['scheduledMinutes']);
    }

    public function test_an_end_equal_to_the_start_rolls_a_full_day_and_is_then_refused_as_too_long(): void
    {
        [$status, $answer] = $this->create(['startAt' => self::DAY . 'T18:00:00', 'endAt' => self::DAY . 'T18:00:00']);

        $this->assertSame(422, $status);
        $this->assertArrayHasKey('endAt', $answer['error']['fields']);
        $this->assertSame(0, $this->rowsOn(self::DAY));
    }

    public function test_an_inverted_span_never_persists_a_negative_shift(): void
    {
        // 20:00 -> 19:30 rolls to 23h30 next day: too long, refused. Nothing negative is ever stored.
        [$status] = $this->create(['startAt' => self::DAY . 'T20:00:00', 'endAt' => self::DAY . 'T19:30:00']);
        $this->assertSame(422, $status);
        $this->assertSame(0, $this->rowsOn(self::DAY));

        // 22:00 -> 03:00 rolls to a valid 5h shift.
        [$status, $answer] = $this->create(['startAt' => self::DAY . 'T22:00:00', 'endAt' => self::DAY . 'T03:00:00']);
        $this->assertSame(200, $status);
        $this->assertSame(300, $answer['totals']['scheduledMinutes']);
        $this->assertSame('2031-05-07 03:00:00', $this->stored($answer['shifts'][0]['id'])['end_at']);
    }

    public function test_seconds_are_snapped_to_zero(): void
    {
        [$status, $answer] = $this->create(['startAt' => self::DAY . 'T18:00:45', 'endAt' => self::DAY . 'T20:00:59']);

        $this->assertSame(200, $status);
        $row = $this->stored($answer['shifts'][0]['id']);
        $this->assertSame(self::DAY . ' 18:00:00', $row['start_at']);
        $this->assertSame(self::DAY . ' 20:00:00', $row['end_at']);
        $this->assertSame(120, $answer['totals']['scheduledMinutes']);
    }

    public function test_the_length_bounds_are_60_and_840_minutes_inclusive(): void
    {
        [$status] = $this->create(['startAt' => self::DAY . 'T18:00:00', 'endAt' => self::DAY . 'T18:30:00']);
        $this->assertSame(422, $status, '30 minutes');

        [$status, $answer] = $this->create(['startAt' => self::DAY . 'T18:00:00', 'endAt' => self::DAY . 'T18:59:00']);
        $this->assertSame(422, $status, '59 minutes');
        $this->assertArrayHasKey('endAt', $answer['error']['fields']);

        [$status] = $this->create(['startAt' => self::DAY . 'T10:00:00', 'endAt' => self::DAY . 'T01:00:00']);
        $this->assertSame(422, $status, '15 hours');

        [$status] = $this->create(['startAt' => self::DAY . 'T10:00:00', 'endAt' => self::DAY . 'T00:01:00']);
        $this->assertSame(422, $status, '14h01m');
        $this->assertSame(0, $this->rowsOn(self::DAY));

        [$status] = $this->create(['startAt' => self::DAY . 'T18:00:00', 'endAt' => self::DAY . 'T19:00:00']);
        $this->assertSame(200, $status, 'exactly 60 minutes');
        [$status] = $this->create(['startAt' => self::DAY . 'T10:00:00', 'endAt' => self::DAY . 'T00:00:00']);
        $this->assertSame(200, $status, 'exactly 14 hours');
        $this->assertSame(2, $this->rowsOn(self::DAY));
    }

    public function test_an_unknown_or_unschedulable_role_is_refused(): void
    {
        [$status, $answer] = $this->create(['roleId' => 2147483000]);
        $this->assertSame(422, $status);
        $this->assertSame('Άγνωστος ρόλος', $answer['error']['fields']['roleId']);

        $auth = $this->em->getRepository(Role::class)->findOneBy(['name' => 'webmaster']);
        if ($auth !== null) {
            [$status] = $this->create(['roleId' => $auth->getId()]);
            $this->assertSame(422, $status, 'an authorisation role is not schedulable');
        }

        [$status] = $this->create(['roleId' => 'abc']);
        $this->assertSame(422, $status);
        $this->assertSame(0, $this->rowsOn(self::DAY));
    }

    public function test_an_unknown_user_is_refused(): void
    {
        [$status, $answer] = $this->create(['userId' => 2147483000]);
        $this->assertSame(422, $status);
        $this->assertSame('Άγνωστος χρήστης', $answer['error']['fields']['userId']);
        $this->assertSame(0, $this->rowsOn(self::DAY));
    }

    public function test_a_bad_date_or_instant_is_refused(): void
    {
        foreach ([
            ['date' => '2031-02-30'],
            ['date' => 'tomorrow'],
            ['startAt' => 'soon'],
            ['endAt' => self::DAY . 'T18:00:00+02:00'],
            ['startAt' => null],
        ] as $over) {
            [$status, $answer] = $this->create($over);
            $this->assertSame(422, $status, json_encode($over));
            $this->assertSame('validation', $answer['error']['code']);
        }
        $this->assertSame(0, $this->rowsOn(self::DAY));
    }

    public function test_a_non_array_body_is_a_400(): void
    {
        [$status, $answer] = $this->send(CreateShift::class, 'POST', [], null);
        $this->assertSame(400, $status);
        $this->assertSame('bad_request', $answer['error']['code']);
    }

    public function test_the_start_must_belong_to_the_rota_day(): void
    {
        foreach (['2031-12-25T18:00:00' => '2031-12-25T23:00:00', '2031-05-05T18:00:00' => '2031-05-05T23:00:00', '2031-05-08T00:00:00' => '2031-05-08T05:00:00'] as $start => $end) {
            [$status, $answer] = $this->create(['startAt' => $start, 'endAt' => $end]);
            $this->assertSame(422, $status, $start);
            $this->assertSame('Η ώρα έναρξης δεν ανήκει σε αυτή τη μέρα', $answer['error']['fields']['startAt']);
        }
        $this->assertSame(0, $this->rowsOn(self::DAY));

        [$status] = $this->create(['startAt' => self::DAY . 'T18:00:00', 'endAt' => self::DAY . 'T23:00:00']);
        $this->assertSame(200, $status, 'a normal start');
        [$status, $answer] = $this->create(['startAt' => '2031-05-07T00:30:00', 'endAt' => '2031-05-07T04:30:00']);
        $this->assertSame(200, $status, 'a post-midnight start on date+1');
        $this->assertSame(2, $this->rowsOn(self::DAY));
        $this->assertCount(2, $answer['shifts']);
    }

    public function test_update_applies_the_same_start_bound(): void
    {
        $shift = $this->seed(null, self::DAY, self::DAY . ' 18:00:00', self::DAY . ' 23:00:00');

        [$status, $answer] = $this->send(UpdateShift::class, 'PUT', ['id' => (string) $shift->getId()], $this->body([
            'startAt' => '2031-12-25T18:00:00',
            'endAt' => '2031-12-25T23:00:00',
        ]));

        $this->assertSame(422, $status);
        $this->assertArrayHasKey('startAt', $answer['error']['fields']);
        $this->assertSame(self::DAY . ' 18:00:00', $this->stored($shift->getId())['start_at']);
    }

    // ---------------------------------------------------------------- update

    public function test_update_moves_a_shifts_role_user_and_time(): void
    {
        $shift = $this->seed(null, self::DAY, self::DAY . ' 18:00:00', self::DAY . ' 23:00:00');
        $user = $this->user();
        $kitchen = $this->em->getRepository(Role::class)->findOneBy(['name' => 'waiter']);
        $other = $this->em->getRepository(Role::class)->createQueryBuilder('r')
            ->andWhere('r.id <> :id')->andWhere('r.name NOT IN (:x)')
            ->setParameter('id', $kitchen->getId())->setParameter('x', ['webmaster', 'employee', 'terminal', 'shopping_lists_manager'])
            ->setMaxResults(1)->getQuery()->getOneOrNullResult();
        $roleId = $other?->getId() ?? $kitchen->getId();

        [$status, $answer] = $this->send(UpdateShift::class, 'PUT', ['id' => (string) $shift->getId()], $this->body([
            'userId' => $user->getId(),
            'roleId' => $roleId,
            'startAt' => self::DAY . 'T19:00:00',
            'endAt' => self::DAY . 'T22:30:00',
        ]));

        $this->assertSame(200, $status);
        $this->assertSame([$shift->getId()], $this->shiftIds($answer));
        $row = $this->stored($shift->getId());
        $this->assertSame($user->getId(), (int) $row['user_id']);
        $this->assertSame($roleId, (int) $row['role_id']);
        $this->assertSame(self::DAY . ' 19:00:00', $row['start_at']);
        $this->assertSame(self::DAY . ' 22:30:00', $row['end_at']);
        $this->assertSame(210, $answer['totals']['scheduledMinutes']);
    }

    public function test_update_can_unassign_a_person(): void
    {
        $shift = $this->seed($this->user(), self::DAY, self::DAY . ' 18:00:00', self::DAY . ' 23:00:00');

        [$status, $answer] = $this->send(UpdateShift::class, 'PUT', ['id' => (string) $shift->getId()], $this->body(['userId' => null]));

        $this->assertSame(200, $status);
        $this->assertNull($this->stored($shift->getId())['user_id']);
        $this->assertSame(1, $answer['totals']['openCount']);
    }

    public function test_an_inactive_assigned_person_stays_editable_on_update(): void
    {
        $gone = $this->user(false);
        $shift = $this->seed($gone, self::DAY, self::DAY . ' 18:00:00', self::DAY . ' 23:00:00');

        [$status] = $this->send(UpdateShift::class, 'PUT', ['id' => (string) $shift->getId()], $this->body([
            'userId' => $gone->getId(),
            'endAt' => self::DAY . 'T22:00:00',
        ]));

        $this->assertSame(200, $status);
        $this->assertSame(self::DAY . ' 22:00:00', $this->stored($shift->getId())['end_at']);
    }

    public function test_update_applies_the_same_length_rules_and_leaves_the_row_alone_on_refusal(): void
    {
        $shift = $this->seed(null, self::DAY, self::DAY . ' 18:00:00', self::DAY . ' 23:00:00');

        [$status] = $this->send(UpdateShift::class, 'PUT', ['id' => (string) $shift->getId()], $this->body(['endAt' => self::DAY . 'T18:20:00']));

        $this->assertSame(422, $status);
        $this->assertSame(self::DAY . ' 23:00:00', $this->stored($shift->getId())['end_at']);
    }

    public function test_update_cannot_move_a_shift_to_another_day(): void
    {
        $shift = $this->seed(null, self::DAY, self::DAY . ' 18:00:00', self::DAY . ' 23:00:00');

        [$status, $answer] = $this->send(UpdateShift::class, 'PUT', ['id' => (string) $shift->getId()], $this->body([
            'date' => '2031-05-07',
            'startAt' => '2031-05-07T18:00:00',
            'endAt' => '2031-05-07T23:00:00',
        ]));

        $this->assertSame(422, $status);
        $this->assertArrayHasKey('date', $answer['error']['fields']);
        $this->assertSame(self::DAY, $this->stored($shift->getId())['date']);
        $this->assertSame(self::DAY . ' 18:00:00', $this->stored($shift->getId())['start_at']);
    }

    public function test_update_of_an_unknown_id_is_a_404(): void
    {
        [$status, $answer] = $this->send(UpdateShift::class, 'PUT', ['id' => '2147483000'], $this->body());
        $this->assertSame(404, $status);
        $this->assertSame('not_found', $answer['error']['code']);

        [$status] = $this->send(UpdateShift::class, 'PUT', ['id' => '99999999999'], $this->body());
        $this->assertSame(404, $status, 'an id beyond int4 is a miss, not a database error');
    }

    // ---------------------------------------------------------------- delete

    public function test_delete_removes_the_shift_and_answers_its_dates_payload(): void
    {
        $keep = $this->seed(null, self::DAY, self::DAY . ' 12:00:00', self::DAY . ' 16:00:00');
        $drop = $this->seed(null, self::DAY, self::DAY . ' 18:00:00', self::DAY . ' 23:00:00');

        [$status, $answer] = $this->send(DeleteShift::class, 'DELETE', ['id' => (string) $drop->getId()], null);

        $this->assertSame(200, $status);
        $this->assertSame([$keep->getId()], $this->shiftIds($answer));
        $this->assertSame(1, $this->rowsOn(self::DAY));
    }

    public function test_delete_of_an_unknown_id_is_a_404(): void
    {
        [$status, $answer] = $this->send(DeleteShift::class, 'DELETE', ['id' => '2147483000'], null);
        $this->assertSame(404, $status);
        $this->assertSame('not_found', $answer['error']['code']);
    }

    // ------------------------------------------------------------- copy week

    public function test_copy_week_copies_last_weeks_shifts_re_dated_with_new_ids(): void
    {
        $user = $this->user();
        $a = $this->seed($user, self::LAST_WEEK, self::LAST_WEEK . ' 18:00:00', self::LAST_WEEK . ' 23:00:00');
        $b = $this->seed(null, self::LAST_WEEK, self::LAST_WEEK . ' 20:30:00', '2031-04-30 01:00:00');   // crosses midnight

        [$status, $answer] = $this->send(CopyWeek::class, 'POST', [], ['date' => self::DAY]);

        $this->assertSame(200, $status);
        $this->assertSame(self::DAY, $answer['date']['key']);
        $this->assertCount(2, $answer['shifts']);
        $this->assertSame(2, $this->rowsOn(self::LAST_WEEK), 'the source is untouched');
        $this->assertNotContains($a->getId(), $this->shiftIds($answer));
        $this->assertNotContains($b->getId(), $this->shiftIds($answer));

        $rows = array_map(fn(int $id): array => $this->stored($id), $this->shiftIds($answer));
        usort($rows, static fn(array $x, array $y): int => strcmp($x['start_at'], $y['start_at']));
        $this->assertSame([self::DAY . ' 18:00:00', self::DAY . ' 20:30:00'], array_column($rows, 'start_at'));
        $this->assertSame([self::DAY . ' 23:00:00', '2031-05-07 01:00:00'], array_column($rows, 'end_at'));
        $this->assertSame([self::DAY, self::DAY], array_column($rows, 'date'));
        $this->assertSame($user->getId(), (int) $rows[0]['user_id']);
        $this->assertNull($rows[1]['user_id']);
        $this->assertSame(300 + 270, $answer['totals']['scheduledMinutes']);
    }

    /** The 2031 DST changes: Athens springs forward on Sun 2031-03-30 and falls back on Sun 2031-10-26 (last Sundays). */
    public function test_a_copied_shift_keeps_its_exact_duration_across_a_daylight_saving_change(): void
    {
        // Fall back: source Sunday 2031-10-19, target Sunday 2031-10-26 (the 25 h night). 14 h and 18:30->01:00 shifts.
        $long = $this->seed(null, '2031-10-19', '2031-10-19 10:00:00', '2031-10-20 00:00:00');
        $cross = $this->seed(null, '2031-10-19', '2031-10-19 18:30:00', '2031-10-20 01:00:00');
        $this->assertSame(840, $long->getMinutes());

        [$status, $answer] = $this->send(CopyWeek::class, 'POST', [], ['date' => '2031-10-26']);

        $this->assertSame(200, $status);
        $this->assertCount(2, $answer['shifts']);
        $minutes = array_map(fn(int $id): int => $this->em->getRepository(RotaShift::class)->find($id)->getMinutes(), $this->shiftIds($answer));
        sort($minutes);
        $this->assertSame([390, 840], $minutes, 'the lengths are exactly the sources\'');
        foreach ($this->shiftIds($answer) as $id) {
            $row = $this->stored($id);
            $this->assertContains(substr($row['start_at'], 11), ['10:00:00', '18:30:00'], 'wall-clock start time of day kept');
            $this->assertSame('2031-10-26', substr($row['start_at'], 0, 10));
        }

        // Spring forward: source 2031-03-23, target 2031-03-30. A shift 22:00 -> 04:00 next day is 6 h on the source
        // side; its copy must stay 6 h exactly (re-dating both ends by wall clock would make it 5 h).
        $this->seed(null, '2031-03-23', '2031-03-23 22:00:00', '2031-03-24 04:00:00');
        [$status, $answer] = $this->send(CopyWeek::class, 'POST', [], ['date' => '2031-03-30']);
        $this->assertSame(200, $status);
        $copy = $this->em->getRepository(RotaShift::class)->find($answer['shifts'][0]['id']);
        $this->assertSame(360, $copy->getMinutes());
        $this->assertSame('2031-03-30 22:00:00', $this->stored($copy->getId())['start_at']);
    }

    public function test_copy_week_onto_a_non_empty_day_is_a_409_and_writes_nothing(): void
    {
        $this->seed(null, self::LAST_WEEK, self::LAST_WEEK . ' 18:00:00', self::LAST_WEEK . ' 23:00:00');
        $this->seed(null, self::DAY, self::DAY . ' 12:00:00', self::DAY . ' 16:00:00');

        [$status, $answer] = $this->send(CopyWeek::class, 'POST', [], ['date' => self::DAY]);

        $this->assertSame(409, $status);
        $this->assertSame('conflict', $answer['error']['code']);
        $this->assertArrayHasKey('date', $answer['error']['fields']);
        $this->assertSame(1, $this->rowsOn(self::DAY));
    }

    public function test_copy_week_with_an_empty_source_is_a_successful_no_op(): void
    {
        [$status, $answer] = $this->send(CopyWeek::class, 'POST', [], ['date' => self::DAY]);

        $this->assertSame(200, $status);
        $this->assertSame([], $answer['shifts']);
        $this->assertSame(self::DAY, $answer['date']['key']);
        $this->assertSame(0, $this->rowsOn(self::DAY));
    }

    public function test_copy_week_needs_a_real_date(): void
    {
        foreach ([[], ['date' => 'nope'], ['date' => '2031-13-01'], ['date' => null]] as $body) {
            [$status, $answer] = $this->send(CopyWeek::class, 'POST', [], $body);
            $this->assertSame(422, $status, json_encode($body));
            $this->assertArrayHasKey('date', $answer['error']['fields']);
        }
    }
}
