<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\ForecastExcludedDaysRepository;

/**
 * A trading day the owner has told the forecast to ignore as history (a private event, a closure, a rained-out
 * night). Spec `2026-12-07-forecast-page-design`, "Exclude a day". The day still shows its own figures on the
 * Forecast page; it only stops feeding the base, trend, tuning, range and accuracy.
 *
 * `day` is the Athens trading day (05:00 rule) and the primary key. It is mapped as a `Y-m-d` **string**, not a
 * `date_immutable`: Doctrine keys its identity map by casting the identifier to a string, which a DateTimeImmutable
 * cannot survive. The column itself is a real `DATE`; Postgres reads and writes the ISO string form unchanged.
 */
#[ORM\Entity(repositoryClass: ForecastExcludedDaysRepository::class)]
#[ORM\Table(name: 'forecast_excluded_days')]
class ForecastExcludedDay
{
    public const NOTE_MAX = 255;

    #[ORM\Id]
    #[ORM\Column(type: 'string', name: 'day')]
    private string $day;

    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $note;

    // `datetimetz` (the lenient override), not `datetimetz_immutable`: the column defaults to now(), whose
    // microseconds the strict immutable parser refuses on read.
    #[ORM\Column(type: 'datetimetz', name: 'created_at')]
    private DateTimeInterface $createdAt;

    public function __construct(string $day, ?string $note, DateTimeImmutable $createdAt)
    {
        $this->day = $day;
        $this->note = $note;
        $this->createdAt = \DateTime::createFromImmutable($createdAt);
    }

    /** 'Y-m-d' */
    public function getDay(): string
    {
        return $this->day;
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): void
    {
        $this->note = $note;
    }

    public function getCreatedAt(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->createdAt);
    }
}
