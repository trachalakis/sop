<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Supplies\Input;

use Application\Actions\Admin\Api\Menus\Input\IdList;
use Application\Actions\Admin\Api\Supplies\SupplyApiSupport;
use Domain\Entities\Supply;
use Domain\Enums\SupplyUnit;

final class SupplyInput
{
    /**
     * `supplies.base_quantity` is NUMERIC(12,3): anything smaller rounds to 0 on the way in, and the
     * recipe lines on that supply would then report a missing pack size next to a filled-in field.
     */
    private const MIN_BASE_QUANTITY = 0.001;

    private const BASE_UNITS = ['g', 'ml', 'pc'];

    /**
     * Shape-checks the body. On update only the keys present in the body end up in `data`.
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
        if (array_key_exists('note', $body)) {
            $note = $body['note'];
            if ($note !== null && !is_string($note)) {
                $errors['note'] = 'Μη έγκυρη σημείωση';
            } else {
                $trimmed = $note === null ? '' : trim($note);
                if (mb_strlen($trimmed) > 255) {
                    $errors['note'] = 'Η σημείωση δεν μπορεί να ξεπερνά τους 255 χαρακτήρες';
                } else {
                    $data['note'] = $trimmed === '' ? null : $trimmed;
                }
            }
        }
        if ($create || array_key_exists('groupId', $body)) {
            $groupId = self::id($body['groupId'] ?? null);
            if ($groupId === null) {
                $errors['groupId'] = 'Επιλέξτε κατηγορία';
            } else {
                $data['groupId'] = $groupId;
            }
        }
        if ($create || array_key_exists('unit', $body)) {
            // The default applies only when the key is absent (create); a present value must be valid.
            $raw = array_key_exists('unit', $body) ? $body['unit'] : 'kg';
            $unit = is_string($raw) ? SupplyUnit::tryFrom($raw) : null;
            if ($unit === null) {
                $errors['unit'] = 'Μη έγκυρη μονάδα';
            } else {
                $data['unit'] = $unit;
            }
        }
        if ($create || array_key_exists('price', $body)) {
            $price = array_key_exists('price', $body) ? $body['price'] : 0;
            if (!is_numeric($price) || !is_finite((float) $price) || (float) $price < 0 || (float) $price > 1000000) {
                $errors['price'] = 'Δώστε μια τιμή (0 ή μεγαλύτερη)';
            } else {
                $data['price'] = (float) $price;
            }
        }
        if (array_key_exists('vatRate', $body)) {
            $vat = $body['vatRate'];
            if ($vat === null || $vat === '') {
                $data['vatRate'] = null;
            } elseif (!is_numeric($vat) || (float) $vat < 0 || (float) $vat > 100) {
                $errors['vatRate'] = 'Ο ΦΠΑ πρέπει να είναι από 0 έως 100';
            } else {
                $data['vatRate'] = (float) $vat;
            }
        }
        if (array_key_exists('baseUnit', $body)) {
            $raw = $body['baseUnit'];
            if ($raw === null || $raw === '') {
                $data['baseUnit'] = null;
            } elseif (is_string($raw) && in_array($raw, self::BASE_UNITS, true)) {
                $data['baseUnit'] = $raw;
            } else {
                $errors['baseUnit'] = 'Μη έγκυρη μονάδα περιεχομένου';
            }
        }
        if (array_key_exists('baseQuantity', $body)) {
            $raw = $body['baseQuantity'];
            if ($raw === null || $raw === '') {
                $data['baseQuantity'] = null;
            } elseif (!is_numeric($raw) || !is_finite((float) $raw) || (float) $raw < self::MIN_BASE_QUANTITY || (float) $raw >= 1000000000) {
                $errors['baseQuantity'] = 'Το περιεχόμενο πρέπει να είναι θετικός αριθμός (τουλάχιστον 0,001)';
            } else {
                $data['baseQuantity'] = (float) $raw;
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
        if (array_key_exists('supplierId', $body)) {
            $raw = $body['supplierId'];
            if ($raw === null || $raw === '') {
                $data['supplierId'] = null;
            } else {
                $id = self::id($raw);
                if ($id === null) {
                    $errors['supplierId'] = 'Μη έγκυρος προμηθευτής';
                } else {
                    $data['supplierId'] = $id;
                }
            }
        }
        if (array_key_exists('backupSupplierIds', $body)) {
            $ids = IdList::parse($body['backupSupplierIds']);
            if ($ids === null) {
                $errors['backupSupplierIds'] = 'Αναμενόταν λίστα προμηθευτών';
            } else {
                // The preferred supplier is never also a back-up.
                $preferred = $data['supplierId'] ?? null;
                $data['backupSupplierIds'] = array_values(array_filter($ids, fn(int $id) => $id !== $preferred));
            }
        }
        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * The pack size the supply will have once `$data` is applied. A new supply, or a changed purchase
     * unit, starts from that unit's default pack size (1 kg is 1000 g; a crate has none until the owner
     * says); base fields in the same request then win over the default.
     *
     * @return array{unit: ?string, quantity: ?float, purchaseUnitChanged: bool}
     */
    public static function resolveBase(Supply $supply, array $data, bool $create = false): array
    {
        $changed = !$create && array_key_exists('unit', $data) && $data['unit']->value !== $supply->getPriceUnit();
        if ($create || $changed) {
            [$unit, $quantity] = ($data['unit']->defaultBase() ?? [null, null]);
        } else {
            $unit = $supply->getBaseUnit();
            $quantity = $supply->getBaseQuantity();
        }
        if (array_key_exists('baseUnit', $data)) {
            $unit = $data['baseUnit'];
        }
        if (array_key_exists('baseQuantity', $data)) {
            $quantity = $data['baseQuantity'];
        }
        return ['unit' => $unit, 'quantity' => $quantity, 'purchaseUnitChanged' => $changed];
    }

    /**
     * Resolves ids and writes the parsed fields onto the supply. Everything is resolved before the
     * first write, so a field error leaves the entity untouched.
     *
     * @param bool $create the supply is new, so there is no stored purchase unit to compare with
     * @return array<string,string>|null field errors, or null when applied
     */
    public static function apply(Supply $supply, array $data, SupplyApiSupport $support, bool $create = false): ?array
    {
        $errors = [];

        $group = null;
        if (array_key_exists('groupId', $data)) {
            $group = $support->groupsById()[$data['groupId']] ?? null;
            if ($group === null) {
                $errors['groupId'] = 'Η κατηγορία δεν βρέθηκε';
            }
        }

        $supplier = null;
        if (array_key_exists('supplierId', $data) && $data['supplierId'] !== null) {
            $supplier = $support->suppliersById([$data['supplierId']])[$data['supplierId']] ?? null;
            if ($supplier === null) {
                $errors['supplierId'] = 'Ο προμηθευτής δεν βρέθηκε';
            }
        }

        $backups = null;
        if (array_key_exists('backupSupplierIds', $data)) {
            $backups = $support->suppliersById($data['backupSupplierIds']);
            if ($backups === null) {
                $errors['backupSupplierIds'] = 'Ένας ή περισσότεροι προμηθευτές δεν βρέθηκαν';
            }
        }

        $base = self::resolveBase($supply, $data, $create);
        if ($base['quantity'] !== null && $base['unit'] === null) {
            $errors['baseUnit'] = 'Διαλέξτε μονάδα για το περιεχόμενο';
        }

        if ($errors !== []) {
            return $errors;
        }

        if ($create || $base['purchaseUnitChanged'] || array_key_exists('baseUnit', $data) || array_key_exists('baseQuantity', $data)) {
            $supply->setBaseUnit($base['unit']);
            $supply->setBaseQuantity($base['quantity']);
        }
        if (array_key_exists('name', $data)) {
            $supply->setName($data['name']);
        }
        if (array_key_exists('note', $data)) {
            $supply->setNote($data['note']);
        }
        if ($group !== null) {
            $supply->setSupplyGroup($group);
        }
        if (array_key_exists('unit', $data)) {
            $supply->setPriceUnit($data['unit']);
        }
        if (array_key_exists('price', $data)) {
            $supply->setPrice($data['price']);
        }
        if (array_key_exists('vatRate', $data)) {
            $supply->setVatRate($data['vatRate']);
        }
        if (array_key_exists('isActive', $data)) {
            $supply->setIsActive($data['isActive']);
        }
        if (array_key_exists('supplierId', $data)) {
            $supply->setSupplier($supplier);
        }

        // Back-ups change with the list, or when a new preferred supplier was one of them.
        if ($backups !== null || $supplier !== null) {
            $wanted = $backups ?? [];
            if ($backups === null) {
                foreach ($supply->getBackupSuppliers() as $existing) {
                    $wanted[$existing->getId()] = $existing;
                }
            }
            // The preferred supplier (new or unchanged) is never also a back-up.
            $preferred = $supply->getSupplier();
            if ($preferred !== null) {
                unset($wanted[$preferred->getId()]);
            }
            // Edit the existing collection in place so Doctrine sees only the rows that changed.
            $collection = $supply->getBackupSuppliers();
            foreach ($collection->toArray() as $existing) {
                if (!isset($wanted[$existing->getId()])) {
                    $collection->removeElement($existing);
                }
            }
            foreach ($wanted as $candidate) {
                if (!$collection->contains($candidate)) {
                    $collection->add($candidate);
                }
            }
        }
        return null;
    }

    private static function id(mixed $raw): ?int
    {
        if (is_int($raw) && $raw > 0) {
            return $raw;
        }
        if (is_string($raw) && ctype_digit($raw) && (int) $raw > 0) {
            return (int) $raw;
        }
        return null;
    }
}
