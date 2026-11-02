<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Staff\Input;

use Application\Http\RouteId;
use Domain\Entities\Role;
use Domain\Entities\User;

final class PersonInput
{
    public const MAX_HOURLY_RATE = 200;
    public const EMAIL_INVALID = 'Δώστε μια έγκυρη διεύθυνση email (έως 128 χαρακτήρες)';

    /**
     * Shape-checks the body. On update only the keys present in the body end up in `data`; a present key
     * must validate (`null` is accepted only where it clears a value: `phone` and `notes`).
     *
     * `email` on update is only type-checked here (a string); a value that differs from the stored one is
     * format-checked in StaffGuards::lookupErrors().
     *
     * `data` keys: name, email, pin, password, roleIds (int[], not yet looked up), hourlyRate (float), phone, notes, isActive.
     *
     * `hourlyRate`: absent on create means 0 (unpaid), absent on update means unchanged. A present value must be
     * a JSON number from 0 to 200; `null` is refused because the column cannot be cleared through the entity
     * (its setter takes a plain float) and no live row holds null.
     *
     * @return array{data: array, errors: array<string,string>}
     */
    public static function parse(array $body, bool $create): array
    {
        $data = [];
        $errors = [];

        if ($create || array_key_exists('name', $body)) {
            $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
            if ($name === '' || mb_strlen($name) > 160) {
                $errors['name'] = 'Δώστε ένα όνομα (έως 160 χαρακτήρες)';
            } else {
                $data['name'] = $name;
            }
        }

        if ($create || array_key_exists('email', $body)) {
            $email = is_string($body['email'] ?? null) ? trim($body['email']) : null;
            // On create the format always applies. On update it is checked against the stored value by
            // StaffGuards::lookupErrors(): live rows hold '' or a bare word, and resending one must keep working.
            if ($email === null || ($create && self::emailError($email) !== null)) {
                $errors['email'] = self::EMAIL_INVALID;
            } else {
                $data['email'] = $email;
            }
        }

        if ($create || array_key_exists('pin', $body)) {
            // A string only: a JSON number would have lost its leading zeros. Not trimmed, it is a secret.
            $pin = $body['pin'] ?? null;
            if (!is_string($pin) || preg_match('/^[0-9]{4,8}\z/', $pin) !== 1) {
                $errors['pin'] = 'Το PIN πρέπει να αποτελείται από 4 έως 8 ψηφία';
            } else {
                $data['pin'] = $pin;
            }
        }

        // The password, SEPARATE from the PIN since the 2026-11-04 split: /login checks it, the users-app PIN paths
        // do not. Optional on create and on update alike - an absent key means the stored password stays as it is
        // (the drawer omits the key when its box is empty).
        if (array_key_exists('password', $body)) {
            $password = $body['password'] ?? null;
            if (!is_string($password) || mb_strlen($password) < 8) {
                $errors['password'] = 'Ο κωδικός πρέπει να έχει τουλάχιστον 8 χαρακτήρες';
            } else {
                $data['password'] = $password;
            }
        }

        if (array_key_exists('roleIds', $body)) {
            $ids = self::roleIds($body['roleIds']);
            if ($ids === null) {
                $errors['roleIds'] = 'Μη έγκυρη λίστα ρόλων';
            } else {
                $data['roleIds'] = $ids;
            }
        }

        if (array_key_exists('hourlyRate', $body)) {
            $rate = $body['hourlyRate'];
            if ((!is_int($rate) && !is_float($rate)) || !is_finite((float) $rate) || $rate < 0 || $rate > self::MAX_HOURLY_RATE) {
                $errors['hourlyRate'] = 'Το ωρομίσθιο πρέπει να είναι αριθμός από 0 έως ' . self::MAX_HOURLY_RATE;
            } else {
                $data['hourlyRate'] = (float) $rate;
            }
        }

        $texts = [
            'phone' => [32, 'Το τηλέφωνο δεν μπορεί να ξεπερνά τους 32 χαρακτήρες'],
            'notes' => [2000, 'Οι σημειώσεις δεν μπορούν να ξεπερνούν τους 2000 χαρακτήρες'],
        ];
        foreach ($texts as $key => [$max, $tooLong]) {
            if (!array_key_exists($key, $body)) {
                continue;
            }
            $raw = $body[$key];
            if ($raw !== null && !is_string($raw)) {
                $errors[$key] = 'Μη έγκυρη τιμή';
                continue;
            }
            $value = $raw === null ? '' : trim($raw);
            if (mb_strlen($value) > $max) {
                $errors[$key] = $tooLong;
            } else {
                $data[$key] = $value === '' ? null : $value;
            }
        }

        if (array_key_exists('isActive', $body)) {
            if (!is_bool($body['isActive'])) {
                $errors['isActive'] = 'Η κατάσταση πρέπει να είναι ναι ή όχι';
            } else {
                $data['isActive'] = $body['isActive'];
            }
        }

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * A new person from validated create data. Both secrets are hashed by the entity; nothing here keeps either.
     *
     * With no password given, the PIN seeds the password too - the same copy-to-both rule the split migration
     * applied to existing rows, so a person created PIN-only can still sign in at /login with it until a real
     * password is set.
     *
     * @param array<int, Role> $rolesById the looked-up roles for `data['roleIds']`
     */
    public static function create(array $data, array $rolesById): User
    {
        $user = new User(
            $data['isActive'] ?? true,
            $data['email'],
            $data['password'] ?? $data['pin'],
            $data['name'],
            $data['hourlyRate'] ?? 0.0,
            array_values($rolesById)
        );
        $user->setPin($data['pin']);
        $user->setNotes($data['notes'] ?? null);
        $user->setPhone($data['phone'] ?? null);
        return $user;
    }

    /**
     * Writes the parsed fields onto the person.
     *
     * @param array<int, Role> $rolesById the looked-up roles for `data['roleIds']`
     */
    public static function apply(User $user, array $data, array $rolesById): void
    {
        if (array_key_exists('name', $data)) {
            $user->setFullName($data['name']);
        }
        if (array_key_exists('email', $data)) {
            $user->setEmailAddress($data['email']);
        }
        if (array_key_exists('pin', $data)) {
            // The PIN column only: since the split, changing a PIN never changes what /login accepts.
            $user->setPin($data['pin']);
        }
        if (array_key_exists('password', $data)) {
            $user->setPassword($data['password']);
        }
        if (array_key_exists('roleIds', $data)) {
            $user->setRoles(array_values($rolesById));
        }
        if (array_key_exists('hourlyRate', $data)) {
            $user->setHourlyRate($data['hourlyRate']);
        }
        if (array_key_exists('phone', $data)) {
            $user->setPhone($data['phone']);
        }
        if (array_key_exists('notes', $data)) {
            $user->setNotes($data['notes']);
        }
        if (array_key_exists('isActive', $data)) {
            $user->setIsActive($data['isActive']);
        }
    }

    /** The error for an address that cannot be saved as a new value, or null when it can. */
    public static function emailError(string $email): ?string
    {
        return $email === '' || mb_strlen($email) > 128 || !self::looksLikeEmail($email) ? self::EMAIL_INVALID : null;
    }

    /**
     * Deliberately loose (one "@", something on both sides, no whitespace), like the Supplies section:
     * FILTER_VALIDATE_EMAIL rejects the existing dev address "giannis@trachalakis".
     */
    private static function looksLikeEmail(string $value): bool
    {
        return preg_match('/^[^@\s]+@[^@\s]+$/u', $value) === 1;
    }

    /** @return int[]|null unique ids in first-seen order; null when the value is not a list of valid ids */
    private static function roleIds(mixed $raw): ?array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return null;
        }
        $ids = [];
        foreach ($raw as $value) {
            // An id past int4 can never name a role; it is refused here rather than reaching the column.
            $id = RouteId::from($value);
            if ($id === null) {
                return null;
            }
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }
}
