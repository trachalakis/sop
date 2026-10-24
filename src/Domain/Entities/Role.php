<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\RolesRepository;

#[ORM\Entity(repositoryClass: RolesRepository::class)]
#[ORM\Table(name: 'roles')]
class Role
{
    /**
     * Role names the code itself depends on: Login, the Authorization middleware, User::isEmployee() /
     * isWaiter() and RoleAuthorizer::ORDERS_ROLES compare against them as literals, so these rows can be
     * neither renamed nor deleted. (The Staff page enforces this; the run-once repair migration keeps its
     * own file-local copy.)
     */
    public const RESERVED_NAMES = ['webmaster', 'employee', 'terminal', 'waiter'];

    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'string', name: 'name', unique: true)]
    private string $name;

    #[ORM\Column(type: 'string', name: 'label')]
    private string $label;

    #[ORM\Column(type: 'float', name: 'minimum_man_hours', nullable: true)]
    private ?float $minimumManHours;

    public function __construct(string $name, string $label, ?float $minimumManHours = null)
    {
        $this->setName($name);
        $this->setLabel($label);
        $this->setMinimumManHours($minimumManHours);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function isReserved(): bool
    {
        return in_array($this->name, self::RESERVED_NAMES, true);
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function setLabel(string $label): void
    {
        $this->label = $label;
    }

    public function getMinimumManHours(): ?float
    {
        return $this->minimumManHours;
    }

    public function setMinimumManHours(?float $minimumManHours): void
    {
        $this->minimumManHours = $minimumManHours;
    }
}
