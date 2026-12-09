<script setup>
import { computed, ref, watch } from 'vue'
import FamilyBar from './FamilyBar.vue'
import OptionsSheet from '../../components/OptionsSheet.vue'
import ReviewPanel from './ReviewPanel.vue'
import SentView from './SentView.vue'
import { t, plural } from '../../lib/i18n.js'
import { familyLabel, money } from './labels.js'
import {
  addConfigured, addFamily, addPlain, counts, emptyDraft, familiesOf, indexMenu, needsSheet, plainLineOf, pruneToMenu,
  reassign, removeLine, removePlain, roundTotal, toBody, toggleHold, updateLine,
} from './draft.js'
import { clearDraft, loadDraft, newClientKey, saveDraft, withClientKey } from './draftStore.js'

// Menu → options → review → send (MenuA on the phone: three views in one screen; MenuWeb on the tablet: the menu with
// the review panel live beside it). The draft round lives here and in sessionStorage, per order. `send(body)` is the
// app's POST …/rounds (it also queues the kitchen tickets); every figure after a send is the server's answer.
const props = defineProps({
  order: { type: Object, required: true },
  menu: { type: Object, default: null }, // GET /orders-app/api/menu, or null while the first read is on its way
  menuLoading: { type: Boolean, default: false },
  menuError: { type: Boolean, default: false },
  send: { type: Function, required: true }, // (body) → {ok, data} | {ok:false, status, code, message, fields}
  wide: { type: Boolean, default: false },
  printState: { type: Object, default: null },
  printFailures: { type: Array, default: () => [] },
})
const emit = defineEmits(['back', 'tables', 'reload-menu', 'dismiss-failure'])

const orderId = props.order.id
const draft = ref(loadDraft(orderId))
watch(draft, (d) => saveDraft(orderId, d))

const view = ref('menu') // 'menu' | 'review' | 'sent' (the tablet uses only 'menu' and 'sent')
const sheet = ref(null)
const errors = ref({})
const refusal = ref('')
const sending = ref(false)
const sent = ref(null)
const toast = ref('')

const sections = computed(() => (props.menu && props.menu.sections) || [])
const menuIndex = computed(() => indexMenu(props.menu))
watch(() => props.menu, (m) => { if (m) draft.value = pruneToMenu(draft.value, menuIndex.value) }, { immediate: true })

const sectionId = ref(null)
const section = computed(() => sections.value.find((s) => s.id === sectionId.value) || sections.value[0] || null)

const existingFamilies = computed(() => (props.order.families || []).map((f) => f.n))
const families = computed(() => familiesOf(draft.value, existingFamilies.value))
const family = ref(1)

const roundNo = computed(() => props.order.nextRound)
const c = computed(() => counts(draft.value))
const round = computed(() => roundTotal(draft.value, menuIndex.value))
const kicker = computed(() => t('orders.menu.kicker', {
  name: props.order.table.name,
  adults: plural('orders.tile.adults', props.order.adults),
  children: plural('orders.tile.children', props.order.children),
}))

// ── badges ───────────────────────────────────────────────────────────────────────────────────────────────────────
const qtyByItem = computed(() => {
  const out = new Map()
  for (const l of draft.value.lines) out.set(l.itemId, (out.get(l.itemId) || 0) + l.quantity)
  return out
})
const qtyBySection = computed(() => {
  const out = new Map()
  for (const l of draft.value.lines) {
    const hit = menuIndex.value.get(l.itemId)
    if (hit) out.set(hit.section.id, (out.get(hit.section.id) || 0) + l.quantity)
  }
  return out
})
const familyChips = computed(() => families.value.map((n) => ({
  n,
  count: draft.value.lines.filter((l) => l.family === n).reduce((s, l) => s + l.quantity, 0),
})))

const isKg = (item) => item.priceUnit === 'kg'
const mustChoose = (item) => !item.outOfStock && needsSheet(item)
const priceText = (item) => (isKg(item) ? t('orders.menu.perKg', { price: money(item.price) }) : money(item.price))
function tapLabel(item) {
  if (item.outOfStock) return t('orders.menu.tapOut', { name: item.name })
  if (mustChoose(item)) return t('orders.menu.tapRequired', { name: item.name })
  const n = qtyByItem.value.get(item.id) || 0
  return n ? t('orders.menu.tapAddCount', { name: item.name, n }) : t('orders.menu.tapAdd', { name: item.name })
}

// ── changes to the draft: one door ──────────────────────────────────────────────────────────────────────────────
/** Apply `fn` to the draft — unless a send is unconfirmed, when nothing may change until it is retried. */
function mutate(fn, key = null) {
  if (draft.value.inDoubt) {
    toast.value = t('orders.menu.locked')
    return false
  }
  draft.value = withClientKey(fn(draft.value))
  if (key && errors.value[key]) {
    const next = { ...errors.value }
    delete next[key]
    errors.value = next
  }
  if (view.value === 'sent') sent.value = null
  if (props.wide && view.value === 'sent') view.value = 'menu'
  return true
}

function tap(item) {
  if (item.outOfStock) return
  if (needsSheet(item)) return openAdd(item)
  mutate((d) => addPlain(d, item, family.value))
}
function minus(item) {
  mutate((d) => removePlain(d, item, family.value))
}
function openAdd(item) {
  if (item.outOfStock) return
  const hit = menuIndex.value.get(item.id)
  sheet.value = { mode: 'add', item, sectionName: hit ? hit.section.name : '', family: family.value, initial: null, key: null }
}
function openEdit(key) {
  const line = draft.value.lines.find((l) => l.key === key)
  const hit = line && menuIndex.value.get(line.itemId)
  if (!hit) return
  sheet.value = { mode: 'edit', item: hit.item, sectionName: hit.section.name, family: line.family, initial: line, key }
}
function saveSheet(payload) {
  const s = sheet.value
  if (!s) return
  const ok = s.mode === 'edit'
    ? mutate((d) => updateLine(d, s.key, payload), s.key)
    : mutate((d) => addConfigured(d, { item: s.item, family: s.family, ...payload }))
  if (ok) sheet.value = null
}

function pickFamily(n) {
  family.value = n
}
function newFamily() {
  let added = null
  if (mutate((d) => { const out = addFamily(d, existingFamilies.value); added = out.family; return out.draft })) family.value = added
}

const nameOf = (line) => (menuIndex.value.get(line.itemId) || { item: { name: '' } }).item.name
function setQuantity(key, quantity) {
  mutate((d) => updateLine(d, key, { quantity }), key)
}
function doReassign(key, qty, target) {
  const line = draft.value.lines.find((l) => l.key === key)
  if (!line) return
  if (mutate((d) => reassign(d, key, qty, target), key)) {
    toast.value = t('orders.review.reassigned', { n: Math.min(qty, line.quantity), name: nameOf(line), label: familyLabel(target) })
  }
}
function reassignNew(key, qty) {
  const line = draft.value.lines.find((l) => l.key === key)
  if (!line) return
  let target = null
  const ok = mutate((d) => {
    const out = addFamily(d, existingFamilies.value)
    target = out.family
    return reassign(out.draft, key, qty, target)
  }, key)
  if (ok) toast.value = t('orders.review.reassigned', { n: Math.min(qty, line.quantity), name: nameOf(line), label: familyLabel(target) })
}
function setNote(text) {
  mutate((d) => ({ ...d, note: text }))
}

// ── send ─────────────────────────────────────────────────────────────────────────────────────────────────────────
const message = computed(() => (draft.value.inDoubt ? t('orders.review.inDoubt') : refusal.value))

async function sendRound() {
  if (sending.value || !draft.value.lines.length) return
  sending.value = true
  refusal.value = ''
  errors.value = {}
  if (!draft.value.clientKey) draft.value = { ...draft.value, clientKey: newClientKey() }
  const snapshot = draft.value
  let out
  try {
    out = await props.send(toBody(snapshot, snapshot.clientKey))
  } catch {
    out = { ok: false, status: 0, code: 'error', message: '', fields: {} }
  } finally {
    sending.value = false
  }

  if (out.ok) {
    const data = out.data || {}
    const answered = (data.rounds || []).find((r) => r.id === data.roundId)
    const lines = answered ? answered.lines : []
    sent.value = {
      number: answered ? answered.number : roundNo.value - 1,
      now: lines.filter((l) => !l.held).reduce((s, l) => s + l.quantity, 0),
      held: lines.filter((l) => l.held).reduce((s, l) => s + l.quantity, 0),
    }
    draft.value = emptyDraft()
    clearDraft(orderId)
    family.value = 1
    view.value = 'sent'
    return
  }
  if (out.status === 0 || out.status >= 500) {
    // no answer: the round may or may not exist. Keep the draft AND its key, so the retry is a replay.
    draft.value = { ...draft.value, inDoubt: true }
    return
  }
  draft.value = { ...draft.value, inDoubt: false }
  if (out.status === 409 && out.code === 'conflict') draft.value = { ...draft.value, clientKey: newClientKey() }
  const lineErrors = {}
  for (const [field, sentence] of Object.entries(out.fields || {})) {
    const m = /^lines\.(\d+)$/.exec(field)
    const line = m && snapshot.lines[Number(m[1])]
    if (line) lineErrors[line.key] = sentence
  }
  errors.value = lineErrors
  const loose = Object.entries(out.fields || {}).filter(([f]) => !/^lines\.\d+$/.test(f)).map(([, s]) => s)
  refusal.value = loose.length ? loose.join(' · ') : out.message || ''
  if (!props.wide && Object.keys(lineErrors).length) view.value = 'review'
}

function backFromSent() {
  sent.value = null
  view.value = 'menu'
  emit('back')
}

const sheetFamily = computed(() => (sheet.value ? sheet.value.family : family.value))
</script>

<template>
  <div class="ord-mv" :class="{ 'ord-mv--wide': wide }" data-testid="menu-view">
    <!-- ── the menu (phone view 'menu'; the tablet's main column) ──────────────────────────────────────────── -->
    <component :is="wide ? 'main' : 'section'" v-if="wide || view === 'menu'" class="ord-menu" data-testid="menu">
      <div class="ord-menu__head">
        <div class="ord-menu__titlebar">
          <button type="button" class="ord-back" :aria-label="t('orders.menu.back', { name: order.table.name })" data-testid="menu-back" @click="emit('back')">
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
          </button>
          <div class="ord-menu__title">
            <span data-testid="menu-kicker">{{ kicker }}</span>
            <h1 data-testid="menu-title">{{ t('orders.menu.title', { n: roundNo }) }}</h1>
          </div>
        </div>
        <div v-if="sections.length" class="ord-cats" :aria-label="t('orders.menu.categories')" data-testid="categories">
          <button
            v-for="s in sections"
            :key="s.id"
            type="button"
            class="ord-cat"
            :class="{ 'ord-cat--on': section && s.id === section.id }"
            :aria-pressed="section && s.id === section.id ? 'true' : 'false'"
            data-testid="category"
            @click="sectionId = s.id"
          >
            {{ s.name }}<span v-if="qtyBySection.get(s.id)" class="ord-cat__badge" data-testid="category-badge">{{ qtyBySection.get(s.id) }}</span>
          </button>
        </div>
      </div>

      <div class="ord-menu__list">
        <p v-if="!menu && menuError" class="ord-menu__state" role="alert" data-testid="menu-error">
          {{ t('orders.menu.error') }}
          <button type="button" class="ord-secondary" data-testid="menu-retry" @click="emit('reload-menu')">{{ t('orders.menu.retry') }}</button>
        </p>
        <p v-else-if="!menu" class="ord-menu__state" data-testid="menu-loading">{{ t('orders.menu.loading') }}</p>
        <p v-else-if="!section" class="ord-menu__state" data-testid="menu-empty">{{ t('orders.menu.empty') }}</p>
        <template v-else>
          <div class="ord-menu__sechead">
            <h2>{{ section.name }}</h2>
            <span>{{ plural('orders.menu.items', section.items.length) }}</span>
          </div>
          <p class="ord-menu__hint">
            {{ t('orders.menu.hintBefore') }}
            <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" role="img" :aria-label="t('orders.menu.hintPencil')"><path d="M4 20h4L19 9l-4-4L4 16z" /></svg>
            {{ t('orders.menu.hintAfter') }}
          </p>
          <div class="ord-items">
            <div v-for="item in section.items" :key="item.id" class="ord-item" :class="{ 'ord-item--out': item.outOfStock }" data-testid="menu-item">
              <button type="button" class="ord-item__tap" :aria-label="tapLabel(item)" :aria-disabled="item.outOfStock ? 'true' : null" data-testid="item-tap" @click="tap(item)">
                <span class="ord-item__name">{{ item.name }}</span>
                <span v-if="item.description" class="ord-item__desc">{{ item.description }}</span>
                <span class="ord-item__meta">
                  <span data-testid="item-price">{{ priceText(item) }}</span>
                  <span v-if="item.outOfStock" class="ord-badge ord-badge--out" data-testid="badge-out">{{ t('orders.menu.outOfStock') }}</span>
                  <span v-if="mustChoose(item)" class="ord-badge ord-badge--req" data-testid="badge-required">{{ t('orders.menu.mustChoose') }}</span>
                  <span v-if="qtyByItem.get(item.id)" class="ord-badge ord-badge--in" data-testid="badge-in-round">{{ t('orders.menu.inRound', { n: qtyByItem.get(item.id) }) }}</span>
                </span>
              </button>
              <button v-if="plainLineOf(draft, item, family)" type="button" class="ord-round-btn ord-item__minus" :aria-label="t('orders.menu.removeOne', { name: item.name })" data-testid="item-minus" @click="minus(item)">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
              </button>
              <button
                type="button"
                class="ord-item__pen"
                :class="{ 'ord-item__pen--req': mustChoose(item) }"
                :disabled="item.outOfStock"
                :aria-label="t('orders.menu.options', { name: item.name })"
                data-testid="item-pencil"
                @click="openAdd(item)"
              >
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z" /><path d="M13.5 6.5l4 4" /></svg>
              </button>
            </div>
          </div>
        </template>
      </div>

      <div class="ord-menu__foot">
        <FamilyBar :chips="familyChips" :selected="family" @pick="pickFamily" @add="newFamily" />
        <template v-if="!wide">
          <button v-if="c.total > 0" type="button" class="ord-primary ord-menu__review" data-testid="to-review" @click="view = 'review'">
            <span>{{ t('orders.menu.review', { n: roundNo, count: plural('orders.menu.items', c.total) }) }}</span>
            <span>{{ money(round) }}</span>
          </button>
          <div v-else class="ord-menu__emptyfoot" data-testid="footer-empty">{{ t('orders.menu.emptyFooter') }}</div>
        </template>
      </div>
    </component>

    <!-- ── review (phone view 'review') ─────────────────────────────────────────────────────────────────────── -->
    <section v-if="!wide && view === 'review'" class="ord-rv" data-testid="review-view">
      <div class="ord-rv__head">
        <button type="button" class="ord-back" :aria-label="t('orders.review.back')" data-testid="review-back" @click="view = 'menu'">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M15 5l-7 7 7 7" /></svg>
        </button>
        <div class="ord-menu__title">
          <span>{{ kicker }}</span>
          <h1>{{ t('orders.review.title', { n: roundNo }) }}</h1>
        </div>
      </div>
      <ReviewPanel
        :draft="draft" :menu-index="menuIndex" :order="order" :families="families" :errors="errors" :message="message" :sending="sending"
        @quantity="setQuantity" @edit="openEdit" @hold="(k) => mutate((d) => toggleHold(d, k), k)" @reassign="doReassign" @reassign-new="reassignNew"
        @remove="(k) => mutate((d) => removeLine(d, k), k)" @note="setNote" @send="sendRound" @menu="view = 'menu'"
      />
    </section>

    <!-- ── sent (phone) ─────────────────────────────────────────────────────────────────────────────────────── -->
    <SentView
      v-if="!wide && view === 'sent' && sent"
      :number="sent.number" :now="sent.now" :held="sent.held" :table-name="order.table.name" :print-state="printState" :failures="printFailures"
      @table="backFromSent" @tables="emit('tables')" @dismiss="emit('dismiss-failure', $event)"
    />

    <!-- ── the tablet's review panel ─────────────────────────────────────────────────────────────────────────── -->
    <aside v-if="wide" class="ord-mv__aside" :aria-label="t('orders.review.panelAria', { n: roundNo })" data-testid="review-aside">
      <div class="ord-mv__asidehead">
        <h2>{{ t('orders.review.panelTitle', { n: roundNo }) }}</h2>
        <span>{{ plural('orders.menu.items', c.total) }}</span>
      </div>
      <ReviewPanel
        :draft="draft" :menu-index="menuIndex" :order="order" :families="families" :errors="errors" :message="message" :sending="sending" :wide="true"
        @quantity="setQuantity" @edit="openEdit" @hold="(k) => mutate((d) => toggleHold(d, k), k)" @reassign="doReassign" @reassign-new="reassignNew"
        @remove="(k) => mutate((d) => removeLine(d, k), k)" @note="setNote" @send="sendRound"
      />
      <SentView
        v-if="view === 'sent' && sent"
        :wide="true" :number="sent.number" :now="sent.now" :held="sent.held" :table-name="order.table.name" :print-state="printState" :failures="printFailures"
        @table="backFromSent" @dismiss="emit('dismiss-failure', $event)"
      />
    </aside>

    <OptionsSheet
      v-if="sheet"
      :key="`${sheet.mode}-${sheet.item.id}-${sheet.key}`"
      :item="sheet.item" :section-name="sheet.sectionName" :round="roundNo" :family="sheetFamily" :mode="sheet.mode" :initial="sheet.initial" :wide="wide"
      @save="saveSheet" @close="sheet = null"
    />

    <div v-if="toast && !sheet" class="ord-mtoast" role="status" data-testid="menu-toast">
      <span>{{ toast }}</span>
      <button type="button" data-testid="menu-toast-ok" @click="toast = ''">{{ t('orders.review.ok') }}</button>
    </div>
  </div>
</template>
