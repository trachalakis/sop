<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\RotaShiftsRepository;

/**
 * One PLANNED shift on the back-office Rota: who (or nobody yet, an open shift) works which role on which rota date,
 * and between which two instants. Planned, not worked - `scans` stays the payroll record.
 *
 * `date` is the rota day the shift belongs to; the two instants may cross midnight (18:30 -> 01:00 next day) and
 * still belong to that one date. The instants are `datetimetz_immutable` for the same reason `Scan`'s are: the
 * columns are timestamptz, so they travel WITH offsets. Length is derived from them, never stored.
 */
#[ORM\Entity(repositoryClass: RotaShiftsRepository::class)]
#[ORM\Table(name: 'rota_shifts')]
class RotaShift
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'date_immutable', name: 'date')]
    private DateTimeImmutable $date;

    // Nullable: an open shift has no person yet. The FK is ON DELETE SET NULL in the migration (the ORM mapping does
    // not enforce it), so removing a person turns their planned shifts into open ones instead of failing.
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true)]
    private ?User $user;

    #[ORM\ManyToOne(targetEntity: Role::class)]
    #[ORM\JoinColumn(name: 'role_id', referencedColumnName: 'id', nullable: false)]
    private Role $role;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'start_at')]
    private DateTimeImmutable $startAt;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'end_at')]
    private DateTimeImmutable $endAt;

    public function __construct(
        DateTimeImmutable $date,
        ?User $user,
        Role $role,
        DateTimeImmutable $startAt,
        DateTimeImmutable $endAt
    ) {
        $this->date = $date;
        $this->user = $user;
        $this->role = $role;
        $this->startAt = $startAt;
        $this->endAt = $endAt;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getDate(): DateTimeImmutable
    {
        return $this->date;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function getRole(): Role
    {
        return $this->role;
    }

    public function getStartAt(): DateTimeImmutable
    {
        return $this->startAt;
    }

    public function getEndAt(): DateTimeImmutable
    {
        return $this->endAt;
    }

    /** Planned length in whole minutes, from the two instants (so a clock change or a cross-midnight shift just works). */
    public function getMinutes(): int
    {
        return intdiv($this->endAt->getTimestamp() - $this->startAt->getTimestamp(), 60);
    }

    public function setDate(DateTimeImmutable $date): void
    {
        $this->date = $date;
    }

    public function setUser(?User $user): void
    {
        $this->user = $user;
    }

    public function setRole(Role $role): void
    {
        $this->role = $role;
    }

    public function setStartAt(DateTimeImmutable $startAt): void
    {
        $this->startAt = $startAt;
    }

    public function setEndAt(DateTimeImmutable $endAt): void
    {
        $this->endAt = $endAt;
    }
}
