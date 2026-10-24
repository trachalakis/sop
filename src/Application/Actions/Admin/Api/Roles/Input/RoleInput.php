<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Roles\Input;

use Domain\Entities\Role;

final class RoleInput
{
    public const MAX_LABEL = 80;
    public const MAX_HOURS = 1000;
    public const NAME_INVALID = 'Το όνομα πρέπει να ξεκινά με λατινικό γράμμα και να περιέχει μόνο πεζά λατινικά γράμματα, ψηφία και κάτω παύλες (2 έως 41 χαρακτήρες)';

    /**
     * Shape-checks the body. On update only the keys present in the body end up in `data`; a present key
     * must validate (`null` is accepted only where it clears a value: `minimumManHours`).
     *
     * `data` keys: name (a slug, not trimmed: it is an identifier), label, minimumManHours (?float).
     * Uniqueness of `name` needs the database and is checked by RoleGuards::nameErrors().
     *
     * `minimumManHours`: absent on create means no target, absent on update means unchanged. A present value
     * must be a JSON number from 0 to 1000, or `null` to clear the target.
     *
     * @return array{data: array, errors: array<string,string>}
     */
    public static function parse(array $body, bool $create): array
    {
        $data = [];
        $errors = [];

        if ($create || array_key_exists('name', $body)) {
            $name = $body['name'] ?? null;
            // \z, not $: "bar\n" would otherwise pass.
            if (!is_string($name) || preg_match('/^[a-z][a-z0-9_]{1,40}\z/', $name) !== 1) {
                $errors['name'] = self::NAME_INVALID;
            } else {
                $data['name'] = $name;
            }
        }

        if ($create || array_key_exists('label', $body)) {
            $label = is_string($body['label'] ?? null) ? trim($body['label']) : '';
            if ($label === '' || mb_strlen($label) > self::MAX_LABEL) {
                $errors['label'] = 'Δώστε μια ετικέτα (έως ' . self::MAX_LABEL . ' χαρακτήρες)';
            } else {
                $data['label'] = $label;
            }
        }

        if (array_key_exists('minimumManHours', $body)) {
            $hours = $body['minimumManHours'];
            if ($hours === null) {
                $data['minimumManHours'] = null;
            } elseif ((!is_int($hours) && !is_float($hours)) || !is_finite((float) $hours) || $hours < 0 || $hours > self::MAX_HOURS) {
                $errors['minimumManHours'] = 'Οι ελάχιστες ώρες πρέπει να είναι αριθμός από 0 έως ' . self::MAX_HOURS . ' ή κενό';
            } else {
                $data['minimumManHours'] = (float) $hours;
            }
        }

        return ['data' => $data, 'errors' => $errors];
    }

    /** A new role from validated create data. */
    public static function create(array $data): Role
    {
        return new Role($data['name'], $data['label'], $data['minimumManHours'] ?? null);
    }

    /** Writes the parsed fields onto the role. */
    public static function apply(Role $role, array $data): void
    {
        if (array_key_exists('name', $data)) {
            $role->setName($data['name']);
        }
        if (array_key_exists('label', $data)) {
            $role->setLabel($data['label']);
        }
        if (array_key_exists('minimumManHours', $data)) {
            $role->setMinimumManHours($data['minimumManHours']);
        }
    }
}
