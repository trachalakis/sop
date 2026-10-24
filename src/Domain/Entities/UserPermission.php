<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\UserPermissionsRepository;

#[ORM\Entity(repositoryClass: UserPermissionsRepository::class)]
#[ORM\Table(name: 'user_permissions')]
class UserPermission
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    /**
     * Nullable because simple_array writes an empty list as NULL; DBAL reads NULL back as [].
     */
    #[ORM\Column(type: 'simple_array', name: 'allowed_roles', nullable: true)]
    private array $allowedRoles;

    #[ORM\Column(type: 'string', name: 'path')]
    private string $path;

    public function getId(): int
    {
        return $this->id;
    }

    public function getAllowedRoles(): array
    {
        // simple_array reads '' as [''], one phantom role name; a row with no roles is [] however it was written.
        return array_values(array_filter($this->allowedRoles, fn($name) => $name !== ''));
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function setAllowedRoles(array $allowedRoles)
    {
        $this->allowedRoles = array_values(array_filter($allowedRoles));
    }

    public function setPath(string $path)
    {
        $this->path = $path;
    }
}