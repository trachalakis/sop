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
}
