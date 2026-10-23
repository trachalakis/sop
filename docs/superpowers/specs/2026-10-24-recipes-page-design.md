# Recipes page (back-office sub-project 4) — design

**Date:** 2026-10-24
**Design source:** `design/05-back-office/BORecipes.dc.html` (B8 · Recipes — dishes & preparations, ingredients from supplies, cost & food cost, 1280×820) and `design/README.md` (tokens; "Recipes: dishes and preparations; ingredients are supplies (g/ml/pc, converted from how they're bought) or other preparations; cost per portion and food-cost % against the menu price").
**Builds on:** sub-project 1 (shell, design-system CSS, `Bo*` components, `lib/{api,i18n,toast,urlState,overlays,list,text}.js`, JSON-API conventions), 2b (Menus page, which links to a menu item's recipe) and 3 (Supplies page, whose supplies are the ingredients).

## 0. Intent

Let the owner cost a dish: write down what goes into it, in the units a cook thinks in (grams, millilitres, pieces), and see what it costs per portion and what that is as a percentage of the menu price. Preparations (tzatziki, fries, a sauce) are recipes too, measured per batch, and a dish can use them. Everything is costed from the last prices held in Supplies, so the number moves when a supplier's price moves.

The user chose to build straight from the design screen without a requirements conversation; every product decision the design does not settle is marked **(my call)** for review.

**Goals:** the B8 screen in Greek on the new shell; the model and API it needs; an honest cost rollup through preparations; retire the legacy recipe editors.
**Non-goals:** the kitchen screen that shows the method; reports (they consume the cost, they are not changed here); purchasing or stock; recipe photos; scaling a recipe for a service.
**Anti-goals:** breaking `OrdersReportService`'s food-cost figures (a report that silently changes its numbers is worse than no change); losing the `method` text or ingredient rows that exist today; making a supply's cost per gram a guess where the real pack size is unknown.

## 1. Backend

### 1.1 Model changes (one migration: `migrations/add_recipe_kind_menu_item_link_and_base_units.php`, idempotent, `--dry-run`, exit 1 on failure)

Live data is small, which is why this is safe: 3 recipes (2 linked to a menu item), 2 ingredients (both supplies, unit `kg`), 2 `menu_item_ingredients` rows.

- **A recipe serves several menu items.** The design's "On the menu" panel lists more than one (a burger on À la carte and on Take-away share one recipe). Today `recipes.menu_item_id` points the other way, one recipe to one item. Add `menu_items.recipe_id INT NULL REFERENCES recipes(id) ON DELETE SET NULL`, copy the two existing links across, then drop `recipes.menu_item_id` and the `Recipe::$menuItem` mapping. `MenuItem` gains `getRecipe()/setRecipe(?Recipe)`; `Recipe` gains `getMenuItems(): Collection` (the inverse side, ordered by menu name then item name).
- **Dish or preparation is explicit.** Add `recipes.kind VARCHAR(16) NOT NULL DEFAULT 'dish'` mapped through a new `Domain\Enums\RecipeKind` (`dish`, `prep`); the migration sets `prep` for recipes with no menu-item link and `dish` for the rest. The screen lets the owner switch kind, which also resets the yield (see §2.4).
- **A supply knows what one purchase unit contains.** Costing in grams needs it: a kilo is 1000 g, but a crate of eggs is 30 pieces and a pack of buns is 6. Add `supplies.base_unit VARCHAR(8) NULL` (`g`, `ml`, `pc`) and `supplies.base_quantity NUMERIC(12,3) NULL` (base units per purchase unit). The migration fills the obvious ones — `kg` → (g, 1000), `liters` → (ml, 1000), `item` → (pc, 1) — which covers all 311 live supplies, and leaves `carton`, `crate`, `bottle`, `pack` null, because only the owner knows what is in one. A supply with no base quantity costs nothing and is reported as such rather than guessed **(my call: a visible "set the pack size" prompt beats a wrong cost)**.
- **Ingredient quantities are in base units.** `ingredients.unit` already exists; it now holds the ingredient's base unit (`g`/`ml`/`pc` for a supply, the preparation's yield unit for a preparation). The migration converts the two existing rows from `kg` to `g` (quantity × 1000, unit `g`).
- **A stored unit must never drift from what it measures (my call).** `ingredients.unit` stays a stored column, and the invariant is that it always equals the referenced supply's `base_unit` or the referenced preparation's `yield_unit`. The two edits that could break it are refused rather than guessed at:
  - `PUT /admin/api/supplies/{id}` returns 409 `Η προμήθεια χρησιμοποιείται σε συνταγές — αλλάξτε πρώτα εκεί` when `baseUnit` would change to a different unit and any `ingredients` row references that supply. Changing only `baseQuantity` is allowed, because it rescales the cost without changing what "200 g" means.
  - `PUT /admin/api/recipes/{id}` returns the same shape of 409 when `yieldUnit` would change while another recipe uses this one as an ingredient.
  - Changing a supply's **purchase** unit (`priceUnit`) nulls `base_unit` and `base_quantity`, because a price per crate says nothing about grams. Every recipe line on that supply then costs 0 and reports `missing_base_quantity` until the owner sets the pack size — the prompt the anti-goals ask for, instead of a cost that is quietly a thousand times off.

  The alternative, deriving the unit at read time, was rejected: it turns a changed base unit into a silent re-interpretation of every stored quantity.
- `recipes.yield_unit` holds `portion` for dishes and `g`/`ml`/`pc` for preparations; `recipes.yield` is the portion count or the batch size. The three live rows need normalising: the two linked ones (yields 0 and 1, unit `item`) become dishes in `portion`, with the zero yield set to 1 so no dish starts un-costable, and "πατάτες καθαρισμένες" (yield 0.9, unit `kg`) becomes a preparation of 900 g. A yield of 0 is rejected by the API (`yield` must be greater than 0), so the cost engine's `zero_yield` problem is defence for data that predates this branch rather than a state the page can reach; it carries no `ingredientId`, so no line and no banner renders it (**corrected 2026-10-24 during execution: this line first said the page shows the yield field as the problem, which it does not and need not**).
- **The report's lookup changes direction with the link.** `OrdersReportService` builds `$recipesByMenuItemId` by querying recipes on `menu_item_id` and then divides `getFoodCost($end)` by `getYield()` — so it reads `getFoodCost()` as the cost of the whole batch, not per portion. Two consequences the implementation must honour: `RecipesRepository::findMenuItemRecipes()` (its only caller is that service, at `OrdersReportService.php:42`) moves to the new `menu_items.recipe_id` direction and keeps returning a map the service can key by menu-item id, and `Recipe::getFoodCost()` keeps returning the **batch** cost when it starts delegating to the service, so the report's arithmetic is unchanged.
- `MenuItem::getFoodCost()` is a different, older path that sums `menu_item_ingredients`; its only reader is `menu_item_recipe.twig`, which §1.5 deletes. It was to stay in the entity, unused and untouched, rather than being removed in a sub-project that is not about it **(my call)** — **reversed 2026-10-24 during execution: it was deleted. Once this sub-project converted ingredient quantities to base units, that method's `quantity × price` sum silently meant something a thousand times off, and leaving unreachable code holding the old arithmetic is a trap for whoever reaches for it next. Zero readers were confirmed before deleting.**
- Unchanged and untouched: `recipes.duration`, `recipes.comments` (the method text), and the `menu_item_ingredients` table, which is the legacy "supplies straight on a menu item" path that no screen in this sub-project reads **(my call: leaving it alone is cheaper than migrating two rows nobody looks at)**.

### 1.2 Cost engine

New `Domain\Services\RecipeCostService`:

- `costOf(Recipe $recipe, ?DateTimeInterface $at = null): RecipeCost` where `RecipeCost` carries `batch` (the whole yield), `perUnit` (`batch / yield`, 0 when the yield is 0), `lines` (per ingredient: `cost`, `shareOfBatch`), and `problems` (a list of `{ingredientId, kind}` for `missing_base_quantity`, `missing_record`, `cycle`).
- A supply line costs `quantity × (price ÷ base_quantity)`, with `price` the current price or `getPriceAt($at)` when a date is given. A preparation line costs `quantity × (that preparation's perUnit)`, computed recursively.
- Recursion is memoised per call and guarded by a visited set: a cycle contributes 0 and is reported as a `cycle` problem rather than throwing. The design's depth cap of 6 is replaced by the visited set **(my call: a cap silently truncates a legitimately deep chain, a visited set cannot)**.
- `Recipe::getFoodCost(?DateTimeInterface)` is rewritten to delegate to the service so `OrdersReportService` keeps its signature and its numbers stay comparable. The meaning of a quantity changes with this sub-project (base units, not purchase units), so the migration's conversion of the two live rows is what keeps those numbers correct.

### 1.3 JSON API (`src/Application/Actions/Admin/Api/Recipes/`, conventions from CLAUDE.md)

One list payload plus per-record writes, as in Supplies.

- `GET /admin/api/recipes` → `{recipes: [RecipeSummary], supplies: [SupplyRef], menuItems: [MenuItemRef], units: [{id, label}]}`.
  - `RecipeSummary {id, name, kind, yield, yieldUnit, perUnitCost, batchCost, ingredientCount, menuItemCount, usedInCount, hasProblems}`, ordered by name.
  - `SupplyRef {id, name, groupName, price, priceUnit, baseUnit, baseQuantity, costPerBase}` (`costPerBase` null when the base quantity is missing), ordered by name.
  - `MenuItemRef {id, name, menuName, price, recipeId, isDrink}`, ordered by menu name then item name; non-archived and active items only.
  - **What counts as "needing a recipe" (my call).** The live menus hold 687 non-archived items, of which 399 are drinks and 51 inactive, and exactly 2 have a recipe — so a naive count would shout "685 items without a recipe", which is noise about bottled beer. The header's count and the red note under the list therefore count active, non-drink items only. The link select still lists every active item without a recipe, drinks included, because a cocktail may well deserve one. Both numbers come from the same payload, so the page needs no extra query.
- `GET /admin/api/recipes/{id}` → `{recipe: RecipeDetail, summary: RecipeSummary}` — the same pair every write answers with, so opening a recipe also corrects the cost on the list row that opened it (**corrected 2026-10-23 during execution: this line first said `{recipe}` alone, and the page's row-opening interaction cannot work without the summary**). `RecipeDetail` adds `method`, `ingredients: [{id, kind: 'supply'|'preparation', refId, name, quantity, unit, cost, shareOfBatch, problem}]` in insertion order, `menuItems: [{id, name, menuName, price, foodCost}]` (`foodCost` = perUnitCost ÷ price, null when the price is 0), `usedIn: [{recipeId, name, kind, quantity, unit}]`, and `problems`.
- Writes: `POST /admin/api/recipes` (`{name, kind}`, 201; a dish starts at 1 portion, a preparation at 1000 g); `PUT /admin/api/recipes/{id}` (`{name?, kind?, yield?, yieldUnit?, method?}`); a `kind` change is refused with 409 while the recipe is in use — `Χρησιμοποιείται σε: {names} — αφαιρέστε το από εκεί πρώτα` for a preparation that other recipes consume, and `Συνδεδεμένο με: {items} — αποσυνδέστε τα πρώτα` for a dish with linked menu items — because the quiet alternative, detaching them, would drop a sold dish's cost out of the reports **(my call, matching the delete guard)**; `DELETE /admin/api/recipes/{id}` (204; 409 `Χρησιμοποιείται σε: {names} — αφαιρέστε το από εκεί πρώτα` while another recipe uses it; deleting a dish recipe nulls its menu items' `recipe_id`); `POST /admin/api/recipes/{id}/duplicate` (201, copies name + " (αντίγραφο)", kind, yield, method and every ingredient row, links no menu items).
- Ingredients: `POST /admin/api/recipes/{id}/ingredients` (`{kind, refId, quantity?}` — default 100 for g/ml, 1 for pc; 422 when the referenced supply or preparation is unknown, when it is the recipe itself, or when adding it would create a cycle); `PUT /admin/api/ingredients/{id}` (`{quantity}`, ≥ 0); `DELETE /admin/api/ingredients/{id}` (200 with the `{recipe, summary}` pair — the caller needs the recalculated cost, so this one does not answer 204; **corrected 2026-10-23 during execution**).
- Menu-item links: `PUT /admin/api/menu-items/{id}/recipe` (`{recipeId: int|null}` — null unlinks; 422 when the recipe is a preparation, since only a dish can be sold).
- Changing a supply's price or base quantity changes every cost, so the Supplies API's writes must clear the same APCu cache the recipes API uses: both already call their support class's `flush()`, which clears the whole cache.
- Permissions: `migrations/add_api_permissions_for_recipes.php`, copied from the supplies one, granting the roles of `/admin/recipes` to `admin/api/recipes`, `admin/api/ingredients` and `admin/api/menu-items` **(my call: `/admin/menu-items/{id}/recipe` sits under its own path because it writes a menu item, not a recipe)**.

### 1.4 Supplies page addition

The Supplies drawer gains one row, "Περιεχόμενο μονάδας": a base-unit select (Γραμμάρια / Μιλιλίτρα / Τεμάχια) and a quantity field, with the hint "Πόσα {base} έχει ένα {purchase unit} — χρειάζεται για το κόστος στις συνταγές." The supplies list shows "Λείπει το περιεχόμενο" on a supply whose base quantity is missing and that is used in a recipe. The supplies API accepts `baseUnit` and `baseQuantity` (both nullable; a quantity without a unit, or ≤ 0, is 422), and `SupplySerializer` gains both fields. **(my call: the alternative, a separate screen for pack sizes, would leave the field far from the price it belongs next to.)**

### 1.5 Page action and removals

`Application\Actions\Admin\Recipes` renders `admin/bo_skeleton.twig` with `section: 'recipes'`, `pageTitle: 'Συνταγές'`, `activeNavLink: 'recipes'`, `props: {data: <the list payload>, selected: <RecipeDetail|null>}`. Selection comes from `?recipe=<id>`; `?item=<menuItemId>` selects that item's recipe when it has one. When it has none the page selects nothing and offers one button, "Δημιουργία συνταγής για {item}", which creates the recipe and links the item — a GET must never write, and that is what the Menus item drawer's "Συνταγή" link needs.

**There are no client-side drafts (my call).** "+ Νέα συνταγή πιάτου" and "+ Νέα παρασκευή" POST immediately with the placeholder name "Νέα συνταγή" or "Νέα παρασκευή", then select the new row with its name field focused and the ingredient picker open, as the design shows. The ingredient endpoints need a recipe id to attach to, so the alternative — holding an unsaved recipe in the browser — would mean a second code path for every write and a first save that fires three requests. The cost is that abandoning a new recipe leaves a placeholder row in the list, which is visible and one click to delete.

- Removed routes and actions: `/admin/recipes/create|update|delete` (`CreateRecipe`, `UpdateRecipe`, `DeleteRecipe`) and `GET|POST /admin/menu-items/recipe` (`MenuItemRecipe`); templates `recipes.twig`, `create_recipe.twig`, `update_recipe.twig`, `menu_item_recipe.twig`.
- Kept: `GET /admin/recipes/print` (`PrintRecipe`, `print_recipe.twig`) — the design has no print view and the kitchen uses this one; its back-link points at `/admin/recipes?recipe=X`.
- The Menus item drawer's "Συνταγή" link changes from `/admin/menu-items/recipe?id=` to `/admin/recipes?item=`; `menu_item_statistics.twig`'s recipe tab link changes the same way. A route test pins the removed and kept routes.

## 2. Front end

### 2.1 Files

```
frontend/src/admin/sections/recipes/
  main.js            mounts RecipesApp with the embedded props
  RecipesApp.vue     header, list pane, editor, overlays
  useRecipes.js      state + API calls
  recipes.js         pure helpers: costText, foodCostBand, summaryText, searchRecipes,
                     kindLabel, yieldText, listSubline, ingredientSubline, draftOf
  RecipeList.vue     search, All/Dishes/Preparations filter, rows, the unlinked-items note
  RecipeEditor.vue   name, kind, yield, cost card, ingredient table, panels
  IngredientRow.vue  one ingredient line with its quantity field
  IngredientPicker.vue  the add-ingredient overlay (preparations first, then supplies)
  MenuLinkPanel.vue  "On the menu" rows with food-cost chips, and the link select
  *.test.js
frontend/src/admin/messages/el.js         adds recipes.*
frontend/src/admin/styles/components.css  adds the classes in §2.6
```

Reused unchanged: `BoHeader`, `BoChip`, `BoField`, `BoSegmented`, `BoConfirmInline`, `BoToast`, `BoEmpty`, `BoIcon`, `BoModal` (for the picker), plus `api`, `t`/`plural`, `useUrlState`, `useToast`, `lib/text.js`.

### 2.2 State and URL

`useRecipes(props)` holds `recipes` (summaries), `supplies`, `menuItems`, `units`, `recipe` (the open detail), `recipeId`, `filter` (`all|dish|prep`), `q`, `pickerOpen`, `busy`. The URL mirrors `recipe` and `item`. Selecting a recipe fetches `GET /admin/api/recipes/{id}`; every write replaces the affected records from the response, and because any edit moves the cost, a write returns the recalculated detail and the list summary for that recipe, which the composable swaps in. Switching selection while a request is in flight must not let the old response overwrite the new recipe (the Menus `selectMenu` guard is the pattern).

### 2.3 The screen (Greek; design mapping)

**Header.** "Συνταγές"; summary "{d} συνταγές πιάτων · {p} παρασκευές · {k} προϊόντα μενού χωρίς συνταγή"; actions "+ Νέα παρασκευή" and "+ Νέα συνταγή πιάτου".

**Left pane (300px).** Search "Αναζήτηση συνταγής"; a three-way filter (Όλες / Πιάτα / Παρασκευές); one row per recipe with the name, the cost ("€2,84 / μερίδα" for a dish, "€0,42 / 100 g" for a preparation, "€0,30 / τεμ." when the yield unit is pieces), and a second line that is the count of linked menu items for a dish or the count of recipes using it for a preparation — in red when a dish is on no menu or a preparation is used nowhere, because both mean a cost nobody sees. Under the list: "{k} προϊόντα μενού δεν έχουν συνταγή — το κόστος τους είναι άγνωστο στις αναφορές." or "Κάθε προϊόν μενού έχει συνταγή." Empty state "Καμία συνταγή δεν ταιριάζει."

**Editor (right).** Nothing selected: "Διαλέξτε μια συνταγή αριστερά, ή ξεκινήστε μια νέα." Otherwise: the name field; a Πιάτο / Παρασκευή segmented control; the yield ("κάνει {n} μερίδες" for a dish, "{n} {unit} ανά παρτίδα" with a unit select for a preparation); and a cost card showing "Κόστος ανά μερίδα" / "Κόστος ανά 100 {unit}" with the figure and a sub-line ("{n} υλικά · με τις τελευταίες τιμές", or "παρτίδα €18,40 · με τις τελευταίες τιμές").

**Ingredients.** A table `minmax(0,1.6fr) 150px 90px 36px`: Υλικό (name; a "ΠΑΡΑΣΚΕΥΗ" chip when it is one; sub-line "€9,80 / kg · 34% του κόστους", or "€0,42 ανά 100 g · 12% του κόστους" for a preparation) · Ποσότητα (a number field with the unit beside it) · Κόστος · remove. A row whose supply has no base quantity reads "Λείπει το περιεχόμενο της μονάδας — ορίστε το στις Προμήθειες" in red and costs 0; a row whose record is gone reads "Διαγράφηκε — αφαιρέστε τη γραμμή". Empty state "Κανένα υλικό ακόμη — προσθέστε προμήθειες ή παρασκευές." Below: "+ Προσθήκη υλικού" opening `IngredientPicker` (search, preparations first with "€x ανά 100 {unit}", then supplies with "€x / {purchase unit}"; a preparation already used, the recipe itself, and anything that would make a cycle are left out; footer note "Τα νέα υλικά δημιουργούνται στις Προμήθειες").

**Panels (a responsive row of cards).** "Στο μενού": one row per linked menu item with the item name, "{menu} · πωλείται {price}" and a food-cost chip "{n}% food cost" coloured green to 35%, amber to 45%, red above; an unlink button; a select "+ Σύνδεση προϊόντος μενού…" listing items with no recipe; the note "Food cost = κόστος συνταγής ÷ τιμή μενού. Στόχος 25–35% στο φαγητό." A preparation shows no such panel. "Χρησιμοποιείται σε": one row per recipe using this one, with the quantity ("150 g ανά μερίδα" / "ανά παρτίδα"), clicking through to it; "Δεν χρησιμοποιείται σε καμία συνταγή ακόμη."

**Method.** A textarea, "Μέθοδος", with the hint "σύντομες οδηγίες για την κουζίνα· εμφανίζονται στην οθόνη κουζίνας όταν πατήσουν το πιάτο".

**Footer.** "Διαγραφή συνταγής" (an inline confirm that warns how many menu items lose their recipe; disabled with the 409 reason when another recipe uses this one), "Αντίγραφο", and the note "Αποθηκεύεται αυτόματα · τα κόστη χρησιμοποιούν τις τελευταίες τιμές από τις Προμήθειες".

### 2.4 Editing model

The design has no save button: edits save automatically. Name, yield, quantity and method autosave 600 ms after typing stops (and immediately on blur); the kind switch, a unit change, adding or removing an ingredient, and linking or unlinking a menu item save at once. The footer note is the only feedback on success; a failure shows the server message inline next to the field it came from and leaves the typed value in place. **(my call, following the design: there is no undo, so a mistyped quantity is corrected by typing again. Deleting a recipe and removing an ingredient both ask first — the ingredient only when it is the last one, since a removed row is one click to re-add.)** Switching kind resets the yield the way the design does: to Πιάτο means 1 portion, to Παρασκευή means 1000 g (or keeps a non-portion unit already set).

### 2.5 Costs are read-only in this screen

Every figure comes from the server's `RecipeCostService`, never recomputed in the browser, so the page and the reports can never disagree. A write returns the recalculated detail; the list row's cost updates from the same response.

### 2.6 CSS additions (`components.css`, all `bo-`)

`.bo-recipes` (the `300px minmax(0,1fr)` grid, one column under 900px), `.bo-recipe-row` / `__cost` / `__sub` / `.is-selected`, `.bo-table--ingredients` (the column template above; under 600px `minmax(0,1fr) 110px 36px` hiding the cost column), `.bo-cost-card`, `.bo-panels` (`repeat(auto-fit, minmax(260px,1fr))`), `.bo-panel` / `__row`, `.bo-chip--fc-good` / `--fc-warn` / `--fc-bad` (the three bands), `.bo-qty` (the number field with its unit). Reuse `.bo-page--pane`, `.bo-toolbar`, `.bo-cats__row-main`, `.bo-link-btn`, `.bo-empty`.

### 2.7 Messages

All strings under `recipes.*` in `messages/el.js`; unit labels under `recipes.units` (g Γραμμάρια, ml Μιλιλίτρα, pc Τεμάχια, portion Μερίδα) and the list/chip wording under `recipes.list.*` and `recipes.fc.*`.

## 3. Testing

- PHP: the migration (run, re-run, and the data it converts — the two kg ingredient rows, the two menu-item links, the kind backfill, the base-unit defaults for all 311 supplies); `RecipeCostServiceTest` (a supply line with a pack size, a missing base quantity costing 0 with a problem, a preparation nested two deep, a cycle reported not thrown, `getPriceAt` honoured for a dated cost, and `Recipe::getFoodCost` agreeing with the service); `RecipesApiTest` (list and detail shapes and ordering, create/update/delete, the 409 while used, duplicate copying rows but no links, ingredient add rejecting a cycle and the recipe itself, quantity update, menu-item link rejecting a preparation, unlink); `SuppliesApiTest` extended for `baseUnit`/`baseQuantity`; `RecipesPageTest` (skeleton, props, `?recipe=`, `?item=` both branches); `AdminRoutesTest` extended.
- Vitest: `recipes.test.js` for the helpers (cost text per kind and unit, the three food-cost bands at their boundaries, the summary with and without the unlinked tail, search, the sub-lines); component tests for `IngredientPicker` (exclusions and search), `IngredientRow` (quantity debounce and the two problem states), `MenuLinkPanel` (bands, link and unlink), `RecipeList` (filter, red warnings), `RecipeEditor` (kind switch resetting the yield, autosave firing once per pause, a server field error staying put); `RecipesApp.test.js` with `api` mocked: render from props, select a recipe, the stale-response guard, add and remove an ingredient with the cost updating from the response, link a menu item, duplicate, delete with the confirm, `?item=` pre-filling a new dish.
- Manual (user): the checklist in the plan, at 1280px and 390px, including one dish that uses a preparation and one supply whose pack size is missing.

## 4. Files (summary)

New: `frontend/src/admin/sections/recipes/`, `migrations/add_recipe_kind_menu_item_link_and_base_units.php`, `migrations/add_api_permissions_for_recipes.php`, `src/Domain/Enums/RecipeKind.php`, `src/Domain/Services/RecipeCostService.php` (+ its `RecipeCost` value object), `src/Application/Actions/Admin/Api/Recipes/*`, `src/Application/Serializers/{RecipeSerializer,IngredientSerializer,MenuItemRefSerializer}.php`, the tests above.
Changed: `src/Domain/Entities/{Recipe,Ingredient,MenuItem,Supply}.php`, `src/Application/Services/OrdersReportService.php` (the recipe lookup's direction), `src/Application/Actions/Admin/Recipes.php` (rewritten), `src/Application/Serializers/SupplySerializer.php`, the supplies API input parser and drawer, `app/routes.php`, `src/templates/admin/{print_recipe,menu_item_statistics}.twig`, the Menus item drawer's recipe link, `frontend/src/admin/messages/el.js`, `frontend/src/admin/styles/components.css`, `CLAUDE.md`.
Removed: the four legacy actions and four templates listed in §1.5.
