<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoField, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'

// A supply category's settings, opened by the pencil on its row (the Menus page's category drawer, cut down to what a
// supply group has: a name, and a delete that only an empty category gets).
const props = defineProps({
  open: { type: Boolean, default: false },
  group: { type: Object, required: true },
  // How many supplies sit in the category: it cannot be deleted while there are any.
  count: { type: Number, default: 0 },
  busy: { type: Boolean, default: false },
  onRename: { type: Function, required: true },
  onDelete: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const name = ref(props.group.name)
const nameError = ref('')
const errorText = ref('')
const saving = ref(false)
const confirming = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  name.value = props.group.name
  nameError.value = ''
  errorText.value = ''
  confirming.value = false
})

const title = computed(() => name.value.trim() || props.group.name)
const canSave = computed(() => name.value.trim() !== '' && !props.busy && !saving.value)
const canDelete = computed(() => props.count === 0 && !props.busy)

async function save() {
  const next = name.value.trim()
  if (next === '' || saving.value) return
  if (next === props.group.name) { emit('close'); return }
  nameError.value = ''
  errorText.value = ''
  saving.value = true
  try {
    await props.onRename(props.group.id, next)
    emit('close')
  } catch (e) {
    const field = e && e.fields && e.fields.name
    if (field) nameError.value = field
    else errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    saving.value = false
  }
}

async function remove() {
  try {
    await props.onDelete(props.group.id)
    emit('close')
  } catch (e) {
    errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    confirming.value = false
  }
}
</script>

<template>
  <BoDrawer :open="open" :title="title" :kicker="t('supplies.cat.kicker')" :width="520" @close="emit('close')">
    <form class="bo-stack" @submit.prevent="save">
      <BoField :label="t('supplies.cat.name')" :error="nameError" for="supply-cat-name">
        <input id="supply-cat-name" v-model="name" class="bo-input bo-input--strong" data-test="cat-name" maxlength="128" :aria-invalid="nameError ? 'true' : 'false'" @input="nameError = ''" />
      </BoField>

      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </form>

    <!-- Delete sits at the bottom, beside Cancel and Save (the Staff drawer's footer); its confirmation takes the footer over. -->
    <template #footer>
      <BoConfirmInline v-if="confirming" data-test="cat-confirm" :title="t('supplies.cats.confirmDelete', { name: group.name })" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="remove" @keep="confirming = false" />
      <template v-else>
        <button type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="!canDelete" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('common.delete') }}</button>
        <span v-if="count > 0" class="bo-drawer__footer-hint" data-test="delete-blocked">{{ t('supplies.cats.deleteBlocked') }}</span>
        <span v-else class="bo-drawer__footer-hint" data-test="footer-count">{{ plural('supplies.summary.supplies', count) }}</span>
        <button type="button" class="bo-btn bo-btn--outline" data-test="close" @click="emit('close')">{{ t('common.cancel') }}</button>
        <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ t('common.save') }}</button>
      </template>
    </template>
  </BoDrawer>
</template>
