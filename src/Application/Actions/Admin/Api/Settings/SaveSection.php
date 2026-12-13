<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Settings;

use Application\Http\JsonResponse;
use Application\Services\Settings\SettingsSchema;
use Application\Services\Settings\SettingsStore;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * `PUT /admin/api/settings/{section}` with the section's fields as the body: replaces the whole section, or writes
 * nothing. An unknown section is 404; a bad or missing field is 422 with `fields.<name>` =
 * `required | invalid | too_small | too_large | too_long`. Answers {@see ListSettings::payload()}.
 */
final class SaveSection
{
    public function __construct(private SettingsStore $store, private ListSettings $list)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $section = isset($args['section']) && is_string($args['section']) ? $args['section'] : '';
        if (!SettingsSchema::has($section)) {
            return JsonResponse::error($response, 404, 'not_found', 'Άγνωστη ενότητα ρυθμίσεων');
        }

        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Μη έγκυρο αίτημα');
        }

        $errors = $this->store->save($section, $body);
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Κάποιες ρυθμίσεις δεν είναι έγκυρες', $errors);
        }

        return JsonResponse::ok($response, $this->list->payload());
    }
}
