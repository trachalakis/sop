<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Languages;

use Application\Actions\Admin\Api\Languages\Input\LanguageInput;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateLanguage
{
    public function __construct(private LanguageApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $language = $this->support->languages()->find(RouteId::of($args));
        if ($language === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η γλώσσα δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        ['data' => $data, 'errors' => $errors] = LanguageInput::parse($body, false);
        $errors += LanguageGuards::lookupErrors($data, $language, $this->support);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }
        $refusal = LanguageGuards::refuseOnSave($language, $data, $this->support);
        if ($refusal !== null) {
            return JsonResponse::error($response, 409, 'conflict', $refusal);
        }

        LanguageInput::apply($language, $data);
        try {
            $this->support->flush();
        } catch (UniqueConstraintViolationException $e) {
            // A rename that collided with one made on another screen since the lookup above. `name` is the only
            // unique column this endpoint can write, so any other index in the message is a different fault and
            // must not be dressed up as a taken name (see CreateLanguage).
            if (!str_contains($e->getMessage(), 'languages_name_uniq')) {
                throw $e;
            }
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['name' => LanguageGuards::NAME_TAKEN]);
        }

        return JsonResponse::ok($response, $this->support->payload());
    }
}
