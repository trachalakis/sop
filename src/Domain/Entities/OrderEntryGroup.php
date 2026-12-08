<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use Domain\Entities\Order;
use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\OrderEntryGroupsRepository;

#[ORM\Entity(repositoryClass: OrderEntryGroupsRepository::class)]
#[ORM\Table(name: 'order_entry_groups')]
class OrderEntryGroup
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'string', name: 'notes')]
    private string $notes;

    #[ORM\OneToMany(targetEntity: 'OrderEntry', mappedBy: 'orderEntryGroup', cascade: ['persist'], orphanRemoval: true)]
    private $orderEntries;

    #[ORM\ManyToOne(targetEntity: Order::class, inversedBy: 'orderEntryGroups')]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id')]
    private Order $order;

    /** Who sent the round. */
    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    /** Client-generated key that makes a re-sent round a no-op. */
    #[ORM\Column(type: 'string', name: 'client_key', length: 36, nullable: true, unique: true)]
    private ?string $clientKey = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getNotes(): string
    {
        return $this->notes;
    }

    public function getOrderEntries()
    {
        return $this->orderEntries;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): void
    {
        $this->user = $user;
    }

    public function getClientKey(): ?string
    {
        return $this->clientKey;
    }

    public function setClientKey(?string $clientKey): void
    {
        $this->clientKey = $clientKey;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): void
    {
    	$this->createdAt = $createdAt;
    }

    public function setNotes(string $notes): void
    {
    	$this->notes = $notes;
    }

    public function setOrderEntries($orderEntries): void
    {
    	$this->orderEntries = $orderEntries;
    }

    public function setOrder(Order $order): void
    {
    	$this->order = $order;
    }
}