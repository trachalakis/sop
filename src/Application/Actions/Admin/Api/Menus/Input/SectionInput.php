<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class SectionInput
{
    /** @return array{data: array, errors: array<string,string>} */
    public static function parse(array $body, array $activeCodes, string $defaultCode, bool $create): array
    {
        $data = [];
        $errors = [];

        if ($create || array_key_exists('translations', $body)) {
            $t = TranslationsInput::parse($body['translations'] ?? null, $activeCodes, $defaultCode, $create, false);
            $errors += $t['errors'];
            $data['translations'] = $t['translations'];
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
        if (array_key_exists('isActive', $body)) {
            $data['isActive'] = filter_var($body['isActive'], FILTER_VALIDATE_BOOLEAN);
        }
        return ['data' => $data, 'errors' => $errors];
    }
}
