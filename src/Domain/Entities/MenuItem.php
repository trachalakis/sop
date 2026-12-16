<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Domain\Entities\Extra;
use Domain\Entities\MenuItemIngredient;
use Domain\Entities\MenuSection;
use Domain\Entities\OptionGroup;
use Domain\Entities\Printer;
use Domain\Entities\Recipe;
use Domain\Enums\PriceUnit;
use Domain\Repositories\MenuItemsRepository;

#[ORM\Entity(repositoryClass: MenuItemsRepository::class)]
#[ORM\Table(name: 'menu_items')]
class MenuItem
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'integer', name: 'available_quantity')]
    private ?int $availableQuantity;

    #[ORM\Column(type: 'json', name: 'custom_fields')]
    private ?array $customFields;

    #[ORM\OneToMany(targetEntity: Extra::class, mappedBy: 'menuItem', cascade: ['persist'], orphanRemoval: true)]
    private Collection $extras;

    #[ORM\OneToMany(targetEntity: MenuItemIngredient::class, mappedBy: 'menuItem', cascade: ['persist'], orphanRemoval: true)]
    private Collection $ingredients;

    #[ORM\ManyToOne(targetEntity: Recipe::class, inversedBy: 'menuItems')]
    #[ORM\JoinColumn(name: 'recipe_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?Recipe $recipe = null;

    #[ORM\Column(type: 'boolean', name: 'is_active')]
    private bool $isActive;

    #[ORM\Column(type: 'boolean', name: 'in_stock')]
    private bool $inStock = true;

    #[ORM\OneToMany(targetEntity: OptionGroup::class, mappedBy: 'menuItem', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $optionGroups;

    #[ORM\Column(type: 'string', name: 'barcode', nullable: true)]
    private ?string $barcode = null;

    #[ORM\Column(type: 'integer', name: 'fiscal_department', nullable: true)]
    private ?int $fiscalDepartment = null;

    /** The VAT rate this item is sold at, one of the rates listed on the Settings page; null until one is chosen. */
    #[ORM\ManyToOne(targetEntity: VatRate::class)]
    #[ORM\JoinColumn(name: 'vat_rate_id', referencedColumnName: 'id', nullable: true)]
    private ?VatRate $vatRate = null;

    #[ORM\Column(type: 'boolean', name: 'is_drink')]
    private bool $isDrink;

    #[ORM\ManyToOne(targetEntity: MenuSection::class, cascade: ['persist'])]
    #[ORM\JoinColumn(name: 'menu_section_id', referencedColumnName: 'id')]
    private MenuSection $menuSection;
    
    #[ORM\Column(type: 'integer', name: 'position')]
    private int $position;

    #[ORM\Column(type: 'float', name: 'price')]
    private float $price;

    #[ORM\Column(type: 'string', enumType: PriceUnit::class, name: 'price_unit')]
    private PriceUnit $priceUnit;

    #[ORM\ManyToMany(targetEntity: Printer::class)]
    #[ORM\JoinTable(name: 'menu_items_printers', joinColumns: [new ORM\JoinColumn(name: 'menu_item_id', referencedColumnName: 'id')], inverseJoinColumns: [new ORM\JoinColumn(name: 'station_id', referencedColumnName: 'id')])]
    private $printers;

    #[ORM\Column(type: 'boolean', name: 'track_available_quantity')]
    private bool $trackAvailableQuantity;

    #[ORM\OneToMany(targetEntity: MenuItemTranslation::class, mappedBy: 'menuItem', cascade: ['persist'], orphanRemoval: true)]
    #[ORM\OrderBy(['id' => 'ASC'])]
    private $translations;

    public function __construct() {
        $this->extras = new ArrayCollection;
        $this->ingredients = new ArrayCollection;
        $this->printers = new ArrayCollection;
        $this->translations = new ArrayCollection;
        $this->optionGroups = new ArrayCollection;
    }

    public function addExtra(Extra $extra)
    {
        $this->extras[] = $extra;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getAllExtras()
    {
        $extras = [];

        foreach ($this->getMenuSection()->getExtras() as $extra) {
            $extras[] = $extra;
        }
        foreach ($this->getExtras() as $extra) {
            $extras[] = $extra;
        }

        return $extras;
    }


    public function getAvailableQuantity(): ?int
    {
        return $this->availableQuantity;
    }

    public function getBarcode(): ?string
    {
        return $this->barcode;
    }

    public function getFiscalDepartment(): ?int
    {
        return $this->fiscalDepartment;
    }

    public function getCustomField(string $field): ?string
    {
    	if (isset($this->customFields[$field])) {
    		return $this->customFields[$field];
    	} else {
    		return null;
    	}
    }

    public function getCustomFields(): ?array
    {
    	return $this->customFields;
    }

    public function getExtras(): Collection
    {
        return $this->extras;
    }

    public function getIngredients()
    {
        return $this->ingredients;
    }

    public function getIsActive(): bool
    {
        return $this->isActive;
    }

    public function getIsDrink(): bool
    {
    	return $this->isDrink;
    }

    public function getMenuPosition(): int
    {
        return ($this->getMenuSection()->getPosition() * 100) + $this->getPosition();
    }

    public function getMenuSection(): MenuSection
    {
        return $this->menuSection;
    }

    public function getPosition(): ?int
    {
        return $this->position;
    }

    public function getPrice(): float
    {
        return $this->price;
    }

    public function getPriceUnit(): string
    {
        return $this->priceUnit->value;
    }

    public function getPrinters()
    {
        return $this->printers;
    }

    public function getTrackAvailableQuantity(): bool
    {
        return $this->trackAvailableQuantity;
    }

    /**
     * By two-letter ISO code. Two locales can share one (pt_PT, pt_BR), so this cannot identify a language:
     * new code takes the row through getTranslationFor(). Kept for the legacy screens that pass 'el' or 'en'.
     */
    public function getTranslation(string $language): ?MenuItemTranslation
    {
    	foreach($this->translations as $translation) {
    		if ($translation->getLanguage()->getIsoCode() == $language) {
    			return $translation;
    		}
    	}

    	return null;
    }

    /**
     * The translation belonging to this language row. Matching on the id also keeps a row left over from before
     * the ON DELETE RESTRICT foreign keys harmless: a lazy Language answers getId() without loading the missing
     * row, where getIsoCode() would raise EntityNotFoundException.
     */
    public function getTranslationFor(Language $language): ?MenuItemTranslation
    {
    	foreach ($this->translations as $translation) {
    		if ($translation->getLanguage()->getId() === $language->getId()) {
    			return $translation;
    		}
    	}

    	return null;
    }

    public function getTranslations(): Collection
    {
    	return $this->translations;
    }

    public function setAvailableQuantity(?int $availableQuantity): void
    {
        $this->availableQuantity = $availableQuantity;
    }

    public function setBarcode(?string $barcode): void
    {
        $this->barcode = $barcode;
    }

    public function getVatRate(): ?VatRate
    {
        return $this->vatRate;
    }

    public function setVatRate(?VatRate $vatRate): void
    {
        $this->vatRate = $vatRate;
    }

    public function setFiscalDepartment(?int $fiscalDepartment): void
    {
        $this->fiscalDepartment = $fiscalDepartment;
    }

    public function setCustomField($field, $value): void
    {
        $this->customFields[$field] = $value;
    }

    public function setCustomFields(?array $customFields): void
    {
    	$this->customFields = $customFields;
    }

    public function setExtras(Collection $extras): void 
    {
        $this->extras = $extras;
    }

    public function setIngredients(Collection $ingredients): void
    {
        $this->ingredients = $ingredients;
    }

    public function setIsActive(bool $isActive): void
    {
        $this->isActive = $isActive;
    }

    public function setIsDrink(bool $isDrink): void
    {
    	$this->isDrink = $isDrink;
    }

    public function setMenuSection(MenuSection $menuSection): void
    {
        $this->menuSection = $menuSection;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    public function setPrice(float $price): void
    {
        $this->price = $price;
    }

    public function setPriceUnit(PriceUnit $priceUnit): void
    {
        $this->priceUnit = $priceUnit;
    }

    public function setPrinters($printers): void
    {
        $this->printers = $printers;
    }

    public function setTrackAvailableQuantity(bool $trackAvailableQuantity): void
    {
        $this->trackAvailableQuantity = $trackAvailableQuantity;
    }

    public function setTranslations($translations): void
    {
    	$this->translations = $translations;
    }

    public function getInStock(): bool { return $this->inStock; }

    public function getRecipe(): ?Recipe
    {
        return $this->recipe;
    }

    public function setRecipe(?Recipe $recipe): void
    {
        $this->recipe = $recipe;
    }
    public function setInStock(bool $inStock): void { $this->inStock = $inStock; }

    /** @return Collection<int, OptionGroup> */
    public function getOptionGroups(): Collection { return $this->optionGroups; }
    public function setOptionGroups(Collection $optionGroups): void { $this->optionGroups = $optionGroups; }
    public function addOptionGroup(OptionGroup $group): void
    {
        $group->setMenuItem($this);
        $this->optionGroups[] = $group;
    }

    /** Extras that belong to no option group. @return Extra[] */
    public function getUngroupedExtras(): array
    {
        return array_values(array_filter($this->extras->toArray(), fn(Extra $e) => $e->getOptionGroup() === null));
    }

    /** The item's own printers, or the section's when the item has none. @return Printer[] */
    public function getEffectivePrinters(): array
    {
        $own = $this->printers instanceof Collection ? $this->printers->toArray() : (array) $this->printers;
        if ($own !== []) {
            return array_values($own);
        }
        return array_values($this->menuSection->getPrinters()->toArray());
    }
}
