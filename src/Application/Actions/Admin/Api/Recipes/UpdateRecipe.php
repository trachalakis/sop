<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Actions\Admin\Api\Recipes\Input\RecipeInput;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Entities\Ingredient;
use Domain\Entities\MenuItem;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

final class UpdateRecipe
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $recipe = $this->support->recipeOr404(RouteId::of($args));
        if ($recipe === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Η συνταγή δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }
        $parsed = RecipeInput::parse($body, false);
        $errors = $parsed['errors'];
        $data = $parsed['data'];

        $kind = $data['kind'] ?? $recipe->getKind();
        $kindChanges = $kind !== $recipe->getKind();
        // The unit must fit the kind the recipe ends up with, which the parser only knows when the body names one.
        if (!isset($errors['yieldUnit']) && !isset($errors['kind'])) {
            if (isset($data['yieldUnit'])) {
                if (!RecipeInput::unitFits($kind, $data['yieldUnit'])) {
                    $errors['yieldUnit'] = RecipeInput::unitMessage($kind);
                }
            } elseif ($kindChanges) {
                // The stored unit belongs to the old kind: restart the yield at the new kind's default
                // (unless the body gives a yield) so a dish never ends up as "4 portions" of a preparation.
                $data['yieldUnit'] = RecipeInput::defaultUnit($kind);
                $data['yield'] ??= RecipeInput::defaultYield($kind);
            }
        }
        if ($errors !== []) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', $errors);
        }

        if ($kindChanges) {
            // Read the unfiltered links: an archived or inactive menu item still points at this recipe.
            $items = array_map(
                fn(MenuItem $item) => $item->getTranslation('el')?->getName() ?? ($item->getTranslations()->first() ?: null)?->getName() ?? '#' . $item->getId(),
                $recipe->getMenuItems()->toArray()
            );
            if ($items !== []) {
                return JsonResponse::error($response, 409, 'conflict', 'Συνδεδεμένο με: ' . implode(', ', $items) . ' — αποσυνδέστε τα πρώτα');
            }
            if (($refusal = $this->refuseIfUsed($recipe, $response)) !== null) {
                return $refusal;
            }
        } elseif (array_key_exists('yieldUnit', $data) && $data['yieldUnit'] !== $recipe->getYieldUnit()) {
            // Every line that consumes this preparation stores its unit, so re-batching it in another unit
            // would leave those lines labelled in a unit the batch no longer is. A kind change has already
            // run the same check above, which is why only the unchanged-kind case reaches here.
            if (($refusal = $this->refuseIfUsed($recipe, $response)) !== null) {
                return $refusal;
            }
        }

        if (array_key_exists('name', $data)) {
            $recipe->setName($data['name']);
        }
        if ($kindChanges) {
            $recipe->setKind($kind);
        }
        if (array_key_exists('yield', $data)) {
            $recipe->setYield($data['yield']);
        }
        if (array_key_exists('yieldUnit', $data)) {
            $recipe->setYieldUnit($data['yieldUnit']);
        }
        if (array_key_exists('method', $data)) {
            $recipe->setComments($data['method']);
        }
        $this->support->flush();
        return JsonResponse::ok($response, $this->support->pair($recipe));
    }

    /** The 409 both unit-breaking edits answer with, or null when no other recipe uses this one. */
    private function refuseIfUsed(\Domain\Entities\Recipe $recipe, Response $response): ?Response
    {
        $users = $this->usedBy($recipe);
        if ($users === []) {
            return null;
        }
        return JsonResponse::error($response, 409, 'conflict', 'Χρησιμοποιείται σε: ' . implode(', ', $users) . ' — αφαιρέστε το από εκεί πρώτα');
    }

    /** @return string[] the names of the recipes that use this one as a preparation */
    private function usedBy(\Domain\Entities\Recipe $recipe): array
    {
        $names = array_map(
            fn(Ingredient $i) => $i->getRecipe()->getName() ?? '#' . $i->getRecipe()->getId(),
            $this->support->recipes()->ingredientsUsing($recipe)
        );
        return array_values(array_unique($names));
    }
}
