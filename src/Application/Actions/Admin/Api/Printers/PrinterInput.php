<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Printers;

use Domain\Entities\Printer;
use Domain\Enums\PrinterRole;
use Domain\Enums\PrinterType;
use Domain\Services\PrinterName;

/**
 * Shape-checks a printers body, and builds or updates the printer from it: all the validation in one place (spec
 * 2026-10-30-printers-page-design 1.4).
 *
 * Nothing here touches the database. Whether a name is already taken is the action's question, because that is a
 * lookup and a 409 rather than a shape error, and the unique index behind `printers.name` is the backstop for the
 * race the lookup cannot close.
 *
 * On create every required key must be there; on update only the keys the body carries end up in `data`, and a
 * present key always validates — there is no silent fallback and no key is quietly dropped.
 */
final class PrinterInput
{
    /**
     * `printers.name` is `varchar(64)` and so is `print_jobs.printer`, the column the queue is addressed by. A
     * longer name is a 22001 from the driver, not a form error, so the limit is checked here. Counted in
     * CHARACTERS, as PostgreSQL counts a `varchar(64)`: a Greek name of 64 characters is 128 bytes and fits.
     */
    public const MAX_NAME = 64;

    /** `printers.printer_address` is `varchar(64)` too. */
    public const MAX_ADDRESS = 64;

    public const NAME_INVALID = 'Δώστε ένα όνομα για τον εκτυπωτή';
    public const NAME_TOO_LONG = 'Το όνομα δεν μπορεί να ξεπερνά τους 64 χαρακτήρες';
    public const NAME_TAKEN = 'Υπάρχει ήδη εκτυπωτής με αυτό το όνομα';
    public const ROLE_INVALID = 'Άγνωστος ρόλος εκτυπωτή';
    public const TYPE_INVALID = 'Άγνωστος τύπος σύνδεσης';
    public const ACTIVE_INVALID = 'Η κατάσταση πρέπει να είναι ναι ή όχι';
    public const UTILITY_INVALID = 'Οι λίστες αγορών πρέπει να είναι ναι ή όχι';
    public const ADDRESS_REQUIRED = 'Δώστε τη διεύθυνση του εκτυπωτή: ο server στέλνει σε αυτήν';
    public const ADDRESS_TOO_LONG = 'Η διεύθυνση δεν μπορεί να ξεπερνά τους 64 χαρακτήρες';
    public const ADDRESS_INVALID = 'Η διεύθυνση πρέπει να είναι κείμενο';

    /**
     * @param ?Printer $printer the printer being saved, or null on a create. It is read only to answer a question
     *        the body cannot: whether the stored address satisfies the type, when one of the two is not being sent.
     * @return array{data: array, errors: array<string,string>} `data` keys: name, role (PrinterRole), isActive,
     *         isUtilityPrinter, printerType (PrinterType), printerAddress
     */
    public static function parse(array $body, bool $create, ?Printer $printer = null): array
    {
        $data = [];
        $errors = [];

        if ($create || array_key_exists('name', $body)) {
            self::readName($body['name'] ?? null, $data, $errors);
        }

        if (array_key_exists('role', $body)) {
            // A LABEL and nothing else: `role` never writes `is_utility_printer`, and `bill` is the one role a
            // boolean genuinely backs (see apply()).
            $role = is_string($body['role'] ?? null) ? PrinterRole::tryFrom($body['role']) : null;
            if ($role === null) {
                $errors['role'] = self::ROLE_INVALID;
            } else {
                $data['role'] = $role;
            }
        }

        if (array_key_exists('isActive', $body)) {
            // A real boolean, not `'0'` or `'yes'`: the legacy form sent `boolval($requestData['isActive'])`,
            // which read every non-empty string as active, so `'false'` deactivated nothing.
            if (!is_bool($body['isActive'])) {
                $errors['isActive'] = self::ACTIVE_INVALID;
            } else {
                $data['isActive'] = $body['isActive'];
            }
        }

        // `is_utility_printer` is a FLAG another application reads, not a second spelling of `role`: the
        // shopping-lists app prints its list on the printers that carry it and `Admin\Predict` lists the same ones.
        // `update_printer.twig` was its only editor and this sub-project retires that form, so without this key the
        // column would be unwritable from anywhere and the shopping list's printer frozen in the database (spec
        // 1.1). It is parsed exactly like `isActive`, and `applyRole()` still never touches it.
        if (array_key_exists('isUtilityPrinter', $body)) {
            if (!is_bool($body['isUtilityPrinter'])) {
                $errors['isUtilityPrinter'] = self::UTILITY_INVALID;
            } else {
                $data['isUtilityPrinter'] = $body['isUtilityPrinter'];
            }
        }

        if ($create || array_key_exists('printerType', $body)) {
            $type = is_string($body['printerType'] ?? null) ? PrinterType::tryFrom($body['printerType']) : null;
            if ($type === null) {
                $errors['printerType'] = self::TYPE_INVALID;
            } else {
                $data['printerType'] = $type;
            }
        }

        if (array_key_exists('printerAddress', $body)) {
            // A non-string is reported, not blanked. `role`, `printerType` and `isActive` all refuse one, and
            // blanking this key silently is the worse answer of the two anyway: it is how an SDP printer loses the
            // address the server pushes to while the save answers 200.
            if (!is_string($body['printerAddress'])) {
                $errors['printerAddress'] = self::ADDRESS_INVALID;
            } else {
                $address = trim($body['printerAddress']);
                // In CHARACTERS, because `printer_address` is a `varchar(64)` and PostgreSQL counts a varchar in
                // characters. A longer one is a 22001 from the driver -- a 500 on a form the owner can fix.
                if (mb_strlen($address) > self::MAX_ADDRESS) {
                    $errors['printerAddress'] = self::ADDRESS_TOO_LONG;
                } else {
                    $data['printerAddress'] = $address;
                }
            }
        }

        // Required for `server_direct_print` and optional for `cloud_prnt`, decided from the type and address this
        // save will LEAVE BEHIND rather than from the keys the body happens to carry: changing only the type of a
        // CloudPRNT printer with no address would otherwise leave an SDP printer the server can never push to.
        //
        // Never `'0.0.0.0'` as a silent default. The legacy CreatePrinter hard-codes it, which is part of why it is
        // being replaced: the column is NOT NULL, so a blank address is stored as the empty string the card renders
        // as "no address", not as an address that looks real and routes nowhere.
        $type = $data['printerType'] ?? ($printer === null ? null : PrinterType::from($printer->getPrinterType()));
        $address = $data['printerAddress'] ?? ($printer === null ? '' : (string) $printer->getPrinterAddress());
        if ($type === PrinterType::SDP && trim($address) === '' && !array_key_exists('printerAddress', $errors)) {
            $errors['printerAddress'] = self::ADDRESS_REQUIRED;
        }

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * A name the database can hold, and compare, as the name it was given.
     *
     * `PrinterName::isAddressable()` is the one-copy rule both device endpoints already use — it refuses a NUL, a
     * non-UTF-8 string, an empty one and a non-string — and it is here because the queue is addressed BY THIS NAME.
     * libpq reads a NUL as the end of a string, so a bound `"Bar\0junk"` reaches the database as `"Bar"`: without
     * this check a printer could be created under a name that silently truncates onto another printer's, and
     * `renamePrinter()` would then match jobs nobody asked about.
     *
     * The name is trimmed, and a trimmed-away name is refused rather than stored: a trailing space is invisible on
     * screen, would have to be reproduced exactly in the device's SDP `ID`, and would make every job queued under
     * the visible name unprintable.
     */
    private static function readName(mixed $raw, array &$data, array &$errors): void
    {
        if (!PrinterName::isAddressable($raw)) {
            $errors['name'] = self::NAME_INVALID;

            return;
        }

        $name = trim($raw);
        if ($name === '') {
            $errors['name'] = self::NAME_INVALID;
        } elseif (mb_strlen($name) > self::MAX_NAME) {
            $errors['name'] = self::NAME_TOO_LONG;
        } else {
            $data['name'] = $name;
        }
    }

    /**
     * A new printer from validated create data.
     *
     * Active unless the body says otherwise, because a printer is added to be used; `kitchen` unless the body says
     * otherwise, because it is the role the migration gave every existing printer and the one that means "prints
     * the food it is routed".
     */
    public static function create(array $data): Printer
    {
        $printer = new Printer();
        $printer->setName($data['name']);
        $printer->setIsActive($data['isActive'] ?? true);
        $printer->setPrinterType($data['printerType']);
        $printer->setPrinterAddress($data['printerAddress'] ?? '');
        // Never written from a role, and off unless the body asks for it: the shopping-lists app picks its printer
        // with this flag (ShoppingListsApp\UpdateShoppingList.php:57-58) and the live `Pass` is the one it finds. A
        // role can no more create one than it can clear one; only the drawer's own toggle writes it.
        $printer->setIsUtilityPrinter($data['isUtilityPrinter'] ?? false);
        self::applyRole($printer, $data['role'] ?? PrinterRole::kitchen);

        return $printer;
    }

    /** Writes the parsed fields onto the printer. The name is written here too; moving the queue is the action's. */
    public static function apply(Printer $printer, array $data): void
    {
        if (array_key_exists('name', $data)) {
            $printer->setName($data['name']);
        }
        if (array_key_exists('isActive', $data)) {
            $printer->setIsActive($data['isActive']);
        }
        if (array_key_exists('isUtilityPrinter', $data)) {
            $printer->setIsUtilityPrinter($data['isUtilityPrinter']);
        }
        if (array_key_exists('printerType', $data)) {
            $printer->setPrinterType($data['printerType']);
        }
        if (array_key_exists('printerAddress', $data)) {
            $printer->setPrinterAddress($data['printerAddress']);
        }
        // Only when the body asked for one: a body that says nothing about the role writes neither the column nor
        // either boolean. This endpoint takes PARTIAL bodies, so the live `Receipts` printer saved with
        // `{isActive: false}` must come back `bill` with `is_receipt_printer` still true -- a default applied here
        // would demote it and clear the flag the orders app reads, with nothing on screen to say so.
        if (array_key_exists('role', $data)) {
            self::applyRole($printer, $data['role']);
        }
    }

    /**
     * The role, and the one boolean it is allowed to write.
     *
     * `role = bill` iff `is_receipt_printer`, in both directions, so the two can never disagree: `bill` sets the
     * flag and every other role clears it. `is_utility_printer` is NEVER written from a role — see create().
     *
     * **The order of these two lines is load-bearing.** `Printer::setRole()` READS `isReceiptPrinter` to normalise
     * what it stores, and that property is uninitialised on a bare `new Printer()`, so calling setRole() first
     * throws on an uninitialised property exactly as getRole() does. The boolean goes first, and the drawer's field
     * ordering follows from it.
     */
    private static function applyRole(Printer $printer, PrinterRole $role): void
    {
        $printer->setIsReceiptPrinter($role === PrinterRole::bill);
        $printer->setRole($role);
    }
}
