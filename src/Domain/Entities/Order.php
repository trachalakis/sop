<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use Domain\Entities\Reservation;
use Domain\Entities\Table;
use Domain\Entities\User;
use Domain\Repositories\OrdersRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrdersRepository::class)]
#[ORM\Table(name: 'orders')]
class Order
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'integer', name: 'adults')]
    private int $adults;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'employee_id', referencedColumnName: 'id')]
    private ?User $employee;

    #[ORM\Column(type: 'integer', name: 'minors')]
    private int $minors;

    #[ORM\Column(type: 'string', name: 'notes')]
    private string $notes;

    #[ORM\OneToMany(targetEntity: OrderEntry::class, mappedBy: 'order', cascade: ['persist'], orphanRemoval: true)]
    private $orderEntries;

    #[ORM\OneToMany(targetEntity: OrderEntryGroup::class, mappedBy: 'order', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['createdAt' => 'DESC'])]
    private $orderEntryGroups;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'paid_at')]
    private ?DateTimeImmutable $paidAt;

    #[ORM\Column(type: 'string', name: 'status')]
    private string $status;

    /** Set by {@see cancel()} and by nothing else; the report services exclude every row where it is set. */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'cancelled_at', nullable: true)]
    private ?DateTimeImmutable $cancelledAt = null;

    /** Stamped when the bill is queued: the table "wants the bill" until paid or re-ordered. */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'bill_printed_at', nullable: true)]
    private ?DateTimeImmutable $billPrintedAt = null;

    /** @var Collection<int, OrderPayment> */
    #[ORM\OneToMany(targetEntity: OrderPayment::class, mappedBy: 'order', cascade: ['persist'])]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private $payments;

    #[ORM\OneToOne(targetEntity: Reservation::class)]
    #[ORM\JoinColumn(name: 'reservation_id', referencedColumnName: 'id')]
    private ?Reservation $reservation;

    #[ORM\ManyToOne(targetEntity: Table::class, inversedBy: 'orders')]
    #[ORM\JoinColumn(name: 'table_id', referencedColumnName: 'id')]
    private ?Table $table;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id')]
    private ?User $waiter;

    #[ORM\Column(type: 'integer', name: 'ticket_number', nullable: true)]
    private ?int $ticketNumber = null;

    #[ORM\Column(type: 'string', name: 'uuid')]
    private string $uuid;

    public function __construct()
    {
        $this->payments = new ArrayCollection();
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getAdults(): int
    {
        return $this->adults;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getEmployee(): ?User
    {
        return $this->employee;
    }

    public function isPaid()
    {
    	foreach($this->orderEntries as $orderEntry) {
    		if (!$orderEntry->getIsPaid()) {
    			return false;
    		}
    	}

    	return true;
    }

    public function getMinors(): int
    {
    	return $this->minors;
    }

    public function getNotes(): string
    {
        return $this->notes;
    }

    public function getOrderEntries()
    {
        return $this->orderEntries;
    }

    public function getOrderEntryGroups()
    {
        return $this->orderEntryGroups;
    }

    public function getPaidAt(): ?DateTimeImmutable
    {
    	return $this->paidAt;
    }

    public function getPaymentMethod()
   	{
   		return 'BOTH';
        
        $cashEntries = 0;
   		$creditCardEntries = 0;
   		foreach($this->orderEntries as $orderEntry) {
   			if ($orderEntry->getPaymentMethod() == 'CASH') {
   				$cashEntries++;
   			}
   			if ($orderEntry->getPaymentMethod() == 'CREDIT_CARD') {
   				$creditCardEntries++;
   			}
   		}

   		if ($cashEntries == count($this->orderEntries)) {
   			return 'CASH';
   		} else if ($creditCardEntries == count($this->orderEntries)) {
   			return 'CREDIT_CARD';
   		} else {
   			return 'BOTH';
   		}
   	}

   	public function getPrice(): float
    {
    	$cost = 0;
    	foreach ($this->getOrderEntries() as $entry) {
    		$cost += $entry->getPrice();
    	}

    	return round($cost, 1);
    }

    public function getStatus(): string
    {
    	return $this->status;
    }

    public function getReservation(): ?Reservation
    {
        return $this->reservation;
    }

    public function getTable(): ?Table
    {
        return $this->table;
    }

    public function getTicketNumber(): ?int
    {
        return $this->ticketNumber;
    }

    public function setTicketNumber(?int $ticketNumber): void
    {
        $this->ticketNumber = $ticketNumber;
    }

    public function getUuid(): string
    {
    	return $this->uuid;
    }

    public function getWaiter(): ?User
    {
    	return $this->waiter;
    }

    public function hasCancelledEntries()
    {
        foreach($this->orderEntries as $orderEntry) {
            if (count($orderEntry->getOrderEntryCancellations()) > 0) {
                return true;
            }
        }

        return false;
    }

    public function hasDiscountedEntries()
    {
        foreach($this->orderEntries as $orderEntry) {
            if ($orderEntry->getDiscount() != 0) {
                return true;
            }
        }

        return false;
    }

    public function isDrinksOnly(): bool
    {
        foreach($this->orderEntries as $orderEntry) {
            if (!$orderEntry->getMenuItem()->getIsDrink()) {
                return false;
            }
        }

        return true;
    }

    public function setAdults(int $adults): void
    {
    	$this->adults = $adults;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): void
    {
    	$this->createdAt = $createdAt;
    }

    public function setEmployee(?User $employee)
    {
        $this->employee = $employee;
    }

    public function setMinors(int $minors): void
    {
    	$this->minors = $minors;
    }

    public function setNotes(string $notes): void
    {
    	$this->notes = $notes;
    }

    public function setOrderEntries($orderEntries): void
    {
    	$this->orderEntries = $orderEntries;
    }

    public function setOrderEntryGroups($orderEntryGroups): void
    {
        $this->orderEntryGroups = $orderEntryGroups;
    }

    public function setPaidAt(?DateTimeImmutable $paidAt): void
    {
    	$this->paidAt = $paidAt;
    }

   	public function setStatus(string $status): void
    {
    	$this->status = $status;
    }

    public function getCancelledAt(): ?DateTimeImmutable
    {
        return $this->cancelledAt;
    }

    /** Whole-order cancel: the one place that writes `CANCELLED` and `cancelled_at`, so the two cannot disagree. */
    public function cancel(DateTimeImmutable $now): void
    {
        $this->status = 'CANCELLED';
        $this->cancelledAt = $now;
    }

    public function getBillPrintedAt(): ?DateTimeImmutable
    {
        return $this->billPrintedAt;
    }

    public function setBillPrintedAt(?DateTimeImmutable $billPrintedAt): void
    {
        $this->billPrintedAt = $billPrintedAt;
    }

    /** @return Collection<int, OrderPayment> every payment taken, voided ones included, oldest first */
    public function getPayments(): Collection
    {
        return $this->payments;
    }

    public function addPayment(OrderPayment $payment): void
    {
        $this->payments->add($payment);
    }

    public function setReservation(?Reservation $reservation): void
    {
        $this->reservation = $reservation;
    }

    public function setTable(?Table $table): void
    {
    	$this->table = $table;
    }

    public function setUuid(string $uuid): void
    {
    	$this->uuid = $uuid;
    }

    public function setWaiter(?User $waiter): void
    {
    	$this->waiter = $waiter;
    }
}