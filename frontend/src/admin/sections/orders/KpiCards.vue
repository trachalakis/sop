<script setup>
import { computed } from 'vue'
import { kpiCards } from './orders.js'
const props = defineProps({ kpis: { type: Object, required: true }, isToday: { type: Boolean, default: false } })
const cards = computed(() => kpiCards(props.kpis, props.isToday))
</script>

<template>
  <div class="ord-kpis">
    <section v-for="k in cards" :key="k.label" class="ord-kpi" data-test="kpi">
      <span class="ord-kpi__label">{{ k.label }}</span>
      <span class="ord-kpi__value" :class="`is-${k.tone}`">{{ k.value }}</span>
      <span class="ord-kpi__note">{{ k.note }}</span>
    </section>
  </div>
</template>
