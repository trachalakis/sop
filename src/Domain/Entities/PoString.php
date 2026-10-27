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

    /**
     * Whitespace collapsed and trimmed: the key a label is looked up by.
     *
     * The implementation lives here, beside the column, because `po_strings.label` carries a UNIQUE index on the
     * RAW value while Translator keys its catalogue on this normalised form. Two rows differing only in whitespace
     * would otherwise both be accepted, and the strings editor would show two rows for one string with only one of
     * them able to resolve. `Translator::normalise()` delegates here, so there is exactly one implementation.
     */
    public static function normaliseLabel(string $label): string
    {
    	return trim(preg_replace('/\s+/', ' ', $label));
    }

    /** Normalised on the way in, so the unique index and the lookup key agree whatever the caller passes. */
    public function setLabel(string $label): void
    {
    	$this->label = self::normaliseLabel($label);
    }
}