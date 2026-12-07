<script setup>
import { computed, ref, watch } from 'vue'
import { BoEmpty } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { bookingsLine, kg, kpiTiles, rangeText, settingsLine, trendText, weightPct, whole } from './predict.js'

/**
 * One day's detail: KPI tiles (forecast + range; on a past day the actual and the miss), how the figure was worked
 * out, the sections/items table, and — on a past day only — exclude / re-include. Presentational: the exclusion is
 * emitted, and the page hands back a refusal as `error` to show inline.
 */
const props = defineProps({
  day: { type: Object, required: true },
  isPast: { type: Boolean, default: false },
  excluded: { type: Boolean, default: false },
  excludedNote: { type: String, default: null },
  busy: { type: Boolean, default: false },
  error: { type: String, default: '' },
})
const emit = defineEmits(['exclude', 'include'])

const note = ref('')
watch(() => props.excluded, () => { note.value = '' })

const hasForecast = computed(() => props.day.forecast !== null && props.day.forecast !== undefined)
const tiles = computed(() => kpiTiles(props.day))
const showTiles = computed(() => hasForecast.value || Boolean(props.day.actual))
const sections = computed(() => props.day.sections || [])
const hasActual = computed(() => Boolean(props.day.actual))
</script>

<template>
  <div class="pr-detail" data-test="detail">
    <div v-if="showTiles" class="pr-kpis">
      <section v-for="k in tiles" :key="k.key" class="pr-kpi" :data-test="`kpi-${k.key}`">
        <span class="pr-kpi__label">{{ k.label }}</span>
        <span class="pr-kpi__value">{{ k.value }}</span>
        <span v-if="k.range" class="pr-kpi__note">{{ t('predict.kpi.range', { range: k.range }) }}</span>
        <span v-if="k.actual !== null" class="pr-kpi__actual" data-test="kpi-actual">{{ t('predict.kpi.actual', { value: k.actual }) }}<template v-if="k.miss"> · {{ t('predict.kpi.miss', { pct: k.miss }) }}</template></span>
      </section>
    </div>

    <BoEmpty v-if="!hasForecast" data-test="empty">{{ t('predict.empty') }}</BoEmpty>

    <template v-else>
      <section class="pr-card" data-test="how">
        <h2 class="pr-card__title">{{ t('predict.how.title') }}</h2>
        <p class="pr-note" data-test="settings">{{ settingsLine(day.settings) }}</p>
        <div>
          <span class="pr-h">{{ t('predict.how.basedOn') }}</span>
          <ul class="pr-based">
            <li v-for="b in day.basedOn" :key="b.day" data-test="based-on">
              <span>{{ b.label }}</span>
              <span class="pr-mono">{{ t('predict.how.basedOnRow', { covers: whole(b.covers), weight: weightPct(b.weight) }) }}</span>
            </li>
          </ul>
        </div>
        <p class="pr-note" data-test="trend">{{ t('predict.how.trend', { pct: trendText(day.trend) }) }}</p>
        <p v-if="day.reservations" class="pr-note" data-test="bookings">{{ bookingsLine(day.reservations) }}</p>
      </section>

      <section class="pr-card pr-items" data-test="items">
        <h2 class="pr-card__title">{{ t('predict.items.title') }}</h2>
        <p v-if="!sections.length" class="pr-note" data-test="items-none">{{ t('predict.items.none') }}</p>
        <div v-else class="pr-items__table" :class="{ 'has-actual': hasActual }">
          <div class="pr-items__row pr-thead">
            <span>{{ t('predict.items.name') }}</span>
            <span class="pr-right">{{ t('predict.items.count') }}</span>
            <span class="pr-right">{{ t('predict.items.range') }}</span>
            <span class="pr-right">{{ t('predict.items.kg') }}</span>
            <span v-if="hasActual" class="pr-right">{{ t('predict.items.actual') }}</span>
          </div>
          <template v-for="s in sections" :key="s.id">
            <div class="pr-items__row pr-items__section" data-test="section">
              <span>{{ s.name }}</span>
              <span class="pr-right pr-mono">{{ whole(s.count) }}</span>
              <span class="pr-right pr-mono">{{ rangeText(s) }}</span>
              <span />
              <span v-if="hasActual" class="pr-right pr-mono">{{ whole(s.actual) }}</span>
            </div>
            <div v-for="i in s.items" :key="i.id" class="pr-items__row" data-test="item">
              <span>{{ i.name }}</span>
              <span class="pr-right pr-mono">{{ whole(i.count) }}</span>
              <span class="pr-right pr-mono">{{ rangeText(i) }}</span>
              <span class="pr-right pr-mono">{{ kg(i.weightKg) }}</span>
              <span v-if="hasActual" class="pr-right pr-mono" data-test="item-actual">{{ whole(i.actual) }}</span>
            </div>
          </template>
        </div>
      </section>
    </template>

    <section v-if="isPast" class="pr-card" data-test="exclusion">
      <h2 class="pr-card__title">{{ t('predict.exclude.title') }}</h2>
      <template v-if="excluded">
        <p class="pr-excluded" data-test="excluded-mark"><span class="bo-chip bo-chip--amber">{{ t('predict.week.excluded') }}</span> {{ t('predict.exclude.excluded') }}</p>
        <p v-if="excludedNote" class="pr-note" data-test="excluded-note">{{ excludedNote }}</p>
        <div><button type="button" class="bo-btn bo-btn--outline" data-test="include" :disabled="busy" @click="emit('include')">{{ busy ? t('predict.exclude.saving') : t('predict.exclude.include') }}</button></div>
      </template>
      <template v-else>
        <p class="pr-note">{{ t('predict.exclude.hint') }}</p>
        <label class="bo-field">
          <span class="bo-field__label">{{ t('predict.exclude.note') }}</span>
          <input v-model="note" class="bo-input" maxlength="255" data-test="note">
        </label>
        <div><button type="button" class="bo-btn bo-btn--outline" data-test="exclude" :disabled="busy" @click="emit('exclude', note)">{{ busy ? t('predict.exclude.saving') : t('predict.exclude.action') }}</button></div>
      </template>
      <p v-if="error" class="pr-error" role="alert" data-test="exclusion-error">{{ error }}</p>
    </section>
  </div>
</template>
