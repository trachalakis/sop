<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\PrinterRoutes;

use Application\Actions\Admin\Api\Printers\PrinterApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Language;
use Domain\Entities\MenuSection;
use Domain\Entities\Printer;
use Domain\Repositories\MenusRepository;
use Domain\Repositories\MenuSectionsRepository;
use Domain\Services\CategoryRouting;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `POST /admin/api/printer-routes/apply-all` with `{menuId}`: the design's *"Use this routing on all menus (by
 * category name)"* (spec 2026-10-30-printers-page-design 1.5).
 *
 * It answers `{sections, items, skipped}`, where `skipped` is a list of `{name, reason}` -- see the REASON_*
 * constants for why it is not a list of names.
 *
 * **It copies only the cells that are a set.** An `all` cell goes in, a `none` cell goes out, and a `some` cell is
 * neither: it is a per-item pattern, and there is no set to copy. Because a write applies ONE set to a whole
 * category, a category with any partial cell is skipped whole rather than half-copied -- half of it would quietly
 * flatten the other half -- and the answer names it, so the owner is told what was left alone instead of
 * discovering it at the printer. The live data contains exactly this case: `Επιδόρπια` is `some` on `Bar` in one
 * menu and `none` in another, and `some` on `Pass` in that menu and `all` in the other.
 *
 * Matching is on the trimmed name in the default language, case-sensitively. Case-sensitive because a category's
 * name is the owner's own text rather than an identifier: two menus holding `Μπύρες` and `ΜΠΥΡΕΣ` are as likely to
 * be two different lists as one, and flattening them is the irreversible reading of an ambiguity.
 *
 * A **target** is held to the same standard, which §1.5 did not say and the live data punishes: copying onto a
 * partial target destroys the per-item pattern that made it partial, so a partial target is skipped and named too
 * -- with its own reason, because the remedy is different.
 * And a name that two categories in the SOURCE menu disagree about is ambiguous in the same way, rather than
 * resolving itself as "whichever came last".
 *
 * A target with no non-archived items is not written and not counted: that is the 409 `UpdateRoute` answers for
 * the same shape, as a bulk operation has to put it.
 *
 * The source menu is excluded, so a menu with two categories of one name cannot copy them onto each other.
 * `menu_sections.menu_id` is NOT NULL and single-valued, so "outside this menu" is a total complement and no
 * section is both a source and a target.
 *
 * Every target it writes keeps its ungoverned routes, exactly as a single cell write does: the governed set is the
 * matrix's columns, so a `bill` or parked route on a target item survives being copied over.
 */
final class ApplyToAllMenus
{
    /**
     * Why a category was not copied. Machine keys, so the Vue section maps them to Greek in `messages/el.js` and
     * this endpoint carries no copy.
     *
     * Three keys and not one flag, because each one asks something different of the owner: a partial **source** is
     * fixed by routing its items individually, a partial **target** by deciding which of the two patterns should
     * win, and disagreeing namesakes by renaming one of them. A bulk operation that declines work and cannot say
     * why invites the owner to click again hoping for a different answer -- and in the `none` direction clicking
     * again is destructive.
     */
    public const REASON_PARTIAL_SOURCE = 'partial_source';
    public const REASON_PARTIAL_TARGET = 'partial_target';
    public const REASON_DISAGREEING_NAMESAKES = 'disagreeing_namesakes';
    public function __construct(
        private PrinterApiSupport $support,
        private MenusRepository $menus,
        private MenuSectionsRepository $sections
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $menuId = RouteId::from($body['menuId'] ?? null);
        if ($menuId === null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['menuId' => 'Επιλέξτε μενού']);
        }
        $menu = $this->menus->find($menuId);
        if ($menu === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το μενού δεν βρέθηκε');
        }

        $columns = RouteMatrix::columns($this->support->allByName());
        $default = $this->support->defaultLanguage();
        $sourceSections = $this->sections->routingRowsFor($menu);
        $targetSections = $this->sections->routingRowsOutside($menu);
        $sources = self::byName($sourceSections, $default);
        $targets = self::byName($targetSections, $default);
        // Both sides, in two batched passes: the source has to be unambiguous to be copied, and so does the
        // target, because copying onto a partial target destroys the per-item pattern that made it partial.
        $states = CategoryRouting::statesOf($sourceSections, $columns)
            + CategoryRouting::statesOf($targetSections, $columns);

        $written = 0;
        $items = 0;
        $skipped = [];
        foreach ($sources as $name => $group) {
            $matches = $targets[$name] ?? [];
            if ($matches === []) {
                // Nothing of this name anywhere else, so there is no write to make and nothing to report: a
                // `skipped` list padded with categories that have no counterpart would read as a list of
                // failures. A category with no usable name at all is in here too, since byName() keys nothing
                // under the empty string.
                continue;
            }

            // An item-less source decides nothing for anybody -- 12 live cells are in that state, and `empty` is
            // not "route nowhere" -- so it is dropped before the group is judged rather than making the whole
            // name ambiguous.
            $deciding = array_values(array_filter($group, fn (MenuSection $s) => CategoryRouting::writableCount($s) > 0));
            if ($deciding === []) {
                continue;
            }

            // Either a cell of this name is partial -- a per-item pattern, not a set -- or the source menu holds
            // two categories of this one name that do not agree about where it prints. Both are ambiguous, the
            // second one silently resolved itself as "the last one wins", and they are reported apart because
            // they ask different things of the owner.
            [$wanted, $why] = self::agreedSelection($deciding, $columns, $states);
            if ($wanted === null) {
                if ($why !== null) {
                    $skipped[] = ['name' => $name, 'reason' => $why];
                }
                continue;
            }

            foreach ($matches as $target) {
                if (CategoryRouting::writableCount($target) === 0) {
                    // Nothing to route, so nothing is written and it is not counted: the 409 UpdateRoute answers
                    // for this shape, as a bulk operation has to put it.
                    continue;
                }
                if (in_array(CategoryRouting::STATE_SOME, $states[$target->getId()] ?? [], true)) {
                    // **A partial TARGET is as ambiguous as a partial source**, and overwriting it is the
                    // destructive direction: live, apply-all from menu 10 would flatten menu 1's `Επιδόρπια`
                    // (Bar 1/11, Pass 10/11) to `none, all`, deleting the Bar route and minting the 11th Pass
                    // route. §1.5 names the partial source; the same argument covers the target, because the
                    // per-item pattern the owner built is what the copy destroys.
                    $skipped[] = ['name' => $name, 'reason' => self::REASON_PARTIAL_TARGET];
                    continue;
                }
                $counts = $this->support->routing()->setForSection($target, $wanted, $columns);
                $written++;
                $items += $counts['items'];
            }
        }

        if ($written > 0) {
            // One flush for every target, so a failure halfway leaves no menu half-copied -- and the APCu clear
            // belongs with it: without the clear the floor keeps the old routing for up to 12 hours. When nothing
            // matched, nothing was written and the 43,200-second cache every waiter app reads is left alone,
            // rather than emptied so that all of them go back to the database for an answer that did not change.
            $this->support->flush();
        }

        return JsonResponse::ok($response, [
            'sections' => $written,
            'items' => $items,
            'skipped' => self::reported($skipped),
        ]);
    }

    /**
     * The candidate targets grouped by the name they are matched on. A name can hold several: two menus can each
     * have a `Σαλάτες`, and so can one menu twice.
     *
     * @param MenuSection[] $sections
     * @return array<string, MenuSection[]>
     */
    private static function byName(array $sections, ?Language $default): array
    {
        $byName = [];
        foreach ($sections as $section) {
            $name = RouteMatrix::name($section, $default);
            if ($name !== '') {
                $byName[$name][] = $section;
            }
        }

        return $byName;
    }

    /**
     * The skip list as it is published: one entry per (name, reason) pair, in the order the names were met, which
     * is the order the source menu arranges its categories in -- so the toast reads the same way twice.
     *
     * Deduplicated so that two menus each holding a partial `Σαλάτες` are one thing to tell the owner and not two.
     *
     * The key is the (reason, name) PAIR although only one reason per name is reachable today -- an ambiguous
     * source skips the name before any target of it is looked at, and the target path has only one reason of its
     * own -- so a mutant narrowing this to the name alone survives, and deliberately: the identity of an entry in
     * this list is what it tells the owner, and if a second target-side reason is ever added, a name-keyed dedupe
     * would drop it silently rather than noisily.
     *
     * @param list<array{name: string, reason: string}> $skipped
     * @return list<array{name: string, reason: string}>
     */
    private static function reported(array $skipped): array
    {
        $seen = [];
        $out = [];
        foreach ($skipped as $entry) {
            $key = $entry['reason'] . "\0" . $entry['name'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $entry;
        }

        return $out;
    }

    /**
     * The one set every source of this name agrees on, with the reason there is no such set: when a cell of any of
     * them is partial, or when two categories of the same name in the source menu disagree about a column.
     *
     * The second case is not hypothetical arithmetic -- a menu may hold two categories of one name, and nothing in
     * the schema forbids it -- and before this it resolved itself as "whichever the loop reached last", wrote the
     * target twice and counted it twice.
     *
     * @param MenuSection[] $deciding sources of this name that have something to say
     * @param Printer[] $columns
     * @param array<int, array<int, string>> $states by section id, then printer id
     * @return array{0: Printer[]|null, 1: string|null} the selection, or null and one of this class's REASON_*
     */
    private static function agreedSelection(array $deciding, array $columns, array $states): array
    {
        $agreed = null;
        foreach ($deciding as $source) {
            $cells = $states[$source->getId()] ?? [];
            if (in_array(CategoryRouting::STATE_SOME, $cells, true)) {
                return [null, self::REASON_PARTIAL_SOURCE];
            }
            $selection = self::selected($columns, $cells);
            $ids = array_map(fn (Printer $p) => $p->getId(), $selection);
            if ($agreed === null) {
                $agreed = [$ids, $selection];
                continue;
            }
            if ($agreed[0] !== $ids) {
                return [null, self::REASON_DISAGREEING_NAMESAKES];
            }
        }

        // Nothing to copy and nothing to report: the caller has already dropped the sources that say nothing, so
        // this is only here to make the function total.
        return $agreed === null ? [null, null] : [$agreed[1], null];
    }

    /**
     * The columns an unambiguous row says yes to: the `all` ones. A `none` column is simply absent from the set,
     * which is how the service is told to take it off every item.
     *
     * @param Printer[] $columns
     * @param array<int, string> $cells by printer id
     * @return Printer[]
     */
    private static function selected(array $columns, array $cells): array
    {
        $wanted = [];
        foreach ($columns as $column) {
            if (($cells[$column->getId()] ?? null) === CategoryRouting::STATE_ALL) {
                $wanted[] = $column;
            }
        }

        return $wanted;
    }
}
