<?php

declare(strict_types=1);

namespace Domain\Entities;

use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\PrintJobsRepository;
use Domain\Enums\PrintJobStatus;
use DateTimeImmutable;

#[ORM\Entity(repositoryClass: PrintJobsRepository::class)]
#[ORM\Table(name: 'print_jobs')]
class PrintJob
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    #[ORM\GeneratedValue]
    private int $id;

    #[ORM\Column(type: 'datetimetz_immutable', name: 'created_at')]
    private DateTimeImmutable $createdAt;

    #[ORM\Column(type: 'string', name: 'printer')]
    private string $printer;

    #[ORM\Column(type: 'string', enumType: PrintJobStatus::class, name: 'status')]
    private PrintJobStatus $status;

    #[ORM\Column(type: 'string', name: 'xml')]
    private string $xml;

    // Retry bookkeeping (spec 2026-10-29-printer-liveness 1.2), adapted from the ECR jobs.

    /** Incremented each time the job is handed to a device. */
    #[ORM\Column(type: 'integer', name: 'attempts', options: ['default' => 0])]
    private int $attempts = 0;

    /** When the job was last handed out. */
    #[ORM\Column(type: 'datetimetz_immutable', name: 'last_attempted_at', nullable: true)]
    private ?DateTimeImmutable $lastAttemptedAt = null;

    /** The device's own failure text. */
    #[ORM\Column(type: 'string', length: 255, name: 'error', nullable: true)]
    private ?string $error = null;

    public function getId()
    {
        return $this->id;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getPrinter(): string
    {
        return $this->printer;
    }
    
    public function getStatus(): string
    {
        return $this->status->value;
    }

    public function getXml(): string
    {
        return $this->xml;
    }

    public function setCreatedAt(DateTimeImmutable $createdAt): void
    {
        $this->createdAt = $createdAt;
    }

    public function setPrinter(string $printer): void
    {
        $this->printer = $printer;
    }

    public function setStatus(PrintJobStatus $status): void
    {
        $this->status = $status;
    }

    public function setXml(string $xml): void
    {
        $this->xml = $xml;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function setAttempts(int $attempts): void
    {
        $this->attempts = $attempts;
    }

    public function getLastAttemptedAt(): ?DateTimeImmutable
    {
        return $this->lastAttemptedAt;
    }

    public function setLastAttemptedAt(?DateTimeImmutable $lastAttemptedAt): void
    {
        $this->lastAttemptedAt = $lastAttemptedAt;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): void
    {
        $this->error = $error;
    }
}
