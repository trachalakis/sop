<script setup>
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { pct, whole } from './predict.js'

/** The last 28 days' miss against the old model's, and the per-day list (forecast · actual · miss). */
const props = defineProps({ accuracy: { type: Object, default: null } })
const days = computed(() => (props.accuracy && props.accuracy.days) || [])
</script>

<template>
  <section class="pr-card" data-test="accuracy">
    <h2 class="pr-card__title">{{ t('predict.accuracy.title') }}</h2>
    <p v-if="!days.length" class="pr-note" data-test="accuracy-none">{{ t('predict.accuracy.none') }}</p>
    <template v-else>
      <div class="pr-acc__summary">
        <span class="pr-acc__miss" data-test="accuracy-miss">{{ t('predict.accuracy.miss', { pct: pct(accuracy.missPct) }) }}</span>
        <span class="pr-note" data-test="accuracy-baseline">{{ t('predict.accuracy.baseline', { pct: pct(accuracy.baselineMissPct) }) }}</span>
      </div>
      <div class="pr-acc__table">
        <div class="pr-acc__row pr-thead">
          <span>{{ t('predict.accuracy.day') }}</span>
          <span class="pr-right">{{ t('predict.accuracy.forecast') }}</span>
          <span class="pr-right">{{ t('predict.accuracy.actual') }}</span>
          <span class="pr-right">{{ t('predict.accuracy.missCol') }}</span>
        </div>
        <div v-for="d in days" :key="d.day" class="pr-acc__row" data-test="accuracy-day">
          <span>{{ d.label }}</span>
          <span class="pr-right pr-mono">{{ whole(d.forecast) }}</span>
          <span class="pr-right pr-mono">{{ whole(d.actual) }}</span>
          <span class="pr-right pr-mono">{{ pct(d.missPct) }}</span>
        </div>
      </div>
    </template>
  </section>
</template>
