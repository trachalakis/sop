<script setup>
import { computed } from 'vue'
import { BoChip } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { scopeRows } from './languages.js'

/**
 * The screen's answer to "what does adding a language actually cover": one row per translatable surface, one chip
 * per active language. Every number and every word comes from `scopeRows()` — the rows, their order, which
 * languages have a chip and what each chip says — so nothing here can disagree with the progress bars above.
 */
const props = defineProps({ languages: { type: Array, required: true } })

/**
 * The tones `scopeRows()` returns, mapped to the chip variants that exist: `good` is the accent, `warn` the amber,
 * `muted` the quiet one the receipt row uses. `bad` is not among them today and is mapped anyway, so a chip the
 * helper starts toning red cannot land here as an untoned one.
 */
const TONES = { good: 'success', warn: 'amber', bad: 'red', muted: 'muted' }

const rows = computed(() => scopeRows(props.languages))
const toneOf = (tone) => TONES[tone] || 'default'
</script>

<template>
  <section class="bo-card bo-card--pad" :aria-label="t('languages.scope.title')">
    <h2 class="bo-card__title">{{ t('languages.scope.title') }}</h2>
    <div class="bo-scope">
      <div v-for="row in rows" :key="row.key" class="bo-scope__row" :data-test="`row-${row.key}`">
        <span class="bo-scope__text">
          <span class="bo-scope__name" data-test="name">{{ row.name }}</span>
          <span class="bo-table__sub bo-table__sub--wrap" data-test="who">{{ row.who }}</span>
        </span>
        <span class="bo-scope__chips">
          <BoChip v-for="chip in row.chips" :key="chip.id" :tone="toneOf(chip.tone)" :title="chip.title">
            <span class="bo-scope__chip-code" data-test="chip-code">{{ chip.code }}</span>
            <span class="bo-scope__chip-text" data-test="chip-text">{{ chip.text }}</span>
          </BoChip>
        </span>
      </div>
    </div>
  </section>
</template>
