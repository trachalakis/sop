<?php

declare(strict_types=1);

namespace Application\Services\Settings;

use DateTimeImmutable;
use DateTimeZone;
use Domain\Entities\Setting;
use Domain\Repositories\SettingsRepository;

/**
 * The one door to the restaurant-wide settings, for readers and writers alike. A section is one row of JSON in
 * `settings`; what it may hold is {@see SettingsSchema}'s business.
 *
 *   $store->get('reservations')['length']   // always a valid value: the stored one, or the default
 */
final class SettingsStore
{
    public function __construct(private SettingsRepository $rows)
    {
    }

    /** @return array<string, mixed> every field of the section; defaults where nothing (valid) is stored */
    public function get(string $section): array
    {
        $row = $this->rows->find($section);

        return SettingsSchema::resolve($section, $row === null ? [] : $row->getData());
    }

    /** @return array<string, array<string, mixed>> every section, by name */
    public function all(): array
    {
        $all = [];
        foreach (SettingsSchema::sections() as $section) {
            $all[$section] = $this->get($section);
        }

        return $all;
    }

    /**
     * Replace a whole section. Nothing is written unless every field is valid.
     *
     * @return array<string, string> the refusals by field; empty when saved
     */
    public function save(string $section, array $input, ?DateTimeImmutable $now = null): array
    {
        [$values, $errors] = SettingsSchema::validate($section, $input);
        if ($errors !== []) {
            return $errors;
        }

        $now ??= new DateTimeImmutable('now', new DateTimeZone('Europe/Athens'));
        $row = $this->rows->find($section);
        if ($row === null) {
            $row = new Setting($section, $values, $now);
        } else {
            $row->replace($values, $now);
        }
        $this->rows->save($row);

        return [];
    }
}
