<?php

declare(strict_types=1);

namespace Domain\Enums;

enum SupplyUnit: string
{
    case kg = 'kg';
    case liters = 'liters';
    case item = 'item';
    case carton = 'carton';
    case crate = 'crate';
    case bottle = 'bottle';
    case pack = 'pack';

    /** @return array<string, string> value => Greek label, in display order */
    public static function labels(): array
    {
        return [
            self::kg->value => 'Κιλό',
            self::liters->value => 'Λίτρο',
            self::item->value => 'Τεμάχιο',
            self::carton->value => 'Κιβώτιο',
            self::crate->value => 'Τελάρο',
            self::bottle->value => 'Μπουκάλι',
            self::pack->value => 'Πακέτο',
        ];
    }

    /**
     * What one purchase unit obviously contains, as [base unit, base quantity]; null for the pack-style
     * units (carton, crate, bottle, pack), whose contents only the owner knows. Matches the defaults of
     * migrations/add_recipe_kind_menu_item_link_and_base_units.php.
     *
     * @return array{0: string, 1: float}|null
     */
    public function defaultBase(): ?array
    {
        return match ($this) {
            self::kg => ['g', 1000.0],
            self::liters => ['ml', 1000.0],
            self::item => ['pc', 1.0],
            default => null,
        };
    }
}
