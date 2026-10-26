<?php

declare(strict_types=1);

namespace Domain\Services;

use Domain\Entities\Language;
use Domain\Repositories\LanguagesRepository;

/**
 * The language whose name is mandatory on items and sections: the row marked is_default.
 * With no default marked, the first active language by position; failing that the first language at all.
 * An empty table falls back to 'el' so the answer is never null. Not memoised: the default can change mid-request.
 */
final class DefaultLanguage
{
    private const LAST_RESORT = 'el';

    public function __construct(private LanguagesRepository $languages)
    {
    }

    public function code(): string
    {
        $language = $this->languages->findOneBy(['isDefault' => true])
            ?? $this->languages->findOneBy(['isActive' => true], ['position' => 'asc', 'id' => 'asc'])
            ?? $this->languages->findOneBy([], ['position' => 'asc', 'id' => 'asc']);

        return $language instanceof Language ? $language->getIsoCode() : self::LAST_RESORT;
    }
}
