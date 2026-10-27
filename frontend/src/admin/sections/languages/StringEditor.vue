<script setup>
import { computed, reactive, watch } from 'vue'
import { BoEmpty, BoIcon, BoSegmented } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { cellKey, translationLanguages } from './languages.js'

/**
 * The Κείμενα tab: every translatable string in the store, one input per language the app translates into, saved
 * when the owner leaves the field — the way the Recipes ingredient quantities are.
 *
 * It calls nothing, saves nothing and toasts nothing: a changed field leaves as a `translate` emit, and the
 * composable owns the write, the pending key and the refusal that comes back. Silent on success, deliberately —
 * autosave must not toast, so there is no copy key for a saved translation at all.
 */
const props = defineProps({
  /** StringRow[]: `{id, label, isActive, translations: {<languageId>: string}}`, in the order the server paged them. */
  strings: { type: Array, required: true },
  /** LanguageRow[] — the whole list. The columns are worked out from it, never from a row's `translations`. */
  languages: { type: Array, required: true },
  /** The two-letter code the labels are already written in: that language gets no column. */
  sourceCode: { type: String, default: null },
  /** How many strings the filters matched, which is not how many are on this page. */
  total: { type: Number, default: 0 },
  page: { type: Number, default: 1 },
  pages: { type: Number, default: 1 },
  q: { type: String, default: '' },
  /** `''`, `all` or `untranslated` — the only three values the API takes (anything else is a 422). */
  only: { type: String, default: '' },
  /**
   * A write or a read is out somewhere on the page: said to assistive technology, and to nothing else.
   *
   * The page passes `busy || loading`, because the two things worth announcing here are a cell being saved and the
   * grid being re-read under a new filter, and only the first of those is a write.
   */
  busy: { type: Boolean, default: false },
  /** The cells whose write is out, as `"<stringId>:<languageId>"` — the shape sub-project 5's matrix settled on. */
  pending: { type: Array, default: () => [] },
  /**
   * What the server refused, by the cell that asked for it: `{"<stringId>:<languageId>": message}`. An addition to
   * the brief's prop list for the same reason Task 11's `refusals` was one — a component that may not call the API
   * cannot learn that a 422 happened unless the page hands it back, and a refusal rendered anywhere but against
   * its own control is a refusal nobody reads.
   *
   * The page keeps it **per cell**: a refusal is written under that cell's key and **deleted when that cell's own
   * write succeeds**, never replaced wholesale. Replacing it would drop every other cell's refusal the moment any
   * one write landed, which is the opposite of what keying by cell is for; leaving it would keep a cell red over a
   * value that saved. Vue 3 tracks the mutation either way. The server's own field names are `translation` and
   * `languageId` (`SetTranslation.php`), so the page collapses both onto the cell key before it gets here.
   */
  errors: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['translate', 'update:q', 'update:only', 'update:page'])

/** The filter values, which are also the copy keys under `languages.strings.filters`. `''` is read as `all`. */
const ALL = 'all'
const UNTRANSLATED = 'untranslated'

/**
 * The columns, from the languages payload: active, source excluded, in the back office's own order.
 *
 * Never from iterating a row's `translations` — that object is keyed by integer-like strings, which V8 re-sorts
 * ascending as it parses the body, so its key order carries no information and the API's own ORDER BY cannot be
 * observed through it. Here the order is positions, and each cell is looked up by language id.
 */
const columns = computed(() => translationLanguages(props.languages, props.sourceCode))

const filters = computed(() => [ALL, UNTRANSLATED].map((id) => ({ id, label: t(`languages.strings.filters.${id}`) })))
const filter = computed(() => (props.only === UNTRANSLATED ? UNTRANSLATED : ALL))

/**
 * The cell key, from the section's own helper rather than spelled out again here: `pending` and `errors` are both
 * handed down keyed by it, and a format that drifted from the composable's would silently stop matching — no
 * pending cells, no refusals, and nothing to throw.
 */
const keyOf = cellKey
/** What the server holds for this cell. `columns()` in ListStrings fills a missing language with `''`, and so does this. */
const textOf = (row, language) => {
  const stored = row.translations && row.translations[language.id]
  return typeof stored === 'string' ? stored : ''
}
// `|| []` / `|| {}` on top of the prop defaults: a default only applies to `undefined`, and a page that has not
// filled its refs yet can hand either of these over as null.
const isPending = (row, language) => (props.pending || []).includes(keyOf(row.id, language.id))
const errorOf = (row, language) => (props.errors || {})[keyOf(row.id, language.id)] || ''
const errorId = (row, language) => `bo-string-error-${row.id}-${language.id}`

/**
 * The text in a field that the stored value does not account for yet — typed and not blurred, or sent and not
 * answered — keyed by cell, as `{text, base, sent}`. Nothing else in the file holds state.
 *
 * A draft is not an optimisation and the grid cannot work without one: Vue **force-patches** the `value` DOM
 * property on every re-render of an input (`patchProp` runs when `next !== prev || key === 'value'`, and
 * `patchDOMProp` then assigns `el.value`), comparing against the live field rather than the previous render. So
 * with no draft, any re-render at all — a `pending` change, an `errors` change, the row next door being patched in
 * — wipes whatever the owner has typed, and the blur that follows finds the stored value and emits nothing. This is
 * `IngredientRow`'s local value and dirty flag, as one map across the grid rather than a component per cell.
 *
 * Three fields, because one text cannot answer the three questions this cell is asked:
 *
 * - **`text`** — what the field shows, and what a blur would send.
 * - **`base`** — the stored text when the owner's first keystroke landed. It is what makes "the server has moved"
 *   distinguishable from "the server has not answered yet", and that distinction is ruling 4 again: a cell can read
 *   blank because the rows were fetched for the column set that was active then, and if an emptied draft outlived
 *   the reload that brings the real translation, the field would hide it and the next blur would delete it. A draft
 *   therefore dies when the stored text **moves away from `base`**, not only when it matches `text`.
 * - **`sent`** — the text this cell last emitted. A refused write keeps its draft on purpose, but a focus-and-leave
 *   with nothing typed must not send it again: that second write would land over a stored value that may have moved
 *   since, which is the refused text overwriting a good one on a tab-through.
 *
 * **Coupling worth naming:** the watcher below is woken by `strings` being **replaced**, not mutated.
 * `useLanguages.setTranslation` does `strings.value = strings.value.map(...)` and `loadStrings` assigns a fresh
 * array, so the shipped path is sound; a future caller that patched a row in place would leave the draft standing.
 */
const drafts = reactive(new Map())

/** What the field shows: the owner's own text while there is any, and the stored text once there is not. */
const valueOf = (row, language) => {
  const key = keyOf(row.id, language.id)
  const draft = drafts.get(key)
  return draft ? draft.text : textOf(row, language)
}

/**
 * The server has spoken, or the page has moved. A draft is dropped when
 *
 * - its cell is no longer on screen — paged or filtered away, or its column deactivated: unsaved typing belongs to
 *   the page it was typed on;
 * - the stored text has **caught up with** `text`: the write landed, and the cell is the server's again;
 * - the stored text has **moved away from** `base`: something else wrote this cell, or the page was re-read for a
 *   new column set, and whatever arrived is newer than a draft that was begun against the old value.
 *
 * It survives only the answer that changed nothing, which is exactly the case a refusal leaves behind — so the
 * owner's text stays in front of them, and the message beside it still has something to point at.
 *
 * The two conditions overlap: a landed write satisfies both (its text arrived, so the stored value also moved off
 * `base`), and they part only where `stored === text === base` — a draft that says what the store already says,
 * which renders identically whether it is dropped or kept, and which the next blur deletes anyway. Both are kept
 * because they are the two independent reasons a cell goes back to the server, and the `text` one does not depend
 * on `base` being right.
 */
watch(
  () => [props.strings, columns.value],
  () => {
    if (drafts.size === 0) return
    const live = new Map()
    for (const row of props.strings) {
      for (const language of columns.value) live.set(keyOf(row.id, language.id), textOf(row, language))
    }
    for (const [key, draft] of [...drafts.entries()]) {
      if (!live.has(key)) {
        drafts.delete(key)
        continue
      }
      const stored = live.get(key)
      if (stored === draft.text || stored !== draft.base) drafts.delete(key)
    }
  }
)

/**
 * Nothing matched, and why: the search names what was typed, which is the narrower answer and the later edit.
 *
 * The gone page answers first, because it is the one true thing about such a result: the store may be full and the
 * filter may match plenty, one page back. `page` is echoed back as asked for rather than clamped (`ListStrings`,
 * and the page action with it), so a hand-edited `?page=40` over two pages reaches this — and "there are no texts
 * yet" under a pager reading "page 40 of 2" would be a lie about a store holding 69 of them.
 */
const emptyText = computed(() => {
  if (props.page > props.pages) return t('languages.strings.emptyPage')
  if (props.q !== '') return t('languages.strings.emptySearch', { q: props.q })
  return t(filter.value === UNTRANSLATED ? 'languages.strings.emptyUntranslated' : 'languages.strings.empty')
})

/**
 * The pager's two targets. `prev` is capped at the last page so a hand-edited `?page=40` on a two-page result walks
 * back in one click rather than thirty-eight; `pages` is at least 1, and `page` is echoed back as asked for rather
 * than clamped, which is the only way this disagreement can arise.
 */
const prevPage = computed(() => Math.min(props.page - 1, props.pages))
const nextPage = computed(() => props.page + 1)
const hasPager = computed(() => props.pages > 1 || props.page > props.pages)

function go(to) {
  if (to < 1 || to === props.page) return
  emit('update:page', to)
}

/**
 * Every keystroke, straight into the draft: from here on the field shows the owner's text and not the server's.
 * `base` is taken at the first keystroke only, so a draft remembers the stored value it was begun against however
 * many more keys are pressed.
 */
function onInput(event, row, language) {
  const key = keyOf(row.id, language.id)
  const held = drafts.get(key)
  drafts.set(key, {
    text: event.target.value,
    base: held ? held.base : textOf(row, language),
    sent: held ? held.sent : null,
  })
}

/**
 * The owner has left a field. The text is trimmed — leading and trailing whitespace is never what was meant, and
 * `Translator` normalises it away anyway — and the draft is set to the trimmed text, so the field shows exactly
 * what was sent for the whole time it is out and after any refusal of it.
 *
 * **An unchanged value emits nothing, and that is not an optimisation.** A cell can read blank because the page has
 * not caught up with the languages that were active when it was fetched; if every blur emitted, that blank would
 * send `''` and delete a translation the owner never saw. The guard is the second half of that defence (the first
 * is the composable re-reading the page whenever the columns change).
 */
function save(event, row, language) {
  const key = keyOf(row.id, language.id)
  const held = drafts.get(key)
  const stored = textOf(row, language)
  const text = event.target.value.trim()
  // A write for this cell is already out. The field is `readonly` for as long as it is, so nothing can have been
  // typed since; this guard covers the blur that follows the one that sent it, which must not send it twice.
  if (isPending(row, language)) return
  if (text === stored) {
    // Nothing to save, and nothing to show that the stored text does not already say — including the whitespace
    // the owner typed around a value that was already there.
    drafts.delete(key)
    return
  }
  // Already sent, and answered: a bare focus-and-leave after a refusal is not a second thing to say. The draft
  // stays, because its message is still on screen beside it.
  if (held && text === held.sent) return
  drafts.set(key, { text, base: held ? held.base : stored, sent: text })
  emit('translate', { stringId: row.id, languageId: language.id, text })
}
</script>

<template>
  <div class="bo-stack">
    <!--
      Nothing to translate into: the tab is one sentence, pointing at the Γλώσσες tab. The toolbar, the note and the
      pager go with the grid rather than standing over an empty one — a filter over nothing, a count of texts nobody
      can type into, and a note about "the languages below" are each worse than absent.
    -->
    <BoEmpty v-if="columns.length === 0" dashed data-test="no-languages">{{ t('languages.strings.noLanguages') }}</BoEmpty>

    <template v-else>
      <!--
        No group label on the toolbar: each control here already carries its own name, and the only copy that could
        label the group is `tabs.strings` — the name the grid below it goes by, so a reader would hear Κείμενα twice.
      -->
      <div class="bo-toolbar bo-strings__tools">
        <BoSegmented data-test="filters" :options="filters" :model-value="filter" @update:model-value="emit('update:only', $event)" />
        <label class="bo-search">
          <BoIcon name="search" :size="16" />
          <input
            type="search"
            data-test="search"
            :value="q"
            :placeholder="t('languages.strings.search')"
            :aria-label="t('languages.strings.search')"
            @input="emit('update:q', $event.target.value)"
          />
        </label>
        <span class="bo-strings__count" data-test="count">{{ plural('languages.strings.count', total) }}</span>
      </div>

      <!-- Said once, above the grid: what the labels are, and that leaving a field is what saves it. -->
      <p class="bo-strings__note" data-test="source-note">{{ t('languages.strings.sourceNote') }}</p>

      <div class="bo-card bo-table__scroll">
        <section
          class="bo-table bo-table--strings"
          data-test="grid"
          :aria-label="t('languages.tabs.strings')"
          :aria-busy="busy ? 'true' : 'false'"
        >
          <div class="bo-table__head bo-strings__row">
            <span class="bo-strings__label" data-test="head-label">{{ t('languages.strings.columns.label') }}</span>
            <span v-for="language in columns" :key="language.id" class="bo-strings__cell bo-strings__head" :data-test="`head-${language.id}`">
              <span class="bo-lang__code" :data-test="`head-code-${language.id}`">{{ language.code }}</span>
              <span class="bo-strings__head-name" :data-test="`head-name-${language.id}`">{{ language.nativeName }}</span>
            </span>
          </div>

          <BoEmpty v-if="strings.length === 0" data-test="empty">{{ emptyText }}</BoEmpty>

          <div
            v-for="row in strings"
            :key="row.id"
            class="bo-table__row bo-strings__row"
            :class="{ 'is-retired': !row.isActive }"
            :data-test="`row-${row.id}`"
          >
            <span class="bo-strings__label">
              <span class="bo-strings__text" data-test="label">{{ row.label }}</span>
              <!-- Muted, with its translations intact: a string out of every template can come back, and the typing comes back with it. -->
              <span v-if="!row.isActive" class="bo-table__sub bo-table__sub--wrap" data-test="retired">{{ t('languages.strings.inactive') }}</span>
            </span>

            <span
              v-for="language in columns"
              :key="language.id"
              class="bo-field bo-strings__cell"
              :class="{ 'is-error': errorOf(row, language), 'is-pending': isPending(row, language) }"
              :data-test="`cell-${row.id}-${language.id}`"
            >
              <!--
                A cell whose write is out is `readonly` and `aria-disabled`, and never `disabled`: both keep the
                press from landing, but `disabled` would also drop the focus and leave the tab order, throwing the
                owner out of the grid they are typing across. `readonly` refuses the keystroke as it is typed
                rather than taking it and discarding it at blur.
              -->
              <input
                type="text"
                class="bo-input bo-strings__input"
                :data-test="`input-${row.id}-${language.id}`"
                :value="valueOf(row, language)"
                :readonly="isPending(row, language)"
                :aria-label="t('languages.strings.inputLabel', { language: language.nativeName, label: row.label })"
                :aria-invalid="errorOf(row, language) ? 'true' : 'false'"
                :aria-describedby="errorOf(row, language) ? errorId(row, language) : undefined"
                :aria-busy="isPending(row, language) ? 'true' : undefined"
                :aria-disabled="isPending(row, language) ? 'true' : undefined"
                @input="onInput($event, row, language)"
                @blur="save($event, row, language)"
              />
              <span
                v-if="errorOf(row, language)"
                :id="errorId(row, language)"
                class="bo-field__hint"
                role="alert"
                :data-test="`error-${row.id}-${language.id}`"
              >{{ errorOf(row, language) }}</span>
            </span>
          </div>
        </section>
      </div>

      <div v-if="hasPager" class="bo-strings__pager">
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="prev" :disabled="prevPage < 1" @click="go(prevPage)">{{ t('languages.strings.previous') }}</button>
        <span class="bo-strings__page" data-test="page">{{ t('languages.strings.page', { page, pages }) }}</span>
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="next" :disabled="page >= pages" @click="go(nextPage)">{{ t('languages.strings.next') }}</button>
      </div>
    </template>
  </div>
</template>
