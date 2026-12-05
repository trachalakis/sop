<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\SuppliersRepository;

#[ORM\Entity(repositoryClass: SuppliersRepository::class)]
#[ORM\Table(name: 'suppliers')]
class Supplier
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(name: 'name', type: 'string', unique: true)]
    private string $name;

    #[ORM\Column(name: 'afm', type: 'string', length: 20, nullable: true, unique: true)]
    private ?string $afm = null;

    #[ORM\Column(name: 'telephone_number', type: 'string', nullable: true)]
    private ?string $telephone = null;

    #[ORM\Column(name: 'details', type: 'json', nullable: true)]
    private ?array $details = null;

    #[ORM\Column(name: 'contact_person', type: 'string', length: 128, nullable: true)]
    private ?string $contactPerson = null;

    #[ORM\Column(name: 'email_address', type: 'string', length: 128, nullable: true)]
    private ?string $email = null;

    #[ORM\Column(name: 'delivery_days', type: 'json', nullable: true)]
    private ?array $deliveryDays = null;

    #[ORM\Column(name: 'note', type: 'string', length: 255, nullable: true)]
    private ?string $note = null;

    #[ORM\Column(type: 'boolean', name: 'is_active')]
    private bool $isActive = true;

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTelephoneNumber(): ?string
    {
        return $this->telephone;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function setTelephone(?string $telephone): void
    {
        $this->telephone = $telephone;
    }

    public function getDetails(): ?array
    {
        return $this->details;
    }

    public function setDetails(?array $details): void
    {
        $this->details = $details;
    }

    public function getAfm(): ?string
    {
        return $this->afm;
    }

    public function setAfm(?string $afm): void
    {
        $this->afm = $afm;
    }

    public function getContactPerson(): ?string
    {
        return $this->contactPerson;
    }

    public function setContactPerson(?string $contactPerson): void
    {
        $this->contactPerson = $contactPerson;
    }

    public function getEmail(): ?string
    {
        return $this->email;
    }

    public function setEmail(?string $email): void
    {
        $this->email = $email;
    }

    /** @return int[] ISO weekdays, Monday = 1; empty when unset */
    public function getDeliveryDays(): array
    {
        return $this->deliveryDays ?? [];
    }

    /** @param int[] $deliveryDays */
    public function setDeliveryDays(array $deliveryDays): void
    {
        $this->deliveryDays = $deliveryDays;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): void
    {
        $this->note = $note;
    }

    public function getIsActive(): bool
    {
        return $this->isActive;
    }

    public function setIsActive(bool $isActive): void
    {
        $this->isActive = $isActive;
    }
}
