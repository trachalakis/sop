<?php

declare(strict_types=1);

namespace Domain\Entities;

use DateTimeImmutable;
use DateTimeInterface;
use Doctrine\ORM\Mapping as ORM;
use Domain\Repositories\SettingsRepository;

/**
 * One section of the restaurant-wide settings (e.g. `reservations`) as a JSON object of its fields. Read and written
 * only through `Application\Services\Settings\SettingsStore`, which validates against `SettingsSchema`.
 */
#[ORM\Entity(repositoryClass: SettingsRepository::class)]
#[ORM\Table(name: 'settings')]
class Setting
{
    #[ORM\Id]
    #[ORM\Column(type: 'string', length: 64)]
    private string $section;

    #[ORM\Column(type: 'json')]
    private array $data;

    #[ORM\Column(type: 'datetimetz', name: 'updated_at')]
    private DateTimeInterface $updatedAt;

    public function __construct(string $section, array $data, DateTimeImmutable $now)
    {
        $this->section = $section;
        $this->data = $data;
        $this->updatedAt = \DateTime::createFromImmutable($now);
    }

    public function getSection(): string
    {
        return $this->section;
    }

    public function getData(): array
    {
        return $this->data;
    }

    public function replace(array $data, DateTimeImmutable $now): void
    {
        $this->data = $data;
        $this->updatedAt = \DateTime::createFromImmutable($now);
    }

    public function getUpdatedAt(): DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->updatedAt);
    }
}
