<script setup>
import { t } from '../../lib/i18n.js'
const props = defineProps({ period: { type: Object, required: true }, preset: { type: String, required: true } })
const emit = defineEmits(['preset', 'from', 'to'])
const PRESETS = ['today', 'yesterday', 'last7', 'last30', 'custom']
</script>

<template>
  <div class="ord-periodrow">
    <div role="tablist" class="ord-pills">
      <button v-for="p in PRESETS" :key="p" type="button" role="tab" class="ord-pill" :class="{ 'is-on': p === preset }"
        :aria-selected="p === preset" :data-test="`preset-${p}`" @click="emit('preset', p)">{{ t(`orders.presets.${p}`) }}</button>
    </div>
    <div class="ord-dates">
      <label>{{ t('orders.dateFrom') }}
        <input type="date" data-test="from" :value="period.from" :min="period.minDate" :max="period.maxDate" :aria-label="t('orders.dateFrom')"
          @change="emit('from', $event.target.value)">
      </label>
      <label>{{ t('orders.dateTo') }}
        <input type="date" data-test="to" :value="period.to" :min="period.minDate" :max="period.maxDate" :aria-label="t('orders.dateTo')"
          @change="emit('to', $event.target.value)">
      </label>
    </div>
  </div>
</template>
