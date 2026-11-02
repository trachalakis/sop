<script setup>
import { BoChip } from '../../components/index.js'
import { computed } from 'vue'
import { t } from '../../lib/i18n.js'
import { printerNames } from './menus.js'

/**
 * The printers ONE item prints on, editable - and what it prints on when that list is empty.
 *
 * An item's own list replaces its category's default, and an empty list inherits it (spec 2026-11-01 1.2, 1.4). This
 * is the "same as category" display ruling 17 removed while nothing honoured inheritance at print time; it is back
 * because the composer now reads effectivePrinters. `categoryName` is what makes this an ITEM's chips: without it
 * (the category drawer reuses them for the default itself) there is no inheritance to describe.
 *
 * `inheritedIds` is the category's `ownPrinterIds` - never its derived `printerIds` union, which is full on day one
 * while every default is empty. The caller passes the DRAFT category's, because the drawer can change the category
 * and the printers in one save.
 */
const props = defineProps({
  modelValue: { type: Array, required: true },
  printers: { type: Array, required: true },
  hint: { type: String, default: '' },
  // The "prints nowhere" line is about an ITEM; the category drawer reuses these chips for the category's default.
  showNowhere: { type: Boolean, default: true },
  categoryName: { type: String, default: null },
  inheritedIds: { type: Array, default: () => [] },
})
const emit = defineEmits(['update:modelValue'])

function toggle(id) {
  emit('update:modelValue', props.modelValue.includes(id) ? props.modelValue.filter((x) => x !== id) : [...props.modelValue, id])
}

const own = computed(() => props.modelValue.length > 0)
const inheritedNames = computed(() => printerNames(props.inheritedIds, props.printers))
const forItem = computed(() => props.categoryName !== null)
</script>

<template>
  <div class="bo-stack" style="gap: 8px">
    <div class="bo-row">
      <BoChip v-for="p in printers" :key="p.id" filter :tone="modelValue.includes(p.id) ? 'on' : 'default'" class="bo-chip--toggle" :data-test="`printer-${p.id}`" @click="toggle(p.id)">{{ p.name }}</BoChip>
    </div>
    <template v-if="forItem">
      <span v-if="!own && inheritedNames !== ''" class="bo-field__hint" data-test="inherited">{{ t('menus.printers.itemInherited', { cat: categoryName, names: inheritedNames }) }}</span>
      <span v-else-if="!own && showNowhere" class="bo-field__hint" data-test="prints-nowhere">{{ t('menus.printers.itemNowhere', { cat: categoryName }) }}</span>
      <span v-else-if="own" class="bo-field__hint" data-test="opt-in">{{ inheritedNames !== '' ? t('menus.printers.itemOptIn', { cat: categoryName, names: inheritedNames }) : t('menus.printers.itemOptInNone', { cat: categoryName }) }}</span>
    </template>
    <span v-if="hint" class="bo-field__hint">{{ hint }}</span>
  </div>
</template>
