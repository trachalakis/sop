<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoField, BoSegmented, BoToggleRow, BoConfirmInline, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { itemDraft, itemDraftProblem, itemInput, nameOf, printerNames, sectionDefaultIds, vatRateLabel } from './menus.js'
import TranslationsFields from './TranslationsFields.vue'
import PrinterChips from './PrinterChips.vue'
import OptionGroupsEditor from './OptionGroupsEditor.vue'

const props = defineProps({
  open: { type: Boolean, default: false },
  item: { type: Object, default: null },
  sectionId: { type: Number, default: null },
  menuName: { type: String, required: true },
  sections: { type: Array, required: true },
  languages: { type: Array, required: true },
  defaultLanguageId: { type: Number, default: null },   // null only when the languages table is empty
  printers: { type: Array, required: true },
  // The VAT rates the owner listed on the Settings page: [{id, name, rate}]. An item names one of them, or none.
  vatRates: { type: Array, default: () => [] },
  busy: { type: Boolean, default: false },
  onSave: { type: Function, required: true },
  onDelete: { type: Function, required: true },
})
const emit = defineEmits(['close', 'copy'])

const UNITS = ['item', 'kg', 'carton', 'liters']
const unitOptions = UNITS.map((id) => ({ id, label: t(`menus.item.units.${id}`) }))

const draft = ref(makeDraft())
const fieldErrors = ref({})
const errorText = ref('')
const saving = ref(false)
const confirming = ref(false)
const deleteError = ref('')

function makeDraft() {
  const sectionId = props.item ? props.item.sectionId : (props.sectionId ?? (props.sections[0] ? props.sections[0].id : null))
  return itemDraft(props.item, { sectionId, languages: props.languages })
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
const section = computed(() => props.sections.find((s) => s.id === draft.value.sectionId) || null)
const catName = computed(() => (section.value ? nameOf(section.value, props.defaultLanguageId) : ''))
const savedName = computed(() => (props.item ? nameOf(props.item, props.defaultLanguageId) : ''))
const draftName = computed(() => ((draft.value.translations[props.defaultLanguageId] || {}).name || '').trim())
const title = computed(() => draftName.value || savedName.value || t('menus.item.newTitle'))
const kicker = computed(() => t(isNew.value ? 'menus.item.newKicker' : 'menus.item.editKicker', { menu: props.menuName, cat: catName.value }))
const problem = computed(() => itemDraftProblem(draft.value, props.defaultLanguageId))
const hint = computed(() => {
  if (problem.value === 'name') return t('menus.item.hintName')
  if (problem.value === 'price') return t('menus.item.hintPrice')
  if (problem.value === 'group') return t('menus.item.hintGroup')
  return t(draft.value.optionGroups.some((g) => g.isRequired) ? 'menus.item.hintRequired' : 'menus.item.hintOneTap')
})
const canSave = computed(() => problem.value === null && !props.busy && !saving.value)
const priceLabel = computed(() => t(draft.value.priceUnit === 'kg' ? 'menus.item.pricePerKg' : 'menus.item.price'))
const translationErrors = computed(() => ({ name: fieldErrors.value.name || '', translations: fieldErrors.value.translations || '' }))

// What an item with no printers of its own prints to: the DRAFT category's own default (`ownPrinterIds`), not the
// saved category's - the drawer can change both in one save - and not the derived `printerIds` union.
const inheritedIds = computed(() => sectionDefaultIds(props.sections, draft.value.sectionId))
const categoryName = computed(() => catName.value)

// Changing category re-routes an item that inherits (its list is empty in the draft, which is what will be saved).
// What it printed to before is its own list if it had one, else its old category's default; warn only when the new
// default really is somewhere else, since moving between two categories with the same default changes nothing.
const rerouteWarning = computed(() => {
  if (isNew.value || !props.item || draft.value.sectionId === props.item.sectionId || draft.value.printerIds.length > 0) return ''
  const saved = props.item.printerIds || []
  const before = saved.length > 0 ? saved : sectionDefaultIds(props.sections, props.item.sectionId)
  const after = inheritedIds.value
  if (before.length === after.length && before.every((id) => after.includes(id))) return ''
  const names = printerNames(after, props.printers)
  return names === ''
    ? t('menus.printers.itemMovesNowhere', { cat: catName.value })
    : t('menus.printers.itemMoves', { cat: catName.value, names })
})

function onPrinters(ids) {
  draft.value.printerIds = ids
}

async function save() {
  fieldErrors.value = {}
  errorText.value = ''
  saving.value = true
  try {
    await props.onSave(itemInput(draft.value), draft.value.id)
    emit('close')
  } catch (e) {
    if (e && e.fields && Object.keys(e.fields).length > 0) fieldErrors.value = e.fields
    else errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    saving.value = false
  }
}

async function remove() {
  try {
    await props.onDelete(props.item.id)
    emit('close')
  } catch (e) {
    deleteError.value = (e && e.message) || t('common.error.generic')
  } finally {
    confirming.value = false
  }
}
</script>

<template>
  <BoDrawer :open="open" :title="title" :kicker="kicker" :width="520" @close="emit('close')">
    <div class="bo-stack">
      <TranslationsFields v-model="draft.translations" :languages="languages" :default-language-id="defaultLanguageId" with-description :errors="translationErrors" id-prefix="item" />

      <BoField :label="t('menus.item.category')" :error="fieldErrors.sectionId || ''" for="item-section">
        <select id="item-section" v-model.number="draft.sectionId" class="bo-input" data-test="section">
          <option v-for="s in sections" :key="s.id" :value="s.id">{{ nameOf(s, defaultLanguageId) }}</option>
        </select>
      </BoField>

      <BoField :label="priceLabel" :error="fieldErrors.price || fieldErrors.priceUnit || ''" :hint="draft.priceUnit === 'kg' ? t('menus.item.perKgHint') : ''" for="item-price">
        <div class="bo-row">
          <input id="item-price" v-model="draft.price" class="bo-input" style="width: 120px" inputmode="decimal" placeholder="0,00" data-test="price" />
          <BoSegmented v-model="draft.priceUnit" :options="unitOptions" />
        </div>
      </BoField>

      <BoField :label="t('menus.item.vat')" :error="fieldErrors.vatRateId || ''" :hint="vatRates.length === 0 ? t('menus.item.vatNone') : ''" for="item-vat">
        <select id="item-vat" v-model="draft.vatRateId" class="bo-input" data-test="vat" :disabled="vatRates.length === 0 && draft.vatRateId === null">
          <option :value="null">{{ t('menus.item.vatUnset') }}</option>
          <option v-for="r in vatRates" :key="r.id" :value="r.id">{{ vatRateLabel(r) }}</option>
        </select>
      </BoField>
      <div v-if="vatRates.length === 0" class="bo-links"><a href="/admin/settings" data-test="vat-settings">{{ t('menus.item.vatSettings') }}</a></div>

      <BoToggleRow v-model="draft.isActive" :title="t('menus.item.active')" :description="t('menus.item.activeHint')" data-test="active" />
      <BoToggleRow v-model="draft.inStock" :title="t('menus.item.inStock')" :description="t('menus.item.inStockHint')" data-test="in-stock" />

      <PrinterChips :model-value="draft.printerIds" :printers="printers" :category-name="categoryName" :inherited-ids="inheritedIds" :hint="fieldErrors.printerIds || t('menus.printers.itemHint')" @update:model-value="onPrinters" />
      <span v-if="rerouteWarning" class="bo-field__hint" style="color: var(--bo-red-text)" role="status" data-test="reroute-warning">{{ rerouteWarning }}</span>

      <OptionGroupsEditor v-model="draft.optionGroups" :title="t('menus.groups.title')" />
      <span v-if="fieldErrors.optionGroups" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="groups-error">{{ fieldErrors.optionGroups }}</span>

      <template v-if="!isNew">
        <div class="bo-row">
          <button type="button" class="bo-btn bo-btn--outline" data-test="copy" :disabled="busy" @click="emit('copy', draft.id)"><BoIcon name="copy" :size="16" />{{ t('menus.item.copy') }}</button>
          <button v-if="!confirming && !deleteError" type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="busy" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('menus.item.delete') }}</button>
        </div>
        <BoConfirmInline v-if="confirming" :title="t('menus.item.confirmDelete.title', { name: savedName })" :hint="t('menus.item.confirmDelete.hint')" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="remove" @keep="confirming = false" />
        <div v-if="deleteError" class="bo-confirm" role="alert" data-test="delete-error">
          <span class="bo-confirm__title">{{ deleteError }}</span>
          <div class="bo-confirm__actions"><button type="button" class="bo-btn bo-btn--outline" @click="deleteError = ''">{{ t('common.ok') }}</button></div>
        </div>
        <div class="bo-links">
          <a :href="`/admin/menu-items/statistics?id=${draft.id}`">{{ t('menus.item.statistics') }}</a>
          <a :href="`/admin/recipes?item=${draft.id}`">{{ t('menus.item.recipe') }}</a>
        </div>
      </template>

      <span v-if="errorText" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ errorText }}</span>
    </div>

    <template #footer>
      <span class="bo-drawer__footer-hint" data-test="hint">{{ hint }}</span>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ isNew ? t('menus.item.create') : t('menus.item.save') }}</button>
    </template>
  </BoDrawer>
</template>
