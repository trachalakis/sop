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
  /** A write is out: the arrows and the × stop, because moveLanguage() declines a second move rather than queueing it. */
  busy: { type: Boolean, default: false },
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

/** The default is where the caveat about changing it belongs; without one it goes under the table instead. */
const hasDefault = computed(() => rows.value.some((r) => r.language.isDefault))

/** The message for this control on this row, or '' — a refusal naming another row is not this row's to show. */
function refusalFor(control, id) {
  const refusal = props.refusals[control]
  return refusal && refusal.id === id && refusal.message ? refusal.message : ''
}

function pickDefault(language) {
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
  <section class="bo-card bo-table bo-table--languages" :aria-label="t('languages.title')" :aria-busy="busy ? 'true' : 'false'">
    <div class="bo-table__head">
      <span>{{ t('languages.list.columns.order') }}</span>
      <span>{{ t('languages.list.columns.language') }}</span>
      <span>{{ t('languages.list.columns.default') }}</span>
      <span>{{ t('languages.list.columns.active') }}</span>
      <span class="bo-col-hide-narrow">{{ t('languages.list.columns.progress') }}</span>
      <span></span>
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

        <span class="bo-lang__cell" data-test="default-cell">
          <button
            type="button"
            role="radio"
            class="bo-lang__radio"
            :class="{ 'is-on': row.language.isDefault }"
            :aria-checked="row.language.isDefault ? 'true' : 'false'"
            :aria-label="t('languages.list.makeDefault', { name: row.name })"
            data-test="default"
            @click="pickDefault(row.language)"
          >
            <span class="bo-lang__radio-dot" aria-hidden="true" />
            <span v-if="row.language.isDefault">{{ t('languages.list.columns.default') }}</span>
          </button>
          <!-- The count the API carries per row, so the owner reads why the radio will be refused before clicking it. -->
          <span v-if="!row.language.isDefault && row.language.missingDefaultNames > 0" class="bo-lang__warn" data-test="missing-names">
            {{ plural('languages.list.missingNames', row.language.missingDefaultNames) }}
          </span>
          <span v-if="row.language.isDefault" class="bo-lang__note" data-test="default-note">{{ t('languages.list.defaultNote') }}</span>
          <span v-if="refusalFor('default', row.language.id)" class="bo-error bo-lang__refusal" data-test="default-refusal">{{ refusalFor('default', row.language.id) }}</span>
        </span>

        <span class="bo-lang__cell" data-test="active-cell">
          <BoSwitch
            v-if="!row.language.isDefault"
            class="bo-table__controls"
            data-test="active"
            :model-value="row.language.isActive"
            :label="t('languages.list.activeLabel', { name: row.name })"
            @update:model-value="emit('save', { id: row.language.id, isActive: $event })"
          >{{ row.language.isActive ? t('languages.list.activeOn') : t('languages.list.activeOff') }}</BoSwitch>
          <span v-else class="bo-lang__note" data-test="default-active">{{ t('languages.list.defaultStaysActive') }}</span>
          <span v-if="refusalFor('active', row.language.id)" class="bo-error bo-lang__refusal" data-test="active-refusal">{{ refusalFor('active', row.language.id) }}</span>
        </span>

        <span class="bo-lang__progress bo-col-hide-narrow">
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
          <!-- No × at all for a language that holds translations or is the default: the hint says what to do instead. -->
          <span v-else class="bo-lang__nodelete" data-test="not-deletable" :title="t('languages.list.notDeletable')">—</span>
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
      <span v-if="!hasDefault" data-test="default-note-footer">{{ t('languages.list.defaultNote') }}</span>
    </div>
  </section>
</template>
