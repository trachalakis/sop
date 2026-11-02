<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateInterval;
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

    #[ORM\Column(type: 'datetime', name: 'check_in')]
    private Datetime $checkIn;

    #[ORM\Column(type: 'datetime', name: 'check_out')]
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
     * The worked time in whole minutes, the one figure payroll and every screen derive from. Null while the shift is
     * open; 0 for an inverted row (the honest span is unknowable, and it must never pay negative money).
     *
     * It counts the WHOLE span - DateInterval::$h and ::$i alone drop every full day, so a 47.8 h shift paid as 23.8
     * (spec 2026-11-03 §0). It is taken from the two instants' timestamps rather than days*1440 + h*60 + i because
     * the days component is wall-clock: a two-day shift across the Athens clock change is 49 real hours, and the
     * interval would say 48. Seconds are dropped, never rounded up.
     */
    public function getMinutes(): ?int
    {
        if ($this->checkOut === null) {
            return null;
        }

        if ($this->isInverted()) {
            return 0;
        }

        return intdiv($this->checkOut->getTimestamp() - $this->checkIn->getTimestamp(), 60);
    }

    public function getSalary(): float
    {
        $minutes = $this->getMinutes();

        return $minutes === null ? 0.0 : ($minutes / 60) * $this->hourlyRate;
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