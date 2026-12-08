<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\OrderPaymentsRepository;

/**
 * One payment taken on a table. Money columns are NUMERIC(10,2) mapped as decimal strings and exposed only as
 * integer cents, so no float ever carries an amount. A voided payment keeps its row and stops counting.
 */
#[ORM\Entity(repositoryClass: OrderPaymentsRepository::class)]
#[ORM\Table(name: 'order_payments')]
class OrderPayment
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\ManyToOne(targetEntity: Order::class, inversedBy: 'payments')]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id', nullable: false, onDelete: 'CASCADE')]
    private Order $order;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, name: 'amount')]
    private string $amount = '0.00';

    /** 'cash' | 'card' | 'other' */
    #[ORM\Column(type: 'string', length: 8, name: 'method')]
    private string $method = 'cash';

    #[ORM\Column(type: 'integer', name: 'family', nullable: true)]
    private ?int $family = null;

    #[ORM\Column(type: 'integer', name: 'share_index', nullable: true)]
    private ?int $shareIndex = null;

    #[ORM\Column(type: 'integer', name: 'share_count', nullable: true)]
    private ?int $shareCount = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, name: 'share_base', nullable: true)]
    private ?string $shareBase = null;

    #[ORM\Column(type: 'decimal', precision: 10, scale: 2, name: 'tendered', nullable: true)]
    private ?string $tendered = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'user_id', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $user = null;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'voided_at', nullable: true)]
    private ?DateTimeImmutable $voidedAt = null;

    #[ORM\ManyToOne(targetEntity: User::class)]
    #[ORM\JoinColumn(name: 'voided_by', referencedColumnName: 'id', nullable: true, onDelete: 'SET NULL')]
    private ?User $voidedBy = null;

    public static function toCents(?string $value): ?int
    {
        return $value === null ? null : (int) round(((float) $value) * 100);
    }

    public static function fromCents(?int $cents): ?string
    {
        if ($cents === null) {
            return null;
        }
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);

        return sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getOrder(): Order
    {
        return $this->order;
    }

    public function setOrder(Order $order): void
    {
        $this->order = $order;
    }

    public function getAmountCents(): int
    {
        return (int) self::toCents($this->amount);
    }

    public function setAmountCents(int $cents): void
    {
        $this->amount = (string) self::fromCents($cents);
    }

    public function getMethod(): string
    {
        return $this->method;
    }

    public function setMethod(string $method): void
    {
        $this->method = $method;
    }

    public function getFamily(): ?int
    {
        return $this->family;
    }

    public function setFamily(?int $family): void
    {
        $this->family = $family;
    }

    public function getShareIndex(): ?int
    {
        return $this->shareIndex;
    }

    public function setShareIndex(?int $shareIndex): void
    {
        $this->shareIndex = $shareIndex;
    }

    public function getShareCount(): ?int
    {
        return $this->shareCount;
    }

    public function setShareCount(?int $shareCount): void
    {
        $this->shareCount = $shareCount;
    }

    public function getShareBaseCents(): ?int
    {
        return self::toCents($this->shareBase);
    }

    public function setShareBaseCents(?int $cents): void
    {
        $this->shareBase = self::fromCents($cents);
    }

    public function getTenderedCents(): ?int
    {
        return self::toCents($this->tendered);
    }

    public function setTenderedCents(?int $cents): void
    {
        $this->tendered = self::fromCents($cents);
    }

    public function getUser(): ?User
    {
        return $this->user;
    }

    public function setUser(?User $user): void
    {
        $this->user = $user;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function getVoidedAt(): ?DateTimeImmutable
    {
        return $this->voidedAt;
    }

    public function getVoidedBy(): ?User
    {
        return $this->voidedBy;
    }

    public function isVoided(): bool
    {
        return $this->voidedAt !== null;
    }

    public function void(DateTimeImmutable $at, ?User $by): void
    {
        $this->voidedAt = $at;
        $this->voidedBy = $by;
    }
}
