<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Menus\Input;

use Application\Http\RouteId;

final class TranslationsInput
{
    public const NAME_MAX = 128;
    public const DESCRIPTION_MAX = 500;

    /**
     * Parses a body keyed by **language id** — a language is its row, and two locales can share a two-letter code.
     *
     * A key that is present always answers: an id no active language holds is a 422 on `fields.translations`,
     * never a silent skip. The default language's name stays mandatory.
     *
     * @param array<int, string> $languages active languages as id => locale, from MenuApiSupport::localesById()
     * @param int|null $defaultId the default language's id, null only on an empty languages table
     * @return array{translations: array<int, array{name:string, description:?string}>, errors: array<string,string>}
     */
    public static function parse(mixed $raw, array $languages, ?int $defaultId, bool $requireDefault, bool $withDescription): array
    {
        $errors = [];
        $out = [];
        if ($raw === null) {
            return ['translations' => [], 'errors' => $requireDefault ? ['name' => 'Δώστε όνομα στην προεπιλεγμένη γλώσσα'] : []];
        }
        if (!is_array($raw)) {
            return ['translations' => [], 'errors' => ['translations' => 'Αναμενόταν μεταφράσεις ανά γλώσσα']];
        }
        foreach ($raw as $key => $t) {
            $id = RouteId::from(is_int($key) ? $key : (string) $key);
            if ($id === null || !isset($languages[$id])) {
                $errors['translations'] = sprintf('Άγνωστη γλώσσα «%s»', (string) $key);
                continue;
            }
            $locale = $languages[$id];
            $isDefault = $id === $defaultId;
            if (!is_array($t)) {
                $errors['translations'] = sprintf('Μη έγκυρη μετάφραση για «%s»', $locale);
                continue;
            }
            if ((isset($t['name']) && !is_scalar($t['name'])) || (isset($t['description']) && !is_scalar($t['description']))) {
                $errors[$isDefault ? 'name' : 'translations'] = 'Μη έγκυρο όνομα ή περιγραφή';
                continue;
            }
            $name = trim((string) ($t['name'] ?? ''));
            $description = $withDescription ? trim((string) ($t['description'] ?? '')) : '';
            if (mb_strlen($name) > self::NAME_MAX) {
                $errors[$isDefault ? 'name' : 'translations'] = sprintf('Το όνομα (%s) δεν μπορεί να ξεπερνά τους %d χαρακτήρες', $locale, self::NAME_MAX);
            }
            if (mb_strlen($description) > self::DESCRIPTION_MAX) {
                $errors['translations'] = sprintf('Η περιγραφή (%s) δεν μπορεί να ξεπερνά τους %d χαρακτήρες', $locale, self::DESCRIPTION_MAX);
            }
            if ($isDefault && $name === '') {
                $errors['name'] = 'Δώστε όνομα στην προεπιλεγμένη γλώσσα';
            }
            $out[$id] = ['name' => $name, 'description' => $withDescription && $description !== '' ? $description : null];
        }
        if ($requireDefault && ($defaultId === null || !isset($out[$defaultId]))) {
            $errors['name'] = 'Δώστε όνομα στην προεπιλεγμένη γλώσσα';
        }
        return ['translations' => $out, 'errors' => $errors];
    }
}
