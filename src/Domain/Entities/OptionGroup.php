<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/** A group of choices (extras) on a menu item, or a default group on a section. */
#[ORM\Entity]
#[ORM\Table(name: 'option_groups')]
class OptionGroup
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'string', name: 'title', length: 128)]
    private string $title;

    #[ORM\Column(type: 'boolean', name: 'is_required')]
    private bool $isRequired = false;

    #[ORM\Column(type: 'integer', name: 'max_choices')]
    private int $maxChoices = 1;

    #[ORM\Column(type: 'integer', name: 'position')]
    private int $position = 0;

    #[ORM\ManyToOne(targetEntity: MenuItem::class, inversedBy: 'optionGroups')]
    #[ORM\JoinColumn(name: 'menu_item_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?MenuItem $menuItem = null;

    #[ORM\ManyToOne(targetEntity: MenuSection::class, inversedBy: 'optionGroups')]
    #[ORM\JoinColumn(name: 'menu_section_id', referencedColumnName: 'id', nullable: true, onDelete: 'CASCADE')]
    private ?MenuSection $menuSection = null;

    #[ORM\OneToMany(targetEntity: Extra::class, mappedBy: 'optionGroup', cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\OrderBy(['position' => 'ASC', 'id' => 'ASC'])]
    private Collection $choices;

    public function __construct()
    {
        $this->choices = new ArrayCollection();
    }

    public function getId(): int { return $this->id; }
    public function getTitle(): string { return $this->title; }
    public function setTitle(string $title): void { $this->title = $title; }
    public function getIsRequired(): bool { return $this->isRequired; }
    public function setIsRequired(bool $isRequired): void { $this->isRequired = $isRequired; }
    public function getMaxChoices(): int { return $this->maxChoices; }
    public function setMaxChoices(int $maxChoices): void { $this->maxChoices = $maxChoices; }
    public function getPosition(): int { return $this->position; }
    public function setPosition(int $position): void { $this->position = $position; }
    public function getMenuItem(): ?MenuItem { return $this->menuItem; }
    public function setMenuItem(?MenuItem $menuItem): void { $this->menuItem = $menuItem; }
    public function getMenuSection(): ?MenuSection { return $this->menuSection; }
    public function setMenuSection(?MenuSection $menuSection): void { $this->menuSection = $menuSection; }

    /** @return Collection<int, Extra> */
    public function getChoices(): Collection { return $this->choices; }

    public function addChoice(Extra $extra): void
    {
        $extra->setOptionGroup($this);
        $this->choices[] = $extra;
    }

    public function getOwner(): MenuItem|MenuSection
    {
        return $this->menuItem ?? $this->menuSection;
    }
}
