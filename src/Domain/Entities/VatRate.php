<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\VatRatesRepository;

/**
 * One VAT rate the restaurant applies (e.g. «Φαγητό» 13%). The owner lists them on the Settings page (Money tab);
 * a menu item names one of them, or none. Written only through `Application\Services\Settings\VatRates`.
 */
#[ORM\Entity(repositoryClass: VatRatesRepository::class)]
#[ORM\Table(name: 'vat_rates')]
class VatRate
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'string', length: 64)]
    private string $name;

    /** The percentage as PostgreSQL's NUMERIC(5,2) hands it over: a string such as "13.00". */
    #[ORM\Column(type: 'decimal', precision: 5, scale: 2)]
    private string $rate;

    #[ORM\Column(type: 'integer')]
    private int $position = 0;

    public function __construct(string $name, float $rate, int $position = 0)
    {
        $this->name = $name;
        $this->setRate($rate);
        $this->position = $position;
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /** The percentage, e.g. 13.0 or 13.5. */
    public function getRate(): float
    {
        return (float) $this->rate;
    }

    public function setRate(float $rate): void
    {
        $this->rate = number_format($rate, 2, '.', '');
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }
}
