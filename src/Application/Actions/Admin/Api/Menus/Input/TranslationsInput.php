<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

final class TranslationsInput
{
    public const NAME_MAX = 128;
    public const DESCRIPTION_MAX = 500;

    /** @return array{translations: array<string, array{name:string, description:?string}>, errors: array<string,string>} */
    public static function parse(mixed $raw, array $activeCodes, string $defaultCode, bool $requireDefault, bool $withDescription): array
    {
        $errors = [];
        $out = [];
        if ($raw === null) {
            return ['translations' => [], 'errors' => $requireDefault ? ['name' => 'Δώστε όνομα στην προεπιλεγμένη γλώσσα'] : []];
        }
        if (!is_array($raw)) {
            return ['translations' => [], 'errors' => ['translations' => 'Αναμενόταν μεταφράσεις ανά γλώσσα']];
        }
        foreach ($raw as $code => $t) {
            if (!in_array($code, $activeCodes, true)) {
                $errors['translations'] = sprintf('Άγνωστη γλώσσα «%s»', (string) $code);
                continue;
            }
            if (!is_array($t)) {
                $errors['translations'] = sprintf('Μη έγκυρη μετάφραση για «%s»', (string) $code);
                continue;
            }
            if ((isset($t['name']) && !is_scalar($t['name'])) || (isset($t['description']) && !is_scalar($t['description']))) {
                $errors[$code === $defaultCode ? 'name' : 'translations'] = 'Μη έγκυρο όνομα ή περιγραφή';
                continue;
            }
            $name = trim((string) ($t['name'] ?? ''));
            $description = $withDescription ? trim((string) ($t['description'] ?? '')) : '';
            if (mb_strlen($name) > self::NAME_MAX) {
                $errors[$code === $defaultCode ? 'name' : 'translations'] = sprintf('Το όνομα (%s) δεν μπορεί να ξεπερνά τους %d χαρακτήρες', $code, self::NAME_MAX);
            }
            if (mb_strlen($description) > self::DESCRIPTION_MAX) {
                $errors['translations'] = sprintf('Η περιγραφή (%s) δεν μπορεί να ξεπερνά τους %d χαρακτήρες', $code, self::DESCRIPTION_MAX);
            }
            if ($code === $defaultCode && $name === '') {
                $errors['name'] = 'Δώστε όνομα στην προεπιλεγμένη γλώσσα';
            }
            $out[$code] = ['name' => $name, 'description' => $withDescription && $description !== '' ? $description : null];
        }
        if ($requireDefault && !isset($out[$defaultCode])) {
            $errors['name'] = 'Δώστε όνομα στην προεπιλεγμένη γλώσσα';
        }
        return ['translations' => $out, 'errors' => $errors];
    }
}
