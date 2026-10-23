<script setup>
import { ref, computed, watch } from 'vue'
import { BoModal, BoField, BoRadioCard, BoToggleRow } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { typeLabel } from './menus.js'

const TYPES = ['a_la_carte', 'take_out', 'delivery', 'stuff']

const props = defineProps({
  open: { type: Boolean, default: false },
  mode: { type: String, required: true },
  menu: { type: Object, default: null },
  menus: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  onSubmit: { type: Function, required: true },
})
const emit = defineEmits(['close'])

function makeDraft() {
  const m = props.mode === 'edit' && props.menu ? props.menu : null
  return { name: m ? m.name : '', note: m && m.note ? m.note : '', menuType: m ? m.menuType : 'a_la_carte', isActive: m ? !!m.isActive : true, startWith: 'empty' }
}

const draft = ref(makeDraft())
const fieldErrors = ref({})
const errorText = ref('')
const working = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  draft.value = makeDraft()
  fieldErrors.value = {}
  errorText.value = ''
})

const isEdit = computed(() => props.mode === 'edit')
const typeOptions = TYPES.map((id) => ({ id, title: typeLabel(id), description: t(`menus.menu.typeDesc.${id}`) }))
const startOptions = computed(() => [
  { id: 'empty', title: t('menus.menu.empty'), description: t('menus.menu.emptyDesc') },
  ...props.menus.map((m) => ({ id: m.id, title: t('menus.menu.copyOf', { menu: m.name }), description: t('menus.menu.copyOfDesc', { sections: m.sectionCount, items: m.itemCount }) })),
])
const canSubmit = computed(() => draft.value.name.trim() !== '' && !props.busy && !working.value)

function input() {
  const base = { name: draft.value.name.trim(), note: draft.value.note.trim() === '' ? null : draft.value.note.trim(), menuType: draft.value.menuType }
  if (isEdit.value) return { ...base, isActive: draft.value.isActive }
  return draft.value.startWith === 'empty' ? base : { ...base, copyFromMenuId: draft.value.startWith }
}

async function submit() {
  fieldErrors.value = {}
  errorText.value = ''
  working.value = true
  try {
    await props.onSubmit(input())
    emit('close')
  } catch (e) {
    if (e && e.fields && Object.keys(e.fields).length > 0) fieldErrors.value = e.fields
    else errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    working.value = false
  }
}
</script>

<template>
  <BoModal :open="open" :title="t(isEdit ? 'menus.menu.editTitle' : 'menus.menu.newTitle')" @close="emit('close')">
    <div class="bo-stack">
      <BoField :label="t('menus.menu.name')" :error="fieldErrors.name || ''" for="menu-name">
        <input id="menu-name" v-model="draft.name" class="bo-input bo-input--strong" maxlength="64" data-test="menu-name" />
      </BoField>
      <BoField :label="t('menus.menu.note')" :error="fieldErrors.note || ''" for="menu-note">
        <input id="menu-note" v-model="draft.note" class="bo-input" maxlength="255" :placeholder="t('menus.menu.notePlaceholder')" data-test="menu-note" />
      </BoField>
      <BoField :label="t('menus.menu.type')" :error="fieldErrors.menuType || ''">
        <BoRadioCard v-model="draft.menuType" :options="typeOptions" name="menu-type" />
      </BoField>
      <BoField v-if="!isEdit" :label="t('menus.menu.startWith')" :error="fieldErrors.copyFromMenuId || ''">
        <BoRadioCard v-model="draft.startWith" :options="startOptions" name="start-with" />
      </BoField>
      <BoToggleRow v-if="isEdit" v-model="draft.isActive" :title="t('menus.menu.active')" :description="t('menus.menu.activeHint')" data-test="menu-active" />
      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="menu-submit" :disabled="!canSubmit" @click="submit">{{ t(isEdit ? 'menus.menu.save' : 'menus.menu.create') }}</button>
    </template>
  </BoModal>
</template>
