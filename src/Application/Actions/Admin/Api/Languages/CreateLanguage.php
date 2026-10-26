<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages;

use Application\Actions\Admin\Api\Languages\Input\LanguageInput;
use Application\Http\JsonResponse;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class CreateLanguage
{
    public function __construct(private LanguageApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        ['data' => $data, 'errors' => $errors] = LanguageInput::parse($body, true);
        // Look up what parsed, then report every field problem in one answer; `+=` keeps the parse error for a
        // key the lookup also has something to say about. A valid `code` beside a bad `locale` or `name` leaves
        // the catalogue's own value in `data`, so the lookup can spend a query on a value the caller never sent —
        // the parse error wins, the answer is 422 either way, and nothing is written.
        $errors += LanguageGuards::lookupErrors($data, null, $this->support);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        $language = LanguageInput::create($data, $this->support->nextPosition());
        $this->support->em()->persist($language);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException $e) {
            // A language added on another screen between the lookup above and this insert. The index named in
            // the message is all the aborted transaction leaves us to go on, and only these two mean a taken
            // value: `languages` also carries its primary key and the single-default index, and reporting a
            // desynced `languages_id_seq` as "that code is taken" would send the owner after the wrong thing.
            $taken = [
                'languages_locale_uniq' => ['locale', LanguageGuards::LOCALE_TAKEN],
                'languages_name_uniq' => ['name', LanguageGuards::NAME_TAKEN],
            ];
            foreach ($taken as $index => [$field, $message]) {
                if (str_contains($e->getMessage(), $index)) {
                    return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', [$field => $message]);
                }
            }
            throw $e;
        }

        return JsonResponse::ok($response, $this->support->payload(), 201);
    }
}
