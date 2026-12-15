<script setup>
import { t } from '../../lib/i18n.js'
// One tab per ACTIVE menu, after "all" (the payload's `menus`: `id` null is "all"). `menu` is the selected id as a
// string, or 'all'.
defineProps({ menus: { type: Array, required: true }, menu: { type: String, required: true } })
const emit = defineEmits(['menu'])
const keyOf = (m) => (m.id == null ? 'all' : String(m.id))
</script>

<template>
  <div role="tablist" class="ord-pills" :aria-label="t('orders.tabs.aria')">
    <button v-for="m in menus" :key="keyOf(m)" type="button" role="tab" class="ord-pill ord-pill--sm" :class="{ 'is-on': keyOf(m) === menu }"
      :aria-selected="keyOf(m) === menu" :data-test="`menu-${keyOf(m)}`" @click="emit('menu', keyOf(m))">
      {{ m.id == null ? t('orders.tabs.all') : m.name }}<span class="ord-count">{{ m.count }}</span>
    </button>
  </div>
</template>
