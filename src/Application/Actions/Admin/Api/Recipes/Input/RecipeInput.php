<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes\Input;

use Domain\Enums\RecipeKind;

final class RecipeInput
{
    /**
     * The smallest batch the page can mean. A float yield divides the batch cost, so a value like 1e-308
     * would overflow the per-unit cost to INF, which JSON refuses to encode — and the value is stored, so
     * every later read of that recipe would throw. 0.001 is the precision base quantities are kept at.
     */
    private const MIN_YIELD = 0.001;

    /** A batch of a million portions or base units is already past anything a kitchen means. */
    private const MAX_YIELD = 1000000.0;

    /** @var array<string, array{yield: float, unit: string}> what a new recipe of each kind starts at */
    private const DEFAULTS = [
        'dish' => ['yield' => 1.0, 'unit' => 'portion'],
        'prep' => ['yield' => 1000.0, 'unit' => 'g'],
    ];

    /**
     * Shape-checks the body. On update only the keys present in the body end up in `data`; on create
     * `kind`, `yield` and `yieldUnit` are always there (a missing key takes the kind's default, a present
     * one must be valid). `yieldUnit` is checked against the kind only when the body fixes the kind
     * (always on create); on update the action checks it against the stored kind.
     *
     * @return array{data: array, errors: array<string,string>}
     */
    public static function parse(array $body, bool $create): array
    {
        $data = [];
        $errors = [];

        if ($create || array_key_exists('name', $body)) {
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            if ($name === '' || mb_strlen($name) > 128) {
                $errors['name'] = 'Δώστε ένα όνομα (έως 128 χαρακτήρες)';
            } else {
                $data['name'] = $name;
            }
        }

        $kind = null;
        if ($create || array_key_exists('kind', $body)) {
            $raw = array_key_exists('kind', $body) ? $body['kind'] : RecipeKind::dish->value;
            $kind = is_string($raw) ? RecipeKind::tryFrom($raw) : null;
            if ($kind === null) {
                $errors['kind'] = 'Μη έγκυρος τύπος συνταγής';
            } else {
                $data['kind'] = $kind;
            }
        }

        if (array_key_exists('yield', $body)) {
            $yield = $body['yield'];
            if (!is_numeric($yield) || !is_finite((float) $yield) || (float) $yield < self::MIN_YIELD || (float) $yield > self::MAX_YIELD) {
                $errors['yield'] = 'Η απόδοση πρέπει να είναι από 0,001 έως 1.000.000';
            } else {
                $data['yield'] = (float) $yield;
            }
        }

        if (array_key_exists('yieldUnit', $body)) {
            $unit = $body['yieldUnit'];
            if (!is_string($unit) || !in_array($unit, self::allUnits(), true)) {
                $errors['yieldUnit'] = 'Μη έγκυρη μονάδα απόδοσης';
            } elseif ($kind !== null && !self::unitFits($kind, $unit)) {
                $errors['yieldUnit'] = self::unitMessage($kind);
            } else {
                $data['yieldUnit'] = $unit;
            }
        }

        if (array_key_exists('method', $body)) {
            $method = $body['method'];
            if ($method !== null && !is_string($method)) {
                $errors['method'] = 'Μη έγκυρη μέθοδος';
            } else {
                $trimmed = $method === null ? '' : trim($method);
                if (mb_strlen($trimmed) > 5000) {
                    $errors['method'] = 'Η μέθοδος δεν μπορεί να ξεπερνά τους 5000 χαρακτήρες';
                } else {
                    $data['method'] = $trimmed === '' ? null : $trimmed;
                }
            }
        }

        if ($create && $kind !== null) {
            $data['yield'] ??= self::defaultYield($kind);
            $data['yieldUnit'] ??= self::defaultUnit($kind);
        }
        return ['data' => $data, 'errors' => $errors];
    }

    public static function defaultYield(RecipeKind $kind): float
    {
        return self::DEFAULTS[$kind->value]['yield'];
    }

    public static function defaultUnit(RecipeKind $kind): string
    {
        return self::DEFAULTS[$kind->value]['unit'];
    }

    /** A dish is measured in portions, a preparation in g, ml or pieces. */
    public static function unitFits(RecipeKind $kind, string $unit): bool
    {
        return $kind === RecipeKind::dish ? $unit === 'portion' : in_array($unit, ['g', 'ml', 'pc'], true);
    }

    public static function unitMessage(RecipeKind $kind): string
    {
        return $kind === RecipeKind::dish
            ? 'Το πιάτο μετριέται σε μερίδες'
            : 'Η παρασκευή μετριέται σε g, ml ή τεμάχια';
    }

    /** @return string[] */
    private static function allUnits(): array
    {
        return ['g', 'ml', 'pc', 'portion'];
    }
}
