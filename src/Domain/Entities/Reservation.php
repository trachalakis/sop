<?php

declare(strict_types=1);

namespace Domain\Entities;

use Datetime;
use Doctrine\ORM\Mapping as ORM;
use Domain\Enums\ReservationStatus;
use Domain\Repositories\ReservationsRepository;

#[ORM\Entity(repositoryClass: ReservationsRepository::class)]
#[ORM\Table(name: 'reservations')]
class Reservation
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'integer', name: 'adults')]
    private int $adults;

    #[ORM\Column(type: 'datetime', name: 'created_at')]
    private Datetime $createdAt;

    #[ORM\Column(type: 'datetime', name: 'date_time')]
    private Datetime $dateTime;

    #[ORM\Column(type: 'string', name: 'email_address')]
    private ?string $emailAddress;

    #[ORM\Column(type: 'string', name: 'comments')]
    private ?string $comments;

    #[ORM\Column(type: 'boolean', name: 'is_table_locked')]
    private bool $isTableLocked;

    #[ORM\Column(type: 'integer', name: 'minors')]
    private int $minors;

    #[ORM\Column(type: 'string', name: 'name')]
    private string $name;

    #[ORM\Column(type: 'string', name: 'status')]
    private string $status;

    #[ORM\Column(type: 'simple_array', name: 'tables')]
    private array $tables;

    #[ORM\Column(type: 'string', name: 'telephone_number')]
    private string $telephoneNumber;

    #[ORM\Column(type: 'integer', name: 'duration_minutes', options: ['default' => 120])]
    private int $durationMinutes = 120;

    #[ORM\Column(type: 'string', length: 255, name: 'customer_requests', nullable: true)]
    private ?string $customerRequests = null;

    public function getId(): int
    {
        return $this->id;
    }

	public function getAdults(): int
    {
    	return $this->adults;
    }

    public function getCreatedAt(): Datetime
    {
        return $this->createdAt;
    }

    public function getDateTime(): Datetime
    {
        return $this->dateTime;
    }

    public function getEmailAddress(): ?string
    {
        return $this->emailAddress;
    }

    public function getComments(): ?string
    {
        return $this->comments;
    }

    public function getIsTableLocked(): bool
    {
        return $this->isTableLocked;
    }

    public function getMinors(): int
    {
    	return $this->minors;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getStatus(): string
    {
    	return $this->status;
    }

    public function getStatusEnum(): ReservationStatus
    {
        return ReservationStatus::fromLegacy($this->status ?? null);
    }

    public function setStatusEnum(ReservationStatus $status): void
    {
        $this->status = $status->value;
    }

    public function getDurationMinutes(): int
    {
        return $this->durationMinutes;
    }

    public function setDurationMinutes(int $durationMinutes): void
    {
        $this->durationMinutes = $durationMinutes;
    }

    public function getCustomerRequests(): ?string
    {
        return $this->customerRequests;
    }

    public function setCustomerRequests(?string $customerRequests): void
    {
        $this->customerRequests = $customerRequests;
    }

    /**
     * The booked table names, as a clean list.
     *
     * The column is a `simple_array` (comma-separated names), but about 2,200 historic rows hold a PHP-serialized
     * string instead (`a:1:{i:0;s:2:"41";}`, `N;`), which `simple_array` reads as one nonsense "name". Such a row
     * has no recoverable table list, so any value carrying a character a table name never holds (`{ } ; "`) yields
     * `[]` as a whole -- never a half-decoded list. NULL, empty and blank entries yield nothing either.
     *
     * @return string[]
     */
    public function getTables(): array
    {
        $names = [];
        foreach ($this->tables ?? [] as $entry) {
            $name = trim((string) $entry);
            if ($name === '') {
                continue;
            }
            if (preg_match('/[{};"]/', $name) === 1) {
                return [];
            }
            $names[] = $name;
        }

        return $names;
    }

    public function getTelephonenumber(): string
    {
    	return $this->telephoneNumber;
    }

    public function setAdults(int $adults): void
    {
    	$this->adults = $adults;
    }

    public function setCreatedAt(Datetime $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function setDateTime(Datetime $dateTime): void
    {
        $this->dateTime = $dateTime;
    }

    public function setEmailAddress(?string $emailAddress): void
    {
        $this->emailAddress = $emailAddress;
    }

    public function setComments(?string $comments): void
    {
        $this->comments = $comments;
    }

    public function setIsTableLocked(bool $isTableLocked): void
    {
        $this->isTableLocked = $isTableLocked;
    }

    public function setMinors(int $minors): void
    {
    	$this->minors = $minors;
    }

	public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function setStatus(string $status): void
    {
    	$this->status = $status;
    }

    public function setTables(array $tables): void
    {
        $this->tables = $tables;
    }

    public function setTelephoneNumber(string $telephoneNumber): void
    {
    	$this->telephoneNumber = $telephoneNumber;
    }
}