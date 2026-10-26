<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\LanguagesRepository;

#[ORM\Entity(repositoryClass: LanguagesRepository::class)]
#[ORM\Table(name: 'languages')]
class Language
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'boolean', name: 'is_active')]
    private bool $isActive;

    #[ORM\Column(type: 'string', name: 'locale', unique: true)]
    private string $locale;

    #[ORM\Column(type: 'string', name: 'name', unique: true)]
    private string $name;

    #[ORM\Column(type: 'boolean', name: 'is_default', options: ['default' => false])]
    private bool $isDefault = false;

    #[ORM\Column(type: 'integer', name: 'position', options: ['default' => 0])]
    private int $position = 0;

    public function getId(): int
    {
        return $this->id;
    }

    public function getIsActive(): bool
    {
    	return $this->isActive;
    }

    public function getIsDefault(): bool
    {
    	return $this->isDefault;
    }

    public function getPosition(): int
    {
    	return $this->position;
    }

    public function getIsoCode(): string
    {
    	return self::isoCodeOf($this->locale);
    }

    /** The two-letter code of a locale string, for callers holding a bare locale rather than a row. */
    public static function isoCodeOf(string $locale): string
    {
    	return substr($locale, 0, 2);
    }

    public function getLocale(): string
    {
    	return $this->locale;
    }

    public function getName(): string
    {
    	return $this->name;
    }

    public function setIsActive(bool $isActive): void
    {
    	$this->isActive = $isActive;
    }

    public function setLocale(string $locale): void
    {
    	$this->locale = $locale;
    }

    public function setName(string $name): void
    {
    	$this->name = $name;
    }

    public function setIsDefault(bool $isDefault): void
    {
    	$this->isDefault = $isDefault;
    }

    public function setPosition(int $position): void
    {
    	$this->position = $position;
    }
}
