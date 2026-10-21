<script setup>
import { BoSwitch, BoReorder, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

defineProps({ tables: { type: Array, required: true }, selectedId: { type: Number, default: null }, busy: { type: Boolean, default: false } })
const emit = defineEmits(['select', 'toggle', 'move'])
</script>

<template>
  <section class="bo-card bo-table bo-table--tables" :aria-label="t('tables.title')">
    <div class="bo-table__head">
      <span>{{ t('tables.columns.order') }}</span>
      <span>{{ t('tables.columns.table') }}</span>
      <span><span class="bo-only-wide">{{ t('tables.columns.shown') }}</span><span class="bo-only-narrow">{{ t('tables.shownOn') }}</span></span>
      <span></span>
    </div>
    <BoEmpty v-if="tables.length === 0">{{ t('tables.empty') }}</BoEmpty>
    <div
      v-for="(table, index) in tables"
      :key="table.id"
      class="bo-table__row is-clickable"
      :class="{ 'is-selected': table.id === selectedId, 'is-faded': !table.isActive }"
      @click="emit('select', table.id)"
    >
      <BoReorder
        class="bo-table__controls"
        :up-disabled="busy || index === 0"
        :down-disabled="busy || index === tables.length - 1"
        :up-label="t('tables.moveUp')"
        :down-label="t('tables.moveDown')"
        @up="emit('move', table.id, -1)"
        @down="emit('move', table.id, 1)"
      />
      <span class="bo-stack" style="gap: 2px">
        <span class="bo-table__name">{{ table.name }}</span>
        <span v-if="!table.isActive" class="bo-table__sub">{{ t('tables.hiddenCaption') }}</span>
      </span>
      <BoSwitch class="bo-table__controls" :disabled="busy" :model-value="table.isActive" :label="table.isActive ? t('tables.shownOn') : t('tables.shownOff')" @update:model-value="emit('toggle', table.id, $event)" />
      <span class="bo-table__right bo-table__controls">
        <button type="button" class="bo-btn bo-btn--outline bo-btn--icon" :aria-label="t('common.edit')" @click.stop="emit('select', table.id)"><BoIcon name="pencil" /></button>
      </span>
    </div>
  </section>
</template>
