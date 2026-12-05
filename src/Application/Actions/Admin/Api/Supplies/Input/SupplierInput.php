<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies\Input;

use Domain\Entities\Supplier;

final class SupplierInput
{
    /**
     * Shape-checks the body. On update only the keys present in the body end up in `data`; a present
     * key must validate (null or blank clears only the optional text fields).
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

        $texts = [
            'contactPerson' => [128, 'Το όνομα επικοινωνίας δεν μπορεί να ξεπερνά τους 128 χαρακτήρες'],
            'telephone' => [64, 'Το τηλέφωνο δεν μπορεί να ξεπερνά τους 64 χαρακτήρες'],
            'email' => [128, 'Το email δεν μπορεί να ξεπερνά τους 128 χαρακτήρες'],
            'note' => [255, 'Η σημείωση δεν μπορεί να ξεπερνά τους 255 χαρακτήρες'],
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
            } elseif ($key === 'email' && $value !== '' && !self::looksLikeEmail($value)) {
                $errors[$key] = 'Μη έγκυρη διεύθυνση email';
            } else {
                $data[$key] = $value === '' ? null : $value;
            }
        }

        if (array_key_exists('deliveryDays', $body)) {
            $days = self::days($body['deliveryDays']);
            if ($days === null) {
                $errors['deliveryDays'] = 'Οι ημέρες παράδοσης πρέπει να είναι αριθμοί από 1 έως 7';
            } else {
                $data['deliveryDays'] = $days;
            }
        }
        if (array_key_exists('isActive', $body)) {
            $raw = $body['isActive'];
            $flag = is_bool($raw) ? $raw : (is_string($raw) || is_int($raw) ? filter_var($raw, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) : null);
            if ($flag === null || $raw === '') {
                $errors['isActive'] = 'Μη έγκυρη τιμή ενεργής κατάστασης';
            } else {
                $data['isActive'] = $flag;
            }
        } elseif ($create) {
            $data['isActive'] = true;
        }
        return ['data' => $data, 'errors' => $errors];
    }

    /** Writes the parsed fields onto the supplier. */
    public static function apply(Supplier $supplier, array $data): void
    {
        if (array_key_exists('name', $data)) {
            $supplier->setName($data['name']);
        }
        if (array_key_exists('contactPerson', $data)) {
            $supplier->setContactPerson($data['contactPerson']);
        }
        if (array_key_exists('telephone', $data)) {
            $supplier->setTelephone($data['telephone']);
        }
        if (array_key_exists('email', $data)) {
            $supplier->setEmail($data['email']);
        }
        if (array_key_exists('deliveryDays', $data)) {
            $supplier->setDeliveryDays($data['deliveryDays']);
        }
        if (array_key_exists('note', $data)) {
            $supplier->setNote($data['note']);
        }
        if (array_key_exists('isActive', $data)) {
            $supplier->setIsActive($data['isActive']);
        }
    }

    /**
     * Deliberately loose (one "@", something on both sides, no whitespace): FILTER_VALIDATE_EMAIL would
     * reject the existing dev address "giannis@trachalakis", which has no top-level domain.
     */
    private static function looksLikeEmail(string $value): bool
    {
        return preg_match('/^[^@\s]+@[^@\s]+$/u', $value) === 1;
    }

    /** @return int[]|null sorted unique ISO weekdays, or null when the value is not a list of ints 1-7 */
    private static function days(mixed $raw): ?array
    {
        if (!is_array($raw) || !array_is_list($raw)) {
            return null;
        }
        foreach ($raw as $day) {
            if (!is_int($day) || $day < 1 || $day > 7) {
                return null;
            }
        }
        $days = array_values(array_unique($raw));
        sort($days);
        return $days;
    }
}
