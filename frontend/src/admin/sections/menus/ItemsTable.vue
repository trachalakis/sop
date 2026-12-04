<script setup>
import { computed, ref } from 'vue'
import { BoReorder, BoChip, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { nameOf, itemSubline, optionChips, formatPrice } from './menus.js'

const props = defineProps({
  items: { type: Array, required: true },
  selectedIds: { type: Array, required: true },
  canReorder: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
  ctx: { type: Object, required: true },
  emptyText: { type: String, required: true },
})
const emit = defineEmits(['toggle-select', 'toggle-all', 'move', 'active', 'open'])

// Inactive items are hidden until the owner asks for them (the button under the table), exactly as the Staff people
// table hides inactive people. Local view state: it is not deep-linked, and a reload starts hidden again.
const showInactive = ref(false)
const inactiveCount = computed(() => props.items.reduce((n, item) => n + (item.isActive === false ? 1 : 0), 0))
const visibleRows = computed(() => (showInactive.value ? props.items : props.items.filter((item) => item.isActive !== false)))
// Select-all and its checkbox state follow only the rows on screen, so the bulk bar can never count a hidden row.
const allSelected = computed(() => visibleRows.value.length > 0 && visibleRows.value.every((item) => props.selectedIds.includes(item.id)))

/** Checkboxes follow the server: undo the browser's toggle now, the row re-renders it once the save is confirmed. */
function onToggle(event, name, id) {
  const value = event.target.checked
  event.target.checked = !value
  emit(name, id, value)
}
</script>

<template>
  <div class="bo-stack">
    <div class="bo-table__scroll">
    <section class="bo-table bo-table--items" :aria-label="t('menus.list.columns.item')">
      <div class="bo-table__head">
        <span><input type="checkbox" class="bo-check" data-test="select-all" :checked="allSelected" :disabled="visibleRows.length === 0" :aria-label="t('menus.list.selectAll')" @change="emit('toggle-all', visibleRows.map((x) => x.id))" /></span>
        <span>{{ t('menus.list.columns.order') }}</span>
        <span>{{ t('menus.list.columns.item') }}</span>
        <span>{{ t('menus.list.columns.price') }}</span>
        <span class="bo-col-options">{{ t('menus.list.columns.options') }}</span>
        <span class="bo-col-active">{{ t('menus.list.columns.active') }}</span>
        <span></span>
      </div>
      <BoEmpty v-if="visibleRows.length === 0">{{ emptyText }}</BoEmpty>
      <div
        v-for="(item, index) in visibleRows"
        :key="item.id"
        class="bo-table__row"
        :class="{ 'is-selected': selectedIds.includes(item.id), 'is-inactive': !item.isActive, 'is-out': !item.inStock }"
        :data-test="`row-${item.id}`"
      >
        <span class="bo-table__controls"><input type="checkbox" class="bo-check" data-test="select" :checked="selectedIds.includes(item.id)" :aria-label="t('menus.list.select', { name: nameOf(item, ctx.defaultLanguageId) })" @change="emit('toggle-select', item.id)" /></span>
        <span class="bo-table__pos bo-table__controls" :title="canReorder ? undefined : t('menus.list.reorderHint')">
          <span data-test="pos">{{ item.position }}</span>
          <BoReorder :up-disabled="!canReorder || busy || index === 0" :down-disabled="!canReorder || busy || index === visibleRows.length - 1" :up-label="t('menus.list.moveUp')" :down-label="t('menus.list.moveDown')" @up="emit('move', item.id, -1)" @down="emit('move', item.id, 1)" />
        </span>
        <span class="bo-stack" style="gap: 2px; min-width: 0">
          <button type="button" class="bo-table__name bo-link-btn" data-test="name" @click="emit('open', item.id)">{{ nameOf(item, ctx.defaultLanguageId) }}</button>
          <span class="bo-table__sub bo-table__sub--wrap" data-test="sub">{{ itemSubline(item, ctx) }}</span>
        </span>
        <span data-test="price">{{ formatPrice(item.price) }}{{ item.priceUnit === 'kg' ? ' ' + t('menus.list.perKg') : '' }}</span>
        <span class="bo-row bo-col-options" style="gap: 4px"><BoChip v-for="(chip, i) in optionChips(item)" :key="i" :tone="chip.tone">{{ chip.text }}</BoChip></span>
        <span class="bo-table__controls bo-col-active"><input type="checkbox" class="bo-check" data-test="active" :checked="item.isActive" :disabled="busy" :aria-label="t('menus.list.activeLabel', { name: nameOf(item, ctx.defaultLanguageId) })" @change="onToggle($event, 'active', item.id)" /></span>
        <span class="bo-table__right bo-table__controls"><button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="edit" :aria-label="t('menus.list.editItem', { name: nameOf(item, ctx.defaultLanguageId) })" @click="emit('open', item.id)"><BoIcon name="pencil" /></button></span>
      </div>
    </section>
    </div>

    <div v-if="inactiveCount > 0" class="bo-people__more">
      <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="toggle-inactive" :aria-pressed="showInactive ? 'true' : 'false'" @click="showInactive = !showInactive">
        {{ showInactive ? t('menus.hideInactive') : t('menus.showInactive', { n: inactiveCount }) }}
      </button>
    </div>
  </div>
</template>
