<script setup>
import { BoChip } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

/**
 * The printers ONE item prints on, editable.
 *
 * There is no "same as category" chip any more, and that is deliberate (spec 2026-10-30 1.5, ruling 17).
 * Inheritance from the category is not real at print time: the composer reads `menuItem.printers`, and the only
 * code that honours MenuItem::getEffectivePrinters() is a GraphQL field no client reads. So an item with no
 * printers of its own prints NOWHERE, and a chip that said "Ίδιοι με την κατηγορία · Bar" was stating a falsehood
 * - invisible only while the mirror it read was empty and it rendered as "—". The copy says what is true instead,
 * and points at the page where the category's routing is set. If inheritance is ever made real at print time, the
 * chip comes back together with the composer change that makes it true.
 */
const props = defineProps({
  modelValue: { type: Array, required: true },
  printers: { type: Array, required: true },
  hint: { type: String, default: '' },
  // The "prints nowhere" line is about an ITEM; the category drawer reuses these chips for the category's default.
  showNowhere: { type: Boolean, default: true },
})
const emit = defineEmits(['update:modelValue'])

function toggle(id) {
  emit('update:modelValue', props.modelValue.includes(id) ? props.modelValue.filter((x) => x !== id) : [...props.modelValue, id])
}
</script>

<template>
  <div class="bo-stack" style="gap: 8px">
    <div class="bo-row">
      <BoChip v-for="p in printers" :key="p.id" filter :tone="modelValue.includes(p.id) ? 'on' : 'default'" class="bo-chip--toggle" :data-test="`printer-${p.id}`" @click="toggle(p.id)">{{ p.name }}</BoChip>
    </div>
    <span v-if="showNowhere && modelValue.length === 0" class="bo-field__hint" data-test="prints-nowhere">{{ t('menus.printers.itemNowhere') }} <a href="/admin/printers">{{ t('menus.printers.catLink') }}</a></span>
    <span v-if="hint" class="bo-field__hint">{{ hint }}</span>
  </div>
</template>
