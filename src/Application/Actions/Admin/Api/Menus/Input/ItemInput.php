<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

use Domain\Enums\PriceUnit;

final class ItemInput
{
    /**
     * @param array<int, string> $languages active languages as id => locale (MenuApiSupport::localesById())
     * @return array{data: array, errors: array<string,string>}
     */
    public static function parse(array $body, array $languages, ?int $defaultId, bool $create): array
    {
        $data = [];
        $errors = [];

        if ($create || array_key_exists('translations', $body)) {
            $t = TranslationsInput::parse($body['translations'] ?? null, $languages, $defaultId, $create, true);
            $errors += $t['errors'];
            $data['translations'] = $t['translations'];
        }
        if ($create || array_key_exists('price', $body)) {
            $price = $body['price'] ?? null;
            if (!is_numeric($price) || !is_finite((float) $price) || (float) $price < 0 || (float) $price > 100000) {
                $errors['price'] = 'Δώστε μια τιμή (0 ή μεγαλύτερη)';
            } else {
                $data['price'] = round((float) $price, 2);
            }
        }
        if ($create || array_key_exists('priceUnit', $body)) {
            $rawUnit = $body['priceUnit'] ?? 'item';
            $unit = is_string($rawUnit) ? PriceUnit::tryFrom($rawUnit) : null;
            if ($unit === null) {
                $errors['priceUnit'] = 'Μη έγκυρη μονάδα τιμής';
            } else {
                $data['priceUnit'] = $unit;
            }
        }
        foreach (['isActive' => true, 'inStock' => true, 'isDrink' => false, 'trackAvailableQuantity' => false] as $flag => $default) {
            if (array_key_exists($flag, $body)) {
                $data[$flag] = filter_var($body[$flag], FILTER_VALIDATE_BOOLEAN);
            } elseif ($create) {
                $data[$flag] = $default;
            }
        }
        if (array_key_exists('availableQuantity', $body)) {
            $q = $body['availableQuantity'];
            if ($q === null || $q === '') {
                $data['availableQuantity'] = null;
            } elseif (!is_numeric($q) || (int) $q < 0) {
                $errors['availableQuantity'] = 'Η ποσότητα πρέπει να είναι 0 ή μεγαλύτερη';
            } else {
                $data['availableQuantity'] = (int) $q;
            }
        }
        if (array_key_exists('barcode', $body) && $body['barcode'] !== null && !is_scalar($body['barcode'])) {
            $errors['barcode'] = 'Μη έγκυρο barcode';
        } elseif (array_key_exists('barcode', $body)) {
            $b = $body['barcode'] === null ? null : trim((string) $body['barcode']);
            if ($b !== null && mb_strlen($b) > 64) {
                $errors['barcode'] = 'Το barcode δεν μπορεί να ξεπερνά τους 64 χαρακτήρες';
            } else {
                $data['barcode'] = $b === '' ? null : $b;
            }
        }
        if (array_key_exists('fiscalDepartment', $body)) {
            $f = $body['fiscalDepartment'];
            if ($f === null || $f === '') {
                $data['fiscalDepartment'] = null;
            } elseif (!is_numeric($f)) {
                $errors['fiscalDepartment'] = 'Το τμήμα ΦΤΜ πρέπει να είναι αριθμός';
            } else {
                $data['fiscalDepartment'] = (int) $f;
            }
        }
        // null (or '') clears the rate; whether the id names a stored rate is ItemWriter's question.
        if (array_key_exists('vatRateId', $body)) {
            $v = $body['vatRateId'];
            if ($v === null || $v === '') {
                $data['vatRateId'] = null;
            } elseif ((is_int($v) || (is_string($v) && ctype_digit($v))) && (int) $v > 0 && (int) $v <= 2147483647) {
                $data['vatRateId'] = (int) $v;
            } else {
                $errors['vatRateId'] = 'Άγνωστος συντελεστής ΦΠΑ';
            }
        }
        if (array_key_exists('printerIds', $body)) {
            $ids = IdList::parse($body['printerIds']);
            if ($ids === null) {
                $errors['printerIds'] = 'Αναμενόταν λίστα εκτυπωτών';
            } else {
                $data['printerIds'] = $ids;
            }
        }
        if (array_key_exists('optionGroups', $body)) {
            $g = OptionGroupsInput::parse($body['optionGroups']);
            if ($g['error'] !== null) {
                $errors['optionGroups'] = $g['error'];
            } else {
                $data['optionGroups'] = $g['groups'];
            }
        }
        if (array_key_exists('sectionId', $body)) {
            $s = $body['sectionId'];
            if (is_int($s) && $s > 0) {
                $data['sectionId'] = $s;
            } elseif (is_string($s) && ctype_digit($s)) {
                $data['sectionId'] = (int) $s;
            } else {
                $errors['sectionId'] = 'Μη έγκυρη κατηγορία';
            }
        }
        return ['data' => $data, 'errors' => $errors];
    }
}
