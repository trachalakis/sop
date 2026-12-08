<script setup>
import { computed, ref } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { familyColor, familyLabel, money } from './labels.js'
import { MAX_QUANTITY, NOTE_MAX, counts, draftLineTotal, roundTotal } from './draft.js'

// The round before it is sent (MenuA's review view on the phone; MenuWeb's right-hand panel on the tablet): lines by
// family, each with − / +, options, hold, "charged to" (with the partial "charge n of q to…" split) and remove; the
// round note; the totals; the send button. Every change is an emitted event — MenuView owns the draft.
const props = defineProps({
  draft: { type: Object, required: true },
  menuIndex: { type: Map, required: true },
  order: { type: Object, required: true },
  families: { type: Array, required: true }, // every family number the round can be charged to
  errors: { type: Object, default: () => ({}) }, // line key → server sentence
  message: { type: String, default: '' }, // a refusal not tied to a line
  sending: { type: Boolean, default: false },
  wide: { type: Boolean, default: false },
})
const emit = defineEmits(['quantity', 'edit', 'hold', 'reassign', 'reassign-new', 'remove', 'note', 'send', 'menu'])

const assign = ref(null) // { key, qty }

function optionsText(line, item) {
  const parts = []
  const picked = new Set(line.choiceIds.map(String))
  const names = []
  for (const g of item.optionGroups || []) for (const c of g.choices) if (picked.has(String(c.id))) names.push(c.name)
  if (names.length) parts.push(names.join(' · '))
  if (line.weight != null) parts.push(t('orders.review.grams', { g: line.weight }))
  if (line.note) parts.push(t('orders.review.note', { note: line.note }))
  return parts.join(' · ')
}

const rows = computed(() => props.draft.lines.map((line) => {
  const hit = props.menuIndex.get(line.itemId)
  const item = hit ? hit.item : { name: '', optionGroups: [] }
  return { line, name: item.name, opts: optionsText(line, item), total: draftLineTotal(line, props.menuIndex) }
}))

const groups = computed(() => props.families
  .map((n) => {
    const mine = rows.value.filter((r) => r.line.family === n)
    const qty = mine.reduce((s, r) => s + r.line.quantity, 0)
    const total = mine.reduce((s, r) => s + r.total, 0)
    return { n, rows: mine, qty, total }
  })
  .filter((g) => g.rows.length > 0))

const c = computed(() => counts(props.draft))
const round = computed(() => roundTotal(props.draft, props.menuIndex))
const familyTotals = computed(() => (groups.value.length > 1 ? groups.value : []))
const newTotal = computed(() => props.order.total + round.value)
const stillDue = computed(() => props.order.due + round.value)

const sendLabel = computed(() => {
  if (props.sending) return t('orders.review.sending')
  if (c.value.total === 0) return t('orders.review.nothing')
  if (c.value.now === 0) return plural('orders.review.saveHeld', c.value.held)
  return plural('orders.review.send', c.value.now)
})
const canSend = computed(() => c.value.total > 0 && !props.sending)

function toggleAssign(line) {
  assign.value = assign.value && assign.value.key === line.key ? null : { key: line.key, qty: line.quantity }
}
const assigning = (line) => (assign.value && assign.value.key === line.key ? assign.value : null)
const moveQty = (line) => Math.min(assigning(line) ? assigning(line).qty : line.quantity, line.quantity)
function stepMove(line, delta) {
  assign.value = { key: line.key, qty: Math.max(1, Math.min(line.quantity, moveQty(line) + delta)) }
}
function moveText(line) {
  const m = moveQty(line)
  if (m < line.quantity) return t('orders.review.chargeSome', { m, n: line.quantity })
  return line.quantity > 1 ? t('orders.review.chargeAll', { n: line.quantity }) : t('orders.review.chargeIt')
}
function pickTarget(line, family) {
  const qty = moveQty(line)
  assign.value = null
  emit('reassign', line.key, qty, family)
}
function pickNew(line) {
  const qty = moveQty(line)
  assign.value = null
  emit('reassign-new', line.key, qty)
}
</script>

<template>
  <div class="ord-review" :class="{ 'ord-review--wide': wide }" data-testid="review">
    <div class="ord-review__scroll">
      <p v-if="wide && !draft.lines.length" class="ord-review__empty" data-testid="review-empty">{{ t('orders.review.emptyPanel') }}</p>

      <section v-for="g in groups" :key="g.n" class="ord-rgroup" :aria-label="t('orders.review.groupAria', { label: familyLabel(g.n) })" data-testid="review-group">
        <div class="ord-rgroup__head">
          <component :is="wide ? 'h3' : 'h2'"><span class="ord-dot12" :style="{ background: familyColor(g.n) }" />{{ t('orders.family.name', { label: familyLabel(g.n) }) }}</component>
          <span data-testid="group-meta">{{ t('orders.review.groupMeta', { count: plural('orders.menu.items', g.qty), total: money(g.total) }) }}</span>
        </div>
        <div v-for="r in g.rows" :key="r.line.key" class="ord-rline" data-testid="review-line">
          <div class="ord-rline__top">
            <div class="ord-rline__main">
              <span class="ord-rline__name" data-testid="review-name">{{ r.line.quantity }}× {{ r.name }}</span>
              <span v-if="r.opts" class="ord-rline__opts" data-testid="review-opts">{{ r.opts }}</span>
              <span v-if="r.line.hold" class="ord-rline__held" data-testid="review-held">
                <svg width="11" height="11" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="3" stroke-linecap="round" aria-hidden="true"><rect x="6" y="5" width="4" height="14" rx="1" /><rect x="14" y="5" width="4" height="14" rx="1" /></svg>{{ t('orders.review.onHold') }}
              </span>
              <span v-if="errors[r.line.key]" class="ord-rline__error" role="alert" data-testid="review-error">{{ errors[r.line.key] }}</span>
            </div>
            <span class="ord-rline__total" data-testid="review-total">{{ money(r.total) }}</span>
          </div>
          <div class="ord-rline__controls">
            <div class="ord-qtypill">
              <button type="button" :aria-label="t('orders.review.less', { name: r.name })" data-testid="review-less" @click="emit('quantity', r.line.key, r.line.quantity - 1)">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
              </button>
              <span>{{ r.line.quantity }}</span>
              <button type="button" :disabled="r.line.quantity >= MAX_QUANTITY" :aria-label="t('orders.review.more', { name: r.name })" data-testid="review-more" @click="emit('quantity', r.line.key, r.line.quantity + 1)">
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
              </button>
            </div>
            <button type="button" class="ord-rbtn ord-rbtn--icon" :aria-label="t('orders.review.edit', { name: r.name })" data-testid="review-edit" @click="emit('edit', r.line.key)">
              <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 20h4L19 9l-4-4L4 16z" /></svg>
            </button>
            <button type="button" class="ord-rbtn" data-testid="review-hold" @click="emit('hold', r.line.key)">{{ r.line.hold ? t('orders.review.sendNow') : t('orders.review.hold') }}</button>
            <button
              type="button"
              class="ord-rbtn ord-rbtn--family"
              :style="assigning(r.line) ? { borderColor: familyColor(r.line.family), background: familyColor(r.line.family), color: '#FFFFFF' } : { borderColor: familyColor(r.line.family), color: familyColor(r.line.family) }"
              :aria-expanded="assigning(r.line) ? 'true' : 'false'"
              :aria-label="t('orders.review.charged', { label: familyLabel(r.line.family) })"
              data-testid="review-family"
              @click="toggleAssign(r.line)"
            >
              <span class="ord-dot10" :style="{ background: assigning(r.line) ? '#FFFFFF' : familyColor(r.line.family) }" />{{ familyLabel(r.line.family) }}
            </button>
            <button type="button" class="ord-rbtn ord-rbtn--remove" :aria-label="t('orders.review.remove', { name: r.name })" data-testid="review-remove" @click="emit('remove', r.line.key)">
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13" /></svg>
            </button>
          </div>
          <div v-if="assigning(r.line)" class="ord-assign" data-testid="assign-panel">
            <div class="ord-assign__head">
              <span data-testid="assign-text">{{ moveText(r.line) }}</span>
              <div v-if="r.line.quantity > 1" class="ord-assign__step">
                <button type="button" class="ord-round-btn ord-round-btn--40" :disabled="moveQty(r.line) <= 1" :aria-label="t('orders.review.moveLess')" data-testid="assign-less" @click="stepMove(r.line, -1)">
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M5 12h14" /></svg>
                </button>
                <span data-testid="assign-qty">{{ t('orders.review.ofN', { m: moveQty(r.line), n: r.line.quantity }) }}</span>
                <button type="button" class="ord-round-btn ord-round-btn--40" :disabled="moveQty(r.line) >= r.line.quantity" :aria-label="t('orders.review.moveMore')" data-testid="assign-more" @click="stepMove(r.line, 1)">
                  <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>
                </button>
              </div>
            </div>
            <div class="ord-assign__targets">
              <button
                v-for="f in families.filter((n) => n !== r.line.family)"
                :key="f"
                type="button"
                class="ord-assign__target"
                :style="{ borderColor: familyColor(f), color: familyColor(f) }"
                :data-testid="`assign-to-${f}`"
                @click="pickTarget(r.line, f)"
              >
                <span class="ord-dot10" :style="{ background: familyColor(f) }" />{{ familyLabel(f) }}
              </button>
              <button type="button" class="ord-assign__new" data-testid="assign-new" @click="pickNew(r.line)">{{ t('orders.review.newFamily') }}</button>
            </div>
          </div>
        </div>
      </section>

      <label class="ord-field" :class="{ 'ord-field--small': wide }">{{ t('orders.review.roundNote') }}
        <input :value="draft.note" type="text" :maxlength="NOTE_MAX" :placeholder="t('orders.review.roundNotePh')" data-testid="round-note" @input="emit('note', $event.target.value)">
      </label>

      <section class="ord-totals" :class="{ 'ord-totals--wide': wide }" :aria-label="t('orders.review.totals')" data-testid="totals">
        <div class="ord-totals__row"><span>{{ t('orders.review.thisRound') }}</span><strong data-testid="total-round">{{ money(round) }}</strong></div>
        <div v-for="g in familyTotals" :key="g.n" class="ord-totals__fam" data-testid="total-family">
          <span><span class="ord-dot10" :style="{ background: familyColor(g.n) }" />{{ t('orders.family.name', { label: familyLabel(g.n) }) }}</span><strong>{{ money(g.total) }}</strong>
        </div>
        <div class="ord-totals__row"><span>{{ t('orders.review.already') }}</span><strong data-testid="total-already">{{ money(order.total) }}</strong></div>
        <div class="ord-totals__big"><span>{{ t('orders.review.newTotal') }}</span><span data-testid="total-new">{{ money(newTotal) }}</span></div>
        <div class="ord-totals__row"><span>{{ t('orders.review.paidDue', { paid: money(order.paid) }) }}</span><strong class="ord-totals__due" data-testid="total-due">{{ money(stillDue) }}</strong></div>
      </section>

      <button v-if="!wide" type="button" class="ord-addmore" data-testid="add-more" @click="emit('menu')">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14" /></svg>{{ t('orders.review.addMore') }}
      </button>
    </div>

    <div class="ord-review__foot">
      <p v-if="message" class="ord-review__message" role="alert" data-testid="review-message">{{ message }}</p>
      <button type="button" class="ord-primary ord-send" :disabled="!canSend" data-testid="send" @click="emit('send')">
        <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M4 12l16-8-6 16-2.5-6.5z" /></svg>{{ sendLabel }}
      </button>
    </div>
  </div>
</template>
