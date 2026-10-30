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
        if (array_key_exists('printerIds', $body)) {
            // Handed on whatever its shape, and deliberately not validated: SectionWriter refuses the field itself
            // (spec 2026-10-30 1.5, ruling 14), and its message - which names where routing is edited - has to be
            // what the client sees. A shape complaint about a field that no longer exists would send them off
            // fixing the wrong thing, and UpdateSection merges the parser's errors first.
            $data['printerIds'] = $body['printerIds'];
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
