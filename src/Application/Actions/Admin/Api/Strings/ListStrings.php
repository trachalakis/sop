<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Strings;

use Application\Actions\Admin\Api\Languages\LanguageApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Domain\Entities\Language;
use Domain\Entities\PoString;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * The Κείμενα tab: every translatable string with one value per language the editor shows a column for.
 *
 * The search, the untranslated filter, the order and the page are all decided in PHP over a small fixed number of
 * scalar reads. Two reasons, and both are load-bearing:
 *
 * - `unaccent` is available in this PostgreSQL but NOT installed, and installing an extension on the owner's
 *   database is not this task's to assume. Accent-insensitive matching therefore has to happen somewhere SQL is
 *   not, and that place is fold().
 * - Doing it here is what makes "a fixed number of queries whatever the page holds" true rather than aspirational:
 *   the needle, the filter and the page never reach the database, so they cannot add a statement.
 *
 * The cost assumption, stated so it can be checked later: the store holds 69 active labels today and sub-projects
 * 2–4 grow it to a few thousand, times a handful of languages — tens of thousands of short rows at the very most,
 * which is one sub-millisecond scalar read and one pass in PHP. If it ever reaches a scale where that is wrong,
 * the fix is `CREATE EXTENSION unaccent` plus a functional index, not a second query per page.
 */
final class ListStrings
{
    /** The Κείμενα tab's page size, from the design. */
    public const PAGE_SIZE = 50;

    /** The one value `only` filters on. */
    public const ONLY_UNTRANSLATED = 'untranslated';

    /**
     * What `only` accepts for "no filter". The page's URL state is `?tab=texts&q=&only=`, so the all chip sends an
     * empty value and the chip's own name is `all`; both are the whole store. Anything else is a 422 rather than a
     * silent fallback to everything.
     */
    private const ONLY_ALL = ['', 'all'];

    public const Q_INVALID = 'Η αναζήτηση πρέπει να είναι κείμενο';
    public const ONLY_INVALID = 'Το φίλτρο δέχεται μόνο την τιμή untranslated';
    public const PAGE_INVALID = 'Η σελίδα πρέπει να είναι ακέραιος από 1 και πάνω';

    public function __construct(private LanguageApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();
        $errors = [];

        $q = '';
        if (array_key_exists('q', $query)) {
            // `?q[]=x` arrives as an array. A present key always answers for itself.
            if (!is_string($query['q'])) {
                $errors['q'] = self::Q_INVALID;
            } else {
                $q = $query['q'];
            }
        }

        $only = null;
        if (array_key_exists('only', $query)) {
            if ($query['only'] === self::ONLY_UNTRANSLATED) {
                $only = self::ONLY_UNTRANSLATED;
            } elseif (!is_string($query['only']) || !in_array($query['only'], self::ONLY_ALL, true)) {
                $errors['only'] = self::ONLY_INVALID;
            }
        }

        $page = 1;
        // An empty value is the first page, the way an empty `only` is the whole store: a present-but-empty
        // parameter is this endpoint's "nothing asked for". `lib/urlState.js` drops a param whose value is '', so
        // the URL never carries one; the case this answers is a client building the query out of its own refs,
        // where an untouched pager is naturally ''. Returning a blank tab for that would be a bad failure.
        if (array_key_exists('page', $query) && $query['page'] !== '') {
            // A page is not an id, but it is the same thing shaped like one: a positive integer, and capped at the
            // int4 ceiling so the offset arithmetic below cannot be handed a number that overflows it. A page past
            // the end is NOT an error (it answers an empty page with the real total, so the screen says "nothing
            // matches"); only a page that is not a positive integer at all is.
            $page = RouteId::from($query['page']);
            if ($page === null) {
                $errors['page'] = self::PAGE_INVALID;
                $page = 1;
            }
        }

        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        return JsonResponse::ok($response, $this->payload($q, $only, $page));
    }

    /**
     * One page of the editor, and the page action's `strings` prop.
     *
     * `total` and `pages` count what the filters left, not the whole store, so the pager and the "nothing matches"
     * line agree with the rows. `page` is echoed back as asked for — never clamped — so the screen can tell that
     * it asked for a page that is no longer there.
     *
     * @param string $q a needle matched against the label and every translation shown, folded (see fold())
     * @param string|null $only self::ONLY_UNTRANSLATED to keep only the rows missing a translation somewhere
     * @param int $page 1-based
     * @return array{strings: array<int, array>, total: int, page: int, pages: int}
     */
    public function payload(string $q, ?string $only, int $page): array
    {
        $languageIds = $this->targetLanguageIds();
        $rows = $this->rows($languageIds);

        // The label folded once per row, for both the search and the order: fold() is the expensive step, and
        // usort() would otherwise call it O(n log n) times.
        $folded = [];
        foreach ($rows as $row) {
            $folded[$row['id']] = self::fold($row['label']);
        }

        $needle = self::fold($q);
        if ($needle !== '') {
            $rows = array_filter(
                $rows,
                fn(array $row) => str_contains($folded[$row['id']], $needle) || self::matchesTranslation($row, $needle)
            );
        }
        if ($only === self::ONLY_UNTRANSLATED) {
            // Retired strings are left out: they are in no template, so a translation typed for one is work that
            // cannot pay off, and LanguageApiSupport::progress() counts `po_strings WHERE is_active` — a chip that
            // counted them too would list rows while the Γλώσσες tab's bar beside it reads "complete". They stay
            // in the unfiltered list, muted, with their translations intact, which is what the design asks for.
            $rows = array_filter($rows, fn(array $row) => $row['isActive'] && self::isUntranslated($row));
        }
        $rows = array_values($rows);

        // Retired strings last — they are bookkeeping, not work to do — then by the folded label, so Σαλάτα and
        // σαλάτα sit together, and by id, so two reads of the same page never disagree about the order.
        usort(
            $rows,
            fn(array $a, array $b) => [$a['isActive'] ? 0 : 1, $folded[$a['id']], $a['id']]
                <=> [$b['isActive'] ? 0 : 1, $folded[$b['id']], $b['id']]
        );

        $total = count($rows);

        return [
            'strings' => array_slice($rows, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE),
            'total' => $total,
            'page' => $page,
            // At least one page, so an empty result is "page 1 of 1" rather than a pager with nothing to point at.
            'pages' => max(1, (int) ceil($total / self::PAGE_SIZE)),
        ];
    }

    /**
     * One row, read back from the database. The write action answers with this, so a `PUT` and the next `GET`
     * cannot serve the editor two different shapes of the same string.
     */
    public function row(PoString $string): array
    {
        $languageIds = $this->targetLanguageIds();
        $stored = $this->translations($languageIds, $string->getId());

        return [
            'id' => $string->getId(),
            'label' => $string->getLabel(),
            'isActive' => $string->getIsActive(),
            'translations' => self::columns($languageIds, $stored[$string->getId()] ?? []),
        ];
    }

    /**
     * The search fold, mirroring `frontend/src/admin/lib/text.js`'s `normalize()` step for step — NFD, strip the
     * combining diacriticals, lower-case, final sigma, trim — so a needle typed into the Vue filter and the same
     * needle sent here can never disagree about what matches.
     *
     * This is NOT `Translator::normalise()`, which collapses whitespace and nothing else. That one is the label's
     * IDENTITY key: folding case and accents into it would make «Σαλάτα» and «ΣΑΛΑΤΑ» one row of the store, and
     * one of the two templates would then render the other's translation.
     *
     * Only U+0300–U+036F are stripped, not every `\p{Mn}`: that is the range the JS regex covers. A fold that also
     * stripped, say, Arabic harakat would answer a different search here than the screen does, which is the one
     * thing this function exists to prevent.
     */
    public static function fold(string $text): string
    {
        $decomposed = \Normalizer::normalize($text, \Normalizer::FORM_D);
        if ($decomposed === false) {
            // Invalid UTF-8 (a hand-built query string). Fold what can be folded rather than throwing.
            $decomposed = $text;
        }
        $stripped = preg_replace('/[\x{0300}-\x{036F}]/u', '', $decomposed) ?? $decomposed;
        // ς after lower-casing, as the JS does: both ends lower-case ΟΔΟΣ before they get to the final sigma.
        $lowered = str_replace('ς', 'σ', mb_strtolower($stripped, 'UTF-8'));

        return preg_replace('/^[\s\x{00A0}\x{FEFF}]+|[\s\x{00A0}\x{FEFF}]+$/u', '', $lowered) ?? $lowered;
    }

    /**
     * Every string in the store with the translations the editor shows, in two queries.
     *
     * Retired strings are read too: the tab lists them last, muted, with their translations intact.
     *
     * @param int[] $languageIds
     * @return array<int, array{id: int, label: string, isActive: bool, translations: array<int, string>}>
     */
    private function rows(array $languageIds): array
    {
        // `is_active::int`, with the `(bool) (int)` below, is defence rather than a fix. On this stack DBAL 4's
        // pdo_pgsql hands a boolean column back as a native bool (`is_active` reads bool(true), `is_active::int`
        // reads int(1)), so both casts are no-ops today and dropping either one is an EQUIVALENT mutant - a
        // green suite says nothing about it. Kept because a driver that returned the wire form 'f' would make
        // `(bool) 'f'` true, which is the one way this column could read backwards.
        $strings = $this->support->em()->getConnection()->fetchAllAssociative(
            'SELECT id, label, is_active::int AS is_active FROM po_strings'
        );
        $stored = $this->translations($languageIds);

        $rows = [];
        foreach ($strings as $string) {
            $id = (int) $string['id'];
            $rows[] = [
                'id' => $id,
                'label' => (string) $string['label'],
                'isActive' => (bool) (int) $string['is_active'],
                'translations' => self::columns($languageIds, $stored[$id] ?? []),
            ];
        }

        return $rows;
    }

    /**
     * The stored translations in the languages the editor shows, as string id => language id => text. One query,
     * for the whole store or for one string.
     *
     * Only the shown languages are read, so a translation held by an inactive language (or by a second row of the
     * source language) is neither served nor searched — the editor could not show it, and a search that found a
     * row by text nothing on screen holds would look like a bug.
     *
     * @param int[] $languageIds
     * @return array<int, array<int, string>>
     */
    private function translations(array $languageIds, ?int $stringId = null): array
    {
        if ($languageIds === []) {
            // Nothing to translate into: no column to fill, and no query worth running.
            return [];
        }
        $sql = 'SELECT po_string_id, language_id, translation FROM po_string_translations WHERE language_id IN (?)';
        $params = [$languageIds];
        $types = [ArrayParameterType::INTEGER];
        if ($stringId !== null) {
            $sql .= ' AND po_string_id = ?';
            $params[] = $stringId;
            $types[] = ParameterType::INTEGER;
        }

        $out = [];
        foreach ($this->support->em()->getConnection()->fetchAllAssociative($sql, $params, $types) as $row) {
            $out[(int) $row['po_string_id']][(int) $row['language_id']] = (string) $row['translation'];
        }

        return $out;
    }

    /**
     * The languages the editor shows a column for: active, and not the one the labels are already written in.
     *
     * The `ORDER BY` is for a deterministic statement, and nothing more: `translations` is a JSON object keyed by
     * integer-like strings, and V8 re-sorts those ascending when it parses the body, so the order it returns is
     * not observable by any client and must not be read as a promise. Which order the inputs appear in is the
     * screen's own business, decided from the languages payload.
     *
     * The source is excluded by ISO code against LanguageApiSupport::SOURCE_CODE — the very test progress() uses,
     * so a second Greek row (el_CY beside el_GR) is treated the same by the progress bar and by the editor. The
     * labels ARE the Greek source text: nobody is asked to type Greek translations of Greek strings.
     *
     * @return int[]
     */
    private function targetLanguageIds(): array
    {
        $rows = $this->support->em()->getConnection()->fetchAllAssociative(
            'SELECT id, locale FROM languages WHERE is_active ORDER BY position ASC, id ASC'
        );

        $ids = [];
        foreach ($rows as $row) {
            if (Language::isoCodeOf((string) $row['locale']) === LanguageApiSupport::SOURCE_CODE) {
                continue;
            }
            $ids[] = (int) $row['id'];
        }

        return $ids;
    }

    /**
     * One entry per shown language, `''` where there is no translation — the same key set on every row, so the
     * editor renders a stable grid and the Menus payload's convention is kept.
     *
     * @param int[] $languageIds
     * @param array<int, string> $stored
     * @return array<int, string>
     */
    private static function columns(array $languageIds, array $stored): array
    {
        $columns = [];
        foreach ($languageIds as $id) {
            $columns[$id] = $stored[$id] ?? '';
        }

        return $columns;
    }

    /**
     * Whether the row still owes a translation: a value missing or blank in at least one shown language. Blank
     * counts as missing because Translator skips a blank one, so it renders the Greek label and nothing was
     * gained by typing it.
     */
    private static function isUntranslated(array $row): bool
    {
        foreach ($row['translations'] as $translation) {
            if (trim($translation) === '') {
                return true;
            }
        }

        return false;
    }

    /** Whether any translation the row shows contains the folded needle. */
    private static function matchesTranslation(array $row, string $needle): bool
    {
        foreach ($row['translations'] as $translation) {
            if ($translation !== '' && str_contains(self::fold($translation), $needle)) {
                return true;
            }
        }

        return false;
    }
}
