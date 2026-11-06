<script setup>
import { computed, ref, watch } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import { nameOf, isSoldOut, isKg, optionGroupsOf } from './menu.js'

// Categories as pills, the items of the chosen one as rows: a + to add one (a stepper once it is in the order) and a
// pencil for extras and options. An item that cannot be added bare -- a required group or a price per kilo -- sends its
// + to the options dialog instead, so nothing reaches the order half-chosen.
const props = defineProps({
  sections: { type: Array, required: true },
  /** `{ [menuItemId]: quantity }` across the order's lines, for the steppers. */
  quantities: { type: Object, default: () => ({}) },
})
const emit = defineEmits(['add', 'more', 'less', 'options'])

const activeId = ref(props.sections[0]?.id ?? null)
watch(() => props.sections, (next) => {
  if (!next.some((s) => s.id === activeId.value)) activeId.value = next[0]?.id ?? null
})
const active = computed(() => props.sections.find((s) => s.id === activeId.value) || null)
const rows = computed(() => (active.value ? active.value.items : []))

const qtyOf = (item) => props.quantities[item.id] || 0
const groupsOf = (item) => optionGroupsOf(item)
const hasOptions = (item) => groupsOf(item).length > 0 || isKg(item)
const needsDialog = (item) => isKg(item) || groupsOf(item).some((g) => g.required)
const price = (item) => (isKg(item) ? t('takeout.new.perKg', { price: euros(item.price) }) : euros(item.price))

function plus(item) {
  if (isSoldOut(item)) return
  if (needsDialog(item)) emit('options', item)
  else emit('add', item)
}
</script>

<template>
  <div class="to-picker" data-testid="picker">
    <div class="to-cats" role="tablist" :aria-label="t('takeout.new.categories')">
      <button
        v-for="section in sections"
        :key="section.id"
        type="button"
        role="tab"
        class="to-cat"
        :aria-selected="section.id === activeId ? 'true' : 'false'"
        data-testid="category"
        @click="activeId = section.id"
      >{{ section.name }}</button>
    </div>
    <div class="to-rows">
      <div
        v-for="item in rows"
        :key="item.id"
        class="to-row"
        :class="{ 'to-row--in': qtyOf(item) > 0, 'to-row--out': isSoldOut(item) }"
        data-testid="menu-row"
      >
        <button type="button" class="to-row__main" :disabled="isSoldOut(item)" data-testid="row-main" @click="plus(item)">
          <span class="to-row__name">{{ nameOf(item) }}</span>
          <span class="to-row__price">{{ isSoldOut(item) ? t('takeout.new.soldOut') : price(item) }}</span>
        </button>
        <span v-if="qtyOf(item) > 0" class="to-stepper">
          <button type="button" :aria-label="t('takeout.new.less', { name: nameOf(item) })" data-testid="row-less" @click="emit('less', item)">−</button>
          <span data-testid="row-qty">{{ qtyOf(item) }}</span>
          <button type="button" :aria-label="t('takeout.new.more', { name: nameOf(item) })" data-testid="row-more" :disabled="isSoldOut(item)" @click="needsDialog(item) ? emit('options', item) : emit('more', item)">+</button>
        </span>
        <button v-else type="button" class="to-plus" :aria-label="t('takeout.new.addItem', { name: nameOf(item) })" :disabled="isSoldOut(item)" data-testid="row-add" @click="plus(item)">+</button>
        <button v-if="hasOptions(item) && !isSoldOut(item)" type="button" class="to-pencil" :aria-label="t('takeout.new.optionsFor', { name: nameOf(item) })" data-testid="row-options" @click="emit('options', item)">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9a2.8 2.8 0 0 0-4-4L4 16z" /><path d="M13.5 6.5l4 4" /></svg>
        </button>
      </div>
    </div>
  </div>
</template>
