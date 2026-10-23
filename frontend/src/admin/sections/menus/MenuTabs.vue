<script setup>
import { computed } from 'vue'
import { BoTabs, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { tabNote } from './menus.js'

const props = defineProps({ menus: { type: Array, required: true }, modelValue: { type: Number, default: null }, busy: { type: Boolean, default: false } })
const emit = defineEmits(['update:modelValue', 'settings', 'create'])

const tabs = computed(() => props.menus.map((m) => ({
  id: m.id,
  label: m.name,
  inactive: !m.isActive,
  note: `${m.isActive ? '' : `${t('menus.inactive')} · `}${tabNote(m)} · ${plural('menus.itemsCount', m.itemCount || 0)}`,
})))
</script>

<template>
  <div class="bo-tabs-row">
    <BoTabs :tabs="tabs" :model-value="modelValue" @update:model-value="emit('update:modelValue', $event)">
      <template #note="{ tab }">{{ tab.note }}</template>
    </BoTabs>
    <div class="bo-tabs-row__actions">
      <button v-if="modelValue !== null" type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="menu-settings" :aria-label="t('menus.settings')" :disabled="busy" @click="emit('settings')"><BoIcon name="gear" /></button>
      <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="menu-create" @click="emit('create')"><BoIcon name="plus" :size="14" />{{ t('menus.newMenu') }}</button>
    </div>
  </div>
</template>
