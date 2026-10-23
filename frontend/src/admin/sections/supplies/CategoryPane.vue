<script setup>
import { computed, ref, watch } from 'vue'
import { BoReorder, BoChip, BoIcon, BoConfirmInline } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

const props = defineProps({
  groups: { type: Array, required: true },
  counts: { type: Object, required: true },
  total: { type: Number, required: true },
  selectedId: { type: Number, default: null },
  busy: { type: Boolean, default: false },
  onRename: { type: Function, required: true },
})
const emit = defineEmits(['select', 'move', 'add', 'delete'])

const newName = ref('')
const renaming = ref(false)
const renameText = ref('')
const renameError = ref('')
const renameWorking = ref(false)
const confirming = ref(false)

const selectedIndex = computed(() => props.groups.findIndex((g) => g.id === props.selectedId))
const selectedGroup = computed(() => props.groups[selectedIndex.value] || null)
const countOf = (id) => props.counts[id] || 0

watch(() => props.selectedId, () => {
  renaming.value = false
  confirming.value = false
  renameError.value = ''
})

function add() {
  const name = newName.value.trim()
  if (name === '') return
  emit('add', name)
  newName.value = ''
}

function startRename() {
  const group = selectedGroup.value
  if (!group) return
  confirming.value = false
  renameText.value = group.name
  renameError.value = ''
  renaming.value = true
}

function cancelRename() {
  renaming.value = false
  renameError.value = ''
}

async function submitRename() {
  const name = renameText.value.trim()
  if (name === '' || renameWorking.value) return
  renameError.value = ''
  renameWorking.value = true
  try {
    await props.onRename(props.selectedId, name)
    renaming.value = false
  } catch (e) {
    renameError.value = (e && e.fields && e.fields.name) || (e && e.message) || t('common.error.generic')
  } finally {
    renameWorking.value = false
  }
}

function startDelete() {
  renaming.value = false
  confirming.value = true
}

function confirmDelete() {
  confirming.value = false
  emit('delete', props.selectedId)
}
</script>

<template>
  <section class="bo-card bo-cats" :aria-label="t('supplies.cats.title')">
    <div class="bo-cats--list">
      <div class="bo-cats__head">{{ t('supplies.cats.title') }}</div>
      <button type="button" class="bo-cats__row" :class="{ 'is-selected': selectedId === null }" data-test="cat-all" @click="emit('select', null)">
        <span class="bo-cats__name">{{ t('supplies.cats.all') }}</span>
        <span class="bo-cats__count">{{ total }}</span>
      </button>
      <div
        v-for="g in groups"
        :key="g.id"
        class="bo-cats__row"
        :class="{ 'is-selected': g.id === selectedId, 'is-empty': countOf(g.id) === 0 }"
        :data-test="`cat-${g.id}`"
        @click="emit('select', g.id)"
      >
        <button type="button" class="bo-cats__row-main" :aria-pressed="g.id === selectedId ? 'true' : 'false'">
          <span class="bo-cats__name">{{ g.name }}</span>
          <span class="bo-cats__count">{{ countOf(g.id) }}</span>
        </button>
      </div>
    </div>

    <div class="bo-cats--chips">
      <BoChip filter :tone="selectedId === null ? 'on' : 'default'" @click="emit('select', null)">{{ t('supplies.cats.all') }} · {{ total }}</BoChip>
      <BoChip v-for="g in groups" :key="g.id" filter :tone="g.id === selectedId ? 'on' : 'default'" @click="emit('select', g.id)">{{ g.name }} · {{ countOf(g.id) }}</BoChip>
    </div>

    <template v-if="selectedGroup">
      <form v-if="renaming" class="bo-cats__rename" @submit.prevent="submitRename">
        <input v-model="renameText" class="bo-input" data-test="rename-input" maxlength="128" :aria-label="t('supplies.cats.rename')" :aria-invalid="renameError ? 'true' : 'false'" @keydown.esc.prevent="cancelRename" />
        <button type="submit" class="bo-btn bo-btn--primary bo-btn--sm" data-test="rename-save" :disabled="renameWorking || renameText.trim() === ''">{{ t('common.save') }}</button>
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="rename-cancel" @click="cancelRename">{{ t('common.cancel') }}</button>
      </form>
      <span v-if="renaming && renameError" class="bo-field__hint" style="color: var(--bo-red-text); padding: 0 12px 6px" data-test="rename-error">{{ renameError }}</span>
      <BoConfirmInline v-if="confirming" data-test="cat-confirm" :title="t('supplies.cats.confirmDelete', { name: selectedGroup.name })" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="confirmDelete" @keep="confirming = false" />
      <div v-if="!renaming && !confirming" class="bo-cats__rename" data-test="cat-tools">
        <BoReorder :up-disabled="busy || selectedIndex === 0" :down-disabled="busy || selectedIndex === groups.length - 1" :up-label="t('supplies.cats.moveUp')" :down-label="t('supplies.cats.moveDown')" @up="emit('move', selectedGroup.id, -1)" @down="emit('move', selectedGroup.id, 1)" />
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="cat-rename" @click="startRename">{{ t('supplies.cats.rename') }}</button>
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="cat-delete" :disabled="countOf(selectedGroup.id) > 0" :title="countOf(selectedGroup.id) > 0 ? t('supplies.cats.deleteBlocked') : undefined" @click="startDelete">{{ t('supplies.cats.delete') }}</button>
      </div>
    </template>

    <form class="bo-cats__add" @submit.prevent="add">
      <input v-model="newName" class="bo-input" data-test="new-cat" :placeholder="t('supplies.cats.newPlaceholder')" maxlength="128" />
      <button type="submit" class="bo-btn bo-btn--outline bo-btn--icon" data-test="add-cat" :disabled="busy || newName.trim() === ''" :aria-label="t('supplies.cats.add')"><BoIcon name="plus" /></button>
    </form>
  </section>
</template>
