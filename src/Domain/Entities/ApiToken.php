<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\ApiTokensRepository;
use DateTimeImmutable;

#[ORM\Entity(repositoryClass: ApiTokensRepository::class)]
#[ORM\Table(name: 'api_tokens')]
class ApiToken
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: false)]
    private User $user;

    #[ORM\Column(type: 'string', name: 'token_hash', unique: true)]
    private string $tokenHash;

    #[ORM\Column(type: 'string', name: 'device_name', nullable: true)]
    private ?string $deviceName = null;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'last_used_at', nullable: true)]
    private ?DateTimeImmutable $lastUsedAt = null;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'expires_at')]
    private DateTimeImmutable $expiresAt;

    public function getId(): int { return $this->id; }

    public function getUser(): User { return $this->user; }
    public function setUser(User $user): void { $this->user = $user; }

    public function getTokenHash(): string { return $this->tokenHash; }
    public function setTokenHash(string $tokenHash): void { $this->tokenHash = $tokenHash; }

    public function getDeviceName(): ?string { return $this->deviceName; }
    public function setDeviceName(?string $deviceName): void { $this->deviceName = $deviceName; }

    public function getCreatedAt(): DateTimeImmutable { return $this->createdAt; }
    public function setCreatedAt(DateTimeImmutable $createdAt): void { $this->createdAt = $createdAt; }

    public function getLastUsedAt(): ?DateTimeImmutable { return $this->lastUsedAt; }
    public function setLastUsedAt(?DateTimeImmutable $lastUsedAt): void { $this->lastUsedAt = $lastUsedAt; }

    public function getExpiresAt(): DateTimeImmutable { return $this->expiresAt; }
    public function setExpiresAt(DateTimeImmutable $expiresAt): void { $this->expiresAt = $expiresAt; }
}
