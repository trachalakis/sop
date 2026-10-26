<script setup>
import { computed } from 'vue'
import { BoEmpty, BoIcon, BoSegmented } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { translationLanguages } from './languages.js'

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
  /** A write is out somewhere on the page: said to assistive technology, and to nothing else. */
  busy: { type: Boolean, default: false },
  /** The cells whose write is out, as `"<stringId>:<languageId>"` — the shape sub-project 5's matrix settled on. */
  pending: { type: Array, default: () => [] },
  /**
   * What the server refused, by the cell that asked for it: `{"<stringId>:<languageId>": message}`. An addition to
   * the brief's prop list for the same reason Task 11's `refusals` was one — a component that may not call the API
   * cannot learn that a 422 happened unless the page hands it back, and a refusal rendered anywhere but against
   * its own control is a refusal nobody reads. The page replaces the whole object on every answer, so two
   * identical refusals in a row still arrive as a change.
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

const keyOf = (stringId, languageId) => `${stringId}:${languageId}`
/** What the server holds for this cell. `columns()` in ListStrings fills a missing language with `''`, and so does this. */
const textOf = (row, language) => {
  const stored = row.translations && row.translations[language.id]
  return typeof stored === 'string' ? stored : ''
}
const isPending = (row, language) => props.pending.includes(keyOf(row.id, language.id))
const errorOf = (row, language) => props.errors[keyOf(row.id, language.id)] || ''
const errorId = (row, language) => `bo-string-error-${row.id}-${language.id}`

/** Nothing matched, and why: the search names what was typed, which is the narrower answer and the later edit. */
const emptyText = computed(() => {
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
 * The owner has left a field. The text is trimmed — leading and trailing whitespace is never what was meant, and
 * `Translator` normalises it away anyway — and the field is set to show exactly what will be stored.
 *
 * **An unchanged value emits nothing, and that is not an optimisation.** A cell can read blank because the page has
 * not caught up with the languages that were active when it was fetched; if every blur emitted, that blank would
 * send `''` and delete a translation the owner never saw. The guard is the second half of that defence (the first
 * is the composable re-reading the page whenever the columns change).
 */
function save(event, row, language) {
  const field = event.target
  const text = field.value.trim()
  if (field.value !== text) field.value = text
  // The cell is showing that it is waiting, and a second write would only race the first.
  if (isPending(row, language)) return
  if (text === textOf(row, language)) return
  emit('translate', { stringId: row.id, languageId: language.id, text })
}
</script>

<template>
  <div class="bo-stack">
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

    <BoEmpty v-if="columns.length === 0" dashed data-test="no-languages">{{ t('languages.strings.noLanguages') }}</BoEmpty>

    <div v-else class="bo-card bo-table__scroll">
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
              `aria-disabled`, never `disabled`: a disabled input drops focus, so a cell that went pending under the
              owner's hands would throw them out of the grid they are typing across. The press is ignored in save()
              instead, which is where the matrix's own pending cells ignore theirs.
            -->
            <input
              type="text"
              class="bo-input bo-strings__input"
              :data-test="`input-${row.id}-${language.id}`"
              :value="textOf(row, language)"
              :aria-label="t('languages.strings.inputLabel', { language: language.nativeName, label: row.label })"
              :aria-invalid="errorOf(row, language) ? 'true' : 'false'"
              :aria-describedby="errorOf(row, language) ? errorId(row, language) : undefined"
              :aria-busy="isPending(row, language) ? 'true' : undefined"
              :aria-disabled="isPending(row, language) ? 'true' : undefined"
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
  </div>
</template>
