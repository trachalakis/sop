<script setup>
import { computed, ref, watch } from 'vue'
import { BoField, BoIcon, BoModal } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { filterCatalog } from './languages.js'

/**
 * The add picker: the catalogue the API still has to offer, searchable, plus the escape for a language it does not
 * list. It emits what was picked and nothing else — the page calls `addLanguage()` and feeds the answer back as
 * `refusal`.
 *
 * The catalogue arrives already without the languages that have a row (`LanguageApiSupport::payload()` hides an
 * entry as soon as a row holds its locale), and every write answers the whole payload, so the list this dialog
 * shows is the server's own idea of what is left.
 */
const props = defineProps({
  catalog: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  open: { type: Boolean, default: false },
  /** The last refused add, as the composable hands it back: `{fields, message}`. */
  refusal: { type: Object, default: null },
})
const emit = defineEmits(['add', 'close'])

const q = ref('')
const code = ref('')
const name = ref('')
/** What was submitted last — a catalogue code, or the free form — so a refusal lands where the click was. */
const picked = ref('')
const custom = ref(false)
/** Whether anything has been submitted since this opening: a refusal belongs to a click, not to a prop. */
const submitted = ref(false)

// A reopened dialog starts clean: a search, half-typed free fields and a refusal from the last attempt are all
// answers to a question the owner is no longer asking.
watch(() => props.open, (open) => {
  if (!open) return
  q.value = ''
  code.value = ''
  name.value = ''
  picked.value = ''
  custom.value = false
  submitted.value = false
})

const matches = computed(() => filterCatalog(props.catalog, q.value))
const fields = computed(() => (props.refusal && props.refusal.fields) || {})
const message = computed(() => (props.refusal && props.refusal.message) || '')

// The free field is labelled "Κωδικός" and sent as `locale`, which is the name its 422 comes back under; `code` is
// what a catalogue entry is sent as, and is read here too so neither refusal can go unshown.
const codeError = computed(() => (custom.value ? fields.value.locale || fields.value.code || '' : ''))
const nameError = computed(() => (custom.value ? fields.value.name || '' : ''))
/** Beside the submit: what the fields cannot say, which is every refusal that names no field. */
const formError = computed(() => (custom.value && !codeError.value && !nameError.value ? message.value : ''))
/** Everything the refusal carries, in the order the dialog would rather say it. */
const anyError = computed(() => message.value || fields.value.locale || fields.value.code || fields.value.name || '')
/** Whether the row that was clicked is still on screen to carry the message. */
const onRow = computed(() => !custom.value && picked.value !== '' && matches.value.some((e) => e.code === picked.value))
/** Under the row that was clicked: a catalogue pick has no field of its own to carry a refusal. */
const pickError = (entry) => (onRow.value && picked.value === entry.code ? anyError.value : '')
/**
 * The last resort, at the top of the dialog: a refusal whose row has been searched or added away, or one this
 * opening's submission cannot otherwise place. Without it the message would be computed and rendered nowhere —
 * the click that silently did nothing, again.
 *
 * Nothing submitted since the dialog opened means nothing to answer: the `refusal` prop outlives the attempt it
 * describes, and a reopened dialog that still carried it would greet the owner with the last refusal.
 */
const dialogError = computed(() => (!submitted.value || custom.value || onRow.value ? '' : anyError.value))

const canSubmit = computed(() => !props.busy && code.value.trim() !== '' && name.value.trim() !== '')

function pick(entry) {
  if (props.busy) return
  custom.value = false
  picked.value = entry.code
  submitted.value = true
  emit('add', { code: entry.code })
}

function submit() {
  if (!canSubmit.value) return
  custom.value = true
  picked.value = ''
  submitted.value = true
  emit('add', { locale: code.value.trim(), name: name.value.trim() })
}
</script>

<template>
  <BoModal :open="open" :title="t('languages.add')" @close="emit('close')">
    <div class="bo-stack">
      <span v-if="dialogError" class="bo-error" data-test="dialog-error">{{ dialogError }}</span>
      <label class="bo-search">
        <BoIcon name="search" :size="16" />
        <input v-model="q" type="search" data-test="search" :placeholder="t('languages.addDialog.search')" :aria-label="t('languages.addDialog.search')" />
      </label>

      <div class="bo-add__list">
        <p v-if="catalog.length === 0" class="bo-picker__empty" data-test="all-added">{{ t('languages.addDialog.allAdded') }}</p>
        <p v-else-if="matches.length === 0" class="bo-picker__empty" data-test="no-match">{{ t('languages.addDialog.empty') }}</p>
        <template v-for="entry in matches" :key="entry.locale">
          <button type="button" class="bo-picker__row" :data-test="`pick-${entry.code}`" :disabled="busy" @click="pick(entry)">
            <span class="bo-lang__code">{{ entry.code }}</span>
            <span class="bo-lang__names">
              <span class="bo-picker__name">{{ entry.native }}</span>
              <span class="bo-table__sub">{{ entry.english }} · {{ entry.locale }}</span>
            </span>
            <span class="bo-picker__sub">{{ t('common.add') }}</span>
          </button>
          <span v-if="pickError(entry)" class="bo-error bo-add__error" :data-test="`pick-error-${entry.code}`">{{ pickError(entry) }}</span>
        </template>
      </div>

      <div class="bo-add__custom">
        <span class="bo-add__title">{{ t('languages.addDialog.customTitle') }}</span>
        <BoField for="bo-add-code" :label="t('languages.addDialog.code')" :hint="t('languages.addDialog.codeHint')" :error="codeError">
          <input id="bo-add-code" v-model="code" class="bo-input" data-test="code" autocomplete="off" />
        </BoField>
        <BoField for="bo-add-name" :label="t('languages.addDialog.name')" :hint="t('languages.addDialog.nameHint')" :error="nameError">
          <input id="bo-add-name" v-model="name" class="bo-input" data-test="name" autocomplete="off" />
        </BoField>
        <div class="bo-add__actions">
          <!-- The refusal sits next to the button that caused it, not at the far end of the dialog. -->
          <span v-if="formError" class="bo-error bo-add__error" data-test="form-error">{{ formError }}</span>
          <button type="button" class="bo-btn bo-btn--primary" data-test="submit" :disabled="!canSubmit" @click="submit">{{ t('languages.add') }}</button>
        </div>
      </div>
    </div>

    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" data-test="close" @click="emit('close')">{{ t('common.close') }}</button>
    </template>
  </BoModal>
</template>
