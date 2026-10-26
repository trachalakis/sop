<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity(repositoryClass: 'Domain\Repositories\PoStringsRepository')]
#[ORM\Table(name: 'po_strings')]
class PoString
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'boolean', name: 'is_active')]
    private bool $isActive;

    #[ORM\Column(type: 'string', name: 'label')]
    private string $label;

    /** @var Collection<int, PoStringTranslation> */
    #[ORM\OneToMany(targetEntity: PoStringTranslation::class, mappedBy: 'poString')]
    private Collection $translations;

    public function __construct()
    {
        $this->translations = new ArrayCollection();
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getIsActive(): bool
    {
    	return $this->isActive;
    }

    public function getLabel(): string
    {
    	return $this->label;
    }

    /** @return Collection<int, PoStringTranslation> */
    public function getTranslations(): Collection
    {
    	return $this->translations;
    }

    public function setIsActive(bool $isActive): void
    {
    	$this->isActive = $isActive;
    }

    public function setLabel(string $label): void
    {
    	$this->label = $label;
    }
}