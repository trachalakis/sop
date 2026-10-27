<script setup>
import { computed, ref, watch } from 'vue'
import { BoChip, BoConfirmInline, BoEmpty, BoIcon, BoReorder, BoSwitch } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { isSourceLanguage, progressPercent, progressText, progressTone, sortLanguages } from './languages.js'

/**
 * The Γλώσσες tab's table: one row per language, with the default radio, the active switch, the reorder arrows, the
 * translation bar and — only where the API says it would succeed — the ×.
 *
 * It calls nothing and toasts nothing: every click leaves as an emit, and the composable owns the write, the toast
 * and the refusal that comes back.
 */
const props = defineProps({
  languages: { type: Array, required: true },
  /** The two-letter code the app's texts are written in: that language is the source, and has nothing to translate. */
  sourceCode: { type: String, default: null },
  /** A write is out: the arrows, the switches and the × stop, because moveLanguage() declines a second move rather than queueing it. */
  busy: { type: Boolean, default: false },
  /**
   * A read is out, which is said to assistive technology and to nothing else.
   *
   * Separate from `busy` because `busy` also stops the controls, and a re-read must not: the only read that lands
   * here is `loadLanguages()`, which refetches the progress bars and the summary after a translation moved them.
   * `busy` counts writes alone, so without this the table announced nothing at all while its bars were being
   * refetched — the gap `StringEditor` closed with `busy || loading`.
   */
  loading: { type: Boolean, default: false },
  /**
   * What the server refused, by the control that asked for it: `{default|active|remove: {id, message}}`.
   * Each one renders in that row's own cell, beside the control that caused it — a refusal under the table is a
   * click that, as far as the owner can see, did nothing at all.
   */
  refusals: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['save', 'default', 'remove', 'move'])

/**
 * The rows in the back office's order, each with its progress worked out once. The percentage, the text and the tone
 * all come from the helpers: an incomplete language tops out at 99% there, and a bar that computed its own
 * percentage would paint 514 of 515 texts as finished.
 */
const rows = computed(() =>
  sortLanguages(props.languages).map((language) => ({
    language,
    name: language.nativeName || language.englishName || language.code,
    isSource: isSourceLanguage(language, props.sourceCode),
    percent: progressPercent(language.progress),
    text: progressText(language.progress),
    tone: progressTone(language.progress),
  }))
)

/** The row whose × was clicked; one at a time, so a second × moves the question rather than asking twice. */
const confirming = ref(null)
// The row being asked about is gone — removed, or the list was re-read: there is nothing left to confirm.
watch(rows, (list) => {
  if (confirming.value !== null && !list.some((r) => r.language.id === confirming.value)) confirming.value = null
})

/** The message for this control on this row, or '' — a refusal naming another row is not this row's to show. */
function refusalFor(control, id) {
  const refusal = props.refusals[control]
  return refusal && refusal.id === id && refusal.message ? refusal.message : ''
}

/** The table, so the radios can be put back where the props say they are. */
const table = ref(null)
/** The row the props call the default, as the radios' `value` spells it. */
const defaultValue = computed(() => {
  const found = rows.value.find((r) => r.language.isDefault)
  return found ? String(found.language.id) : ''
})

/**
 * Puts every radio back where the props say it is.
 *
 * A native radio checks itself the moment it is clicked — and unchecks its neighbours — while `:checked` is only
 * re-patched when the bound value changes. After a refusal nothing about the languages has changed, so without
 * this the dot would sit on the row the owner clicked while "Προεπιλογή" stayed on the row that is still the
 * default, and reverting the clicked radio alone would leave the column with no dot at all. Only a payload moves
 * the default, and when one lands Vue re-patches these same bindings.
 */
function syncRadios() {
  const root = table.value
  if (!root) return
  for (const input of root.querySelectorAll('input[name="bo-default-language"]')) {
    input.checked = input.value === defaultValue.value
  }
}

function pickDefault(language) {
  syncRadios()
  // Already the default: the radio is checked, and demoting it is a 409. The click is the no-op it looks like.
  if (language.isDefault) return
  emit('default', language.id)
}

function removeRow(id) {
  confirming.value = null
  emit('remove', id)
}
</script>

<template>
  <section ref="table" class="bo-card bo-table bo-table--languages" :aria-label="t('languages.title')" :aria-busy="busy || loading ? 'true' : 'false'">
    <div class="bo-table__head">
      <span data-test="head">{{ t('languages.list.columns.order') }}</span>
      <span data-test="head">{{ t('languages.list.columns.language') }}</span>
      <!--
        The caveat lives in the column header: one site, always on screen, and above every radio rather than beside
        the one radio that is already checked. There is nowhere else it is rendered, so it cannot come to be
        rendered twice.
      -->
      <span class="bo-lang__head-default">
        <span id="bo-default-head" data-test="head">{{ t('languages.list.columns.default') }}</span>
        <span class="bo-lang__head-note" data-test="default-note">{{ t('languages.list.defaultNote') }}</span>
      </span>
      <span data-test="head">{{ t('languages.list.columns.active') }}</span>
      <span data-test="head">{{ t('languages.list.columns.progress') }}</span>
      <span data-test="head"></span>
    </div>

    <BoEmpty v-if="rows.length === 0">{{ t('languages.list.empty') }}</BoEmpty>

    <template v-for="(row, index) in rows" :key="row.language.id">
      <div class="bo-table__row" :class="{ 'is-faded': !row.language.isActive }" :data-test="`row-${row.language.id}`">
        <BoReorder
          class="bo-table__controls"
          :up-disabled="busy || index === 0"
          :down-disabled="busy || index === rows.length - 1"
          :up-label="t('languages.list.moveUp')"
          :down-label="t('languages.list.moveDown')"
          @up="emit('move', { id: row.language.id, direction: -1 })"
          @down="emit('move', { id: row.language.id, direction: 1 })"
        />

        <span class="bo-lang__who">
          <span class="bo-lang__code" data-test="code">{{ row.language.code }}</span>
          <span class="bo-lang__names">
            <span class="bo-lang__native" data-test="native">{{ row.language.nativeName }}</span>
            <span class="bo-table__sub" data-test="english">{{ row.language.englishName }}</span>
            <span v-if="row.isSource" class="bo-table__sub bo-table__sub--wrap" data-test="source-hint">{{ t('languages.list.sourceHint') }}</span>
          </span>
          <BoChip v-if="row.isSource" tone="info" data-test="source">{{ t('languages.list.source') }}</BoChip>
        </span>

        <!--
          `bo-table__controls` on the cell, not on the control inside it: the fade rule for an inactive row is a
          direct-child selector, so a class on the switch itself does nothing and the one control that reactivates
          a language — and any refusal under it — would be shown at half opacity.
        -->
        <span class="bo-lang__cell bo-lang__cell--default bo-table__controls" data-test="default-cell">
          <!--
            A real radio: the group is the shared `name`, not a common ancestor, so arrow keys walk the column
            although every option is in a different grid row. Its accessible name is the language, never the
            imperative — the checked one would otherwise announce "set English as default, checked".
          -->
          <!--
            The action stays as a hover hint on the rows where it is still an action — a bare dot says nothing to a
            mouse — while the radio's own name is the language, which is what the group is choosing between.
          -->
          <label
            class="bo-lang__radio"
            :class="{ 'is-on': row.language.isDefault }"
            :title="row.language.isDefault ? undefined : t('languages.list.makeDefault', { name: row.name })"
          >
            <input
              type="radio"
              class="bo-lang__radio-input"
              name="bo-default-language"
              data-test="default"
              :value="row.language.id"
              :checked="row.language.isDefault"
              :aria-label="row.name"
              aria-describedby="bo-default-head"
              @change="pickDefault(row.language)"
            />
            <span v-if="row.language.isDefault">{{ t('languages.list.columns.default') }}</span>
          </label>
          <!-- The count the API carries per row, so the owner reads why the radio will be refused before clicking it. -->
          <span v-if="!row.language.isDefault && row.language.missingDefaultNames > 0" class="bo-lang__warn" data-test="missing-names">
            {{ plural('languages.list.missingNames', row.language.missingDefaultNames) }}
          </span>
          <span v-if="refusalFor('default', row.language.id)" class="bo-error bo-lang__refusal" data-test="default-refusal">{{ refusalFor('default', row.language.id) }}</span>
        </span>

        <span class="bo-lang__cell bo-lang__cell--active bo-table__controls" data-test="active-cell">
          <BoSwitch
            v-if="!row.language.isDefault"
            data-test="active"
            :disabled="busy"
            :model-value="row.language.isActive"
            :label="t('languages.list.activeLabel', { name: row.name })"
            @update:model-value="emit('save', { id: row.language.id, isActive: $event })"
          >{{ row.language.isActive ? t('languages.list.activeOn') : t('languages.list.activeOff') }}</BoSwitch>
          <span v-else class="bo-lang__note" data-test="default-active">{{ t('languages.list.defaultStaysActive') }}</span>
          <span v-if="refusalFor('active', row.language.id)" class="bo-error bo-lang__refusal" data-test="active-refusal">{{ refusalFor('active', row.language.id) }}</span>
        </span>

        <span class="bo-lang__progress">
          <span class="bo-lang__bar-row">
            <span
              class="bo-progress"
              role="progressbar"
              aria-valuemin="0"
              aria-valuemax="100"
              :aria-valuenow="row.percent"
              :aria-label="t('languages.progress.label', { name: row.name })"
            >
              <!-- A width is the datum, not a decoration: it is the one thing in this file that cannot live in a class. -->
              <span class="bo-progress__bar" :class="`bo-progress__bar--${row.tone}`" :style="{ width: `${row.percent}%` }" />
            </span>
            <span class="bo-lang__pct" data-test="percent">{{ t('languages.progress.percent', { n: row.percent }) }}</span>
          </span>
          <span class="bo-lang__prog-text" :class="`is-${row.tone}`" data-test="progress-text">{{ row.text }}</span>
        </span>

        <span class="bo-table__right bo-table__controls">
          <button
            v-if="row.language.deletable"
            type="button"
            class="bo-btn bo-btn--icon bo-btn--round"
            data-test="remove"
            :disabled="busy"
            :aria-label="t('languages.list.remove', { name: row.name })"
            @click="confirming = row.language.id"
          ><BoIcon name="close" :size="16" /></button>
          <!--
            No × at all for a language that holds translations or is the default: the hint says what to do instead.

            The em dash is for the eye and the `title` for the mouse; neither reaches a screen reader, which on a
            non-focusable span reads the dash alone and nothing else — the trap `ScopeTable`'s chips are tested
            against. So the sentence itself is rendered, off screen, and the dash is hidden from the reader that
            now has something to say.
          -->
          <span v-else class="bo-lang__nodelete" data-test="not-deletable" :title="t('languages.list.notDeletable')">
            <span aria-hidden="true">—</span>
            <span class="bo-sr-only" data-test="not-deletable-why">{{ t('languages.list.notDeletable') }}</span>
          </span>
        </span>
      </div>

      <div
        v-if="confirming === row.language.id || refusalFor('remove', row.language.id)"
        class="bo-lang__band"
        :data-test="`band-${row.language.id}`"
      >
        <span v-if="refusalFor('remove', row.language.id)" class="bo-error" data-test="remove-refusal">{{ refusalFor('remove', row.language.id) }}</span>
        <BoConfirmInline
          v-if="confirming === row.language.id"
          :title="t('languages.list.confirmRemove.title', { name: row.name })"
          :hint="t('languages.list.confirmRemove.hint')"
          :confirm-label="t('languages.list.confirmRemove.yes')"
          :keep-label="t('common.keep')"
          :busy="busy"
          @confirm="removeRow(row.language.id)"
          @keep="confirming = null"
        />
      </div>
    </template>

    <div class="bo-lang__notes">
      <span data-test="order-note">{{ t('languages.list.orderNote') }}</span>
    </div>
  </section>
</template>
