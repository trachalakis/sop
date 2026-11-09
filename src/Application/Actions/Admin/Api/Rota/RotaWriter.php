<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Rota;

use Application\Actions\UsersApp\Api\HoursRefusal;
use Application\Actions\UsersApp\Api\HoursSupport;
use Closure;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Role;
use Domain\Entities\RotaShift;
use Domain\Entities\User;
use Domain\Repositories\RolesRepository;
use Domain\Repositories\RotaShiftsRepository;
use Domain\Repositories\UsersRepository;
use Throwable;

/**
 * The ONE door for every write of the Rota (spec 2026-11-09-rota-design): create, edit, delete a planned shift and copy
 * last week onto a day. Each validates the whole body FIRST, mutates inside one transaction, flushes, and answers
 * {@see ListData::payload()} for the shift's rota date - the same builder the read endpoint uses. A refusal is a
 * {@see HoursRefusal} thrown before (or inside, rolling back) the transaction and answered by the action as the house
 * JSON error; it never reaches the database.
 *
 * Two invariants the READ side depends on are guaranteed HERE and nowhere else:
 *  1. NO INVERTED OR SHORT SHIFT EVER PERSISTS. An end at or before the start rolls +1 day, ONCE; only then is the
 *     length required to be {@see self::MIN_MINUTES} to {@see self::MAX_MINUTES}. So every stored shift has strictly
 *     positive minutes, and `RotaSerializer` may sum `getMinutes()` unguarded.
 *  2. EVERY COMPOSED INSTANT HAS SECONDS = 00. The body carries Athens WALL time (`YYYY-MM-DDTHH:MM[:SS]`, no offset -
 *     the Timesheets contract: a browser's zone never leaks into a planned time), and the seconds are dropped, so the
 *     serializer's minute-floored `doubledMinutes` stays exact.
 *
 * Rules: `roleId` must be a SCHEDULABLE role; `userId` null/absent is an open shift, else must exist (active state is
 * not checked - the picker offers active people on create, and an inactive person already assigned stays editable);
 * copy-week refuses a target day that already has shifts (409) and treats an empty source week as a no-op.
 */
final class RotaWriter
{
    public const MIN_MINUTES = 60;
    public const MAX_MINUTES = 840;

    /** First key of the two-int advisory lock copy-week takes (second key: the target date as YYYYMMDD). */
    public const LOCK_NAMESPACE = 20261109;

    private const INT4_MAX = 2147483647;
    private const MIN_YEAR = 2000;
    private const MAX_YEAR = 2100;

    /** @param Closure(): DateTimeImmutable|null $clock replaces the wall clock; tests only */
    public function __construct(
        private EntityManager $em,
        private RotaShiftsRepository $shifts,
        private RolesRepository $roles,
        private UsersRepository $users,
        private ListData $list,
        private ?Closure $clock = null,
    ) {
    }

    /** @param array<mixed> $body @return array<string, mixed> */
    public function create(array $body): array
    {
        [$date, $user, $role, $start, $end] = $this->parse($body);

        return $this->write(function () use ($date, $user, $role, $start, $end): string {
            $this->shifts->persist(new RotaShift($date, $user, $role, $start, $end));

            return $date->format('Y-m-d');
        });
    }

    /** @param array<mixed> $body @return array<string, mixed> */
    public function update(mixed $id, array $body): array
    {
        $shift = $this->find($id);
        [$date, $user, $role, $start, $end] = $this->parse($body, $shift);

        return $this->write(function () use ($shift, $date, $user, $role, $start, $end): string {
            $shift->setUser($user);
            $shift->setRole($role);
            $shift->setStartAt($start);
            $shift->setEndAt($end);
            $shift->setDate($date);

            return $date->format('Y-m-d');
        });
    }

    /** @return array<string, mixed> */
    public function delete(mixed $id): array
    {
        $shift = $this->find($id);
        $day = $shift->getDate()->format('Y-m-d');

        return $this->write(function () use ($shift, $day): string {
            $this->shifts->delete($shift);

            return $day;
        });
    }

    /** @param array<mixed> $body @return array<string, mixed> */
    public function copyWeek(array $body): array
    {
        $target = self::day($body['date'] ?? null);
        if ($target === null) {
            throw new HoursRefusal(422, 'validation', 'Μη έγκυρη ημερομηνία', ['date' => 'Απαιτείται ημερομηνία ΕΕΕΕ-ΜΜ-ΗΗ']);
        }
        $key = $target->format('Y-m-d');
        $source = $target->modify('-7 days');

        return $this->write(function () use ($target, $key, $source): string {
            // The unique-ish guard "the day is empty" is a read-then-write: serialise two copies of the same day.
            $this->em->getConnection()->executeStatement(
                'SELECT pg_advisory_xact_lock(?, ?)',
                [self::LOCK_NAMESPACE, (int) $target->format('Ymd')]
            );
            if ($this->shifts->hasShiftsOn($target)) {
                throw new HoursRefusal(409, 'conflict', 'Η ημέρα έχει ήδη βάρδιες', ['date' => $key]);
            }
            foreach ($this->shifts->forDate($source) as $shift) {
                $copy = self::redated($shift, $target);
                if ($copy === null) {
                    continue;               // defensive: never persist a shift outside the length bounds
                }
                $this->em->persist($copy);
            }

            return $key;
        });
    }

    /**
     * The shift re-dated onto `$target`: its START keeps the same Athens wall-clock time of day (and the same day offset
     * from its rota date, so a 00:30-next-day start stays after midnight), and its END is the new start plus the source's
     * EXACT length. So a daylight-saving change between the two weeks can neither move the time of day nor change the
     * duration (an elapsed-time +7 days would, by +-60 minutes). Null when the length is outside the bounds.
     */
    private static function redated(RotaShift $source, DateTimeImmutable $target): ?RotaShift
    {
        $start = HoursSupport::athens($source->getStartAt());
        $seconds = $source->getEndAt()->getTimestamp() - $source->getStartAt()->getTimestamp();
        $minutes = intdiv($seconds, 60);
        if ($minutes < self::MIN_MINUTES || $minutes > self::MAX_MINUTES) {
            return null;
        }
        $offset = max(0, intdiv(strtotime($start->format('Y-m-d') . ' UTC') - strtotime($source->getDate()->format('Y-m-d') . ' UTC'), 86400));
        $newStart = $target->modify('+' . $offset . ' days')->setTime((int) $start->format('G'), (int) $start->format('i'), 0);
        $newEnd = $newStart->setTimestamp($newStart->getTimestamp() + $seconds);

        return new RotaShift($target, $source->getUser(), $source->getRole(), $newStart, $newEnd);
    }

    /**
     * Runs one write: `$work` returns the rota date (Y-m-d) to answer; the payload is built after the flush, inside
     * the same transaction.
     *
     * @param Closure(): string $work
     * @return array<string, mixed>
     */
    private function write(Closure $work): array
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            $day = $work();
            $this->em->flush();
            $answer = $this->list->payload($day, HoursSupport::athens($this->clock === null ? HoursSupport::now() : ($this->clock)()));
            $connection->commit();

            return $answer;
        } catch (Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    /** A missing, malformed or out-of-int4-range id is a miss, never a database error. */
    private function find(mixed $raw): RotaShift
    {
        $id = self::idOf($raw);
        $shift = $id === null ? null : $this->shifts->find($id);
        if ($shift === null) {
            throw new HoursRefusal(404, 'not_found', 'Η βάρδια δεν βρέθηκε');
        }

        return $shift;
    }

    /**
     * Validates the whole body and composes the entities' inputs. Every bad field is reported, not just the first.
     *
     * `$existing` is the shift under edit: the editor works within the day it is viewing, so its `date` may not change.
     *
     * @param array<mixed> $body
     * @return array{0: DateTimeImmutable, 1: ?User, 2: Role, 3: DateTimeImmutable, 4: DateTimeImmutable}
     */
    private function parse(array $body, ?RotaShift $existing = null): array
    {
        $fields = [];

        $date = self::day($body['date'] ?? null);
        if ($date === null) {
            $fields['date'] = 'Απαιτείται ημερομηνία ΕΕΕΕ-ΜΜ-ΗΗ';
        } elseif ($existing !== null && $existing->getDate()->format('Y-m-d') !== $date->format('Y-m-d')) {
            // Moving a shift to another day is a drag action, not an edit: answering the NEW day's payload would leave
            // the client, still on the old day, looking at a shift that silently vanished.
            $fields['date'] = 'Η βάρδια δεν μπορεί να αλλάξει ημέρα από τη φόρμα επεξεργασίας';
        }

        $role = null;
        $roleId = self::idOf($body['roleId'] ?? null);
        if ($roleId !== null) {
            foreach ($this->roles->schedulable() as $candidate) {
                if ($candidate->getId() === $roleId) {
                    $role = $candidate;
                    break;
                }
            }
        }
        if ($role === null) {
            $fields['roleId'] = 'Άγνωστος ρόλος';
        }

        $user = null;
        $rawUser = $body['userId'] ?? null;
        if ($rawUser !== null && $rawUser !== '') {
            $userId = self::idOf($rawUser);
            $user = $userId === null ? null : $this->users->find($userId);
            if ($user === null) {
                $fields['userId'] = 'Άγνωστος χρήστης';
            }
        }

        $start = self::instant($body['startAt'] ?? null);
        $end = self::instant($body['endAt'] ?? null);
        if ($start === null) {
            $fields['startAt'] = 'Απαιτείται ώρα έναρξης ΕΕΕΕ-ΜΜ-ΗΗΤΩΩ:ΛΛ';
        }
        if ($end === null) {
            $fields['endAt'] = 'Απαιτείται ώρα λήξης ΕΕΕΕ-ΜΜ-ΗΗΤΩΩ:ΛΛ';
        }
        // The start must belong to the rota day: its own midnight up to the end of the NEXT day (a 00:30 start after
        // midnight is minute 1470 of the day and stays valid). Anything else would blow that day's grid window out.
        if ($start !== null && $date !== null && ($start < $date || $start >= $date->modify('+2 days'))) {
            $fields['startAt'] = 'Η ώρα έναρξης δεν ανήκει σε αυτή τη μέρα';
        }
        if ($start !== null && $end !== null) {
            if ($end->getTimestamp() <= $start->getTimestamp()) {
                $end = $end->modify('+1 day');          // crossed midnight: rolled ONCE, never twice
            }
            $minutes = intdiv($end->getTimestamp() - $start->getTimestamp(), 60);
            if ($minutes < self::MIN_MINUTES) {
                $fields['endAt'] = 'Μια βάρδια πρέπει να διαρκεί τουλάχιστον 1 ώρα';
            } elseif ($minutes > self::MAX_MINUTES) {
                $fields['endAt'] = 'Μια βάρδια δεν μπορεί να διαρκεί πάνω από 14 ώρες';
            }
        }

        if ($fields !== []) {
            throw new HoursRefusal(422, 'validation', reset($fields), $fields);
        }

        return [$date, $user, $role, $start, $end];
    }

    /** The rota day as an Athens midnight, from a real `YYYY-MM-DD`, else null. */
    private static function day(mixed $raw): ?DateTimeImmutable
    {
        if (!is_string($raw) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})\z/', $raw, $m) !== 1) {
            return null;
        }
        [$year, $month, $day] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        if ($year < self::MIN_YEAR || $year > self::MAX_YEAR || !checkdate($month, $day, $year)) {
            return null;
        }

        return new DateTimeImmutable($raw . ' 00:00:00', HoursSupport::zone());
    }

    /**
     * An Athens WALL-time instant from `YYYY-MM-DDTHH:MM` or `...:SS`, with the seconds DROPPED (invariant 2). An
     * offset, a fraction or any other spelling is refused: the contract is wall time, so no browser zone can leak in.
     */
    private static function instant(mixed $raw): ?DateTimeImmutable
    {
        if (!is_string($raw) || preg_match('/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2}))?\z/', $raw, $m) !== 1) {
            return null;
        }
        [$year, $month, $day, $hour, $minute] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4], (int) $m[5]];
        $second = (int) ($m[6] ?? 0);
        if (
            $year < self::MIN_YEAR || $year > self::MAX_YEAR || !checkdate($month, $day, $year)
            || $hour > 23 || $minute > 59 || $second > 59
        ) {
            return null;
        }

        return new DateTimeImmutable(sprintf('%04d-%02d-%02d %02d:%02d:00', $year, $month, $day, $hour, $minute), HoursSupport::zone());
    }

    /** A positive id that fits an int4 column, from an int or a digit string, else null. */
    private static function idOf(mixed $raw): ?int
    {
        if (is_int($raw)) {
            $raw = (string) $raw;
        }
        if (!is_string($raw) || preg_match('/\A[1-9]\d{0,9}\z/', $raw) !== 1 || (int) $raw > self::INT4_MAX) {
            return null;
        }

        return (int) $raw;
    }
}
