<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages;

use Domain\Entities\Language;

/** The checks that need the database, shared by the languages write actions. */
final class LanguageGuards
{
    public const LOCALE_TAKEN = 'Υπάρχει ήδη γλώσσα με αυτόν τον κωδικό';
    public const NAME_TAKEN = 'Υπάρχει ήδη γλώσσα με αυτό το όνομα';

    /**
     * The only two unique indexes on `languages` that mean "a value the owner typed is taken", and the field
     * each one belongs to. `languages` also carries `idx_16413_primary` and `languages_single_default_uniq`,
     * and both raise the very same `UniqueConstraintViolationException`.
     */
    private const TAKEN_BY_INDEX = [
        'languages_locale_uniq' => 'locale',
        'languages_name_uniq' => 'name',
    ];

    public const DEFAULT_DEACTIVATE = 'Η προεπιλεγμένη γλώσσα δεν μπορεί να απενεργοποιηθεί — ορίστε πρώτα άλλη γλώσσα ως προεπιλογή';
    public const DEFAULT_DEMOTE = 'Η προεπιλεγμένη γλώσσα δεν μπορεί να πάψει να είναι προεπιλογή — ορίστε άλλη γλώσσα ως προεπιλογή';
    public const DEFAULT_ELSEWHERE = 'Η προεπιλογή ορίζεται με την ενέργεια προεπιλογής, όχι με αποθήκευση της γλώσσας';
    public const DEFAULT_INACTIVE = 'Η γλώσσα είναι ανενεργή — ενεργοποιήστε την πρώτα για να γίνει προεπιλογή';
    public const DEFAULT_DELETE = 'Η προεπιλεγμένη γλώσσα δεν διαγράφεται — ορίστε πρώτα άλλη γλώσσα ως προεπιλογή';

    /**
     * The field errors for a locale or a name another language already holds, so a form shows both at once.
     *
     * Both columns carry a unique index, so this is a nicer answer to a question the database would refuse
     * anyway — except that it names the field, which a 23505 cannot.
     *
     * @param array $data parsed input; only `locale` and `name` matter here
     * @param Language|null $current the language being edited; null on create
     * @return array<string, string>
     */
    public static function lookupErrors(array $data, ?Language $current, LanguageApiSupport $support): array
    {
        $errors = [];
        $taken = [
            'locale' => self::LOCALE_TAKEN,
            'name' => self::NAME_TAKEN,
        ];
        foreach ($taken as $key => $message) {
            if (!array_key_exists($key, $data)) {
                continue;
            }
            $other = $support->languages()->findOneBy([$key => $data[$key]]);
            // The language's own stored value is not a duplicate: resending it must keep working.
            if ($other !== null && $other->getId() !== $current?->getId()) {
                $errors[$key] = $message;
            }
        }

        return $errors;
    }

    /**
     * The field a 23505 on `languages` is about — `'locale'`, `'name'` — or null when the violation is not a
     * taken value and the caller must rethrow.
     *
     * The write endpoints look a locale and a name up before writing, so reaching here at all means a second
     * screen wrote between the lookup and the insert; the index named in the driver's message is the only thing
     * left to go on, because a 23505 aborts the transaction and no query may run after it. A desynced
     * `languages_id_seq` and a second default raise the same exception class, and reporting either as "that code
     * is already taken" would send the owner after a duplicate that is not there.
     *
     * @param string $driverMessage UniqueConstraintViolationException::getMessage()
     */
    public static function fieldForUniqueViolation(string $driverMessage): ?string
    {
        foreach (self::TAKEN_BY_INDEX as $index => $field) {
            if (str_contains($driverMessage, $index)) {
                return $field;
            }
        }

        return null;
    }

    /** The refusal for a value another language holds, by the field fieldForUniqueViolation() named. */
    public static function takenMessage(string $field): string
    {
        return $field === 'name' ? self::NAME_TAKEN : self::LOCALE_TAKEN;
    }

    /**
     * The Greek refusal when this save would leave the screen without a usable default, or null when it is fine.
     *
     * Two rules, both about the transition rather than the submitted value, so resending the stored state is a
     * no-op: the default language stays active, and the default is never moved by a plain save. The second is
     * why `isDefault` is parsed at all — `PUT /{id}/default` owns the switch, because clearing the old default
     * and setting the new one has to happen in that order in one transaction (the partial unique index cannot be
     * deferred), and a setter here would be the accidental order the spec warns about.
     *
     * Both rules read the row and nothing else, so `$support` is unused here today; it is in the signature the
     * other sections' `refuseOnSave()` have, and every rule that joins these two will need it.
     *
     * @param array $data parsed input; only `isActive` and `isDefault` matter here
     */
    public static function refuseOnSave(Language $language, array $data, LanguageApiSupport $support): ?string
    {
        if (($data['isActive'] ?? true) === false && $language->getIsActive() && $language->getIsDefault()) {
            return self::DEFAULT_DEACTIVATE;
        }
        if (array_key_exists('isDefault', $data) && $data['isDefault'] !== $language->getIsDefault()) {
            return $data['isDefault'] === false ? self::DEFAULT_DEMOTE : self::DEFAULT_ELSEWHERE;
        }

        return null;
    }

    /**
     * The Greek refusal when this language cannot become the default, or null when nothing stands in the way.
     *
     * Two rules. An inactive language is refused because both bill-printing screens preselect the default *from
     * the active list*: an inactive default means no row matches and every bill silently opens in the first
     * active language instead. A language missing menu names is refused because the Menus API treats the default
     * language's name as mandatory, so the switch would make those items and sections unsaveable — the count is
     * in the refusal, and `GET /admin/api/languages` carries it per language so the screen can warn beforehand.
     *
     * The caller is expected to have dealt with the language that is already the default: promoting it is a
     * no-op, and running these rules against it would refuse the state the install is already in.
     */
    public static function refuseOnDefault(Language $language, LanguageApiSupport $support): ?string
    {
        if (!$language->getIsActive()) {
            return self::DEFAULT_INACTIVE;
        }
        $missing = $support->missingDefaultNames($language);

        return $missing > 0 ? self::missingNamesRefusal($missing) : null;
    }

    /**
     * The Greek refusal when this language cannot be deleted, or null when nothing stands in the way.
     *
     * The default is refused first, because that refusal has nothing to do with what it holds and the owner's
     * next move is a different one. Everything else is LanguageApiSupport::deletable()'s single rule; the
     * per-kind counts are read only to say what is in the way, never to decide.
     */
    public static function refuseOnDelete(Language $language, LanguageApiSupport $support): ?string
    {
        if ($language->getIsDefault()) {
            return self::DEFAULT_DELETE;
        }
        if ($support->deletable($language)) {
            return null;
        }

        return self::heldBy($support->translationCounts($language->getId()));
    }

    /** The make-default refusal naming how many items and sections have no name in the language. */
    public static function missingNamesRefusal(int $missing): string
    {
        return sprintf(
            $missing === 1
                ? '1 είδος ή κατηγορία του καταλόγου δεν έχει όνομα σε αυτή τη γλώσσα — συμπληρώστε το πρώτα'
                : '%d είδη ή κατηγορίες του καταλόγου δεν έχουν όνομα σε αυτή τη γλώσσα — συμπληρώστε τα πρώτα',
            $missing
        );
    }

    /**
     * The delete refusal naming what the language holds, or null when it holds nothing. Kinds with a zero count
     * are left out, as the Staff page's blocker message does.
     *
     * @param array{interface: int, items: int, sections: int} $counts from LanguageApiSupport::translationCounts()
     */
    public static function heldBy(array $counts): ?string
    {
        // [singular, plural] per kind. "Κείμενα" is what the back office calls the interface strings tab.
        $nouns = [
            'interface' => ['μετάφραση κειμένου', 'μεταφράσεις κειμένων'],
            'items' => ['όνομα είδους', 'ονόματα ειδών'],
            'sections' => ['όνομα κατηγορίας', 'ονόματα κατηγοριών'],
        ];
        $clauses = [];
        foreach ($nouns as $kind => [$one, $many]) {
            $count = $counts[$kind] ?? 0;
            if ($count > 0) {
                $clauses[] = $count . ' ' . ($count === 1 ? $one : $many);
            }
        }
        if ($clauses === []) {
            return null;
        }
        $last = array_pop($clauses);
        $list = $clauses === [] ? $last : implode(', ', $clauses) . ' και ' . $last;

        return 'Η γλώσσα έχει ' . $list . ' — απενεργοποιήστε την αντί να διαγραφεί';
    }
}
