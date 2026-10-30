<script setup>
import { ref, computed, watch } from 'vue'
import { BoDrawer, BoConfirmInline, BoIcon, BoChip } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { sectionDraft, sectionInput, itemsMissingGroups, nameOf } from './menus.js'
import TranslationsFields from './TranslationsFields.vue'
import OptionGroupsEditor from './OptionGroupsEditor.vue'

const props = defineProps({
  open: { type: Boolean, default: false },
  section: { type: Object, required: true },
  menu: { type: Object, required: true },
  languages: { type: Array, required: true },
  defaultLanguageId: { type: Number, default: null },   // null only when the languages table is empty
  printers: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  onSave: { type: Function, required: true },
  onDelete: { type: Function, required: true },
  onApply: { type: Function, required: true },
})
const emit = defineEmits(['close'])

const draft = ref(sectionDraft(props.section, props.languages))
const fieldErrors = ref({})
const errorText = ref('')
const saving = ref(false)
const applying = ref(false)
const confirming = ref(false)

watch(() => props.open, (open) => {
  if (!open) return
  draft.value = sectionDraft(props.section, props.languages)
  fieldErrors.value = {}
  errorText.value = ''
  confirming.value = false
})

const savedName = computed(() => nameOf(props.section, props.defaultLanguageId))
const draftName = computed(() => ((draft.value.translations[props.defaultLanguageId] || {}).name || '').trim())
const title = computed(() => draftName.value || savedName.value)
const allItems = computed(() => props.menu.items.filter((i) => i.sectionId === props.section.id))
const liveItems = computed(() => allItems.value.filter((i) => !i.isArchived))
const n = computed(() => liveItems.value.length)
const savedTitles = computed(() => (props.section.optionGroups || []).map((g) => g.title))
const missing = computed(() => itemsMissingGroups(savedTitles.value, liveItems.value))
const applyText = computed(() => {
  if (n.value === 0) return t('menus.cat.applyNone')
  if (savedTitles.value.length === 0) return t('menus.cat.applyNoGroups', { n: n.value })
  if (missing.value > 0) return t('menus.cat.applyNeeded', { k: missing.value, n: n.value })
  return t('menus.cat.applyDone', { n: n.value })
})
const showApply = computed(() => n.value > 0 && savedTitles.value.length > 0)
const applyEnabled = computed(() => missing.value > 0 && !props.busy && !applying.value)
const canDelete = computed(() => allItems.value.length === 0 && !props.busy)
const canSave = computed(() => draftName.value !== '' && !props.busy && !saving.value)
/**
 * The category's real routes, read-only. They come from the item table now, and a route can hold for only some of
 * the category's items - which a checkbox cannot express and whose next save would have applied to all of them. So
 * this lists what is true and points at the page that edits it.
 */
const routes = computed(() => (props.section.printerIds || []).map((id) => ({
  id,
  name: (props.printers.find((p) => p.id === id) || {}).name || String(id),
  partial: (props.section.partialPrinterIds || []).includes(id),
})))
// printerIds is in here although this drawer has no such field: a client running cached JS still sends it and the
// API refuses it, and a refusal the owner cannot see is as bad as a silent drop - the drawer would just stay open.
const shownError = computed(() => errorText.value || fieldErrors.value.translations || fieldErrors.value.printerIds || '')
const translationErrors = computed(() => ({ name: fieldErrors.value.name || '', translations: fieldErrors.value.translations || '' }))

async function save() {
  fieldErrors.value = {}
  errorText.value = ''
  saving.value = true
  try {
    await props.onSave(props.section.id, sectionInput(draft.value))
    emit('close')
  } catch (e) {
    if (e && e.fields && Object.keys(e.fields).length > 0) fieldErrors.value = e.fields
    else errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    saving.value = false
  }
}

async function apply() {
  errorText.value = ''
  applying.value = true
  try {
    await props.onApply(props.section.id)
  } catch (e) {
    errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    applying.value = false
  }
}

async function remove() {
  try {
    await props.onDelete(props.section.id)
    emit('close')
  } catch (e) {
    errorText.value = (e && e.message) || t('common.error.generic')
  } finally {
    confirming.value = false
  }
}
</script>

<template>
  <BoDrawer :open="open" :title="title" :kicker="t('menus.cat.kicker', { menu: menu.name })" :width="520" @close="emit('close')">
    <div class="bo-stack">
      <TranslationsFields v-model="draft.translations" :languages="languages" :default-language-id="defaultLanguageId" :errors="translationErrors" id-prefix="cat" />
      <div class="bo-stack" style="gap: 6px" data-test="cat-printers">
        <span class="bo-field__label">{{ t('menus.printers.catTitle') }}</span>
        <div v-if="routes.length > 0" class="bo-row">
          <BoChip v-for="r in routes" :key="r.id" :data-test="`cat-printer-${r.id}`">{{ r.partial ? t('menus.printers.catPartial', { name: r.name }) : r.name }}</BoChip>
        </div>
        <span v-else class="bo-field__hint" data-test="cat-printers-empty">{{ t('menus.printers.catEmpty') }}</span>
        <span class="bo-field__hint">{{ t('menus.printers.catWhere') }} <a href="/admin/printers">{{ t('menus.printers.catLink') }}</a></span>
      </div>
      <OptionGroupsEditor v-model="draft.optionGroups" :title="t('menus.groups.defaultsTitle')" />
      <span v-if="fieldErrors.optionGroups" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="groups-error">{{ fieldErrors.optionGroups }}</span>

      <div class="bo-apply-box" data-test="apply-box">
        <span data-test="apply-text">{{ applyText }}</span>
        <button v-if="showApply" type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="apply" :disabled="!applyEnabled" @click="apply">{{ t('menus.cat.apply') }}</button>
      </div>

      <div class="bo-stack" style="gap: 6px">
        <div class="bo-row">
          <button v-if="!confirming" type="button" class="bo-btn bo-btn--danger-outline" data-test="delete" :disabled="!canDelete" @click="confirming = true"><BoIcon name="trash" :size="16" />{{ t('menus.cat.delete') }}</button>
          <span v-if="allItems.length > 0" class="bo-field__hint" data-test="delete-blocked">{{ t('menus.cat.deleteBlocked', { n: allItems.length }) }}</span>
        </div>
        <BoConfirmInline v-if="confirming" :title="t('menus.cat.confirmDelete.title', { name: savedName })" :hint="t('menus.cat.confirmDelete.hint')" :confirm-label="t('common.delete')" :keep-label="t('common.keep')" :busy="busy" @confirm="remove" @keep="confirming = false" />
      </div>

      <div class="bo-links"><a :href="`/admin/menu-sections/statistics?id=${section.id}`">{{ t('menus.cat.statistics') }}</a></div>
      <span v-if="shownError" class="bo-field__hint" style="color: var(--bo-red-text)" data-test="error">{{ shownError }}</span>
    </div>

    <template #footer>
      <span class="bo-drawer__footer-hint" data-test="footer-count">{{ plural('menus.cat.items', n) }}</span>
      <button type="button" class="bo-btn bo-btn--outline" @click="emit('close')">{{ t('common.cancel') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="save" :disabled="!canSave" @click="save">{{ t('menus.cat.save') }}</button>
    </template>
  </BoDrawer>
</template>
