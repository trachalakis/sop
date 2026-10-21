<script setup>
import { ref, nextTick, computed } from 'vue'
import { BoField, BoToggleRow, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'

const props = defineProps({
  table: { type: Object, required: true },
  busy: { type: Boolean, default: false },
  onRename: { type: Function, required: true }, // (id, name) => Promise<table>
  onRemove: { type: Function, required: true }, // (id) => Promise<void>
})
const emit = defineEmits(['toggle', 'close'])

const name = ref(props.table.name)
const nameError = ref('')
const confirming = ref(false)
const blocked = ref('')
const nameInput = ref(null)

const dirty = computed(() => name.value.trim() !== '' && name.value.trim() !== props.table.name)

async function save() {
  nameError.value = ''
  try {
    await props.onRename(props.table.id, name.value.trim())
  } catch (e) {
    nameError.value = (e && e.fields && e.fields.name) || (e && e.message) || t('common.error.generic')
  }
}

async function confirmDelete() {
  blocked.value = ''
  try {
    await props.onRemove(props.table.id)
  } catch (e) {
    confirming.value = false
    blocked.value = (e && e.message) || t('common.error.generic')
  }
}

async function focusName() {
  await nextTick()
  if (nameInput.value) {
    nameInput.value.focus()
    nameInput.value.select()
  }
}

defineExpose({ focusName })
</script>

<template>
  <section class="bo-card bo-card--pad" :aria-label="t('tables.selectedTitle')">
    <div class="bo-card__title">
      <h2>{{ t('tables.selectedTitle') }}</h2>
      <button type="button" class="bo-btn bo-btn--icon bo-btn--round bo-btn--sm" :aria-label="t('tables.deselect')" @click="emit('close')"><BoIcon name="close" :size="16" /></button>
    </div>

    <BoField :label="t('tables.name')" :error="nameError" for="table-name">
      <input id="table-name" ref="nameInput" v-model="name" data-test="name" class="bo-input bo-input--strong" maxlength="64" @keydown.enter.prevent="dirty && save()">
    </BoField>

    <BoToggleRow :model-value="table.isActive" :title="t('tables.shown')" :description="t('tables.hiddenHint')" @update:model-value="emit('toggle', table.id, $event)" />

    <BoConfirmInline
      v-if="confirming"
      :title="t('tables.confirmDelete.title', { name: table.name })"
      :hint="t('tables.confirmDelete.hint')"
      :confirm-label="t('common.delete')"
      :keep-label="t('common.keep')"
      :busy="busy"
      @confirm="confirmDelete"
      @keep="confirming = false"
    />
    <div v-else-if="blocked" class="bo-confirm" data-test="delete-blocked">
      <span class="bo-confirm__title">{{ blocked }}</span>
      <div class="bo-confirm__actions"><button type="button" class="bo-btn bo-btn--outline" @click="blocked = ''">{{ t('common.ok') }}</button></div>
    </div>

    <div class="bo-row" style="justify-content: space-between">
      <button type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="busy || confirming" @click="confirming = true">{{ t('common.delete') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!dirty || busy" @click="save">{{ t('common.save') }}</button>
    </div>
  </section>
</template>
