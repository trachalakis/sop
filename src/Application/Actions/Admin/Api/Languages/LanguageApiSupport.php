<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages;

use Application\Actions\Admin\Api\Languages\Input\LanguageInput;
use Application\Serializers\LanguageRowSerializer;
use Application\Services\LanguageCatalog;
use Doctrine\ORM\EntityManager;
use Domain\Entities\Language;
use Domain\Repositories\LanguagesRepository;
use Domain\Repositories\PoStringsRepository;
use Domain\Services\ApcuCache;

/**
 * Repositories, the measurements and the flush+cache-clear step shared by the languages API actions.
 *
 * Every measurement here answers for ALL languages in one statement and is optionally narrowed to one, so the list
 * costs the same number of queries however many languages exist, and the write endpoints ask the very same question
 * about a single language instead of keeping a second copy of the rule.
 */
final class LanguageApiSupport
{
    /**
     * The two-letter code of the language every `po_strings.label` is written in. The labels ARE the Greek source
     * text, so the source language is complete by construction (see progress()); it is a property of the
     * catalogue, not the same thing as the default language.
     */
    public const SOURCE_CODE = 'el';

    public function __construct(
        private LanguagesRepository $languages,
        private PoStringsRepository $strings,
        private EntityManager $em,
        private ApcuCache $cache
    ) {
    }

    public function languages(): LanguagesRepository
    {
        return $this->languages;
    }

    public function strings(): PoStringsRepository
    {
        return $this->strings;
    }

    public function em(): EntityManager
    {
        return $this->em;
    }

    /**
     * Every write ends here: `/admin/graph-ql` caches for 12 hours and `AdminQueryType` exposes `languages`, so a
     * change that reached the database but not that cache would show the old list on the next screen that reads it.
     *
     * Through ApcuCache, as MenuApiSupport::flush() does: this used to call the global function behind a
     * function_exists() guard, and the test that proved it was reached was a shadow of that function declared in
     * this namespace - which would have stopped counting, silently and green, if this class ever moved namespace.
     */
    public function flush(): void
    {
        $this->em->flush();
        $this->cache->clear();
    }

    /**
     * Everything the languages page needs, and the body of every answer this section gives — the reads and the
     * writes alike.
     *
     * A write answers the whole payload rather than `{languages}` alone because the other two keys move with it:
     * a create spends a catalogue entry, a delete gives one back, and the default switch changes
     * `summary.defaultCode`. Answering only the array would make every write cost the screen a second GET.
     */
    public function payload(): array
    {
        $languages = $this->rows();
        $added = array_column($languages, 'locale');

        // A language is its row: the catalogue entry is hidden once a row holds its locale, and not before (de_AT
        // does not hide de_DE). The catalogue's own order is kept.
        $catalog = array_values(array_filter(
            LanguageCatalog::all(),
            fn(array $entry) => !in_array($entry['locale'], $added, true)
        ));

        $default = array_values(array_filter($languages, fn(array $row) => $row['isDefault']))[0] ?? null;

        return [
            'languages' => $languages,
            'catalog' => $catalog,
            'summary' => [
                'total' => count($languages),
                'active' => count(array_filter($languages, fn(array $row) => $row['isActive'])),
                // The LOCALE, not the two-letter code: `pt_PT` beside `pt_BR` share a code, so a code could not say
                // which of them is the default. The key keeps its name because the page reads `summary.defaultCode`.
                'defaultCode' => $default['locale'] ?? null,
            ],
        ];
    }

    /**
     * Every language as the page shows it, in the order the back office set (position, then id so the list never
     * reshuffles). Three queries in all: the languages, their progress, and which of them hold a translation.
     *
     * @return array<int, array>
     */
    public function rows(): array
    {
        /** @var Language[] $languages */
        $languages = $this->languages->findBy([], ['position' => 'asc', 'id' => 'asc']);
        $progress = $this->progress();
        $holders = $this->translationHolders();

        return array_map(
            fn(Language $l) => LanguageRowSerializer::toArray(
                $l,
                $progress[$l->getId()],
                self::missingNames($progress[$l->getId()]),
                self::isDeletable($l, $holders)
            ),
            $languages
        );
    }

    /**
     * How far each language is translated, in one statement. A language with no row of its own is absent.
     *
     * - `interface`: `total` is the active `po_strings`; `done` is the active strings this language holds a
     *   non-blank translation for. The source language is reported as complete (`done` = `total`) because nobody
     *   translates Greek into Greek; the number is a real 100%, not a flag, so the front end's progress maths needs
     *   no special case and the key set never varies.
     * - `items`: `total` is the in-use items (not archived); `done` is those with a non-blank name here. A JOIN
     *   against the in-use items, never a count of translation rows: archived items keep theirs (861 rows per
     *   language against 857 items on the live install), so a row count would overshoot the total.
     * - `sections`: the same over active sections, the in-use test a section has (it has no archive flag).
     *
     * @param int|null $languageId narrow to one language
     * @return array<int, array{interface: array{done: int, total: int}, items: array{done: int, total: int}, sections: array{done: int, total: int}}>
     *         keyed by language id
     */
    public function progress(?int $languageId = null): array
    {
        $rows = $this->em->getConnection()->fetchAllAssociative(
            "SELECT l.id, l.locale,
                (SELECT COUNT(*) FROM po_strings WHERE is_active) AS interface_total,
                (SELECT COUNT(*) FROM po_string_translations pt JOIN po_strings p ON p.id = pt.po_string_id
                    WHERE pt.language_id = l.id AND p.is_active AND TRIM(pt.translation) <> '') AS interface_done,
                (SELECT COUNT(*) FROM menu_items WHERE NOT COALESCE(is_archived, false)) AS items_total,
                (SELECT COUNT(*) FROM menu_items i JOIN menu_item_translations t ON t.menu_item_id = i.id
                    WHERE t.language_id = l.id AND NOT COALESCE(i.is_archived, false) AND TRIM(t.name) <> '') AS items_done,
                (SELECT COUNT(*) FROM menu_sections WHERE is_active) AS sections_total,
                (SELECT COUNT(*) FROM menu_sections s JOIN menu_section_translations t ON t.menu_section_id = s.id
                    WHERE t.language_id = l.id AND s.is_active AND TRIM(t.name) <> '') AS sections_done
             FROM languages l" . ($languageId === null ? '' : ' WHERE l.id = :id'),
            $languageId === null ? [] : ['id' => $languageId]
        );
        $out = [];
        foreach ($rows as $row) {
            $interfaceTotal = (int) $row['interface_total'];
            $isSource = Language::isoCodeOf((string) $row['locale']) === self::SOURCE_CODE;
            $out[(int) $row['id']] = [
                'interface' => [
                    'done' => $isSource ? $interfaceTotal : (int) $row['interface_done'],
                    'total' => $interfaceTotal,
                ],
                'items' => ['done' => (int) $row['items_done'], 'total' => (int) $row['items_total']],
                'sections' => ['done' => (int) $row['sections_done'], 'total' => (int) $row['sections_total']],
            ];
        }

        return $out;
    }

    /**
     * What the make-default refusal counts: the in-use items and sections that have no usable name in the
     * language. Derived from progress(), so the figure and the progress bar behind it cannot disagree, and it costs
     * nothing extra when the progress is already in hand.
     *
     * @param array{items: array{done: int, total: int}, sections: array{done: int, total: int}} $progress one entry of progress()
     */
    public static function missingNames(array $progress): int
    {
        return ($progress['items']['total'] - $progress['items']['done'])
            + ($progress['sections']['total'] - $progress['sections']['done']);
    }

    /** The make-default blocker for one language: its in-use items and sections without a name. */
    public function missingDefaultNames(Language $language): int
    {
        $progress = $this->progress($language->getId())[$language->getId()] ?? null;
        if ($progress === null) {
            // A guard must not read "nothing missing" off a language that is not there.
            throw new \InvalidArgumentException(sprintf('No language with id %d to measure.', $language->getId()));
        }

        return self::missingNames($progress);
    }

    /**
     * Whether the delete button may be offered: nothing translated into the language, and it is not the default
     * (that delete is always refused). "Nothing" is any row at all: a blank, an archived item's, an inactive
     * string's, because the foreign keys refuse the delete whatever the row says.
     */
    public function deletable(Language $language): bool
    {
        return self::isDeletable($language, $this->translationHolders($language->getId()));
    }

    /**
     * THE delete rule, in one place: a language may be deleted only when it is not the default and holds no
     * translation. rows() (the button) and deletable() (the guard) both call it, so there is nothing to drift.
     *
     * @param int[] $holders ids of the languages holding a translation, from translationHolders()
     */
    public static function isDeletable(Language $language, array $holders): bool
    {
        return !$language->getIsDefault() && !in_array($language->getId(), $holders, true);
    }

    /**
     * How many translations of each kind the language holds, in one statement. Only the delete refusal asks, and
     * only to say what is in the way: whether the delete is allowed at all is isDeletable()'s single rule.
     *
     * Every row counts, blank or archived or belonging to a retired string, because the `ON DELETE RESTRICT`
     * foreign keys refuse the delete whatever the row says.
     *
     * @return array{interface: int, items: int, sections: int}
     */
    public function translationCounts(int $languageId): array
    {
        $row = $this->em->getConnection()->fetchAssociative(
            'SELECT (SELECT COUNT(*) FROM po_string_translations WHERE language_id = :id) AS interface,
                    (SELECT COUNT(*) FROM menu_item_translations WHERE language_id = :id) AS items,
                    (SELECT COUNT(*) FROM menu_section_translations WHERE language_id = :id) AS sections',
            ['id' => $languageId]
        );

        return [
            'interface' => (int) $row['interface'],
            'items' => (int) $row['items'],
            'sections' => (int) $row['sections'],
        ];
    }

    /**
     * The position a newly added language takes: the end of the list, and never past the 999 the input accepts,
     * so a create can only ever write a position an update could also have sent.
     */
    public function nextPosition(): int
    {
        $max = (int) $this->em->getConnection()->fetchOne('SELECT COALESCE(MAX(position), -1) FROM languages');

        return min($max + 1, LanguageInput::MAX_POSITION);
    }

    /**
     * The ids of the languages that hold at least one translation of any kind (interface, item or section), in
     * one statement.
     *
     * @param int|null $languageId narrow to one language
     * @return int[]
     */
    public function translationHolders(?int $languageId = null): array
    {
        $only = $languageId === null ? '' : ' WHERE language_id = :id';
        $ids = $this->em->getConnection()->fetchFirstColumn(
            "SELECT DISTINCT language_id FROM (
                SELECT language_id FROM po_string_translations
                UNION ALL SELECT language_id FROM menu_item_translations
                UNION ALL SELECT language_id FROM menu_section_translations
             ) held" . $only,
            $languageId === null ? [] : ['id' => $languageId]
        );

        return array_map('intval', $ids);
    }
}
