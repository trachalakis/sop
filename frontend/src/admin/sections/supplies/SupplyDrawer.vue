<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoField, BoToggleRow, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import SupplierPicker from './SupplierPicker.vue'
import { BASE_UNITS, defaultBase, supplyDraft, supplyInput, baseUnitLabel, unitLabel, groupName, supplierName } from './supplies.js'

const props = defineProps({
  open: { type: Boolean, default: false },
  supply: { type: Object, default: null },
  groupId: { type: Number, default: null },
  groups: { type: Array, required: true },
  suppliers: { type: Array, required: true },
  units: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  onSave: { type: Function, required: true },
  onDelete: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const VAT_RATES = ['0', '6', '13', '24']
const FIELD_KEYS = ['name', 'groupId', 'unit', 'price', 'vatRate', 'baseUnit', 'baseQuantity', 'supplierId', 'backupSupplierIds']

const draft = ref(makeDraft())
const fieldErrors = ref({})
const errorText = ref('')
const saving = ref(false)
const confirming = ref(false)
const deleteError = ref('')

function makeDraft() {
  return supplyDraft(props.supply, { groupId: props.supply ? props.supply.groupId : (props.groupId ?? (props.groups[0] ? props.groups[0].id : null)) })
}

watch(() => props.open, (open) => {
  if (!open) return
  draft.value = makeDraft()
  fieldErrors.value = {}
  errorText.value = ''
  confirming.value = false
  deleteError.value = ''
})

const isNew = computed(() => draft.value.id === null)
const savedName = computed(() => (props.supply ? props.supply.name : ''))
const title = computed(() => draft.value.name.trim() || savedName.value || t('supplies.supply.newTitle'))
const kicker = computed(() => {
  const cat = groupName(props.groups, draft.value.groupId)
  if (isNew.value) return t('supplies.supply.newKicker', { cat })
  const supplier = supplierName(props.suppliers, draft.value.supplierId) || t('supplies.supply.noSupplier').toLocaleLowerCase('el')
  return t('supplies.supply.kicker', { cat, supplier })
})
const hasName = computed(() => draft.value.name.trim() !== '')
const hint = computed(() => (hasName.value ? '' : t('supplies.supply.hintName')))
const canSave = computed(() => hasName.value && !props.busy && !saving.value)
const unitOptions = computed(() => props.units.map((u) => u.id))
const vatOptions = computed(() => (draft.value.vatRate !== '' && !VAT_RATES.includes(draft.value.vatRate) ? [...VAT_RATES, draft.value.vatRate] : VAT_RATES))
const priceLabel = computed(() => t('supplies.supply.price', { unit: (unitLabel(props.units, draft.value.unit) || draft.value.unit).toLocaleLowerCase('el') }))
const baseError = computed(() => fieldErrors.value.baseQuantity || fieldErrors.value.baseUnit || '')
const baseHint = computed(() => t('supplies.supply.baseHint', {
  base: (baseUnitLabel(draft.value.baseUnit) || t('supplies.supply.baseQuantity')).toLocaleLowerCase('el'),
  unit: (unitLabel(props.units, draft.value.unit) || draft.value.unit).toLocaleLowerCase('el'),
}))
const supplierError = computed(() => fieldErrors.value.supplierId || fieldErrors.value.backupSupplierIds || '')

const previousPrice = computed(() => {
  const prev = props.supply && props.supply.previousPrice
  if (!prev) return ''
  const [y, m, d] = String(prev.validFrom).slice(0, 10).split('-')
  return t('supplies.supply.previousPrice', { price: Number(prev.price).toFixed(2).replace('.', ','), date: `${d}/${m}/${y}` })
})

/** A price per crate says nothing about grams: a new purchase unit takes that unit's default pack size (blank for crate, carton, bottle, pack); the saved unit gets its saved pack size back. */
function setUnit(unit) {
  draft.value.unit = unit
  const pack = props.supply && props.supply.unit === unit ? supplyDraft(props.supply) : defaultBase(unit)
  draft.value.baseUnit = pack.baseUnit
  draft.value.baseQuantity = pack.baseQuantity
}

async function save() {
  fieldErrors.value = {}
  errorText.value = ''
  saving.value = true
  try {
    await props.onSave(supplyInput(draft.value), draft.value.id)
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
    await props.onDelete(props.supply.id)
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
      <BoField :label="t('supplies.supply.name')" :error="fieldErrors.name || ''" for="supply-name">
        <input id="supply-name" v-model="draft.name" class="bo-input" data-test="name" />
      </BoField>

      <BoField :label="t('supplies.supply.category')" :error="fieldErrors.groupId || ''" for="supply-group">
        <select id="supply-group" v-model.number="draft.groupId" class="bo-input" data-test="group">
          <option v-for="g in groups" :key="g.id" :value="g.id">{{ g.name }}</option>
        </select>
      </BoField>

      <BoField :label="t('supplies.supply.unit')" :error="fieldErrors.unit || ''" for="supply-unit">
        <select id="supply-unit" :value="draft.unit" class="bo-input" data-test="unit" @change="setUnit($event.target.value)">
          <option v-for="id in unitOptions" :key="id" :value="id">{{ unitLabel(units, id) }}</option>
        </select>
      </BoField>

      <BoField :label="t('supplies.supply.preferred')" :hint="supplierError ? '' : t('supplies.supply.preferredHint')">
        <SupplierPicker v-model:preferred-id="draft.supplierId" v-model:backup-ids="draft.backupSupplierIds" :suppliers="suppliers" />
        <span v-if="supplierError" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="supplier-error">{{ supplierError }}</span>
        <span class="bo-field__hint">{{ t('supplies.supply.alsoHint') }}</span>
      </BoField>

      <BoField :label="priceLabel" :hint="t('supplies.supply.priceHint')" :error="fieldErrors.price || ''" for="supply-price">
        <input id="supply-price" v-model="draft.price" class="bo-input" style="width: 140px" inputmode="decimal" placeholder="0,00" data-test="price" />
        <span v-if="previousPrice" class="bo-field__hint" data-test="previous-price">{{ previousPrice }}</span>
      </BoField>

      <BoField :label="t('supplies.supply.baseQuantity')" :error="baseError" for="supply-base-quantity">
        <div class="bo-row" style="gap: 8px">
          <input id="supply-base-quantity" v-model="draft.baseQuantity" class="bo-input" style="width: 140px" inputmode="decimal" placeholder="0" data-test="base-quantity" />
          <select v-model="draft.baseUnit" class="bo-input" style="width: 160px" :aria-label="t('supplies.supply.baseUnit')" data-test="base-unit">
            <option value="">{{ t('supplies.list.none') }}</option>
            <option v-for="id in BASE_UNITS" :key="id" :value="id">{{ baseUnitLabel(id) }}</option>
          </select>
        </div>
        <span v-if="!baseError" class="bo-field__hint" data-test="base-hint">{{ baseHint }}</span>
      </BoField>

      <BoField :label="t('supplies.supply.vat')" :error="fieldErrors.vatRate || ''" for="supply-vat">
        <select id="supply-vat" v-model="draft.vatRate" class="bo-input" style="width: 140px" data-test="vat">
          <option value="">{{ t('supplies.supply.vatNone') }}</option>
          <option v-for="rate in vatOptions" :key="rate" :value="rate">{{ rate }}</option>
        </select>
      </BoField>

      <BoToggleRow v-model="draft.isActive" :title="t('supplies.supply.active')" :description="t('supplies.supply.activeHint')" data-test="active" />

      <BoField :label="t('supplies.supply.note')" :hint="t('supplies.supply.noteHint')" for="supply-note">
        <input id="supply-note" v-model="draft.note" class="bo-input" data-test="note" />
      </BoField>

      <template v-if="!isNew">
        <div class="bo-row">
          <button v-if="!confirming && !deleteError" type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="busy" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('supplies.supply.delete') }}</button>
        </div>
        <BoConfirmInline v-if="confirming" :title="t('supplies.supply.confirmDelete', { name: savedName })" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="remove" @keep="confirming = false" />
        <div v-if="deleteError" class="bo-confirm" role="alert" data-test="delete-error">
          <span class="bo-confirm__title">{{ deleteError }}</span>
          <div class="bo-confirm__actions"><button type="button" class="bo-btn bo-btn--outline" @click="deleteError = ''">{{ t('common.ok') }}</button></div>
        </div>
      </template>

      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>

    <template #footer>
      <span class="bo-drawer__footer-hint" data-test="hint">{{ hint }}</span>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ isNew ? t('supplies.supply.discard') : t('supplies.supply.close') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ isNew ? t('supplies.supply.create') : t('supplies.supply.save') }}</button>
    </template>
  </BoDrawer>
</template>
