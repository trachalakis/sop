<?php

declare(strict_types=1);

namespace Application\Actions\Admin\Api\Recipes;

use Application\Actions\Admin\Api\Recipes\Input\IngredientInput;
use Application\Http\JsonResponse;
use Application\Http\RouteId;
use Domain\Enums\RecipeKind;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;

/**
 * Links a menu item to a dish recipe, or unlinks it (`recipeId: null`). Answers with the `{recipe, summary}`
 * of the recipe the item now has, or of the one it just left. When an item that had no recipe is unlinked
 * there is none to describe and both are null.
 */
final class SetMenuItemRecipe
{
    public function __construct(private RecipeApiSupport $support)
    {
    }

    public function __invoke(Request $request, Response $response, array $args = []): Response
    {
        $item = $this->support->menuItems()->find(RouteId::of($args));
        if ($item === null) {
            return JsonResponse::error($response, 404, 'not_found', 'Το πιάτο δεν βρέθηκε');
        }
        $body = $request->getParsedBody();
        if (!is_array($body)) {
            return JsonResponse::error($response, 400, 'bad_request', 'Αναμενόταν JSON σώμα');
        }

        // The key must be there: null unlinks, anything else must name a dish recipe.
        $target = null;
        if (!array_key_exists('recipeId', $body)) {
            $error = 'Δώστε τη συνταγή ή null για αποσύνδεση';
        } elseif ($body['recipeId'] === null) {
            $error = null;
        } else {
            $id = IngredientInput::id($body['recipeId']);
            $target = $id === null ? null : $this->support->recipes()->find($id);
            $error = match (true) {
                $target === null => 'Η συνταγή δεν βρέθηκε',
                $target->getKind() !== RecipeKind::dish => 'Μόνο ένα πιάτο μπορεί να συνδεθεί με είδος του μενού, όχι ένα παρασκεύασμα',
                default => null,
            };
        }
        if ($error !== null) {
            return JsonResponse::error($response, 422, 'validation', 'Μη έγκυρα στοιχεία', ['recipeId' => $error]);
        }

        $previous = $item->getRecipe();
        $item->setRecipe($target);
        $this->support->flush();
        // setRecipe() only sets the owning side. Reload both recipes so their menuItems collections
        // reflect the link that was just written, instead of the state they were loaded with.
        foreach (array_filter([$previous, $target]) as $recipe) {
            $this->support->em()->refresh($recipe);
        }

        $affected = $target ?? $previous;
        return JsonResponse::ok($response, $affected === null ? ['recipe' => null, 'summary' => null] : $this->support->pair($affected));
    }
}
