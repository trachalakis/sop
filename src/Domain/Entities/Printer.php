<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Domain\Enums\PrinterType;
use Domain\Repositories\PrintersRepository;

#[ORM\Entity(repositoryClass: PrintersRepository::class)]
#[ORM\Table(name: 'printers')]
class Printer
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'boolean', name: 'is_receipt_printer')]
    private bool $isReceiptPrinter;

    #[ORM\Column(type: 'boolean', name: 'is_active')]
    private bool $isActive;

    #[ORM\Column(type: 'string', name: 'name', unique: true)]
    private string $name;

    #[ORM\Column(type: 'string', name: 'printer_address')]
    private ?string $printerAddress;

    #[ORM\Column(type: 'string', enumType: PrinterType::class, name: 'printer_type', nullable: false)]
    private PrinterType $printerType;

    #[ORM\Column(type: 'boolean', name: 'is_utility_printer')]
    private bool $isUtilityPrinter = false;

    // Health (spec 2026-10-29-printer-liveness 1.2). All nullable: "we have never heard from this device" is a real
    // and common state, so every one of them reads null until the device first polls.

    /** The last GetRequest from this printer's device. */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'last_poll_at', nullable: true)]
    private ?DateTimeImmutable $lastPollAt = null;

    /** The last SetStatus from this printer's device. */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'last_seen_at', nullable: true)]
    private ?DateTimeImmutable $lastSeenAt = null;

    /** The worst severity in that payload, e.g. INFO, WARNING, ERROR. */
    #[ORM\Column(type: 'string', length: 32, name: 'last_status', nullable: true)]
    private ?string $lastStatus = null;

    /** The device's own text for the worst non-INFO entry. */
    #[ORM\Column(type: 'string', length: 255, name: 'last_error', nullable: true)]
    private ?string $lastError = null;

    /** Every GetRequest, for the poll-interval measurement of spec 1.1. */
    #[ORM\Column(type: 'integer', name: 'poll_count', options: ['default' => 0])]
    private int $pollCount = 0;

    /** Set on the first poll and never updated: the measurement reads zero if this moves. */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'poll_counting_since', nullable: true)]
    private ?DateTimeImmutable $pollCountingSince = null;

    public function getId(): int
    {
        return $this->id;
    }

    public function getIsReceiptPrinter(): bool
    {
        return $this->isReceiptPrinter;
    }

    public function getIsActive(): bool
    {
        return $this->isActive;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getPrinterType(): string
    {
        return $this->printerType->value;
    }

    public function getPrinterAddress(): ?string
    {
        return $this->printerAddress;
    }

    public function getIsUtilityPrinter(): bool
    {
        return $this->isUtilityPrinter;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * Whether this printer prints bills and receipts. It genuinely changes what comes out of the device:
     * `receipt-canvas.js` branches on it for which order entries print, whether prices print and whether a total does.
     *
     * Required on a new printer: it replaces `setHasReceiptPrinter()`, which assigned a DYNAMIC property rather than
     * the typed one, so `isReceiptPrinter` stayed uninitialised and every create was a 500 (spec
     * 2026-10-30-printers-page-design 1.6). It is independent of `is_utility_printer`, which the shopping-lists app
     * reads (ShoppingListsApp\UpdateShoppingList.php:57-58).
     */
    public function setIsReceiptPrinter(bool $isReceiptPrinter): void
    {
        $this->isReceiptPrinter = $isReceiptPrinter;
    }

    public function setIsActive(bool $isActive): void
    {
        $this->isActive = $isActive;
    }

    public function setPrinterAddress(?string $printerAddress): void
    {
        $this->printerAddress = $printerAddress;
    }

    public function setPrinterType(PrinterType $printerType): void
    {
        $this->printerType = $printerType;
    }

    public function setIsUtilityPrinter(bool $isUtilityPrinter): void
    {
        $this->isUtilityPrinter = $isUtilityPrinter;
    }

    public function getLastPollAt(): ?DateTimeImmutable
    {
        return $this->lastPollAt;
    }

    public function setLastPollAt(?DateTimeImmutable $lastPollAt): void
    {
        $this->lastPollAt = $lastPollAt;
    }

    public function getLastSeenAt(): ?DateTimeImmutable
    {
        return $this->lastSeenAt;
    }

    public function setLastSeenAt(?DateTimeImmutable $lastSeenAt): void
    {
        $this->lastSeenAt = $lastSeenAt;
    }

    public function getLastStatus(): ?string
    {
        return $this->lastStatus;
    }

    public function setLastStatus(?string $lastStatus): void
    {
        $this->lastStatus = $lastStatus;
    }

    public function getLastError(): ?string
    {
        return $this->lastError;
    }

    public function setLastError(?string $lastError): void
    {
        $this->lastError = $lastError;
    }

    public function getPollCount(): int
    {
        return $this->pollCount;
    }

    public function setPollCount(int $pollCount): void
    {
        $this->pollCount = $pollCount;
    }

    public function getPollCountingSince(): ?DateTimeImmutable
    {
        return $this->pollCountingSince;
    }

    public function setPollCountingSince(?DateTimeImmutable $pollCountingSince): void
    {
        $this->pollCountingSince = $pollCountingSince;
    }
}
