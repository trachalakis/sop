<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoField, BoToggleRow, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import DayChips from './DayChips.vue'
import { supplierDraft, supplierInput } from './supplies.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  supplier: { type: Object, default: null },
  // Accepted for the page's call site; the counts shown come from the supplier row, which useSupplies keeps in step with the supplies.
  supplies: { type: Array, default: () => [] },
  busy: { type: Boolean, default: false },
  onSave: { type: Function, required: true },
  onDelete: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const FIELD_KEYS = ['name', 'contactPerson', 'telephone', 'email', 'deliveryDays', 'note']

const draft = ref(supplierDraft(props.supplier))
const fieldErrors = ref({})
const errorText = ref('')
const saving = ref(false)
const confirming = ref(false)
const deleteError = ref('')

watch(() => props.open, (open) => {
  if (!open) return
  draft.value = supplierDraft(props.supplier)
  fieldErrors.value = {}
  errorText.value = ''
  confirming.value = false
  deleteError.value = ''
})

const isNew = computed(() => draft.value.id === null)
const savedName = computed(() => (props.supplier ? props.supplier.name : ''))
const title = computed(() => draft.value.name.trim() || savedName.value || t('supplies.supplier.newTitle'))
const preferredCount = computed(() => (props.supplier ? props.supplier.preferredCount : 0))
const invoiceCount = computed(() => (props.supplier ? props.supplier.invoiceCount : 0))
const kicker = computed(() => (isNew.value ? '' : t('supplies.supplier.kicker', { preferred: plural('supplies.supplier.suppliesCount', preferredCount.value), backup: plural('supplies.supplier.suppliesCount', props.supplier.backupCount) })))
const info = computed(() => {
  if (isNew.value) return t('supplies.supplier.infoNew')
  const base = preferredCount.value > 0 ? plural('supplies.supplier.infoPreferred', preferredCount.value) : t('supplies.supplier.infoNone')
  return invoiceCount.value > 0 ? `${base} ${plural('supplies.supplier.infoInvoices', invoiceCount.value)}` : base
})
const confirmHint = computed(() => (preferredCount.value > 0 ? plural('supplies.supplier.confirmDeleteHint', preferredCount.value) : ''))
const hasName = computed(() => draft.value.name.trim() !== '')
const hint = computed(() => (hasName.value ? '' : t('supplies.supplier.hintName')))
const canSave = computed(() => hasName.value && !props.busy && !saving.value)

async function save() {
  fieldErrors.value = {}
  errorText.value = ''
  saving.value = true
  try {
    await props.onSave(supplierInput(draft.value), draft.value.id)
    emit('close')
  } catch (e) {
    const fields = (e && e.fields) || {}
    if (Object.keys(fields).length > 0) {
      fieldErrors.value = fields
      errorText.value = Object.keys(fields).filter((k) => !FIELD_KEYS.includes(k)).map((k) => fields[k]).join(' ')
    } else {
      errorText.value = (e && e.message) || t('common.error.generic')
    }
  } finally {
    saving.value = false
  }
}

async function remove() {
  try {
    await props.onDelete(props.supplier.id)
    emit('close')
  } catch (e) {
    deleteError.value = (e && e.message) || t('common.error.generic')
  } finally {
    confirming.value = false
  }
}
</script>

<template>
  <BoDrawer :open="open" :title="title" :kicker="kicker" :width="420" @close="emit('close')">
    <div class="bo-stack">
      <BoField :label="t('supplies.supplier.company')" :error="fieldErrors.name || ''" for="supplier-company">
        <input id="supplier-company" v-model="draft.name" class="bo-input" data-test="company" />
      </BoField>

      <BoField :label="t('supplies.supplier.contact')" :error="fieldErrors.contactPerson || ''" for="supplier-contact">
        <input id="supplier-contact" v-model="draft.contactPerson" class="bo-input" data-test="contact" />
      </BoField>

      <BoField :label="t('supplies.supplier.telephone')" :error="fieldErrors.telephone || ''" for="supplier-telephone">
        <input id="supplier-telephone" v-model="draft.telephone" class="bo-input" type="tel" data-test="telephone" />
      </BoField>

      <BoField :label="t('supplies.supplier.email')" :hint="t('supplies.supplier.emailHint')" :error="fieldErrors.email || ''" for="supplier-email">
        <input id="supplier-email" v-model="draft.email" class="bo-input" type="email" data-test="email" />
      </BoField>

      <BoField :label="t('supplies.supplier.days')" :hint="t('supplies.supplier.daysNone')" :error="fieldErrors.deliveryDays || ''">
        <DayChips v-model="draft.deliveryDays" />
      </BoField>

      <BoField :label="t('supplies.supplier.note')" :hint="t('supplies.supplier.noteHint')" :error="fieldErrors.note || ''" for="supplier-note">
        <input id="supplier-note" v-model="draft.note" class="bo-input" data-test="note" />
      </BoField>

      <BoToggleRow v-model="draft.isActive" :title="t('supplies.supplier.active')" :description="t('supplies.supplier.activeHint')" data-test="active" />

      <p class="bo-field__hint" data-test="info">{{ info }}</p>

      <template v-if="!isNew">
        <div class="bo-row">
          <button v-if="!confirming && !deleteError" type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="busy || invoiceCount > 0" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('supplies.supplier.delete') }}</button>
        </div>
        <BoConfirmInline v-if="confirming" :title="t('supplies.supplier.confirmDelete', { name: savedName })" :hint="confirmHint" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="remove" @keep="confirming = false" />
        <div v-if="deleteError" class="bo-confirm" role="alert" data-test="delete-error">
          <span class="bo-confirm__title">{{ deleteError }}</span>
          <div class="bo-confirm__actions"><button type="button" class="bo-btn bo-btn--outline" @click="deleteError = ''">{{ t('common.ok') }}</button></div>
        </div>
      </template>

      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>

    <template #footer>
      <span class="bo-drawer__footer-hint" data-test="hint">{{ hint }}</span>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ isNew ? t('supplies.supplier.discard') : t('supplies.supplier.close') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ isNew ? t('supplies.supplier.create') : t('supplies.supplier.save') }}</button>
    </template>
  </BoDrawer>
</template>
