<script setup>
import { ref } from 'vue'
import { BoReorder, BoChip, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { nameOf } from './menus.js'

defineProps({
  sections: { type: Array, required: true },
  counts: { type: Object, required: true },
  total: { type: Number, required: true },
  selectedId: { type: Number, default: null },
  busy: { type: Boolean, default: false },
  defaultLanguageId: { type: Number, default: null },   // null only when the languages table is empty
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
  <section class="bo-card bo-cats" :aria-label="t('menus.cats.title', { n: sections.length })">
    <div class="bo-cats--list">
      <div class="bo-cats__head">{{ t('menus.cats.title', { n: sections.length }) }}</div>
      <button type="button" class="bo-cats__row" :class="{ 'is-selected': selectedId === null }" data-test="cat-all" @click="emit('select', null)">
        <span class="bo-cats__name">{{ t('menus.cats.all') }}</span>
        <span class="bo-cats__count">{{ total }}</span>
      </button>
      <div
        v-for="(s, index) in sections"
        :key="s.id"
        class="bo-cats__row"
        :class="{ 'is-selected': s.id === selectedId, 'is-empty': !(counts[s.id] > 0) }"
        :data-test="`cat-${s.id}`"
        @click="emit('select', s.id)"
      >
        <button type="button" class="bo-cats__row-main" :aria-pressed="s.id === selectedId ? 'true' : 'false'">
          <span class="bo-cats__name">{{ nameOf(s, defaultLanguageId) }}</span>
          <span class="bo-cats__count">{{ counts[s.id] || 0 }}</span>
        </button>
        <span v-if="s.id === selectedId" class="bo-cats__tools">
          <BoReorder :up-disabled="busy || index === 0" :down-disabled="busy || index === sections.length - 1" :up-label="t('menus.cats.moveUp')" :down-label="t('menus.cats.moveDown')" @up="emit('move', s.id, -1)" @down="emit('move', s.id, 1)" />
          <button type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="cat-settings" :aria-label="t('menus.cats.settings')" :disabled="busy" @click.stop="emit('settings', s.id)"><BoIcon name="pencil" :size="16" /></button>
        </span>
      </div>
    </div>

    <div class="bo-cats--chips">
      <BoChip filter :tone="selectedId === null ? 'on' : 'default'" @click="emit('select', null)">{{ t('menus.cats.all') }} · {{ total }}</BoChip>
      <BoChip v-for="s in sections" :key="s.id" filter :tone="s.id === selectedId ? 'on' : 'default'" @click="emit('select', s.id)">{{ nameOf(s, defaultLanguageId) }} · {{ counts[s.id] || 0 }}</BoChip>
      <button v-if="selectedId !== null" type="button" class="bo-btn bo-btn--ghost bo-btn--icon" data-test="cat-settings-narrow" :aria-label="t('menus.cats.settings')" :disabled="busy" @click="emit('settings', selectedId)"><BoIcon name="pencil" :size="16" /></button>
    </div>

    <form class="bo-cats__add" @submit.prevent="add">
      <input v-model="newName" class="bo-input" data-test="new-cat" :placeholder="t('menus.cats.newPlaceholder')" maxlength="128" />
      <button type="submit" class="bo-btn bo-btn--outline bo-btn--icon" data-test="add-cat" :disabled="busy || newName.trim() === ''" :aria-label="t('menus.cats.add')"><BoIcon name="plus" /></button>
    </form>
  </section>
</template>
