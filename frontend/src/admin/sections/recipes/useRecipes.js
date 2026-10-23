import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { searchRecipes, summaryText, unlinkedCount as countUnlinked } from './recipes.js'

const BASE = '/admin/api'
const FILTERS = ['all', 'dish', 'prep']

function toId(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 ? n : null
}

const byName = (list) => [...list].sort((a, b) => a.name.localeCompare(b.name, 'el'))

/** Replaces the summary with the same id, or inserts it, then keeps the list in name order. */
function upsert(list, summary) {
  return byName([...list.filter((r) => r.id !== summary.id), summary])
}

/**
 * State and API calls for the Recipes page. props = { data: {recipes, supplies, menuItems, units}, selected: RecipeDetail|null }.
 * Costs only ever come from the server: every write answers with the recalculated detail and that recipe's summary.
 */
export function useRecipes(props) {
  const recipes = ref(byName(props.data.recipes))
  const supplies = ref(props.data.supplies)
  const menuItems = ref(props.data.menuItems)
  const units = ref(props.data.units)
  const recipe = ref(props.selected || null)
  const url = useUrlState(['recipe', 'item'])
  const { show } = useToast()

  const filter = ref('all')
  const q = ref('')
  const pickerOpen = ref(false)
  const loading = ref(false)
  const inFlight = ref(0)
  const busy = computed(() => inFlight.value > 0)

  // The page resolves ?recipe= (or the recipe of ?item=) into `selected`; a key it could not resolve is dropped.
  url.recipe.value = recipe.value ? String(recipe.value.id) : null

  const recipeId = computed({ get: () => toId(url.recipe.value), set: (v) => { url.recipe.value = v === null ? null : String(v) } })
  const itemId = computed({ get: () => toId(url.item.value), set: (v) => { url.item.value = v === null ? null : String(v) } })

  const visibleRecipes = computed(() => searchRecipes(recipes.value, q.value, filter.value))
  const summary = computed(() => summaryText({ recipes: recipes.value, menuItems: menuItems.value }))
  const unlinkedCount = computed(() => countUnlinked(menuItems.value))

  /**
   * Items the open dish can take: the active ones with no recipe at all, drinks included. An item that belongs to
   * another dish is not offered — the option text says nothing about that dish, so picking it would move the item
   * off it silently. A preparation takes none.
   */
  const linkableItems = computed(() => {
    if (!recipe.value || recipe.value.kind !== 'dish') return []
    return menuItems.value.filter((item) => item.recipeId === null || item.recipeId === undefined)
  })

  /**
   * What the ingredient picker can offer the open recipe: preparations first, then supplies, minus the recipe itself,
   * the lines it already has and the recipes that use it directly (adding those would close a cycle). Deeper cycles are
   * only known to the server, which answers 409 and is toasted by addIngredient.
   */
  const pickerRows = computed(() => {
    const current = recipe.value
    if (!current) return []
    const usedPreps = new Set(current.ingredients.filter((i) => i.kind === 'preparation').map((i) => i.refId))
    const usedSupplies = new Set(current.ingredients.filter((i) => i.kind === 'supply').map((i) => i.refId))
    const users = new Set(current.usedIn.map((u) => u.recipeId))
    const preparations = recipes.value
      .filter((r) => r.kind === 'prep' && r.id !== current.id && !usedPreps.has(r.id) && !users.has(r.id))
      .map((r) => ({ kind: 'preparation', refId: r.id, name: r.name }))
    const rawSupplies = supplies.value
      .filter((s) => !usedSupplies.has(s.id))
      .map((s) => ({ kind: 'supply', refId: s.id, name: s.name }))
    return [...preparations, ...rawSupplies]
  })

  async function run(fn) {
    inFlight.value++
    try { return await fn() } finally { inFlight.value-- }
  }

  /* ---- swapping server answers in ---- */

  // Bumped by every selection and by every write that lands on the open recipe, so an older detail fetch cannot land over newer state.
  let detailSeq = 0
  // Bumped by every list refresh and by every local change to the list (a write landing, a link moving, a create or delete),
  // so a refresh built before that change is dropped instead of reverting it.
  let listSeq = 0

  /**
   * Swaps in an answer: always that recipe's summary; its detail only while that recipe is still the open one.
   * Either way it is newer than any fetch still in flight, so those are invalidated (an interrupted select stops loading).
   */
  function apply(answer) {
    if (!answer || !answer.recipe || !answer.summary) return
    listSeq++
    recipes.value = upsert(recipes.value, answer.summary)
    if (recipeId.value === answer.recipe.id) {
      detailSeq++
      loading.value = false
      recipe.value = answer.recipe
    }
  }

  /**
   * A recipe's cost moves every recipe that uses it, and a preparation's use count moves when a line pointing at it is
   * added or removed; the answer to a write carries only the written recipe's own summary. So after such a write the
   * list is refetched and replaced (costs only ever come from the server). The open detail is left as the write
   * returned it. Callers do not wait for it: the tokens keep the list coherent. A failed refresh keeps the list as it was.
   */
  async function refreshList() {
    const seq = ++listSeq
    try {
      const payload = await api.get(`${BASE}/recipes`)
      if (seq !== listSeq || !payload || !Array.isArray(payload.recipes)) return
      recipes.value = byName(payload.recipes)
    } catch (e) {
      // The write itself succeeded; the list simply keeps the numbers it had.
    }
  }

  const isUsed = (...summaries) => summaries.some((s) => s && s.usedInCount > 0)

  /** Makes a freshly created or copied recipe the open one, abandoning any detail fetch still in flight. */
  function open(answer) {
    detailSeq++
    listSeq++
    loading.value = false
    recipes.value = upsert(recipes.value, answer.summary)
    recipe.value = answer.recipe
    recipeId.value = answer.recipe.id
    itemId.value = null
  }

  function setMenuItemRecipe(id, target) {
    listSeq++
    menuItems.value = menuItems.value.map((i) => (i.id === id ? { ...i, recipeId: target } : i))
  }

  /** The server answers a relink with the new recipe only, so the one the item left is corrected here. */
  function leaveRecipe(previous, id) {
    listSeq++
    recipes.value = recipes.value.map((r) => (r.id === previous ? { ...r, menuItemCount: Math.max(0, r.menuItemCount - 1) } : r))
    const current = recipe.value
    if (current && current.id === previous) {
      recipe.value = { ...current, menuItemCount: Math.max(0, current.menuItemCount - 1), menuItems: current.menuItems.filter((i) => i.id !== id) }
    }
  }

  /* ---- navigation & filters ---- */

  /** Opens a recipe (or, with null, none) and fetches its detail; only the latest selection may land. */
  async function select(id) {
    const seq = ++detailSeq
    pickerOpen.value = false
    itemId.value = null
    if (id === null || id === undefined) {
      recipeId.value = null
      recipe.value = null
      loading.value = false
      return
    }
    recipeId.value = id
    if (!recipe.value || recipe.value.id !== id) recipe.value = null
    loading.value = true
    try {
      const answer = await api.get(`${BASE}/recipes/${id}`)
      if (seq !== detailSeq) return
      recipes.value = upsert(recipes.value, answer.summary)
      recipe.value = answer.recipe
    } catch (e) {
      if (seq !== detailSeq) return
      recipeId.value = null
      recipe.value = null
      show(e.message)
    } finally {
      if (seq === detailSeq) loading.value = false
    }
  }

  function setFilter(next) {
    filter.value = FILTERS.includes(next) ? next : 'all'
  }

  function setSearch(text) {
    q.value = text
  }

  /* ---- recipes ---- */

  /** Creates a recipe with a placeholder name, selects it and opens the ingredient picker. Toasts a failure, returns null. */
  async function createRecipe(kind) {
    try {
      const answer = await run(() => api.post(`${BASE}/recipes`, { name: t(`recipes.newName.${kind}`), kind }))
      open(answer)
      pickerOpen.value = true
      show(t('recipes.toast.created', { name: answer.summary.name }))
      return answer.recipe
    } catch (e) {
      show(e.message)
      return null
    }
  }

  /** Creates a dish named after the menu item, then links the item to it (in that order). Toasts a failure, returns null. */
  async function createForItem(id) {
    const item = menuItems.value.find((i) => i.id === id)
    const created = await run(async () => {
      try {
        const answer = await api.post(`${BASE}/recipes`, { name: item ? item.name : t('recipes.newName.dish'), kind: 'dish' })
        open(answer)
        show(t('recipes.toast.created', { name: answer.summary.name }))
        return answer
      } catch (e) {
        show(e.message)
        return null
      }
    })
    if (!created) return null
    try {
      await linkMenuItem(id, created.recipe.id)
    } catch (e) {
      show(e.message)
    }
    return created.recipe
  }

  /** Throws ApiError (422/409 fields) for the field to render. Silent on success: autosave must not toast. */
  async function patchRecipe(fields) {
    if (!recipe.value) return null
    const id = recipe.value.id
    const before = recipes.value.find((r) => r.id === id)
    const answer = await run(() => api.put(`${BASE}/recipes/${id}`, fields))
    apply(answer)
    if (isUsed(before, answer.summary)) refreshList()
    return answer.recipe
  }

  /** Throws (409 while the recipe is used as an ingredient). Its menu items lose their recipe. */
  async function deleteRecipe(id) {
    const victim = recipes.value.find((r) => r.id === id)
    await run(() => api.delete(`${BASE}/recipes/${id}`))
    listSeq++
    recipes.value = recipes.value.filter((r) => r.id !== id)
    menuItems.value = menuItems.value.map((i) => (i.recipeId === id ? { ...i, recipeId: null } : i))
    if (recipeId.value === id || (recipe.value && recipe.value.id === id)) {
      detailSeq++
      loading.value = false
      pickerOpen.value = false
      recipeId.value = null
      recipe.value = null
    }
    show(t('recipes.toast.deleted', { name: victim ? victim.name : '' }))
    // Its lines no longer count as uses of the preparations they pointed at.
    if (isUsed(victim) || (victim && victim.ingredientCount > 0)) refreshList()
  }

  /** The copy has the rows but no menu links; it becomes the open recipe. Toasts a failure, returns null. */
  async function duplicateRecipe(id) {
    try {
      const answer = await run(() => api.post(`${BASE}/recipes/${id}/duplicate`))
      open(answer)
      pickerOpen.value = false
      show(t('recipes.toast.duplicated', { name: answer.summary.name }))
      // The copy's lines are new uses of the preparations they point at.
      if (answer.recipe.ingredients.some((i) => i.kind === 'preparation')) refreshList()
      return answer.recipe
    } catch (e) {
      show(e.message)
      return null
    }
  }

  /* ---- ingredients ---- */

  /** Adds a line to the open recipe; the server picks the unit and a default quantity. Toasts a failure (cycle, duplicate), returns null. */
  async function addIngredient(kind, refId) {
    if (!recipe.value) return null
    const id = recipe.value.id
    const before = recipes.value.find((r) => r.id === id)
    try {
      const answer = await run(() => api.post(`${BASE}/recipes/${id}/ingredients`, { kind, refId }))
      apply(answer)
      const ref = kind === 'preparation' ? recipes.value.find((r) => r.id === refId) : supplies.value.find((s) => s.id === refId)
      show(t('recipes.toast.added', { name: ref ? ref.name : '' }))
      if (isUsed(before, answer.summary) || kind === 'preparation') refreshList()
      return answer.recipe
    } catch (e) {
      show(e.message)
      return null
    }
  }

  /** Throws ApiError (422 fields.quantity) for the field to render. Silent on success: autosave must not toast. */
  async function setQuantity(ingredientId, quantity) {
    const before = recipe.value
      ? recipes.value.find((r) => r.id === recipe.value.id)
      : null
    const answer = await run(() => api.put(`${BASE}/ingredients/${ingredientId}`, { quantity }))
    apply(answer)
    if (isUsed(before, answer.summary)) refreshList()
    return answer.recipe
  }

  /** The server answers the removal with the recalculated pair (200, not 204). Toasts a failure, returns null. */
  async function removeIngredient(ingredientId) {
    const line = recipe.value ? recipe.value.ingredients.find((i) => i.id === ingredientId) : null
    const before = recipe.value ? recipes.value.find((r) => r.id === recipe.value.id) : null
    try {
      const answer = await run(() => api.delete(`${BASE}/ingredients/${ingredientId}`))
      apply(answer)
      show(t('recipes.toast.removed', { name: line && line.name ? line.name : t('recipes.editor.ingredients.removedName') }))
      if (isUsed(before, answer.summary) || (line && line.kind === 'preparation')) refreshList()
      return answer.recipe
    } catch (e) {
      show(e.message)
      return null
    }
  }

  /* ---- menu links ---- */

  /**
   * Links a menu item to a recipe (default: the open one), moving it off another recipe if it had one. Throws ApiError.
   * Only the target comes back, so the recipe the item left, in the list and in the open detail, is corrected locally.
   */
  async function linkMenuItem(id, toRecipeId = null) {
    const target = toRecipeId ?? (recipe.value ? recipe.value.id : recipeId.value)
    const item = menuItems.value.find((i) => i.id === id)
    const previous = item ? item.recipeId : null
    const answer = await run(() => api.put(`${BASE}/menu-items/${id}/recipe`, { recipeId: target }))
    setMenuItemRecipe(id, target)
    if (previous !== null && previous !== undefined && previous !== target) leaveRecipe(previous, id)
    apply(answer)
    show(t('recipes.toast.linked', { name: item ? item.name : '' }))
    return answer.recipe
  }

  /**
   * Unlinks a menu item; the answer is the recipe it left. An item that had no recipe answers a null pair,
   * so there is nothing to swap in. Toasts a failure, returns null.
   */
  async function unlinkMenuItem(id) {
    const item = menuItems.value.find((i) => i.id === id)
    try {
      const answer = await run(() => api.put(`${BASE}/menu-items/${id}/recipe`, { recipeId: null }))
      setMenuItemRecipe(id, null)
      apply(answer)
      show(t('recipes.toast.unlinked', { name: item ? item.name : '' }))
      return answer.recipe
    } catch (e) {
      show(e.message)
      return null
    }
  }

  return {
    recipes, supplies, menuItems, units, recipe, recipeId, itemId, filter, q, pickerOpen, busy, loading,
    visibleRecipes, summary, unlinkedCount, linkableItems, pickerRows,
    select, setFilter, setSearch, createRecipe, createForItem, patchRecipe, deleteRecipe, duplicateRecipe,
    addIngredient, setQuantity, removeIngredient, linkMenuItem, unlinkMenuItem,
  }
}
