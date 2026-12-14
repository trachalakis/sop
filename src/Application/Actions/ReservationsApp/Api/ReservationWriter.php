<?php

declare(strict_types=1);

namespace Application\Actions\ReservationsApp\Api;

use Application\Actions\UsersApp\Api\HoursSupport;
use Application\Http\JsonResponse;
use Application\Services\ReportPeriod;
use Closure;
use DateTime;
use DateTimeImmutable;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Reservation;
use Domain\Entities\Table;
use Domain\Enums\ReservationStatus;
use Domain\Repositories\ReservationsRepository;
use Domain\Repositories\TablesRepository;
use Psr\Http\Message\ResponseInterface as Response;
use Throwable;

/**
 * The ONE door for every write of the Reservations app (spec 2026-11-05, Builder-check resolutions): create, edit,
 * set status, assign tables, set duration -- and of the back office's edit form ({@see self::editAll()}). Each validates the whole body FIRST and mutates only when it is clean (so a
 * refusal leaves the unit of work untouched), persists and flushes inside one transaction, and answers
 * {@see ListData::payload()} for the TRADING DAY the written booking belongs to -- the same builder the read endpoint
 * uses -- plus `result` and `reservationId`. That answer carries the `overlap` flags, so a save that creates a clash
 * still saves and just reports `overlap: true` on both rows: overlap is a warning, never a block.
 *
 * Rules that live here and nowhere else:
 *  - a booking is created `pending` with {@see self::DEFAULT_DURATION} minutes; only `name` is required; a blank
 *    telephone is stored as `''` (the column is NOT NULL); text is trimmed, never case-folded; a past date is fine;
 *  - there is no delete: cancelling is `status = cancelled`;
 *  - a table is booked by NAME and must be an ACTIVE table (a name that is not is a 422, never silently dropped);
 *  - the duration clamp ({@see self::clampDuration()}) is the authority; the client's drag is only a hint.
 */
final class ReservationWriter
{
    public const DEFAULT_DURATION = 120;
    public const MIN_DURATION = 30;
    public const DURATION_STEP = 15;

    /**
     * When service ends, as wall-clock `H:i` on the calendar day AFTER the trading day's 05:00 opening. The read
     * payload's `window.end` is the trading day's END (05:00), which is a different line; the resize cap is this one.
     */
    public const SERVICE_ENDS_AT = '02:00';

    private const MAX_NAME = 128;       // reservations.name varchar(128)
    private const MAX_TELEPHONE = 32;   // reservations.telephone_number varchar(32)
    private const MAX_REQUESTS = 255;   // reservations.customer_requests varchar(255)
    private const MAX_PARTY = 500;

    /** @param Closure(): DateTimeImmutable|null $clock replaces the wall clock; tests only */
    public function __construct(
        private EntityManager $em,
        private ReservationsRepository $reservations,
        private TablesRepository $tables,
        private ListData $list,
        private ?Closure $clock = null,
    ) {
    }

    /**
     * Runs one write: `$work` returns `[result, reservation]`; the answer is built from the day that booking is on
     * AFTER the work (an edit can move it to another day), inside the same transaction and after the flush -- the
     * overlap flag reads the booking's id, which a new row only has once it is persisted.
     *
     * @param Closure(): array{0: string, 1: Reservation} $work
     * @return array<string, mixed>
     */
    private function write(Closure $work): array
    {
        $connection = $this->em->getConnection();
        $connection->beginTransaction();
        try {
            [$result, $reservation] = $work();
            $this->em->flush();
            $now = $this->now();
            $day = ReportPeriod::tradingDayOf(HoursSupport::athens($reservation->getDateTime()))->format('Y-m-d');
            $answer = $this->list->payload($day, $now) + ['result' => $result, 'reservationId' => $reservation->getId()];
            $connection->commit();

            return $answer;
        } catch (Throwable $e) {
            if ($connection->isTransactionActive()) {
                $connection->rollBack();
            }

            throw $e;
        }
    }

    private function now(): DateTimeImmutable
    {
        return HoursSupport::athens($this->clock === null ? HoursSupport::now() : ($this->clock)());
    }

    /** @param array<mixed> $body */
    public function create(array $body): array
    {
        $fields = $this->parseFields($body, true);
        $tables = array_key_exists('tables', $body) ? $this->activeTableNames($body['tables']) : [];

        return $this->write(function () use ($fields, $tables): array {
            $reservation = new Reservation();
            $reservation->setCreatedAt(new DateTime('now', HoursSupport::zone()));
            $reservation->setEmailAddress(null);
            $reservation->setIsTableLocked(false);
            $reservation->setStatusEnum(ReservationStatus::pending);
            $reservation->setDurationMinutes(self::DEFAULT_DURATION);
            $reservation->setTables($tables);
            $reservation->setComments('');   // apply() overrides it when the body carries one; the column is read unguarded
            $this->apply($reservation, $fields);
            $this->reservations->persist($reservation);   // persist + flush: the answer needs the id

            return ['created', $reservation];
        });
    }

    /** @param array<mixed> $body */
    public function edit(int $id, array $body): array
    {
        $reservation = $this->find($id);
        $fields = $this->parseFields($body, false);

        return $this->write(function () use ($reservation, $fields): array {
            $this->apply($reservation, $fields);

            return ['updated', $reservation];
        });
    }

    /**
     * The back office's edit form: the booking's own fields AND its status, tables and duration in ONE write, each
     * under the rule its own method applies. Only the keys the body carries are read; everything is validated before
     * anything changes. Order matters: the date first (the duration cap is measured from the new start), then the
     * status (a closing status frees the tables, whatever the body's `tables` says).
     *
     * @param array<mixed> $body
     */
    public function editAll(int $id, array $body): array
    {
        $reservation = $this->find($id);
        $fields = $this->parseFields($body, false);

        $status = null;
        if (array_key_exists('status', $body)) {
            $status = is_string($body['status']) ? ReservationStatus::tryFrom($body['status']) : null;
            if ($status === null) {
                throw new ReservationRefusal(422, 'validation', 'Μη έγκυρη κατάσταση', ['status' => 'Μία από: pending, arrived, cancelled, no_show']);
            }
        }
        $duration = null;
        if (array_key_exists('durationMinutes', $body)) {
            $duration = self::wholeNumber($body['durationMinutes']);
            if ($duration === null) {
                throw new ReservationRefusal(422, 'validation', 'Μη έγκυρη διάρκεια', ['durationMinutes' => 'Απαιτείται ακέραιος αριθμός λεπτών']);
            }
        }
        $tables = array_key_exists('tables', $body) ? $this->activeTableNames($body['tables']) : null;

        return $this->write(function () use ($reservation, $fields, $status, $duration, $tables): array {
            $this->apply($reservation, $fields);
            if ($duration !== null) {
                $reservation->setDurationMinutes(self::clampDuration($duration, HoursSupport::athens($reservation->getDateTime())));
            }
            if ($tables !== null) {
                $reservation->setTables($tables);
            }
            if ($status !== null) {
                $reservation->setStatusEnum($status);
            }
            if (!$reservation->getStatusEnum()->occupies()) {
                $reservation->setTables([]);
            }

            return ['updated', $reservation];
        });
    }

    /** @param array<mixed> $body */
    public function setStatus(int $id, array $body): array
    {
        $reservation = $this->find($id);
        $raw = $body['status'] ?? null;
        $status = is_string($raw) ? ReservationStatus::tryFrom($raw) : null;
        if ($status === null) {
            throw new ReservationRefusal(422, 'validation', 'Μη έγκυρη κατάσταση', ['status' => 'Μία από: pending, arrived, cancelled, no_show']);
        }

        return $this->write(function () use ($reservation, $status): array {
            $reservation->setStatusEnum($status);
            // A cancelled or no-show booking frees its table(s): it leaves the timeline grid and the slot reopens.
            // `occupies()` is true only for pending/arrived, so this clears exactly the two closing statuses.
            if (!$status->occupies()) {
                $reservation->setTables([]);
            }

            return ['status', $reservation];
        });
    }

    /** @param array<mixed> $body */
    public function assignTables(int $id, array $body): array
    {
        $reservation = $this->find($id);
        if (!array_key_exists('tables', $body)) {
            throw new ReservationRefusal(422, 'validation', 'Μη έγκυρα τραπέζια', ['tables' => 'Απαιτείται λίστα τραπεζιών']);
        }
        $names = $this->activeTableNames($body['tables']);

        return $this->write(function () use ($reservation, $names): array {
            $reservation->setTables($names);

            return ['tables', $reservation];
        });
    }

    /** @param array<mixed> $body */
    public function setDuration(int $id, array $body): array
    {
        $reservation = $this->find($id);
        $raw = $body['durationMinutes'] ?? null;
        if (is_string($raw) && preg_match('/^-?\d{1,9}$/D', $raw) === 1) {
            $raw = (int) $raw;
        }
        if (!is_int($raw)) {
            throw new ReservationRefusal(422, 'validation', 'Μη έγκυρη διάρκεια', ['durationMinutes' => 'Απαιτείται ακέραιος αριθμός λεπτών']);
        }

        return $this->write(function () use ($reservation, $raw): array {
            $reservation->setDurationMinutes(self::clampDuration($raw, HoursSupport::athens($reservation->getDateTime())));

            return ['duration', $reservation];
        });
    }

    /**
     * The duration a booking may actually have, the server's word on a resize.
     *
     *  1. SNAP to the nearest 15 minutes, a half-step rounding UP (the integer line is at 8: 37 -> 30, 38 -> 45).
     *  2. CAP so the booking ends by {@see self::SERVICE_ENDS_AT} of its own trading day, measured from its own
     *     start: a 01:00 booking may run 60 minutes, a 19:00 one 420. The cap is itself a whole number of steps.
     *  3. FLOOR at {@see self::MIN_DURATION}. The floor is applied LAST, so it beats the cap: a booking that starts
     *     at or after 01:30 (or after service ended, say 03:00, which is still inside the trading day) still gets
     *     30 minutes and runs past 02:00 -- a booking is never shorter than 30 minutes.
     */
    public static function clampDuration(int $requested, DateTimeImmutable $start): int
    {
        $snapped = intdiv(max(0, $requested) + intdiv(self::DURATION_STEP, 2), self::DURATION_STEP) * self::DURATION_STEP;

        $start = HoursSupport::athens($start);   // the wall clock the 02:00 is read on is Athens', whatever zone the caller holds
        $day = ReportPeriod::tradingDayOf($start);
        [$hour, $minute] = array_map('intval', explode(':', self::SERVICE_ENDS_AT));
        $serviceEnd = $day->modify('+1 day')->setTime($hour, $minute);
        $room = intdiv($serviceEnd->getTimestamp() - $start->getTimestamp(), 60);
        $cap = intdiv($room, self::DURATION_STEP) * self::DURATION_STEP;   // negative past the end: the floor takes over

        return max(self::MIN_DURATION, min($snapped, $cap));
    }

    private function find(int $id): Reservation
    {
        $reservation = $this->reservations->find($id);
        if ($reservation === null) {
            throw new ReservationRefusal(404, 'not_found', 'Η κράτηση δεν βρέθηκε');
        }

        return $reservation;
    }

    /**
     * The editable fields of a body, validated. On create every required key must be present; on edit only the keys
     * the body carries are read and changed (a `PUT` of one field must not blank the others).
     *
     * @param array<mixed> $body
     * @return array<string, mixed> the validated, normalised values of the keys to write
     */
    private function parseFields(array $body, bool $creating): array
    {
        $errors = [];
        $out = [];

        if ($creating || array_key_exists('name', $body)) {
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            if ($name === '') {
                $errors['name'] = 'Το όνομα είναι υποχρεωτικό';
            } elseif (mb_strlen($name) > self::MAX_NAME) {
                $errors['name'] = 'Το όνομα είναι πολύ μεγάλο';
            } else {
                $out['name'] = $name;
            }
        }

        if (array_key_exists('telephone', $body)) {
            $phone = $body['telephone'];
            if ($phone === null) {
                $out['telephone'] = '';
            } elseif (!is_string($phone) && !is_int($phone)) {
                $errors['telephone'] = 'Μη έγκυρο τηλέφωνο';
            } elseif (mb_strlen(trim((string) $phone)) > self::MAX_TELEPHONE) {
                $errors['telephone'] = 'Το τηλέφωνο είναι πολύ μεγάλο';
            } else {
                $out['telephone'] = trim((string) $phone);
            }
        } elseif ($creating) {
            $out['telephone'] = '';
        }

        foreach (['adults' => $creating, 'minors' => false] as $key => $required) {
            if (!array_key_exists($key, $body)) {
                if ($required) {
                    $errors[$key] = 'Απαιτείται ακέραιος αριθμός';
                } elseif ($creating) {
                    $out[$key] = 0;
                }
                continue;
            }
            $count = self::wholeNumber($body[$key]);
            if ($count === null || $count < 0 || $count > self::MAX_PARTY) {
                $errors[$key] = 'Απαιτείται ακέραιος αριθμός από 0 έως ' . self::MAX_PARTY;
            } else {
                $out[$key] = $count;
            }
        }

        if ($creating || array_key_exists('dateTime', $body)) {
            $when = self::parseDateTime($body['dateTime'] ?? null);
            if ($when === null) {
                $errors['dateTime'] = 'Μη έγκυρη ημερομηνία ή ώρα';
            } else {
                $out['dateTime'] = $when;
            }
        }

        foreach (['customerRequests' => self::MAX_REQUESTS, 'comments' => null] as $key => $max) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            $text = $body[$key];
            if ($text !== null && !is_string($text)) {
                $errors[$key] = 'Μη έγκυρο κείμενο';
            } elseif ($max !== null && $text !== null && mb_strlen(trim($text)) > $max) {
                $errors[$key] = 'Το κείμενο είναι πολύ μεγάλο';
            } else {
                $out[$key] = $text === null ? '' : trim($text);
            }
        }

        if ($errors === [] && $creating && ($out['adults'] + $out['minors']) < 1) {
            $errors['adults'] = 'Η κράτηση χρειάζεται τουλάχιστον ένα άτομο';
        }

        if ($errors !== []) {
            throw new ReservationRefusal(422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        return $out;
    }

    /** @param array<string, mixed> $fields */
    private function apply(Reservation $reservation, array $fields): void
    {
        if (isset($fields['name'])) {
            $reservation->setName($fields['name']);
        }
        if (isset($fields['telephone'])) {
            $reservation->setTelephoneNumber($fields['telephone']);
        }
        if (isset($fields['adults'])) {
            $reservation->setAdults($fields['adults']);
        }
        if (isset($fields['minors'])) {
            $reservation->setMinors($fields['minors']);
        }
        if (isset($fields['dateTime'])) {
            $reservation->setDateTime($fields['dateTime']);
        }
        if (array_key_exists('customerRequests', $fields)) {
            $reservation->setCustomerRequests($fields['customerRequests']);
        }
        if (array_key_exists('comments', $fields)) {
            $reservation->setComments($fields['comments']);
        }
    }

    /** An int, or a string of digits; anything else (a float, a bool, `1e3`, `' 2'`) is not a head count. */
    private static function wholeNumber(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d{1,9}$/D', $value) === 1) {
            return (int) $value;
        }

        return null;
    }

    /**
     * `2037-05-05T20:30`, `2037-05-05 20:30[:00]`, or either with an offset/`Z` (re-expressed in Athens). A value
     * with no offset is Athens wall-clock time. Impossible dates (`02-31`) are refused, not rolled over.
     */
    private static function parseDateTime(mixed $value): ?DateTime
    {
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]\d{2}:?\d{2})?$/D', $value, $m) !== 1) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $m[1], HoursSupport::zone());
        if ($date === false || $date->format('Y-m-d') !== $m[1] || (int) $m[2] > 23 || (int) $m[3] > 59 || (int) ($m[4] ?? 0) > 59) {
            return null;
        }
        try {
            $instant = new DateTimeImmutable($value, HoursSupport::zone());
        } catch (Throwable) {
            return null;
        }

        return DateTime::createFromImmutable(HoursSupport::athens($instant));
    }

    /**
     * Table names for a booking: a list of strings that are each the name of an ACTIVE table, de-duplicated in the
     * order given. An empty list is fine (no table yet). Anything else is a 422 and nothing is written.
     *
     * @return string[]
     */
    private function activeTableNames(mixed $names): array
    {
        if (!is_array($names) || !array_is_list($names)) {
            throw new ReservationRefusal(422, 'validation', 'Μη έγκυρα τραπέζια', ['tables' => 'Απαιτείται λίστα ονομάτων τραπεζιών']);
        }

        $active = [];
        /** @var Table $table */
        foreach ($this->tables->findBy(['isActive' => true]) as $table) {
            $active[$table->getName()] = true;
        }

        $out = [];
        foreach ($names as $name) {
            if (!is_string($name) || !isset($active[$name])) {
                throw new ReservationRefusal(422, 'validation', 'Άγνωστο τραπέζι', ['tables' => 'Άγνωστο ή ανενεργό τραπέζι']);
            }
            if (!in_array($name, $out, true)) {
                $out[] = $name;
            }
        }

        return $out;
    }

    /** The house JSON error for a refusal. */
    public static function refuse(Response $response, ReservationRefusal $refusal): Response
    {
        return JsonResponse::error($response, $refusal->status, $refusal->errorCode, $refusal->getMessage(), $refusal->fields);
    }
}
