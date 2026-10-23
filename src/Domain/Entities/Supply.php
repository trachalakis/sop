<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeInterface;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Domain\Entities\SupplyGroup;
use Domain\Entities\Supplier;
use Domain\Enums\SupplyUnit;
use Domain\Repositories\SuppliesRepository;

#[ORM\Entity(repositoryClass: SuppliesRepository::class)]
#[ORM\Table(name: 'supplies')]
class Supply
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer', name: 'id')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'json', name: 'custom_fields')]
    private $customFields;

    #[ORM\Column(type: 'string', name: 'name', unique: true)]
    private string $name;

    #[ORM\Column(type: 'float', name: 'price')]
    private float $price;

    #[ORM\Column(type: 'string', enumType: SupplyUnit::class, name: 'price_unit')]
    private SupplyUnit $priceUnit;

    #[ORM\Column(type: 'float', name: 'vat_rate', nullable: true)]
    private ?float $vatRate = null;

    #[ORM\ManyToOne(targetEntity: SupplyGroup::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'supply_group_id', referencedColumnName: 'id')]
    private SupplyGroup $supplyGroup;

    #[ORM\OneToMany(targetEntity: SupplyPriceHistory::class, mappedBy: 'supply')]
    private Collection $priceHistory;

    #[ORM\ManyToOne(targetEntity: Supplier::class)]
    #[ORM\JoinColumn(name: 'supplier_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Supplier $supplier = null;

    #[ORM\ManyToMany(targetEntity: Supplier::class)]
    #[ORM\JoinTable(
        name: 'supply_backup_suppliers',
        joinColumns: [new ORM\JoinColumn(name: 'supply_id', referencedColumnName: 'id', onDelete: 'CASCADE')],
        inverseJoinColumns: [new ORM\JoinColumn(name: 'supplier_id', referencedColumnName: 'id', onDelete: 'CASCADE')]
    )]
    private Collection $backupSuppliers;

    #[ORM\Column(type: 'string', name: 'note', length: 255, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(type: 'string', name: 'base_unit', length: 8, nullable: true)]
    private ?string $baseUnit = null;

    #[ORM\Column(type: 'float', name: 'base_quantity', nullable: true)]
    private ?float $baseQuantity = null;

    #[ORM\Column(type: 'boolean', name: 'is_active')]
    private bool $isActive = true;

    public function __construct()
    {
        $this->priceHistory = new ArrayCollection();
        $this->backupSuppliers = new ArrayCollection();
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getCustomField(string $field)
    {
    	if (isset($this->customFields[$field])) {
    		return $this->customFields[$field];
    	} else {
    		return null;
    	}
    }

    public function getCustomFields()
    {
    	return $this->customFields;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPrice(): float
    {
        return $this->price;
    }

    public function getPriceUnit(): string
    {
        return $this->priceUnit->value;
    }

    /** GraphQL `Supply.unit` resolves getUnit() through FieldResolver. */
    public function getUnit(): string
    {
        return $this->priceUnit->value;
    }

    public function getVatRate(): ?float
    {
        return $this->vatRate;
    }

    public function getSupplyGroup(): SupplyGroup
    {
    	return $this->supplyGroup;
    }

    public function getSupplier(): ?Supplier
    {
        return $this->supplier;
    }

    public function setSupplier(?Supplier $supplier): void
    {
        $this->supplier = $supplier;
    }

    public function getIsActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): void
    {
        $this->isActive = $isActive;
    }

    public function setCustomField($field, $value): void
    {
        $this->customFields[$field] = $value;
    }
    
    public function setCustomFields($customFields): void
    {
    	$this->customFields = $customFields;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function setPrice(float $price): void
    {
        $this->price = $price;
    }

    public function setPriceUnit(SupplyUnit $priceUnit): void
    {
        $this->priceUnit = $priceUnit;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): void
    {
        $this->note = $note;
    }

    /** @return Collection<int, Supplier> */
    public function getBackupSuppliers(): Collection
    {
        return $this->backupSuppliers;
    }

    public function setBackupSuppliers(Collection $backupSuppliers): void
    {
        $this->backupSuppliers = $backupSuppliers;
    }

    public function setVatRate(?float $vatRate): void
    {
        $this->vatRate = $vatRate;
    }

    public function setSupplyGroup(SupplyGroup $supplyGroup): void
    {
    	$this->supplyGroup = $supplyGroup;
    }

    public function getBaseUnit(): ?string
    {
        return $this->baseUnit;
    }

    public function setBaseUnit(?string $baseUnit): void
    {
        $this->baseUnit = $baseUnit;
    }

    public function getBaseQuantity(): ?float
    {
        return $this->baseQuantity;
    }

    public function setBaseQuantity(?float $baseQuantity): void
    {
        $this->baseQuantity = $baseQuantity;
    }

    /** Price of one base unit (g, ml or pc); null while the base quantity is unset or zero. */
    public function costPerBase(): ?float
    {
        if ($this->baseQuantity === null || $this->baseQuantity == 0.0) {
            return null;
        }
        return $this->price / $this->baseQuantity;
    }

    public function getPriceHistory(): Collection
    {
        return $this->priceHistory;
    }

    public function getPriceAt(DateTimeInterface $date): float
    {
        $matching = $this->priceHistory
            ->filter(fn(SupplyPriceHistory $h) => $h->getValidFrom() <= $date)
            ->toArray();

        if (empty($matching)) {
            return $this->price;
        }

        usort($matching, fn($a, $b) => $b->getValidFrom() <=> $a->getValidFrom());

        return $matching[0]->getPrice();
    }
}