<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use Doctrine\ORM\Mapping as ORM;
use Domain\Enums\PrinterRole;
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

    /**
     * A label for how the Printers page groups this printer. It never writes `is_receipt_printer` or
     * `is_utility_printer`; see PrinterRole. getRole() agrees with the boolean, so read it through that, never the property.
     */
    #[ORM\Column(type: 'string', length: 16, name: 'role', enumType: PrinterRole::class, options: ['default' => 'kitchen'])]
    private PrinterRole $role = PrinterRole::kitchen;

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

    /**
     * The role this printer reports. `bill` iff `is_receipt_printer`, in both directions, enforced HERE so that no
     * caller can see an illegal pair: a receipt printer is `bill` whatever `role` holds (a legacy page can change the
     * boolean without touching the column), and a stored `bill` on a printer that is not a receipt printer is
     * reported as `kitchen`. setRole() normalises the same way on write, so a row loaded from a database that legacy pages edited is the only way to meet a disagreeing pair, and this accessor still reports the legal one.
     */
    public function getRole(): PrinterRole
    {
        if ($this->isReceiptPrinter) {
            return PrinterRole::bill;
        }

        return $this->role === PrinterRole::bill ? PrinterRole::kitchen : $this->role;
    }

    /**
     * Stores the label, normalised toward `is_receipt_printer` so the column, DQL, GROUP BY and getRole() all agree:
     * `bill` when this is a receipt printer whatever was asked for, and `kitchen` in place of a `bill` asked for on a
     * printer that is not one. The normalisation only ever moves `role` toward the boolean. It writes neither
     * `is_receipt_printer` nor `is_utility_printer`; see PrinterRole.
     */
    public function setRole(PrinterRole $role): void
    {
        if ($this->isReceiptPrinter) {
            $this->role = PrinterRole::bill;

            return;
        }

        $this->role = $role === PrinterRole::bill ? PrinterRole::kitchen : $role;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * Whether this printer prints bills, which is the one legacy boolean a role genuinely backs.
     *
     * It replaces `setHasReceiptPrinter()`, which assigned `$this->hasReceiptPrinter` -- a DYNAMIC property, not
     * the typed one -- so `isReceiptPrinter` stayed uninitialised, Doctrine sent NULL into `is_receipt_printer NOT
     * NULL` and every `/admin/printers/create` was a 500 (spec 2026-10-30-printers-page-design 1.6).
     *
     * **Call it before the first setRole(), and on a new printer call it at all.** `setRole()` and `getRole()` both
     * READ this property, so on a bare `new Printer()` they throw on an uninitialised property rather than
     * answering; the write path (`Api\Printers\PrinterInput`) sets the boolean first for exactly that reason.
     *
     * It never touches `is_utility_printer`, and nothing may derive that flag from a role: the shopping-lists app
     * picks its printer with it (ShoppingListsApp\UpdateShoppingList.php:57-58) and the live `Pass` is the one it
     * finds. `PrinterInput` is the only writer of this pair, and it keeps `role = bill` iff this boolean; a row
     * that disagrees -- written by a legacy page, or before the column existed -- is still reported legally,
     * because getRole() reads the boolean rather than the column.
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
