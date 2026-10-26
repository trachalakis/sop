<?php

declare(strict_types=1);

namespace Application\Serializers;

use Application\Services\LanguageCatalog;
use Domain\Entities\Language;

/** A language as the Languages page lists it. */
final class LanguageRowSerializer
{
    /**
     * @param array{interface: array{done: int, total: int}, items: array{done: int, total: int}, sections: array{done: int, total: int}} $progress
     *        this language's entry from LanguageApiSupport::progress()
     * @param int $missing in-use items and sections with no usable name in this language
     *        (LanguageApiSupport::missingNames()): the count behind the make-default refusal
     * @param bool $deletable false as soon as the language holds a translation, or is the default
     */
    public static function toArray(Language $language, array $progress, int $missing, bool $deletable): array
    {
        return [
            'id' => $language->getId(),
            // The two-letter code: what the catalogue and the source-language check speak. Two rows may share one
            // (pt_PT, pt_BR); `locale` is the identity, `id` is what everything else keys on.
            'code' => $language->getIsoCode(),
            'locale' => $language->getLocale(),
            'nativeName' => $language->getName(),
            // From the catalogue by code; a language it does not list reads as its own stored name.
            'englishName' => LanguageCatalog::find($language->getIsoCode())['english'] ?? $language->getName(),
            'isActive' => $language->getIsActive(),
            'isDefault' => $language->getIsDefault(),
            'position' => $language->getPosition(),
            'deletable' => $deletable,
            'missingDefaultNames' => $missing,
            'progress' => [
                'interface' => $progress['interface'],
                'items' => $progress['items'],
                'sections' => $progress['sections'],
            ],
        ];
    }
}
