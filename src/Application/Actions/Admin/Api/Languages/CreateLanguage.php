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
        // Look up only what parsed cleanly, then report every field problem in one answer. parse() keeps a key
        // out of `data` when it errored, so a lookup error never collides with a parse error.
        $errors += LanguageGuards::lookupErrors($data, null, $this->support);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        $language = LanguageInput::create($data, $this->support->nextPosition());
        $this->support->em()->persist($language);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException $e) {
            // A language added on another screen between the lookup above and this insert. Which column the
            // index belongs to is all the aborted transaction leaves us to go on; both are 422, as the spec's
            // list has them, so the field is the only thing at stake.
            $field = str_contains($e->getMessage(), 'languages_name_uniq') ? 'name' : 'locale';
            $message = $field === 'name' ? LanguageGuards::NAME_TAKEN : LanguageGuards::LOCALE_TAKEN;
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', [$field => $message]);
        }

        return JsonResponse::ok($response, $this->support->payload(), 201);
    }
}
