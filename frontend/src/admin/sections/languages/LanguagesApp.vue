<script setup>
import { computed, nextTick, ref, watch } from 'vue'
import { BoHeader, BoTabs, BoToast } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import AddLanguage from './AddLanguage.vue'
import LanguageList from './LanguageList.vue'
import ScopeTable from './ScopeTable.vue'
import StringEditor from './StringEditor.vue'
import { cellKey, TEXTS_TAB as TEXTS } from './languages.js'
import { useLanguages } from './useLanguages.js'

/**
 * The Languages page: the Γλώσσες tab (the list, the add dialog and the "what gets translated" grid) and the
 * Κείμενα tab (the string store), over `useLanguages`.
 *
 * The page owns exactly one thing none of its children may own: **where a refusal is rendered.** Every component
 * here calls nothing and keeps no error of its own, and every write resolves `{ok, fields, message}` with no id in
 * it, so the page remembers what it submitted and hands the answer back to the control that asked. All three
 * refusal props default to nothing, so a missing wire-up would be a click that silently does nothing — and the
 * composable keeps 409 and 422 out of the statuses it toasts, so there is no safety net behind them either.
 */
const props = defineProps({
  /** The languages payload: `{languages, catalog, summary}`, as `ListLanguages::payload()` sends it. */
  data: { type: Object, required: true },
  /** The first page of the store for this URL's `q`/`only`/`page`: `{strings, total, page, pages}`. */
  strings: { type: Object, required: true },
  /**
   * The two-letter code the app's texts are written in (`LanguageApiSupport::SOURCE_CODE`).
   *
   * Required, and with no fallback on purpose: a guessed `'el'` would hide a page action that stopped sending it,
   * and the symptom would be a Κείμενα column for the source language whose every write is a 422.
   */
  sourceCode: { type: String, required: true },
})

const {
  tab, q, only, page,
  languages, catalog, summaryLine, sourceCode,
  // Renamed: `strings` is also the name of a prop here (the first page the page action embedded), and a template
  // binding that resolves to the setup scope rather than to the prop by rule, not by choice, is a trap to leave in.
  strings: stringRows, total, pages, pending, busy, loading,
  addLanguage, saveLanguage, setDefault, removeLanguage, moveLanguage, setTranslation,
} = useLanguages(props)

const tabList = computed(() => [
  { id: 'languages', label: t('languages.tabs.languages') },
  { id: TEXTS, label: t('languages.tabs.strings') },
])

const { show } = useToast()

/* ---- the Γλώσσες tab ---- */

/**
 * What the server refused, by the control that asked: `{default|active|remove: {id, message}}`.
 *
 * Replaced, never mutated, and **cleared before every write**. Both halves are load-bearing. The identity change
 * is what makes a second, identical refusal render at all (an unchanged prop re-renders nothing and re-announces
 * nothing — sub-project 5's drawer contract), and clearing is what makes the identity change: a refusal whose text
 * is the whole signal cannot be told from the one before it by its value.
 *
 * All three are cleared together rather than one per control, which is right for this table and wrong for the
 * string grid: only one language write can be out at a time (the arrows and the × stop while `busy`, and
 * `moveLanguage` declines a second move), so a refusal left standing under another row's control is stale by the
 * time it is read. The Κείμενα grid is the opposite case — see `stringErrors`.
 */
const refusals = ref({})

async function clearRefusals() {
  if (Object.keys(refusals.value).length === 0) return
  refusals.value = {}
  // The clearing is the load-bearing half, and it is what a mutation test kills. This tick only pins the ORDER:
  // the table renders the cleared state before the answer can land. Vue's scheduler already queues that render as
  // a microtask ahead of the awaited write's continuation, so removing the tick changes nothing observable — it is
  // kept because depending on that ordering silently is how this class of bug came back in sub-project 5.
  await nextTick()
}

/** The id the page submitted, married to the message the answer came back with. */
function refused(control, id, result) {
  refusals.value = { ...refusals.value, [control]: { id, message: result.message } }
}

async function onDefault(id) {
  await clearRefusals()
  const result = await setDefault(id)
  if (!result.ok) refused('default', id, result)
}

/** The only `save` this table emits is the active switch, so a refusal belongs under that switch. */
async function onSave(form) {
  await clearRefusals()
  const result = await saveLanguage(form)
  if (!result.ok) refused('active', form.id, result)
}

async function onRemove(id) {
  await clearRefusals()
  const result = await removeLanguage(id)
  if (!result.ok) refused('remove', id, result)
}

/**
 * A reorder, whose refusal is the one this screen cannot render in place: the arrows are the control that asked and
 * `LanguageList` has no cell for them, so it toasts instead — the composable keeps 422 quiet precisely because a
 * control was expected to show it.
 *
 * A move that was never sent (the end of the list, or a write already out) carries no message, and says nothing.
 */
async function onMove({ id, direction }) {
  await clearRefusals()
  const result = await moveLanguage(id, direction)
  if (!result.ok && result.message) show(result.message)
}

/* ---- the add dialog ---- */

const adding = ref(false)
/** The last refused add, as `AddLanguage` takes it: `{fields, message}`. Replaced, never mutated. */
const addRefusal = ref(null)

function openAdd() {
  addRefusal.value = null
  adding.value = true
}

function closeAdd() {
  adding.value = false
  addRefusal.value = null
}

async function onAdd(input) {
  if (addRefusal.value !== null) {
    addRefusal.value = null
    await nextTick()
  }
  const result = await addLanguage(input)
  if (result.ok) {
    closeAdd()
    return
  }
  addRefusal.value = { fields: { ...result.fields }, message: result.message }
}

/* ---- the Κείμενα tab ---- */

/**
 * What the server refused, **by cell**: `{"<stringId>:<languageId>": message}` — the key `pending` uses.
 *
 * Unlike `refusals` above, this map is never replaced wholesale. The grid has as many controls as it has cells and
 * every one of them saves on blur, so a write landing anywhere would otherwise wipe a refusal the owner is still
 * reading somewhere else. A cell's own entry is instead:
 *
 * - **deleted before its next write**, so a second identical refusal of the same cell is an identity change again;
 * - **deleted when that write succeeds**, or the cell would stay red over a value that saved;
 * - written as a **new object** either way, for the same reason `refusals` is.
 */
const stringErrors = ref({})

/**
 * Drops one cell's refusal, as a new object so the change registers. Returns whether there was one to drop, so the
 * caller only waits for a render that is actually happening.
 */
function clearCell(key) {
  if (!(key in stringErrors.value)) return false
  const next = { ...stringErrors.value }
  delete next[key]
  stringErrors.value = next
  return true
}

/**
 * The one message a cell shows. `SetTranslation` names its fields `translation` and `languageId`, and the grid has
 * one box per cell and none per field, so whichever arrived is collapsed onto the cell.
 *
 * `translation` wins when both are present: it is the field the cell actually holds, and the one the owner can
 * correct by typing. A `languageId` refusal means the columns are stale, which the composable answers by re-reading
 * the page whenever the active languages change.
 */
function cellMessage(result) {
  const fields = result.fields || {}
  // The last fallback is the only thing standing between a refusal with nothing to say and a cell that shows
  // nothing at all. `errorMessage()` already guarantees a non-empty `message`, so this is unreachable — and it is
  // the kind of unreachable that must stay, because the alternative to a generic sentence is a silent refusal.
  return fields.translation || fields.languageId || result.message || t('common.error.generic')
}

/* ---- what leaving a cell takes with it ---- */

/**
 * Which view of the store is on screen: the tab, the search, the filter and the page, as one value.
 *
 * **The one choke point**, the way `columnKey()` is the one choke point for the column reload. Every one of these
 * four is reached by *leaving a cell*, which is what sends the write: clicking the other tab, clicking "Επόμενη",
 * clicking a filter chip, typing in the search box. The tab unmounts `StringEditor` outright and the other three
 * refetch the page under the answer, and all four take `drafts` with them — the only place the owner's un-stored
 * text lives — so a refusal that lands afterwards has neither the control that asked nor the value that was
 * refused. A watcher per control would be three more places to forget; one derived value cannot be.
 *
 * The page's two refusal maps live up here and would otherwise outlive both, so a view change clears them: a
 * message whose text has gone points at a value that was never refused, which is worse than no message at all.
 *
 * The counter is what tells a write's answer whether the grid it came from is still on screen. `tab.value !== TEXTS`
 * alone would miss the round trip — away and back while one write is out — which drops the drafts just the same,
 * and it misses the pager and the filters entirely.
 */
const viewKey = computed(() => [tab.value, q.value, only.value, page.value].join('\u0000'))

let generation = 0
watch(viewKey, () => {
  generation++
  refusals.value = {}
  stringErrors.value = {}
})

async function onTranslate({ stringId, languageId, text }) {
  const key = cellKey(stringId, languageId)
  const sentOn = generation
  if (clearCell(key)) await nextTick()
  const result = await setTranslation(stringId, languageId, text)
  if (result.ok) {
    // The clear above has already dropped this cell's message, so this is the rule stated where it belongs rather
    // than work being done: no cell may stay red over a value that saved. It is unreachable today — StringEditor
    // makes a cell `readonly` while its write is out, so no second refusal of the same cell can arrive in between —
    // and a mutation test therefore cannot kill it. It is kept because the rule must not depend on a guard that
    // lives in another component.
    clearCell(key)
    return
  }
  // The grid that asked is gone — and this is the ordinary way out of a cell, not a race: the click on the other
  // tab, on "Επόμενη" or on a filter chip IS what blurs the input and sends the write. Nothing is mounted to carry
  // the message, or the rows under it have been replaced and the text it refused died with the drafts, so it
  // toasts, exactly as a refused reorder does.
  if (sentOn !== generation) {
    show(cellMessage(result))
    return
  }
  stringErrors.value = { ...stringErrors.value, [key]: cellMessage(result) }
}
</script>

<template>
  <BoHeader :title="t('languages.title')" :summary="summaryLine">
    <template #actions>
      <button type="button" class="bo-btn bo-btn--primary" data-test="add" :disabled="busy" @click="openAdd">{{ t('languages.add') }}</button>
    </template>
    <template #below>
      <BoTabs :tabs="tabList" :model-value="tab" @update:model-value="tab = $event" />
    </template>
  </BoHeader>

  <!--
    Each tab is mounted only while it is the one on screen; the store's rows come from the props, so arriving at
    Κείμενα costs nothing.

    `:busy` is the writes AND the reads: `busy` counts only what goes through the composable's `run()`, and
    `loadStrings` does not — so a filter change, a page change or a column-driven re-read would otherwise leave
    stale rows on screen and announce nothing, on the one tab whose whole job is filtering.
  -->
  <div class="bo-page bo-stack">
    <StringEditor
      v-if="tab === TEXTS"
      v-model:q="q"
      v-model:only="only"
      v-model:page="page"
      :strings="stringRows"
      :languages="languages"
      :source-code="sourceCode"
      :total="total"
      :pages="pages"
      :busy="busy || loading"
      :pending="pending"
      :errors="stringErrors"
      @translate="onTranslate"
    />

    <template v-else>
      <LanguageList
        :languages="languages"
        :source-code="sourceCode"
        :busy="busy"
        :loading="loading"
        :refusals="refusals"
        @save="onSave"
        @default="onDefault"
        @remove="onRemove"
        @move="onMove"
      />
      <ScopeTable :languages="languages" />
    </template>
  </div>

  <AddLanguage
    :catalog="catalog"
    :open="adding"
    :busy="busy"
    :refusal="addRefusal"
    @add="onAdd"
    @close="closeAdd"
  />

  <BoToast />
</template>
