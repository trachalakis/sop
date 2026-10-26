<?php

declare(strict_types=1);

namespace Application\Actions\Admin;

use Application\Actions\Admin\Api\Languages\LanguageApiSupport;
use Application\Actions\Admin\Api\Languages\ListLanguages;
use Application\Actions\Admin\Api\Strings\ListStrings;
use Application\Http\RouteId;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\Twig;

/**
 * The Languages page: the languages payload, the first page of the string store and the language the texts are
 * written in, embedded as Vue props.
 *
 * Both payloads are the API's own (`ListLanguages::payload()`, `ListStrings::payload()`), so the first paint and
 * every later read serve the screen the same shapes and there is no second copy of either to drift.
 *
 * The tab is URL state and not a prop: `useLanguages` reads `?tab=` itself. `?q=`, `?only=` and `?page=` are read
 * here as well, because the first page of the store has to be the page the URL asks for:
 *
 * - `page` is the one of the three the screen can correct by itself (`ListStrings` echoes which page it served and
 *   the composable refetches when that disagrees with the URL), and it is served **as asked for, never clamped** —
 *   a clamp would hand the screen a page the URL does not name, which it would then fetch again, for the same
 *   empty view one query later.
 * - `q` and `only` are **not** echoed in the payload, so nothing downstream can notice them being ignored: a page
 *   action that dropped them would serve the whole store under a filter chip saying otherwise, for as long as the
 *   owner left the screen open.
 *
 * None of the three is validated into a refusal, because this is a page and not an endpoint: a hand-edited
 * `?page=abc` renders the first page, and an unreadable `?q[]=x` is no search at all. The endpoints answer 422 for
 * the same values, which is where a client that built them deserves to be told.
 */
final class Languages
{
    public function __construct(
        private Twig $twig,
        private ListLanguages $languages,
        private ListStrings $strings
    ) {
    }

    public function __invoke(Request $request, Response $response): Response
    {
        $query = $request->getQueryParams();

        return $this->twig->render($response, 'admin/bo_skeleton.twig', [
            'section' => 'languages',
            'pageTitle' => 'Γλώσσες',
            'activeNavLink' => 'languages',
            'props' => [
                'data' => $this->languages->payload(),
                'strings' => $this->strings->payload(
                    self::search($query),
                    self::filter($query),
                    self::page($query)
                ),
                // The constant, never a literal: the Κείμενα tab renders no column for this language, and
                // `SetTranslation` refuses a write against it, so the two have to be the same value.
                'sourceCode' => LanguageApiSupport::SOURCE_CODE,
            ],
        ]);
    }

    /** The needle, or '' for anything that is not a string (`?q[]=x` arrives as an array). */
    private static function search(array $query): string
    {
        $q = $query['q'] ?? null;

        return is_string($q) ? $q : '';
    }

    /** The untranslated filter, or null for the whole store — the only two things `ListStrings` filters on. */
    private static function filter(array $query): ?string
    {
        return ($query['only'] ?? null) === ListStrings::ONLY_UNTRANSLATED ? ListStrings::ONLY_UNTRANSLATED : null;
    }

    /**
     * The page asked for, or the first one.
     *
     * Through `RouteId` like every other number off a URL: the value is multiplied into a slice offset, and
     * `?page=3000000000` is the one that has no business reaching that arithmetic.
     */
    private static function page(array $query): int
    {
        return RouteId::from($query['page'] ?? null) ?? 1;
    }
}
