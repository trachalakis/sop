<script setup>
import { computed, onBeforeUnmount, reactive, ref, watch } from 'vue'
import { BoConfirmInline, BoEmpty, BoField } from '../../components/index.js'
import IngredientPicker from './IngredientPicker.vue'
import IngredientRow from './IngredientRow.vue'
import MenuLinkPanel from './MenuLinkPanel.vue'
import { plural, t } from '../../lib/i18n.js'
import { costCard, errorMessage, parseQuantity, quantityText, quietly, shortUnit } from './recipes.js'

const SAVE_DELAY = 600
// A kind switch patches the yield with it, in one call: a dish makes one portion, a batch makes 1000 g.
const KIND_RESET = { dish: { yield: 1, yieldUnit: 'portion' }, prep: { yield: 1000, yieldUnit: 'g' } }

const props = defineProps({
  // The open RecipeDetail, or null when nothing is selected.
  recipe: { type: Object, default: null },
  supplies: { type: Array, required: true },
  recipes: { type: Array, required: true },
  units: { type: Array, required: true },
  // MenuItemRefs the open dish can take (the composable's linkableItems).
  linkable: { type: Array, default: () => [] },
  // What the ingredient picker may offer (the composable's pickerRows).
  pickerRows: { type: Array, default: () => [] },
  pickerOpen: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
  // (fields) => Promise; rejects with an ApiError whose message belongs next to the control that sent it.
  onPatch: { type: Function, required: true },
  onAddIngredient: { type: Function, required: true },
  onQuantity: { type: Function, required: true },
  onRemoveIngredient: { type: Function, required: true },
  onLink: { type: Function, required: true },
  onUnlink: { type: Function, required: true },
  onDelete: { type: Function, required: true },
  onDuplicate: { type: Function, required: true },
})
const emit = defineEmits(['select', 'update:pickerOpen'])

/* ---- autosaved text fields (name, yield, method): one per typing pause, and on blur ---- */

const fields = []

/**
 * `read` gives the stored text; `prepare` turns what was typed into the fields to patch,
 * `{error}` when it cannot be saved, or null when it is already what the server holds.
 */
function autosaved(read, prepare) {
  const text = ref(read())
  const error = ref('')
  // True from the first keystroke until what was typed is saved (or found equal to what is stored).
  let dirty = false
  let timer = null

  const cancel = () => {
    if (timer !== null) {
      clearTimeout(timer)
      timer = null
    }
  }

  // A new answer from the server replaces the field, unless the owner is in the middle of typing.
  watch(read, (value) => { if (!dirty) text.value = value })

  function onInput() {
    dirty = true
    error.value = ''
    cancel()
    timer = setTimeout(save, SAVE_DELAY)
  }

  async function save() {
    cancel()
    if (!dirty || !props.recipe) return
    const sent = text.value
    const id = props.recipe.id
    const prepared = prepare(sent)
    if (prepared === null) {
      dirty = false
      text.value = read()
      return
    }
    if (prepared.error) {
      error.value = prepared.error
      return
    }
    try {
      await props.onPatch(prepared.fields)
      if (text.value !== sent || !props.recipe || props.recipe.id !== id) return
      dirty = false
      text.value = read()
    } catch (e) {
      if (text.value !== sent || !props.recipe || props.recipe.id !== id) return
      error.value = errorMessage(e)
    }
  }

  function reset() {
    cancel()
    dirty = false
    error.value = ''
    text.value = read()
  }

  const field = reactive({ text, error, onInput, save, reset, cancel })
  fields.push(field)
  return field
}

const name = autosaved(
  () => (props.recipe ? props.recipe.name : ''),
  (typed) => {
    const value = typed.trim()
    if (value === '') return { error: t('recipes.editor.hintName') }
    return value === props.recipe.name ? null : { fields: { name: value } }
  },
)

const yieldField = autosaved(
  () => (props.recipe ? quantityText(props.recipe.yield) : ''),
  (typed) => {
    const value = parseQuantity(typed)
    if (value === null || value <= 0) return { error: t('recipes.editor.yieldInvalid') }
    return value === Number(props.recipe.yield) ? null : { fields: { yield: value } }
  },
)

const method = autosaved(
  () => (props.recipe ? props.recipe.method : ''),
  (typed) => (typed === props.recipe.method ? null : { fields: { method: typed } }),
)

onBeforeUnmount(() => fields.forEach((field) => field.cancel()))

/* ---- kind, yield unit ---- */

const kindError = ref('')
const isDish = computed(() => !!props.recipe && props.recipe.kind === 'dish')
const yieldUnits = computed(() => props.units.filter((unit) => unit.id !== 'portion'))
const unitChoice = ref(props.recipe ? props.recipe.yieldUnit : null)
watch(() => (props.recipe ? props.recipe.yieldUnit : null), (unit) => { unitChoice.value = unit })

/** Three fields in one call. On a refusal the control keeps showing the kind the recipe still has. */
async function switchKind(kind) {
  if (!props.recipe || props.recipe.kind === kind) return
  kindError.value = ''
  try {
    await props.onPatch({ kind, ...KIND_RESET[kind] })
  } catch (e) {
    kindError.value = errorMessage(e)
  }
}

async function changeUnit() {
  const unit = unitChoice.value
  if (!props.recipe || unit === props.recipe.yieldUnit) return
  // The unit sits in the yield row, so a refusal is reported in that row's one error slot.
  yieldField.error = ''
  try {
    await props.onPatch({ yieldUnit: unit })
  } catch (e) {
    yieldField.error = errorMessage(e)
    unitChoice.value = props.recipe.yieldUnit
  }
}

/* ---- cost, ingredients, panels ---- */

const card = computed(() => (props.recipe ? costCard(props.recipe, props.units) : null))
const ingredients = computed(() => (props.recipe ? props.recipe.ingredients : []))

// The id of the only ingredient, while its removal is being confirmed.
const removing = ref(null)

function askRemove(id) {
  if (ingredients.value.length <= 1) {
    removing.value = id
    return
  }
  remove(id)
}

function remove(id) {
  removing.value = null
  quietly(props.onRemoveIngredient(id))
}

function add(kind, refId) {
  emit('update:pickerOpen', false)
  quietly(props.onAddIngredient(kind, refId))
}

const usedIn = computed(() => (props.recipe ? props.recipe.usedIn : []).map((use) => ({
  id: use.recipeId,
  name: use.name,
  quantity: t(use.kind === 'dish' ? 'recipes.panels.usedIn.perPortion' : 'recipes.panels.usedIn.perBatch', {
    quantity: quantityText(use.quantity),
    unit: shortUnit(props.units, use.unit),
  }),
})))

/* ---- delete & duplicate ---- */

const confirming = ref(false)
const deleteError = ref('')
const losesHint = computed(() => (props.recipe && props.recipe.menuItemCount > 0
  ? plural('recipes.editor.confirmDeleteLoses', props.recipe.menuItemCount)
  : ''))

/** The confirmation reopening drops the last refusal: it belonged to a delete this one has not attempted yet. */
function askDelete() {
  deleteError.value = ''
  confirming.value = true
}

async function confirmDelete() {
  const id = props.recipe.id
  confirming.value = false
  deleteError.value = ''
  try {
    await props.onDelete(id)
  } catch (e) {
    deleteError.value = errorMessage(e)
  }
}

/* ---- opening another recipe drops everything in flight or half-typed ---- */

watch(() => (props.recipe ? props.recipe.id : null), () => {
  fields.forEach((field) => field.reset())
  kindError.value = ''
  deleteError.value = ''
  confirming.value = false
  removing.value = null
  unitChoice.value = props.recipe ? props.recipe.yieldUnit : null
})
</script>

<template>
  <BoEmpty v-if="!recipe" dashed data-test="editor-empty">{{ t('recipes.editor.empty') }}</BoEmpty>

  <section v-else class="bo-card bo-editor" :aria-label="recipe.name || t('recipes.unnamed')">
    <div class="bo-editor__body">
      <div class="bo-editor__head">
        <div class="bo-editor__ident">
          <div class="bo-field" :class="{ 'is-error': name.error }">
            <input
              v-model="name.text"
              type="text"
              class="bo-input bo-editor__name"
              data-test="name"
              maxlength="190"
              :placeholder="t('recipes.editor.namePlaceholder')"
              :aria-label="t('recipes.editor.name')"
              :aria-invalid="name.error ? 'true' : 'false'"
              @input="name.onInput"
              @blur="name.save"
            />
            <span v-if="name.error" class="bo-field__hint" role="alert" data-test="name-error">{{ name.error }}</span>
          </div>

          <div class="bo-editor__makes">
            <div class="bo-segmented" role="radiogroup" :aria-label="t('recipes.editor.kind')" :aria-describedby="kindError ? 'bo-recipe-kind-error' : undefined">
              <button
                v-for="kind in ['dish', 'prep']"
                :key="kind"
                type="button"
                role="radio"
                class="bo-segmented__btn"
                :class="{ 'is-active': recipe.kind === kind }"
                :data-test="`kind-${kind}`"
                :aria-checked="recipe.kind === kind ? 'true' : 'false'"
                :disabled="busy"
                @click="switchKind(kind)"
              >{{ t(`recipes.kind.${kind}`) }}</button>
            </div>

            <span class="bo-editor__label">{{ t('recipes.editor.makes') }}</span>
            <input
              v-model="yieldField.text"
              type="text"
              inputmode="decimal"
              class="bo-input bo-editor__yield"
              data-test="yield"
              :aria-label="t('recipes.editor.yield')"
              :aria-invalid="yieldField.error ? 'true' : 'false'"
              :aria-describedby="yieldField.error ? 'bo-recipe-yield-error' : undefined"
              @input="yieldField.onInput"
              @blur="yieldField.save"
            />
            <span v-if="isDish" class="bo-editor__label">{{ plural('recipes.editor.portions', recipe.yield) }}</span>
            <template v-else>
              <select v-model="unitChoice" class="bo-select bo-editor__unit" data-test="yield-unit" :aria-label="t('recipes.editor.yieldUnit')" :disabled="busy" @change="changeUnit">
                <option v-for="unit in yieldUnits" :key="unit.id" :value="unit.id">{{ unit.label }}</option>
              </select>
              <span class="bo-editor__label">{{ t('recipes.editor.perBatch') }}</span>
            </template>
          </div>
          <span v-if="yieldField.error" id="bo-recipe-yield-error" class="bo-error" role="alert" data-test="yield-error">{{ yieldField.error }}</span>
          <span v-if="kindError" id="bo-recipe-kind-error" class="bo-error" role="alert" data-test="kind-error">{{ kindError }}</span>
        </div>

        <div class="bo-cost-card" data-test="cost-card">
          <span class="bo-cost-card__label" data-test="cost-label">{{ card.label }}</span>
          <span class="bo-cost-card__value" data-test="cost-value">{{ card.value }}</span>
          <span class="bo-cost-card__sub" data-test="cost-sub">{{ card.sub }}</span>
        </div>
      </div>

      <div class="bo-editor__ings">
        <section class="bo-table bo-table--ingredients" data-test="ingredients" :aria-label="t('recipes.editor.ingredients.columns.ingredient')">
          <div class="bo-table__head">
            <span>{{ t('recipes.editor.ingredients.columns.ingredient') }}</span>
            <span>{{ t('recipes.editor.ingredients.columns.quantity') }}</span>
            <span class="bo-table__right bo-col-cost">{{ t('recipes.editor.ingredients.columns.cost') }}</span>
            <span></span>
          </div>
          <BoEmpty v-if="ingredients.length === 0">{{ t('recipes.editor.ingredients.empty') }}</BoEmpty>
          <IngredientRow
            v-for="ingredient in ingredients"
            :key="ingredient.id"
            :ingredient="ingredient"
            :supplies="supplies"
            :units="units"
            :busy="busy"
            :on-quantity="onQuantity"
            @remove="askRemove"
          />
        </section>

        <BoConfirmInline
          v-if="removing !== null"
          data-test="ingredient-confirm"
          :title="t('recipes.editor.ingredients.confirmLast')"
          :hint="t('recipes.editor.ingredients.confirmLastHint')"
          :confirm-label="t('recipes.editor.ingredients.confirmLastYes')"
          :keep-label="t('recipes.editor.keep')"
          :busy="busy"
          @confirm="remove(removing)"
          @keep="removing = null"
        />

        <button v-if="!pickerOpen" type="button" class="bo-btn bo-btn--dashed" data-test="add-ingredient" :disabled="busy" @click="emit('update:pickerOpen', true)">{{ t('recipes.editor.ingredients.add') }}</button>
        <IngredientPicker
          :open="pickerOpen"
          :rows="pickerRows"
          :recipes="recipes"
          :supplies="supplies"
          :units="units"
          @close="emit('update:pickerOpen', false)"
          @pick="add"
        />
      </div>

      <div class="bo-panels">
        <MenuLinkPanel
          v-if="isDish"
          :links="recipe.menuItems"
          :linkable="linkable"
          :busy="busy"
          :on-link="onLink"
          :on-unlink="onUnlink"
        />
        <section v-else class="bo-panel" :aria-label="t('recipes.panels.usedIn.title')">
          <span class="bo-panel__title">{{ t('recipes.panels.usedIn.title') }}</span>
          <button
            v-for="use in usedIn"
            :key="use.id"
            type="button"
            class="bo-panel__link"
            :data-test="`used-in-${use.id}`"
            :aria-label="t('recipes.panels.usedIn.open', { name: use.name })"
            @click="emit('select', use.id)"
          >
            <span class="bo-panel__name">{{ use.name }}</span>
            <span class="bo-panel__qty">{{ use.quantity }}</span>
          </button>
          <span v-if="usedIn.length === 0" class="bo-panel__muted" data-test="used-in-empty">{{ t('recipes.panels.usedIn.none') }}</span>
        </section>

        <BoField :label="t('recipes.editor.method')" :hint="t('recipes.editor.methodHint')" :error="method.error" for="bo-recipe-method">
          <textarea
            id="bo-recipe-method"
            v-model="method.text"
            class="bo-textarea"
            data-test="method"
            rows="5"
            :placeholder="t('recipes.editor.methodPlaceholder')"
            @input="method.onInput"
            @blur="method.save"
          ></textarea>
        </BoField>
      </div>
    </div>

    <div class="bo-editor__foot">
      <BoConfirmInline
        v-if="confirming"
        data-test="delete-confirm"
        :title="t('recipes.editor.confirmDelete', { name: recipe.name || t('recipes.unnamed') })"
        :hint="losesHint"
        :confirm-label="t('recipes.editor.confirmDeleteYes')"
        :keep-label="t('recipes.editor.keep')"
        :busy="busy"
        @confirm="confirmDelete"
        @keep="confirming = false"
      />
      <template v-else>
        <button type="button" class="bo-btn bo-btn--danger-outline bo-btn--sm" data-test="delete" :disabled="busy" @click="askDelete">{{ t('recipes.editor.delete') }}</button>
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="duplicate" :disabled="busy" @click="quietly(onDuplicate(recipe.id))">{{ t('recipes.editor.duplicate') }}</button>
        <a class="bo-btn bo-btn--outline bo-btn--sm" :href="`/admin/recipes/print?id=${recipe.id}`" target="_blank" rel="noopener" data-test="print">{{ t('recipes.editor.print') }}</a>
        <span v-if="deleteError" class="bo-error" role="alert" data-test="delete-error">{{ deleteError }}</span>
        <span class="bo-editor__note" data-test="save-note">{{ t('recipes.editor.saveNote') }}</span>
      </template>
    </div>
  </section>
</template>
