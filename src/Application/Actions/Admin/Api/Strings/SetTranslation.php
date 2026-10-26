<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Strings;

use Application\Actions\Admin\Api\Languages\LanguageApiSupport;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Language;
use Domain\Entities\PoString;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * One input of the Κείμενα tab, saved on blur: the translation of one string in one language.
 *
 * `''` deletes the row rather than storing an empty string, which is what makes the untranslated filter and
 * Translator agree — both treat a blank as missing, and Translator skips it so the screen keeps rendering the
 * Greek label.
 */
final class SetTranslation
{
    /** Characters, not bytes: `translation` is `text`, and the bound is the spec's. */
    public const MAX_TRANSLATION = 2000;

    public const NOT_FOUND = 'Το κείμενο δεν βρέθηκε';
    public const BODY_INVALID = 'Αναμενόταν JSON σώμα';
    public const LANGUAGE_INVALID = 'Διαλέξτε μια ενεργή γλώσσα';
    public const LANGUAGE_SOURCE = 'Τα κείμενα είναι γραμμένα σε αυτή τη γλώσσα — δεν μεταφράζονται στον εαυτό τους';
    public const TRANSLATION_INVALID = 'Η μετάφραση πρέπει να είναι κείμενο έως 2000 χαρακτήρες';

    /**
     * `$strings` is the read action, because the answer is the very row the list serves and a second copy of that
     * shape here is a second thing to keep in step with it.
     */
    public function __construct(private LanguageApiSupport $support, private ListStrings $strings)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $string = $this->support->strings()->find(RouteId::of($args));
        if (!$string instanceof PoString) {
            return JsonResponse::error($response, 404, 'not_found', self::NOT_FOUND);
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', self::BODY_INVALID);
        }

        $errors = [];
        $language = $this->language($body, $errors);
        $translation = $this->translation($body, $errors);
        // Both keys are read before anything is written, so a body that fails on both is told about both.
        if ($errors !== [] || $language === null || $translation === null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        $this->write($string, $language, $translation);
        $this->support->flush();

        return JsonResponse::ok($response, ['string' => $this->strings->row($string)]);
    }

    /**
     * The language of the input, or null with the field error.
     *
     * An id that is not an ACTIVE language is a 422 and not a 404: the stale thing is the body the editor sent,
     * not the URL, and the field the screen has to correct is the language. The body's `languageId` goes through
     * RouteId like any other id, so `3000000000` is a refusal and not the SQLSTATE 22003 that bounding a value
     * past int4 against an id column raises.
     *
     * The source language is refused too, although it is a perfectly active language: the labels are its text, the
     * editor renders no input for it and progress() counts it complete by construction, so the row would be one
     * nothing can ever read back — a silent write.
     *
     * @param array<string, string> $errors
     */
    private function language(array $body, array &$errors): ?Language
    {
        $id = array_key_exists('languageId', $body) ? RouteId::from($body['languageId']) : null;
        $language = $id === null ? null : $this->support->languages()->find($id);
        if ($language === null || !$language->getIsActive()) {
            $errors['languageId'] = self::LANGUAGE_INVALID;

            return null;
        }
        if (Language::isoCodeOf($language->getLocale()) === LanguageApiSupport::SOURCE_CODE) {
            $errors['languageId'] = self::LANGUAGE_SOURCE;

            return null;
        }

        return $language;
    }

    /**
     * The translation to store, trimmed, or null with the field error. An absent or non-string value is a 422
     * rather than an empty translation, because an empty one deletes and no screen should delete by omission.
     *
     * Trimmed like every other text field on this programme's forms, and the bound is measured after the trim.
     * A value that is only whitespace therefore arrives here as `''` and clears the translation, which is the
     * same nothing: Translator skips a blank, so storing one would be a row nothing can read.
     *
     * @param array<string, string> $errors
     */
    private function translation(array $body, array &$errors): ?string
    {
        if (!array_key_exists('translation', $body) || !is_string($body['translation'])) {
            $errors['translation'] = self::TRANSLATION_INVALID;

            return null;
        }
        $translation = trim($body['translation']);
        if (mb_strlen($translation) > self::MAX_TRANSLATION) {
            $errors['translation'] = self::TRANSLATION_INVALID;

            return null;
        }

        return $translation;
    }

    /**
     * Stores the translation, or deletes the row when there is nothing to store.
     *
     * One statement either way, against the `(po_string_id, language_id)` unique pair: the obvious read-then-write
     * would have to answer a 23505 that two screens saving the same input can produce, and no test can stage that
     * race, so this is the version whose every branch is reachable. Nothing reads a translation ENTITY in this
     * request, and the answer is read back from the database, so no identity map goes stale behind it.
     *
     * The statement and the flush() that follows it are not one transaction, so a failing flush would leave this
     * write committed. Nothing is pending when it runs — the flush is there for the cache clear — so there is
     * nothing for it to fail at; a write that does leave the entity manager dirty has to revisit that.
     */
    private function write(PoString $string, Language $language, string $translation): void
    {
        $connection = $this->support->em()->getConnection();
        if ($translation === '') {
            $connection->executeStatement(
                'DELETE FROM po_string_translations WHERE po_string_id = ? AND language_id = ?',
                [$string->getId(), $language->getId()]
            );

            return;
        }

        $connection->executeStatement(
            'INSERT INTO po_string_translations (po_string_id, language_id, translation) VALUES (?, ?, ?)
             ON CONFLICT (po_string_id, language_id) DO UPDATE SET translation = EXCLUDED.translation',
            [$string->getId(), $language->getId(), $translation]
        );
    }
}
