<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Datetime;
use Domain\Entities\User;
use Domain\Repositories\ScansRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: ScansRepository::class)]
#[ORM\Table(name: 'scans')]
class Scan
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    // The scans' timestamps travel WITH offsets, both directions: the columns are timestamptz, so `datetimetz` writes
    // the instant (not wall digits that the session zone would then reinterpret) and reads the offset back. Every
    // other query on these columns binds offset-carrying values too (ScansRepository), so no php/pg zone pair matters.
    #[ORM\Column(type: 'datetimetz', name: 'check_in')]
    private Datetime $checkIn;

    #[ORM\Column(type: 'datetimetz', name: 'check_out')]
    private ?Datetime $checkOut;

    #[ORM\Column(type: 'float', name: 'hourly_rate')]
    private float $hourlyRate;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    private User $user;

    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $roles;

    public function __construct(
        float $hourlyRate,
        Datetime $checkIn,
        ?Datetime $checkOut,
        User $user,
        ?array $roles = null
    ) {
        $this->setHourlyRate($hourlyRate);
        $this->setCheckIn($checkIn);
        $this->setCheckOut($checkOut);
        $this->setUser($user);
        $this->setRoles($roles);
    }

    public function getId()
    {
        return $this->id;
    }

    public function getCheckIn(): Datetime
    {
        return $this->checkIn;
    }

    public function getCheckOut(): ?Datetime
    {
        return $this->checkOut;
    }

    public function getHourlyRate(): ?float
    {
        return $this->hourlyRate;
    }

    public function getInterval(): ?DateInterval
    {
        if ($this->checkIn != null && $this->checkOut != null) {
            return $this->checkOut->diff($this->checkIn);
        }

        return null;
    }

    /**
     * True when the shift ends before it starts (check_out < check_in) - a row somebody keyed wrong, never a real
     * shift. Decided on the two instants, not on DateInterval::$invert: getInterval() diffs check_in FROM check_out,
     * so PHP flags every NORMAL row as inverted and a backwards one as not.
     */
    public function isInverted(): bool
    {
        return $this->checkOut !== null && $this->checkOut < $this->checkIn;
    }

    /**
     * True when the shift ends after "now" - a check-out that cannot have happened yet, i.e. a typo in the year or
     * month (live scan #13393 checks out in 2028). Its span is as unknowable as a backwards row's. Strict: a backwards
     * row is not in the future and a future row is not inverted. A check-out exactly at "now" is not in the future.
     *
     * @param DateTimeInterface|null $now the instant to compare against; defaults to Athens-now. Only the instant
     *        matters (comparison is by timestamp), the zone is for readability.
     */
    public function endsInFuture(?DateTimeInterface $now = null): bool
    {
        return $this->checkOut !== null && $this->checkOut > ($now ?? self::athensNow());
    }

    /**
     * True when the recorded span cannot be believed and counts as zero: the shift runs backwards (isInverted()) or
     * ends in the future (endsInFuture()). This, not isInverted(), is what getMinutes()/getSalary() obey and what a
     * screen should flag. An open shift is not unaccountable - it simply has no span yet.
     */
    public function isUnaccountable(?DateTimeInterface $now = null): bool
    {
        return $this->isInverted() || $this->endsInFuture($now);
    }

    /**
     * The worked time in whole minutes, the one figure payroll and every screen derive from. Null while the shift is
     * open; 0 for an unaccountable row (inverted, or checking out after "now": the honest span is unknowable, and it
     * must never pay negative money or tens of thousands for a year typo).
     *
     * It counts the WHOLE span - DateInterval::$h and ::$i alone drop every full day, so a 47.8 h shift paid as 23.8
     * (spec 2026-11-03 §0). It is taken from the two instants' timestamps rather than days*1440 + h*60 + i because
     * the days component is wall-clock: a two-day shift across the Athens clock change is 49 real hours, and the
     * interval would say 48. Seconds are dropped, never rounded up.
     *
     * @param DateTimeInterface|null $now see endsInFuture(); callers that already hold a clock pass it.
     */
    public function getMinutes(?DateTimeInterface $now = null): ?int
    {
        if ($this->checkOut === null) {
            return null;
        }

        if ($this->isUnaccountable($now)) {
            return 0;
        }

        return intdiv($this->checkOut->getTimestamp() - $this->checkIn->getTimestamp(), 60);
    }

    public function getSalary(?DateTimeInterface $now = null): float
    {
        $minutes = $this->getMinutes($now);

        return $minutes === null ? 0.0 : ($minutes / 60) * $this->hourlyRate;
    }

    private static function athensNow(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));
    }

    public function getUser(): User
    {
        return $this->user;
    }

    public function setCheckIn(Datetime $checkIn)
    {
        $this->checkIn = $checkIn;
    }

    public function setCheckOut(?Datetime $checkOut)
    {
        $this->checkOut = $checkOut;
    }

    public function setHourlyRate(float $hourlyRate)
    {
        $this->hourlyRate = $hourlyRate;
    }

    public function setUser(User $user)
    {
        $this->user = $user;
    }

    public function getRoles(): ?array
    {
        return $this->roles;
    }

    public function setRoles(?array $roles): void
    {
        $this->roles = $roles;
    }
}