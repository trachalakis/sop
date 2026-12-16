<script setup>
import { ref } from 'vue'
import { BoReorder, BoChip, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

// The Menus page's category pane, for supply groups: the selected row carries its own tools (move up / down and a pencil
// that opens the category's drawer, where it is renamed or deleted).
defineProps({
  groups: { type: Array, required: true },
  counts: { type: Object, required: true },
  total: { type: Number, required: true },
  selectedId: { type: Number, default: null },
  busy: { type: Boolean, default: false },
})
const emit = defineEmits(['select', 'move', 'settings', 'add'])

const newName = ref('')

function add() {
  const name = newName.value.trim()
  if (name === '') return
  emit('add', name)
  newName.value = ''
}
</script>

<template>
  <section class="bo-card bo-cats" :aria-label="t('supplies.cats.title', { n: groups.length })">
    <div class="bo-cats--list">
      <div class="bo-cats__head">{{ t('supplies.cats.title', { n: groups.length }) }}</div>
      <button type="button" class="bo-cats__row" :class="{ 'is-selected': selectedId === null }" data-test="cat-all" @click="emit('select', null)">
        <span class="bo-cats__name">{{ t('supplies.cats.all') }}</span>
        <span class="bo-cats__count">{{ total }}</span>
      </button>
      <div
        v-for="(g, index) in groups"
        :key="g.id"
        class="bo-cats__row"
        :class="{ 'is-selected': g.id === selectedId, 'is-empty': !(counts[g.id] > 0) }"
        :data-test="`cat-${g.id}`"
        @click="emit('select', g.id)"
      >
        <button type="button" class="bo-cats__row-main" :aria-pressed="g.id === selectedId ? 'true' : 'false'">
          <span class="bo-cats__name">{{ g.name }}</span>
          <span class="bo-cats__count">{{ counts[g.id] || 0 }}</span>
        </button>
        <span v-if="g.id === selectedId" class="bo-cats__tools">
          <BoReorder :up-disabled="busy || index === 0" :down-disabled="busy || index === groups.length - 1" :up-label="t('supplies.cats.moveUp')" :down-label="t('supplies.cats.moveDown')" @up="emit('move', g.id, -1)" @down="emit('move', g.id, 1)" />
          <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="cat-settings" :aria-label="t('supplies.cats.settings')" :disabled="busy" @click.stop="emit('settings', g.id)"><BoIcon name="pencil" :size="16" /></button>
        </span>
      </div>
    </div>

    <div class="bo-cats--chips">
      <BoChip filter :tone="selectedId === null ? 'on' : 'default'" @click="emit('select', null)">{{ t('supplies.cats.all') }} · {{ total }}</BoChip>
      <BoChip v-for="g in groups" :key="g.id" filter :tone="g.id === selectedId ? 'on' : 'default'" @click="emit('select', g.id)">{{ g.name }} · {{ counts[g.id] || 0 }}</BoChip>
      <button v-if="selectedId !== null" type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="cat-settings-narrow" :aria-label="t('supplies.cats.settings')" :disabled="busy" @click="emit('settings', selectedId)"><BoIcon name="pencil" :size="16" /></button>
    </div>

    <form class="bo-cats__add" @submit.prevent="add">
      <input v-model="newName" class="bo-input" data-test="new-cat" :placeholder="t('supplies.cats.newPlaceholder')" maxlength="128" />
      <button type="submit" class="bo-btn bo-btn--outline bo-btn--icon" data-test="add-cat" :disabled="busy || newName.trim() === ''" :aria-label="t('supplies.cats.add')"><BoIcon name="plus" /></button>
    </form>
  </section>
</template>
