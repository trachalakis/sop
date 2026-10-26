<script setup>
import { BoReorder, BoChip, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { nameOf, itemSubline, optionChips, formatPrice } from './menus.js'

defineProps({
  items: { type: Array, required: true },
  selectedIds: { type: Array, required: true },
  allSelected: { type: Boolean, default: false },
  canReorder: { type: Boolean, default: false },
  busy: { type: Boolean, default: false },
  ctx: { type: Object, required: true },
  emptyText: { type: String, required: true },
})
const emit = defineEmits(['toggle-select', 'toggle-all', 'move', 'active', 'stock', 'open'])

/** Checkboxes follow the server: undo the browser's toggle now, the row re-renders it once the save is confirmed. */
function onToggle(event, name, id) {
  const value = event.target.checked
  event.target.checked = !value
  emit(name, id, value)
}
</script>

<template>
  <div class="bo-table__scroll">
    <section class="bo-table bo-table--items" :aria-label="t('menus.list.columns.item')">
      <div class="bo-table__head">
        <span><input type="checkbox" class="bo-check" data-test="select-all" :checked="allSelected" :disabled="items.length === 0" :aria-label="t('menus.list.selectAll')" @change="emit('toggle-all')" /></span>
        <span>{{ t('menus.list.columns.order') }}</span>
        <span>{{ t('menus.list.columns.item') }}</span>
        <span>{{ t('menus.list.columns.price') }}</span>
        <span class="bo-col-options">{{ t('menus.list.columns.options') }}</span>
        <span class="bo-col-active">{{ t('menus.list.columns.active') }}</span>
        <span class="bo-col-stock">{{ t('menus.list.columns.inStock') }}</span>
        <span></span>
      </div>
      <BoEmpty v-if="items.length === 0">{{ emptyText }}</BoEmpty>
      <div
        v-for="(item, index) in items"
        :key="item.id"
        class="bo-table__row"
        :class="{ 'is-selected': selectedIds.includes(item.id), 'is-inactive': !item.isActive, 'is-out': !item.inStock, 'is-archived': item.isArchived }"
        :data-test="`row-${item.id}`"
      >
        <span class="bo-table__controls"><input type="checkbox" class="bo-check" data-test="select" :checked="selectedIds.includes(item.id)" :aria-label="t('menus.list.select', { name: nameOf(item, ctx.defaultLanguageId) })" @change="emit('toggle-select', item.id)" /></span>
        <span class="bo-table__pos bo-table__controls" :title="canReorder ? undefined : t('menus.list.reorderHint')">
          <span data-test="pos">{{ item.position }}</span>
          <BoReorder :up-disabled="!canReorder || busy || index === 0" :down-disabled="!canReorder || busy || index === items.length - 1" :up-label="t('menus.list.moveUp')" :down-label="t('menus.list.moveDown')" @up="emit('move', item.id, -1)" @down="emit('move', item.id, 1)" />
        </span>
        <span class="bo-stack" style="gap: 2px; min-width: 0">
          <button type="button" class="bo-table__name bo-link-btn" data-test="name" @click="emit('open', item.id)">{{ nameOf(item, ctx.defaultLanguageId) }}</button>
          <span class="bo-table__sub bo-table__sub--wrap" data-test="sub">{{ itemSubline(item, ctx) }}</span>
        </span>
        <span data-test="price">{{ formatPrice(item.price) }}{{ item.priceUnit === 'kg' ? ' ' + t('menus.list.perKg') : '' }}</span>
        <span class="bo-row bo-col-options" style="gap: 4px"><BoChip v-for="(chip, i) in optionChips(item)" :key="i" :tone="chip.tone">{{ chip.text }}</BoChip></span>
        <span class="bo-table__controls bo-col-active"><input type="checkbox" class="bo-check" data-test="active" :checked="item.isActive" :disabled="busy" :aria-label="t('menus.list.activeLabel', { name: nameOf(item, ctx.defaultLanguageId) })" @change="onToggle($event, 'active', item.id)" /></span>
        <span class="bo-table__controls bo-col-stock"><input type="checkbox" class="bo-check" data-test="stock" :checked="item.inStock" :disabled="busy" :aria-label="t('menus.list.stockLabel', { name: nameOf(item, ctx.defaultLanguageId) })" @change="onToggle($event, 'stock', item.id)" /></span>
        <span class="bo-table__right bo-table__controls"><button type="button" class="bo-btn bo-btn--outline bo-btn--icon" data-test="edit" :aria-label="t('menus.list.editItem', { name: nameOf(item, ctx.defaultLanguageId) })" @click="emit('open', item.id)"><BoIcon name="pencil" /></button></span>
      </div>
    </section>
  </div>
</template>
