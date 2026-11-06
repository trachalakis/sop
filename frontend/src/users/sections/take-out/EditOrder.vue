<script setup>
import { computed, onMounted, ref } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { euros } from '../../lib/format.js'
import { nameOf } from './menu.js'
import { useTakeoutPrint } from './useTakeoutPrint.js'
import { draftOf, grossOf, priceOf, totalOf, cancelUnits, restoreUnit, withDiscount, isChanged, isDirty, updateBody, ON_THE_HOUSE } from './edit.js'

// Edit a placed order: take units off a line (with a reason), cancel a whole line (with a reason), give a line a
// discount (with a reason) -- and nothing else. There is deliberately no way to add a new line to a placed order.
// The order is read with GraphQL `order(id:)` (the same read the reprint uses), the edits stay in a local draft, and Save
// posts only the lines that changed to the existing `POST /take-out/update?id=`; the shell then re-reads the list.
const props = defineProps({
  orderId: { type: Number, required: true },
  wide: { type: Boolean, default: false },
})
const emit = defineEmits(['back', 'saved'])

const print = useTakeoutPrint()

const state = ref('loading') // loading | ready | error
const draft = ref(null)
async function load() {
  state.value = 'loading'
  try {
    draft.value = draftOf(await print.loadOrder(props.orderId))
    state.value = 'ready'
  } catch {
    state.value = 'error'
  }
}
onMounted(load)

const dirty = computed(() => (draft.value ? isDirty(draft.value) : false))
const total = computed(() => (draft.value ? euros(totalOf(draft.value)) : ''))
const number = computed(() => (draft.value && draft.value.ticketNumber != null ? `#${draft.value.ticketNumber}` : '#—'))

/** Replace one line of the draft by the function's answer. */
function change(id, fn) {
  draft.value = { ...draft.value, groups: draft.value.groups.map((g) => ({ ...g, entries: g.entries.map((e) => (e.id === id ? fn(e) : e)) })) }
}
const entryById = (id) => draft.value.groups.flatMap((g) => g.entries).find((e) => e.id === id)

/** The wall time of a stored 'Y-m-d H:i:s' (the server already wrote it in Athens), so no clock and no zone is involved. */
const hm = (stored) => (stored ? String(stored).slice(11, 16) : '')
const discountNote = (e) => (e.discount > 0 ? `${t('takeout.edit.discountOf', { amount: euros(e.discount) })} · ${e.discountReason === ON_THE_HOUSE ? t('takeout.edit.onTheHouse') : e.discountReason}` : '')
const optionsOf = (e) => [...e.orderEntryExtras.map((x) => x.name), e.notes].filter(Boolean).join(' · ')

// ── cancelling ──────────────────────────────────────────────────────────────────────────────────────────────────
const reasonFor = ref(null) // { id, all }
const reasonText = ref('')
const reasonEntry = computed(() => (reasonFor.value ? entryById(reasonFor.value.id) : null))
const reasonHeading = computed(() => {
  const e = reasonEntry.value
  if (!e) return ''
  return reasonFor.value.all ? t('takeout.edit.reasonAll', { quantity: e.quantity, name: nameOf(e.menuItem) }) : t('takeout.edit.reasonOne', { name: nameOf(e.menuItem) })
})
const chips = computed(() => [1, 2, 3].map((n) => t(`takeout.edit.reasonChip${n}`)))
function askReason(entry, all) {
  reasonFor.value = { id: entry.id, all }
  reasonText.value = ''
}
function confirmReason() {
  const reason = reasonText.value.trim()
  if (!reason || !reasonEntry.value) return
  const { id, all } = reasonFor.value
  change(id, (e) => cancelUnits(e, all ? e.quantity : 1, reason))
  reasonFor.value = null
}

// ── discount ────────────────────────────────────────────────────────────────────────────────────────────────────
const discountFor = ref(null) // an entry id
const amountText = ref('')
const discountReasonText = ref('')
const discountEntry = computed(() => (discountFor.value != null ? entryById(discountFor.value) : null))
const amount = computed(() => {
  const n = Number(String(amountText.value).replace(',', '.'))
  return amountText.value !== '' && Number.isFinite(n) ? n : null
})
const gross = computed(() => (discountEntry.value ? grossOf(discountEntry.value) : 0))
const amountError = computed(() => {
  if (amount.value === null) return ''
  if (amount.value < 0 || amount.value > gross.value) return t('takeout.edit.amountTooBig')
  if (amount.value > 0 && !discountReasonText.value.trim()) return t('takeout.edit.discountNeedsReason')
  return ''
})
const discountValid = computed(() => amount.value !== null && !amountError.value)
function openDiscount(entry) {
  discountFor.value = entry.id
  amountText.value = entry.discount > 0 ? String(entry.discount) : ''
  discountReasonText.value = entry.discount > 0 ? (entry.discountReason === ON_THE_HOUSE ? t('takeout.edit.onTheHouse') : entry.discountReason) : ''
  houseKept.value = entry.discountReason === ON_THE_HOUSE
}
/** The on-the-house key is kept only while the amount and reason are still the ones that button set. */
const houseKept = ref(false)
function giveAway() {
  amountText.value = String(grossOf(discountEntry.value))
  discountReasonText.value = t('takeout.edit.onTheHouse')
  houseKept.value = true
}
function confirmDiscount() {
  if (!discountValid.value) return
  const reason = houseKept.value && discountReasonText.value === t('takeout.edit.onTheHouse') ? ON_THE_HOUSE : discountReasonText.value.trim()
  change(discountFor.value, (e) => withDiscount(e, amount.value, reason))
  discountFor.value = null
}

// ── save ────────────────────────────────────────────────────────────────────────────────────────────────────────
const saving = ref(false)
const saveError = ref('')
async function save() {
  if (saving.value || !dirty.value) return
  saving.value = true
  saveError.value = ''
  try {
    await api.post(`/take-out/update?id=${draft.value.id}`, updateBody(draft.value))
  } catch (e) {
    saveError.value = e && e.message ? e.message : t('takeout.edit.saveFailed')
    saving.value = false
    return
  }
  saving.value = false
  emit('saved', { number: draft.value.ticketNumber })
}

// ── reprint ─────────────────────────────────────────────────────────────────────────────────────────────────────
const printing = ref(false)
const printNote = ref('')
async function reprint(which) {
  if (printing.value || dirty.value) return
  printing.value = true
  printNote.value = ''
  try {
    const out = await print.reprint(props.orderId, which)
    printNote.value = out.queued ? t('takeout.edit.reprintQueued') : t('takeout.edit.reprintNoPrinter')
  } catch {
    printNote.value = t('takeout.edit.reprintFailed')
  }
  printing.value = false
}
</script>

<template>
  <div class="to-new to-edit" data-testid="view-edit">
    <header class="to-new__top" :class="{ 'to-new__top--wide': wide }">
      <button type="button" class="to-back" :aria-label="t('takeout.edit.back')" data-testid="back" @click="emit('back')">‹</button>
      <div class="to-new__title"><h1 data-testid="edit-title">{{ t('takeout.edit.title', { number }) }}</h1><span>{{ t('takeout.edit.sub') }}</span></div>
      <div v-if="state === 'ready'" class="to-edit__reprints">
        <button type="button" class="to-secondary to-edit__reprint" :disabled="dirty || printing" data-testid="reprint-customer" @click="reprint('customer')">{{ t('takeout.edit.reprintCustomer') }}</button>
        <button type="button" class="to-secondary to-edit__reprint" :disabled="dirty || printing" data-testid="reprint-kitchen" @click="reprint('kitchen')">{{ t('takeout.edit.reprintKitchen') }}</button>
      </div>
    </header>

    <p v-if="state === 'loading'" class="to-empty" role="status" data-testid="edit-loading">{{ t('takeout.edit.loading') }}</p>
    <div v-else-if="state === 'error'" class="to-empty" data-testid="edit-load-error">
      <p>{{ t('takeout.edit.loadFailed') }}</p>
      <button type="button" class="to-secondary" data-testid="edit-retry" @click="load">{{ t('takeout.edit.retry') }}</button>
    </div>

    <template v-else>
      <div class="to-new__scroll to-edit__body">
        <p v-if="dirty" class="to-hint" data-testid="reprint-held">{{ t('takeout.edit.reprintHeld') }}</p>
        <p v-if="printNote" class="to-edit__note" role="status" data-testid="reprint-status">{{ printNote }}</p>

        <section v-for="group in draft.groups" :key="group.id" class="to-egroup" data-testid="edit-group">
          <div class="to-egroup__head">
            <strong>{{ t('takeout.edit.round', { time: hm(group.createdAt) }) }}</strong>
            <span v-if="group.notes">{{ group.notes }}</span>
          </div>
          <div v-for="entry in group.entries" :key="entry.id" class="to-eline" :class="{ 'to-eline--gone': entry.quantity === 0, 'to-eline--changed': isChanged(entry) }" data-testid="edit-line">
            <div class="to-eline__main">
              <span class="to-eline__what">
                <span class="to-eline__name" data-testid="line-name">{{ nameOf(entry.menuItem) }}</span>
                <span v-if="optionsOf(entry)" class="to-line__opts">{{ optionsOf(entry) }}</span>
              </span>
              <span class="to-stepper to-stepper--sm">
                <button type="button" :aria-label="t('takeout.edit.lessUnit')" :disabled="entry.quantity === 0" data-testid="line-less" @click="askReason(entry, false)">−</button>
                <span data-testid="line-qty">{{ entry.quantity }}</span>
                <button type="button" :aria-label="t('takeout.edit.moreUnit')" :disabled="entry.added.length === 0" data-testid="line-more" @click="change(entry.id, restoreUnit)">+</button>
              </span>
              <span class="to-line__price" data-testid="line-price">{{ euros(priceOf(entry)) }}</span>
            </div>
            <div class="to-eline__notes">
              <span v-for="c in entry.orderEntryCancellations" :key="c.id" class="to-eline__cancelled">{{ t('takeout.edit.cancelledAt', { time: hm(c.createdAt), reason: c.cancellationReason }) }}</span>
              <span v-for="(reason, i) in entry.added" :key="`new-${i}`" class="to-eline__cancelled">{{ t('takeout.edit.cancelledUnits', { reason }) }}</span>
              <span v-if="discountNote(entry)" class="to-eline__discount" data-testid="line-discount-note">{{ discountNote(entry) }}</span>
            </div>
            <div class="to-eline__actions">
              <button type="button" class="to-eline__btn" :disabled="entry.quantity === 0 || entry.added.length > 0" data-testid="line-discount" @click="openDiscount(entry)">{{ t('takeout.edit.discount') }}</button>
              <button type="button" class="to-eline__btn to-eline__btn--danger" :disabled="entry.quantity === 0" data-testid="line-cancel" @click="askReason(entry, true)">{{ t('takeout.edit.cancelLine') }}</button>
            </div>
          </div>
        </section>
      </div>

      <div class="to-edit__foot" :class="{ 'to-edit__foot--wide': wide }">
        <div class="to-cart__total"><span>{{ t('takeout.edit.total') }}</span><strong data-testid="edit-total">{{ total }}</strong></div>
        <p v-if="saveError" class="to-error" role="alert" data-testid="edit-save-error">{{ saveError }}</p>
        <button type="button" class="to-primary" :disabled="!dirty || saving" data-testid="edit-save" @click="save">{{ saving ? t('takeout.edit.saving') : t('takeout.edit.save') }}</button>
      </div>
    </template>

    <!-- cancel reason -->
    <div v-if="reasonFor && reasonEntry">
      <div class="to-scrim" data-testid="reason-scrim" @click="reasonFor = null" />
      <div class="to-sheet" role="dialog" aria-modal="true" :aria-label="t('takeout.edit.reasonTitle')" data-testid="reason">
        <span class="to-sheet__grip" aria-hidden="true" />
        <div class="to-options__head">
          <div class="to-sheet__head">
            <span class="to-sheet__title">{{ t('takeout.edit.reasonTitle') }}</span>
            <span class="to-sheet__sub" data-testid="reason-heading">{{ reasonHeading }}</span>
          </div>
          <button type="button" class="to-x" :aria-label="t('takeout.edit.close')" data-testid="reason-close" @click="reasonFor = null">×</button>
        </div>
        <div class="to-chips">
          <button v-for="chip in chips" :key="chip" type="button" class="to-cat" data-testid="reason-chip" @click="reasonText = chip">{{ chip }}</button>
        </div>
        <label class="to-field">
          <span class="to-field__label">{{ t('takeout.edit.reasonLabel') }}</span>
          <input v-model="reasonText" type="text" class="to-input" :placeholder="t('takeout.edit.reasonPlaceholder')" data-testid="reason-input" @keydown.enter.prevent="confirmReason" />
        </label>
        <button type="button" class="to-primary" :disabled="!reasonText.trim()" data-testid="reason-ok" @click="confirmReason">{{ t('takeout.edit.reasonOk') }}</button>
      </div>
    </div>

    <!-- discount -->
    <div v-if="discountEntry">
      <div class="to-scrim" data-testid="discount-scrim" @click="discountFor = null" />
      <div class="to-sheet" role="dialog" aria-modal="true" :aria-label="t('takeout.edit.discountTitle')" data-testid="discount">
        <span class="to-sheet__grip" aria-hidden="true" />
        <div class="to-options__head">
          <div class="to-sheet__head">
            <span class="to-sheet__title">{{ t('takeout.edit.discountTitle') }}</span>
            <span class="to-sheet__sub">{{ t('takeout.edit.discountSub', { name: nameOf(discountEntry.menuItem), gross: euros(gross) }) }}</span>
          </div>
          <button type="button" class="to-x" :aria-label="t('takeout.edit.close')" data-testid="discount-close" @click="discountFor = null">×</button>
        </div>
        <label class="to-field">
          <span class="to-field__label">{{ t('takeout.edit.amountLabel') }}</span>
          <input v-model="amountText" type="number" inputmode="decimal" min="0" step="0.1" class="to-input" data-testid="discount-amount" @input="houseKept = false" />
        </label>
        <button type="button" class="to-secondary" data-testid="discount-house" @click="giveAway">{{ t('takeout.edit.house') }}</button>
        <label class="to-field">
          <span class="to-field__label">{{ t('takeout.edit.discountReasonLabel') }}</span>
          <input v-model="discountReasonText" type="text" class="to-input" :placeholder="t('takeout.edit.discountReasonPlaceholder')" data-testid="discount-reason" />
        </label>
        <p v-if="amountError" class="to-error" role="alert" data-testid="discount-error">{{ amountError }}</p>
        <button type="button" class="to-primary" :disabled="!discountValid" data-testid="discount-ok" @click="confirmDiscount">{{ t('takeout.edit.discountOk') }}</button>
      </div>
    </div>
  </div>
</template>
