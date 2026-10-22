<script setup>
import { computed } from 'vue'
import { BoChip } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { printerNames } from './menus.js'

const props = defineProps({
  modelValue: { type: Array, required: true },
  printers: { type: Array, required: true },
  sameAs: { type: Boolean, default: false },
  categoryPrinterIds: { type: Array, default: () => [] },
  hint: { type: String, default: '' },
})
const emit = defineEmits(['update:modelValue'])

const isSame = computed(() => props.sameAs && props.modelValue.length === 0)
const sameNames = computed(() => printerNames(props.categoryPrinterIds, props.printers) || t('menus.printers.none'))

function toggle(id) {
  emit('update:modelValue', props.modelValue.includes(id) ? props.modelValue.filter((x) => x !== id) : [...props.modelValue, id])
}
</script>

<template>
  <div class="bo-stack" style="gap: 8px">
    <div class="bo-row">
      <BoChip v-if="sameAs" filter :tone="isSame ? 'on' : 'default'" class="bo-chip--toggle" data-test="same-as" @click="emit('update:modelValue', [])">{{ t('menus.printers.sameAs', { names: sameNames }) }}</BoChip>
      <BoChip v-for="p in printers" :key="p.id" filter :tone="modelValue.includes(p.id) ? 'on' : 'default'" class="bo-chip--toggle" :data-test="`printer-${p.id}`" @click="toggle(p.id)">{{ p.name }}</BoChip>
    </div>
    <span v-if="hint" class="bo-field__hint">{{ hint }}</span>
  </div>
</template>
