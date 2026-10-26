<?php

declare(strict_types=1);

namespace Application\Services;

/**
 * The languages the back office offers to add: the design's 22, in the design's order.
 *
 * A constant, not a table: it is reference data that ships with the code, and the screen only ever reads it. Each
 * entry is `{code, locale, native, english}`, where `locale` is exactly what adding the language writes to
 * `languages.locale`. A language is its row, not its two-letter code (pt_PT and pt_BR may coexist), so the locale
 * is what "already added" is judged by.
 *
 * Two entries deliberately carry locales that are not real POSIX ones. The install's two existing rows are `en_EN`
 * and `el_GR` — language doubled as the region, not `en_GB` — and the catalogue entry for English must say `en_EN`
 * or the picker would offer English again beside the row the owner already has. Nothing in the app calls
 * `setlocale()`, so the locale is only ever an identity and an HTML `lang` prefix, never a lookup in the operating
 * system. Every other entry uses its language's own country (de_DE, fr_FR, ...). All 22 fit the free-text
 * escape's `^[a-z]{2}_[A-Z]{2}$`, and every `native` fits the 32-character `languages.name` column.
 */
final class LanguageCatalog
{
    /** @var list<array{code: string, locale: string, native: string, english: string}> */
    private const ENTRIES = [
        ['code' => 'el', 'locale' => 'el_GR', 'native' => 'Ελληνικά', 'english' => 'Greek'],
        ['code' => 'en', 'locale' => 'en_EN', 'native' => 'English', 'english' => 'English'],
        ['code' => 'de', 'locale' => 'de_DE', 'native' => 'Deutsch', 'english' => 'German'],
        ['code' => 'fr', 'locale' => 'fr_FR', 'native' => 'Français', 'english' => 'French'],
        ['code' => 'it', 'locale' => 'it_IT', 'native' => 'Italiano', 'english' => 'Italian'],
        ['code' => 'es', 'locale' => 'es_ES', 'native' => 'Español', 'english' => 'Spanish'],
        ['code' => 'ru', 'locale' => 'ru_RU', 'native' => 'Русский', 'english' => 'Russian'],
        ['code' => 'nl', 'locale' => 'nl_NL', 'native' => 'Nederlands', 'english' => 'Dutch'],
        ['code' => 'pl', 'locale' => 'pl_PL', 'native' => 'Polski', 'english' => 'Polish'],
        ['code' => 'cs', 'locale' => 'cs_CZ', 'native' => 'Čeština', 'english' => 'Czech'],
        ['code' => 'sv', 'locale' => 'sv_SE', 'native' => 'Svenska', 'english' => 'Swedish'],
        ['code' => 'no', 'locale' => 'no_NO', 'native' => 'Norsk', 'english' => 'Norwegian'],
        ['code' => 'da', 'locale' => 'da_DK', 'native' => 'Dansk', 'english' => 'Danish'],
        ['code' => 'fi', 'locale' => 'fi_FI', 'native' => 'Suomi', 'english' => 'Finnish'],
        ['code' => 'tr', 'locale' => 'tr_TR', 'native' => 'Türkçe', 'english' => 'Turkish'],
        ['code' => 'he', 'locale' => 'he_IL', 'native' => 'עברית', 'english' => 'Hebrew'],
        ['code' => 'zh', 'locale' => 'zh_CN', 'native' => '中文', 'english' => 'Chinese'],
        ['code' => 'ro', 'locale' => 'ro_RO', 'native' => 'Română', 'english' => 'Romanian'],
        ['code' => 'bg', 'locale' => 'bg_BG', 'native' => 'Български', 'english' => 'Bulgarian'],
        ['code' => 'sr', 'locale' => 'sr_RS', 'native' => 'Srpski', 'english' => 'Serbian'],
        ['code' => 'uk', 'locale' => 'uk_UA', 'native' => 'Українська', 'english' => 'Ukrainian'],
        ['code' => 'ar', 'locale' => 'ar_SA', 'native' => 'العربية', 'english' => 'Arabic'],
    ];

    /** @return list<array{code: string, locale: string, native: string, english: string}> */
    public static function all(): array
    {
        return self::ENTRIES;
    }

    /** The entry for a two-letter code, or null for one the catalogue does not list. Codes are lower case. */
    public static function find(string $code): ?array
    {
        foreach (self::ENTRIES as $entry) {
            if ($entry['code'] === $code) {
                return $entry;
            }
        }

        return null;
    }
}
