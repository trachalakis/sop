<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes\Input;

/** Body checks shared by the ingredient endpoints. */
final class IngredientInput
{
    public const QUANTITY_MESSAGE = 'Η ποσότητα πρέπει να είναι αριθμός από 0 έως 1.000.000';

    /** The quantity as a float, or null when the value is not a finite number between 0 and 1,000,000. */
    public static function quantity(mixed $value): ?float
    {
        if (!is_int($value) && !is_float($value) && !(is_string($value) && is_numeric($value))) {
            return null;
        }
        $quantity = (float) $value;
        return is_finite($quantity) && $quantity >= 0 && $quantity <= 1000000 ? $quantity : null;
    }

    /** What a new line starts at: 100 for a weight or volume, 1 for pieces. */
    public static function defaultQuantity(string $unit): float
    {
        return in_array($unit, ['g', 'ml'], true) ? 100.0 : 1.0;
    }

    /** A positive integer id given as an int or a string of digits, otherwise null. */
    public static function id(mixed $value): ?int
    {
        if (is_string($value) && ctype_digit($value) && strlen($value) <= 18) {
            $value = (int) $value;
        }
        return is_int($value) && $value > 0 ? $value : null;
    }
}
