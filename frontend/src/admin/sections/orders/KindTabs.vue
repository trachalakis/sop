<script setup>
import { t } from '../../lib/i18n.js'
defineProps({ kinds: { type: Array, required: true }, kind: { type: String, required: true } })
const emit = defineEmits(['kind'])
</script>

<template>
  <div role="tablist" class="ord-pills" :aria-label="t('orders.title')">
    <button v-for="c in kinds" :key="c.key" type="button" role="tab" class="ord-pill ord-pill--sm" :class="{ 'is-on': c.key === kind }"
      :aria-selected="c.key === kind" :data-test="`kind-${c.key}`" @click="emit('kind', c.key)">
      {{ t(`orders.kinds.${c.key}`) }}<span class="ord-count">{{ c.count }}</span>
    </button>
  </div>
</template>
