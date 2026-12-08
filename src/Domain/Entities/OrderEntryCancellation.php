<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use Domain\Entities\OrderEntry;
use Domain\Repositories\OrderEntryCancellationsRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrderEntryCancellationsRepository::class)]
#[ORM\Table(name: 'order_entry_cancellations')]
class OrderEntryCancellation
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'text', name: 'cancellation_reason')]
    private string $cancellationReason;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: OrderEntry::class, inversedBy: 'orderEntryCancellations')]
    #[ORM\JoinColumn(name: 'order_entry_id', referencedColumnName: 'id')]
    private OrderEntry $orderEntry;

    /** Who cancelled the unit. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getCancellationReason(): string
    {
        return $this->cancellationReason;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getOrderEntry(): OrderEntry
    {
        return $this->orderEntry;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): void
    {
        $this->user = $user;
    }

    public function setCancellationReason(string $cancellationReason): void
    {
        $this->cancellationReason = $cancellationReason;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function setOrderEntry(OrderEntry $orderEntry): void
    {
        $this->orderEntry = $orderEntry;
    }
}