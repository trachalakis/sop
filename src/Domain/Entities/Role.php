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
     * isWaiter(), RoleAuthorizer::ORDERS_ROLES and the Shopping Lists app's role gate
     * (UserRole::shoppingListsManager = 'shopping_lists_manager') compare against them as literals, so these rows
     * can be neither renamed nor deleted. A code literal belongs here, not in a second list: both refusals are
     * wanted for it, and this one list already reaches the API's `reserved` flag and the page's `reservedRoles`
     * prop. The in-use guard is
     * no protection, since clearing a role's permission rows in the matrix releases it. (The Staff page enforces
     * this; the run-once repair migration keeps its own file-local copy.)
     */
    public const RESERVED_NAMES = ['owner', 'manager', 'employee', 'terminal', 'waiter', 'shopping_lists_manager'];

    /** The hard-wired role of the account the install was set up with. Never granted or shown on the Staff page. */
    public const OWNER = 'owner';

    /** An ordinary, grantable role that opens everything the owner does — except the owner's own account. */
    public const MANAGER = 'manager';

    /**
     * The roles no permission row limits: they pass every check before a row is read. The one list PermissionRule,
     * User::hasRole(), the sign-in redirect, the orders API gate and the permission matrix all read.
     */
    public const ALL_ACCESS = [self::OWNER, self::MANAGER];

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
