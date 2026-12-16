<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use Domain\Entities\Order;
use Domain\Entities\OrderEntryGroup;
use Domain\Entities\MenuItem;
use Domain\Repositories\OrderEntriesRepository;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: OrderEntriesRepository::class)]
#[ORM\Table(name: 'order_entries')]
class OrderEntry
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'float', name: 'discount')]
    private float $discount;

    #[ORM\Column(type: 'string', name: 'discount_reason')]
    private ?string $discountReason;

    #[ORM\Column(type: 'integer', name: 'family')]
    private int $family;

    #[ORM\Column(type: 'boolean', name: 'is_paid')]
    private bool $isPaid;

    /** On the bill but held back from the kitchen until fired. */
    #[ORM\Column(type: 'boolean', name: 'is_held', options: ['default' => false])]
    private bool $isHeld = false;

    #[ORM\OneToOne(targetEntity: MenuItem::class)]
    #[ORM\JoinColumn(name: 'menu_item_id', referencedColumnName: 'id')]
    private MenuItem $menuItem;

    #[ORM\Column(type: 'float', name: 'menu_item_price')]
    private float $menuItemPrice;

    /**
     * The VAT the line was sold at, copied from its item the moment the line is given the item ({@see setMenuItem()})
     * — the way `menu_item_price` copies the price. `vatPercent` is the record: it does not move when the rate is
     * re-priced, renamed or deleted, or when the item is later given another rate. `vatRate` says which rate it was,
     * for its name (the column is ON DELETE SET NULL, so a deleted rate leaves the percentage behind). Both are null
     * for a line whose item named no rate — and for every line written before 2026-12-16.
     */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 2, name: 'vat_percent', nullable: true)]
    private ?string $vatPercent = null;

    #[ORM\ManyToOne(targetEntity: VatRate::class)]
    #[ORM\JoinColumn(name: 'vat_rate_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?VatRate $vatRate = null;

    #[ORM\Column(type: 'text', name: 'notes')]
    private string $notes;

    #[ORM\ManyToOne(targetEntity: Order::class, inversedBy: 'orderEntries')]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id')]
    private Order $order;

    #[ORM\ManyToOne(targetEntity: OrderEntryGroup::class, inversedBy: 'orderEntries')]
    #[ORM\JoinColumn(name: 'order_entry_group_id', referencedColumnName: 'id')]
    private ?OrderEntryGroup $orderEntryGroup;

    #[ORM\OneToMany(targetEntity: OrderEntryCancellation::class, mappedBy: 'orderEntry', cascade: ['persist'], orphanRemoval: true)]
    private $orderEntryCancellations;

    #[ORM\OneToMany(targetEntity: OrderEntryExtra::class, mappedBy: 'orderEntry', cascade: ['persist'], orphanRemoval: true)]
    private $orderEntryExtras;

    #[ORM\Column(type: 'float', name: 'price')]
    private float $price;

    #[ORM\Column(type: 'integer', name: 'quantity')]
    private int $quantity;

    #[ORM\Column(type: 'integer', name: 'timing')]
    private int $timing;

    #[ORM\Column(type: 'integer', name: 'weight')]
    private ?int $weight;

    public function getId(): int
    {
        return $this->id;
    }

    public function getDiscount(): float
    {
        return $this->discount;
    }

    public function getDiscountReason(): ?string
    {
        return $this->discountReason;
    }

    public function getFamily(): int
    {
        return $this->family;
    }

    public function getIsPaid(): bool
    {
    	return $this->isPaid || $this->getPrice() == 0;
    }

    public function getMenuItem(): MenuItem
    {
        return $this->menuItem;
    }

    public function getMenuItemPrice(): float
    {
        return $this->menuItemPrice;
    }

    public function getNotes(): string
    {
        return $this->notes;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function getOrderEntryGroup(): ?OrderEntryGroup
    {
        return $this->orderEntryGroup;
    }

    public function getOrderEntryCancellations()
    {
        return $this->orderEntryCancellations;
    }

    public function getOrderEntryExtras()
    {
        return $this->orderEntryExtras;
    }

    public function getPrice(): float
    {
        /*hack for 2023 order entry format
        if ($this->getCreatedAt() != null && $this->getCreatedAt()->format('Y') == 2023) {
            return $this->price;
        }*/

        $price = $this->menuItemPrice;

        if ($this->weight != null) {
            if ($this->weight < 1000) {
                $price -= ($price * ((1000 - $this->weight) / 1000));
            } else {
                $price += $price * (($this->weight - 1000) / 1000);
            }
        }

        foreach($this->orderEntryExtras as $orderEntryExtra) {
            $price = $price + $orderEntryExtra->getPrice();
        }

        return round(($this->quantity * $price) - $this->discount, 1);
    }

    public function getQuantity(): int
    {
    	return $this->quantity;
    }

    public function getTiming(): int
    {
        return $this->timing;
    }

    public function getWeight(): ?int
    {
    	return $this->weight;
    }

    public function setDiscount(float $discount): void
    {
    	$this->discount = $discount;
    }

    public function setDiscountReason(?string $discountReason): void
    {
        $this->discountReason = $discountReason;
    }

    public function setFamily(int $family): void
    {
    	$this->family = $family;
    }

    public function isHeld(): bool
    {
        return $this->isHeld;
    }

    public function setHeld(bool $isHeld): void
    {
        $this->isHeld = $isHeld;
    }

    public function setIsPaid(bool $isPaid): void
    {
    	$this->isPaid = $isPaid;
    }

    /**
     * Gives the line its item, and with it the item's VAT rate as it stands now. Every path that creates a line
     * comes through here (the waiter app, take-away, staff meals, the GraphQL mutations), so none can forget the
     * copy. A line split off another one then takes that line's own copy: {@see copyVatFrom()}.
     */
    public function setMenuItem(MenuItem $menuItem): void
    {
    	$this->menuItem = $menuItem;
        $rate = $menuItem->getVatRate();
        $this->vatRate = $rate;
        $this->vatPercent = $rate === null ? null : number_format($rate->getRate(), 2, '.', '');
    }

    /** The VAT percentage this line was sold at, or null when its item named no rate. */
    public function getVatPercent(): ?float
    {
        return $this->vatPercent === null ? null : (float) $this->vatPercent;
    }

    public function getVatRate(): ?VatRate
    {
        return $this->vatRate;
    }

    /** A line split off `$line` was sold when `$line` was: it keeps that line's VAT, not the item's rate of today. */
    public function copyVatFrom(OrderEntry $line): void
    {
        $this->vatRate = $line->vatRate;
        $this->vatPercent = $line->vatPercent;
    }

    public function setMenuItemPrice(float $menuItemPrice): void
    {
        $this->menuItemPrice = $menuItemPrice;
    }

    public function setNotes(string $notes): void
    {
    	$this->notes = $notes;
    }

    public function setOrder(Order $order): void
    {
    	$this->order = $order;
    }

    public function setOrderEntryGroup(?OrderEntryGroup $orderEntryGroup): void
    {
        $this->orderEntryGroup = $orderEntryGroup;
    }

    public function setOrderEntryCancellations($orderEntryCancellations): void
    {
        $this->orderEntryCancellations = $orderEntryCancellations;
    }

    public function setOrderEntryExtras($orderEntryExtras): void
    {
    	$this->orderEntryExtras = $orderEntryExtras;
    }

    public function setPrice(float $price): void
    {
    	$this->price = $price;
    }

    public function setQuantity(int $quantity): void
    {
    	$this->quantity = $quantity;
    }

    public function setTiming(int $timing): void
    {
    	$this->timing = $timing;
    }

    public function setWeight(?int $weight): void
    {
    	$this->weight = $weight;
    }
}