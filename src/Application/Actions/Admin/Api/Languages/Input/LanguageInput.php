<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages\Input;

use Application\Services\LanguageCatalog;
use Domain\Entities\Language;

/**
 * Shape-checks a languages body. Nothing here touches the database: what is already taken is
 * LanguageGuards::lookupErrors()' question, and what the default may be is LanguageGuards::refuseOnSave()'s.
 */
final class LanguageInput
{
    /** `^[a-z]{2}(_[A-Z]{2})?$`: the region is optional, so `zz` and `zz_ZZ` are both a language. */
    public const LOCALE_PATTERN = '/^[a-z]{2}(_[A-Z]{2})?\z/';
    public const MAX_NAME = 32;
    public const MAX_POSITION = 999;

    public const CODE_UNKNOWN = 'Δεν υπάρχει γλώσσα με αυτόν τον κωδικό στον κατάλογο';
    public const LOCALE_INVALID = 'Ο κωδικός της γλώσσας πρέπει να έχει τη μορφή el ή el_GR';
    public const LOCALE_FIXED = 'Ο κωδικός μιας γλώσσας δεν αλλάζει';
    public const NAME_INVALID = 'Δώστε ένα όνομα (έως 32 χαρακτήρες)';
    public const POSITION_INVALID = 'Η σειρά πρέπει να είναι ακέραιος από 0 έως 999';
    public const ACTIVE_INVALID = 'Η κατάσταση πρέπει να είναι ναι ή όχι';
    public const DEFAULT_INVALID = 'Η προεπιλογή πρέπει να είναι ναι ή όχι';
    public const DEFAULT_ON_CREATE = 'Η προεπιλογή ορίζεται από τη λίστα των γλωσσών, όχι κατά την προσθήκη';

    /**
     * On create the body is either a catalogue `code` or a free `locale` plus a `name`; on update only the keys
     * present in the body end up in `data`. A present key must always validate — there is no silent fallback.
     *
     * `code` supplies both the locale and the name from the catalogue, and a `locale` or `name` sent beside it
     * wins: every present key is honoured, so `{code: 'de', name: 'Deutsch (CH)'}` is German under a name of the
     * owner's choosing rather than a quietly ignored key.
     *
     * `locale` is refused outright on update (and so is `code`): a language's identity is its locale — three
     * translation tables point at the row through it — so changing it would silently re-label every translation
     * already typed. The key is reported rather than dropped, so a front end that sends it learns that it does.
     *
     * `isDefault` is read but never written: apply() ignores it. On update it is here only so refuseOnSave() can
     * refuse a demotion or a promotion with the 409 the screen shows, instead of a plain update changing the
     * default behind the back of the transaction that `PUT /{id}/default` needs. On create it is a 422 whatever
     * its value — there is no state for it to conflict with yet, and the list is where the default is set.
     *
     * `data` keys: locale, name, position (int), isActive (bool), isDefault (bool, never written).
     *
     * @return array{data: array, errors: array<string,string>}
     */
    public static function parse(array $body, bool $create): array
    {
        $data = [];
        $errors = [];

        if ($create) {
            $fromCatalog = array_key_exists('code', $body);
            if ($fromCatalog) {
                $entry = is_string($body['code'] ?? null) ? LanguageCatalog::find($body['code']) : null;
                if ($entry === null) {
                    $errors['code'] = self::CODE_UNKNOWN;
                } else {
                    $data['locale'] = $entry['locale'];
                    $data['name'] = $entry['native'];
                }
            }
            // Required unless the catalogue already answered them; validated whenever they are there.
            if (!$fromCatalog || array_key_exists('locale', $body)) {
                $locale = is_string($body['locale'] ?? null) ? trim($body['locale']) : '';
                if (preg_match(self::LOCALE_PATTERN, $locale) !== 1) {
                    $errors['locale'] = self::LOCALE_INVALID;
                } else {
                    $data['locale'] = $locale;
                }
            }
            if (!$fromCatalog || array_key_exists('name', $body)) {
                self::readName($body, $data, $errors);
            }
        } else {
            foreach (['locale', 'code'] as $fixed) {
                if (array_key_exists($fixed, $body)) {
                    $errors[$fixed] = self::LOCALE_FIXED;
                }
            }
            if (array_key_exists('name', $body)) {
                self::readName($body, $data, $errors);
            }
        }

        if (array_key_exists('position', $body)) {
            $position = $body['position'];
            // An integer, not a numeric string and not 1.5: the column is int4 and the screen sends a number.
            // is_int() also turns away true, which PHP would otherwise happily store as 1.
            if (!is_int($position) || $position < 0 || $position > self::MAX_POSITION) {
                $errors['position'] = self::POSITION_INVALID;
            } else {
                $data['position'] = $position;
            }
        }

        if (array_key_exists('isActive', $body)) {
            if (!is_bool($body['isActive'])) {
                $errors['isActive'] = self::ACTIVE_INVALID;
            } else {
                $data['isActive'] = $body['isActive'];
            }
        }

        if (array_key_exists('isDefault', $body)) {
            if ($create) {
                // Whatever its value: a language being added has no state to conflict with, and `false` is the
                // only value a create could honour anyway, so accepting one and refusing the other would be two
                // behaviours for one key. Dropping it silently is what this rule exists to prevent.
                $errors['isDefault'] = self::DEFAULT_ON_CREATE;
            } elseif (!is_bool($body['isDefault'])) {
                $errors['isDefault'] = self::DEFAULT_INVALID;
            } else {
                $data['isDefault'] = $body['isDefault'];
            }
        }

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * A new language from validated create data.
     *
     * Active, because the Κείμενα tab renders one input per active language: a language added inactive could not
     * be translated at all, which is the only reason the owner adds one. That is the default for a body that
     * says nothing; a body that does send `isActive` is honoured like any other present key, and nothing on the
     * screen sends one. Never the default — that is a switch of its own, with its own guards and its own
     * transaction.
     *
     * @param int $appendPosition the position for a body that sent none (LanguageApiSupport::nextPosition())
     */
    public static function create(array $data, int $appendPosition): Language
    {
        $language = new Language();
        $language->setLocale($data['locale']);
        $language->setName($data['name']);
        $language->setIsActive($data['isActive'] ?? true);
        $language->setIsDefault(false);
        $language->setPosition($data['position'] ?? $appendPosition);

        return $language;
    }

    /** Writes the parsed fields onto the language. `isDefault` is deliberately not one of them (see parse()). */
    public static function apply(Language $language, array $data): void
    {
        if (array_key_exists('name', $data)) {
            $language->setName($data['name']);
        }
        if (array_key_exists('position', $data)) {
            $language->setPosition($data['position']);
        }
        if (array_key_exists('isActive', $data)) {
            $language->setIsActive($data['isActive']);
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, string> $errors
     */
    private static function readName(array $body, array &$data, array &$errors): void
    {
        $name = is_string($body['name'] ?? null) ? trim($body['name']) : '';
        // Characters, not bytes: `languages.name` is varchar(32) and every name on this screen is Greek or
        // another non-Latin script, so strlen() would refuse a 16-letter Greek name.
        if ($name === '' || mb_strlen($name) > self::MAX_NAME) {
            $errors['name'] = self::NAME_INVALID;
        } else {
            $data['name'] = $name;
        }
    }
}
