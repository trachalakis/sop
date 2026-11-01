<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class SectionInput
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
            $t = TranslationsInput::parse($body['translations'] ?? null, $languages, $defaultId, $create, false);
            $errors += $t['errors'];
            $data['translations'] = $t['translations'];
        }
        // `printerIds` is deliberately not read: on a section it is an output-only derived field (what the items
        // route to), so a client echoing a GET payload back is ignored like any unknown key rather than refused.
        // `ownPrinterIds` is the section's own list, the one thing here that writes `menu_sections_printers`.
        if (array_key_exists('ownPrinterIds', $body)) {
            $ids = IdList::parse($body['ownPrinterIds']);
            if ($ids === null) {
                $errors['ownPrinterIds'] = 'Αναμενόταν λίστα εκτυπωτών';
            } else {
                $data['ownPrinterIds'] = $ids;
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
        if (array_key_exists('isActive', $body)) {
            $data['isActive'] = filter_var($body['isActive'], FILTER_VALIDATE_BOOLEAN);
        }
        return ['data' => $data, 'errors' => $errors];
    }
}
