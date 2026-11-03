<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Timesheets;

use Application\Actions\UsersApp\Api\HoursRefusal;
use Application\Actions\UsersApp\Api\HoursSupport;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use Domain\Entities\Scan;

/**
 * What the three Timesheets writes (add, edit, delete) agree on, and nothing else: the rules a manager's times must
 * satisfy (spec 2026-11-03-timesheets-page §1.5). It is VALIDATION ONLY. The transaction and the per-person advisory
 * lock that the employee's own toggle takes come from {@see HoursSupport::write()}, which every action calls - this
 * class opens no transaction and writes nothing, so there is no second lock to drift from the first.
 *
 * The rules, in the order they are applied:
 *  1. {@see self::parse()}: `checkIn` is a real instant; `checkOut` is a real instant, or null/'' for an OPEN entry
 *     (the key must be present - an edit that forgot it must not silently reopen a shift). A check-out at or before
 *     the check-in is the NEXT day (the shift crossed midnight), rolled once.
 *  2. {@see self::validate()}: a closed span must still be positive after that roll and at most 16 h (more is a hard
 *     422; 12 h and 1 h are only flags, raised by the read side). Then OVERLAP: the subject's [in, out) against the
 *     person's OTHER CLOSED shifts, as instants, so 22:00 -> 02:00 clashes with a 01:00 start the next day.
 *
 * Who participates in an overlap, and why:
 *  - an OPEN entry never does, in either direction (its span is unknowable; a double check-in is repaired by deleting
 *    one), so an open subject is not checked and an open neighbour does not block;
 *  - only the SUBJECT is checked, so two other entries that already overlap each other never stop an unrelated save
 *    (repair must always be possible); the subject is excluded from its own candidates by id;
 *  - a neighbour with no real span (check-out at or before check-in, a live typo) covers no time, so it blocks
 *    nothing - fix or delete it from its own row;
 *  - the intervals are half-open, so a shift that ends at 17:00 and one that starts at 17:00 do not clash.
 *
 * Every instant is built in Europe/Athens (nothing sets PHP's default); an offset in the input is honoured and then
 * re-expressed there.
 */
final class TimesheetWriter
{
    /** A recorded shift longer than this is refused (spec 1.5). Exactly this long is allowed. */
    public const MAX_SPAN_SECONDS = 16 * 3600;

    /** A year outside this is a keying typo, not a shift: the 16 h rule alone cannot catch a pair of equally wild dates. */
    private const MIN_YEAR = 2000;
    private const MAX_YEAR = 2100;

    /**
     * @param array<string, mixed> $body the decoded JSON body: `checkIn`, `checkOut`
     * @return array{0: DateTime, 1: ?DateTime} the instants to store, in Athens, a next-day roll applied
     * @throws HoursRefusal 422 `validation` with `fields` naming each bad key
     */
    public static function parse(array $body): array
    {
        $errors = [];

        $in = self::instant($body['checkIn'] ?? null);
        if ($in === null) {
            $errors['checkIn'] = 'Μη έγκυρη ώρα προσέλευσης';
        }

        $out = null;
        if (!array_key_exists('checkOut', $body)) {
            $errors['checkOut'] = 'Απαιτείται ώρα αποχώρησης (κενή για ανοιχτή βάρδια)';
        } elseif ($body['checkOut'] !== null && !(is_string($body['checkOut']) && trim($body['checkOut']) === '')) {
            $out = self::instant($body['checkOut']);
            if ($out === null) {
                $errors['checkOut'] = 'Μη έγκυρη ώρα αποχώρησης';
            }
        }

        if ($errors !== []) {
            throw new HoursRefusal(422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        // At or before the check-in means it crossed midnight: the same wall time one calendar day later. Once only -
        // a check-out a whole day earlier is not a midnight crossing, and validate() refuses it.
        if ($out !== null && $out->getTimestamp() <= $in->getTimestamp()) {
            $out = $out->modify('+1 day');
        }

        return [DateTime::createFromImmutable($in), $out === null ? null : DateTime::createFromImmutable($out)];
    }

    /**
     * The refusal to throw, or null when the times may be stored. Pure: it reads only what it is handed.
     *
     * @param Scan|null $self the entry under edit; null for an add. Excluded from $candidates by id.
     * @param Scan[] $candidates the person's scans that might overlap (open ones included; they are ignored here)
     */
    public static function validate(?Scan $self, DateTimeInterface $in, ?DateTimeInterface $out, array $candidates): ?HoursRefusal
    {
        if ($out === null) {
            return null;
        }

        $span = $out->getTimestamp() - $in->getTimestamp();
        if ($span <= 0) {
            return new HoursRefusal(422, 'validation', 'Η αποχώρηση πρέπει να είναι μετά την προσέλευση', [
                'checkOut' => 'Η αποχώρηση πρέπει να είναι μετά την προσέλευση',
            ]);
        }
        if ($span > self::MAX_SPAN_SECONDS) {
            $message = 'Μια βάρδια δεν μπορεί να διαρκεί πάνω από 16 ώρες';

            return new HoursRefusal(422, 'validation', $message, ['checkOut' => $message]);
        }

        foreach ($candidates as $other) {
            if ($self !== null && $other->getId() === $self->getId()) {
                continue;
            }
            $end = $other->getCheckOut();
            if ($end === null) {
                continue;               // open: never participates
            }
            if ($end->getTimestamp() <= $other->getCheckIn()->getTimestamp()) {
                continue;               // no real span: covers no time
            }
            if ($other->getCheckIn()->getTimestamp() < $out->getTimestamp() && $end->getTimestamp() > $in->getTimestamp()) {
                return new HoursRefusal(
                    409,
                    'conflict',
                    sprintf('Η βάρδια συμπίπτει με άλλη καταχωρημένη βάρδια (%s)', self::describe($other)),
                    ['overlap' => (string) $other->getId()]
                );
            }
        }

        return null;
    }

    /** "03/11 09:00-17:30" in Athens, with the date on the end too when it is another day. */
    private static function describe(Scan $scan): string
    {
        $in = HoursSupport::athens($scan->getCheckIn());
        $out = HoursSupport::athens($scan->getCheckOut());
        $end = $out->format('Y-m-d') === $in->format('Y-m-d') ? $out->format('H:i') : $out->format('d/m H:i');

        return $in->format('d/m H:i') . '-' . $end;
    }

    /** A full ISO 8601 date-time, with or without an offset (without: Athens), else null. Fractions are dropped. */
    private static function instant(mixed $raw): ?DateTimeImmutable
    {
        if (!is_string($raw)) {
            return null;
        }
        $pattern = '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(Z|[+-]\d{2}:\d{2})?\z/';
        if (preg_match($pattern, trim($raw), $m) !== 1) {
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
        $offset = $m[7] ?? '';
        if ($offset !== '' && $offset !== 'Z' && (int) substr($offset, 1, 2) > 14) {
            return null;
        }

        $spelled = sprintf('%04d-%02d-%02dT%02d:%02d:%02d%s', $year, $month, $day, $hour, $minute, $second, $offset);

        return $offset === ''
            ? new DateTimeImmutable($spelled, HoursSupport::zone())
            : HoursSupport::athens(new DateTimeImmutable($spelled));
    }
}
