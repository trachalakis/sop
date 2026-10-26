<?php

declare(strict_types=1);

namespace Application\Serializers;

use Domain\Entities\Language;

final class LanguageSerializer
{
    /** `code` is the full locale (`el_GR`), not the two-letter code: `pt_PT` and `pt_BR` are two languages. */
    public static function toArray(Language $language): array
    {
        return ['id' => $language->getId(), 'code' => $language->getLocale(), 'name' => $language->getName()];
    }

    /** @param Language[] $languages */
    public static function collection(array $languages): array
    {
        return array_map([self::class, 'toArray'], array_values($languages));
    }
}
