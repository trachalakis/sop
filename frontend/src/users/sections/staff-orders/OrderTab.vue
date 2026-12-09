<script setup>
import { computed, ref } from 'vue'
import OptionsSheet from '../../components/OptionsSheet.vue'
import PrintFailures from '../../components/PrintFailures.vue'
import { opensSheet, plainLineOf, configuredLinesOf, lineTotalOf } from './cart.js'
import { NOTE_MAX } from '../../lib/orderLines.js'
import { money } from '../../lib/labels.js'
import { monthName } from '../../lib/format.js'
import { t, plural } from '../../lib/i18n.js'

// The Order tab: this month's strip, the Stuff menu by section (staff price only), the cart's bottom bar. A plain item
// is added with a tap and counted with the − / qty / + stepper on its row; an item with option groups, or sold by
// weight, opens the shared options sheet, and each save is a line of its own, listed under the item's row (tap to
// change it, × to remove it).
const props = defineProps({
  s: { type: Object, required: true }, // useStaffOrders()
})

const s = props.s
const data = computed(() => s.data.value)
const cart = computed(() => s.cart.value)
const locked = computed(() => s.locked.value)

const strip = computed(() => {
  const m = data.value.thisMonth
  return t('staffOrders.strip', { month: monthName(m.key), orders: plural('staffOrders.count', m.orders), total: money(m.total) })
})

const sections = computed(() => (data.value.menu.sections || []).filter((sec) => (sec.items || []).length))

function optionText(item, line) {
  const picked = new Set(line.choiceIds.map(String))
  const parts = []
  if (line.weight != null) parts.push(t('staffOrders.grams', { n: line.weight }))
  for (const g of item.optionGroups || []) for (const c of g.choices || []) if (picked.has(String(c.id))) parts.push(c.name)
  if (line.note) parts.push(line.note)
  return parts.join(', ')
}

const rows = (section) => section.items.map((item) => {
  const plain = plainLineOf(cart.value, item)
  const configured = configuredLinesOf(cart.value, item).map((line) => ({
    line,
    text: optionText(item, line),
    total: lineTotalOf(line, s.index.value),
    error: s.lineErrors.value[line.key] || '',
  }))
  return {
    item,
    sheet: opensSheet(item),
    plain,
    configured,
    inCart: Boolean(plain) || configured.length > 0,
    error: plain ? s.lineErrors.value[plain.key] || '' : '',
  }
})

const sheet = ref(null) // { item, section, mode, key, initial }
function tap(item, section) {
  if (locked.value || item.outOfStock) return
  if (opensSheet(item)) sheet.value = { item, section, mode: 'add', key: null, initial: null }
  else s.add(item)
}
function editLine(item, section, line) {
  if (locked.value) return
  sheet.value = { item, section, mode: 'edit', key: line.key, initial: { quantity: line.quantity, hold: false, note: line.note, weight: line.weight, choiceIds: line.choiceIds } }
}
function saveSheet(value) {
  const sh = sheet.value
  if (!sh) return
  const { quantity, note, weight, choiceIds } = value
  if (sh.mode === 'edit') s.updateLine(sh.key, { quantity, note, weight, choiceIds })
  else s.addConfigured(sh.item, { quantity, note, weight, choiceIds })
  sheet.value = null
}

const cartLine = computed(() => plural('staffOrders.cart.line', s.summary.value.count, { list: s.summary.value.parts.join(', ') }))
const full = computed(() => s.count.value > 0)
</script>

<template>
  <div class="so-order" :class="{ 'so-order--full': full }" data-testid="order-tab">
    <div class="so-scroll">
      <div class="so-strip" data-testid="month-strip">
        <span class="so-strip__main">{{ strip }}</span>
        <span class="so-strip__note">{{ t('staffOrders.soFar') }}</span>
      </div>

      <PrintFailures v-if="s.failures.value.length" :failures="s.failures.value" @dismiss="s.dismiss" />

      <p v-if="!sections.length" class="so-empty" data-testid="menu-empty">{{ t('staffOrders.menu.empty') }}</p>

      <template v-for="section in sections" :key="section.id">
        <span class="so-heading" data-testid="section-name">{{ section.name }}</span>
        <section class="so-card" :aria-label="section.name" data-testid="section">
          <template v-for="r in rows(section)" :key="r.item.id">
            <div class="so-item" :class="{ 'so-item--in': r.inCart, 'so-item--out': r.item.outOfStock }" data-testid="item">
              <button type="button" class="so-item__main" :disabled="r.item.outOfStock || locked" data-testid="item-name" @click="tap(r.item, section)">
                <span class="so-item__name">{{ r.item.name }}</span>
                <span class="so-item__sub">
                  <span class="so-item__price" data-testid="item-price">{{ money(r.item.price) }}<template v-if="r.item.priceUnit === 'kg'">{{ t('staffOrders.perKg') }}</template></span>
                  <span v-if="r.item.outOfStock" class="so-item__tag" data-testid="out-of-stock">{{ t('staffOrders.menu.outOfStock') }}</span>
                </span>
              </button>
              <span v-if="r.plain" class="so-step" data-testid="stepper">
                <button type="button" :disabled="locked" :aria-label="t('staffOrders.menu.less', { name: r.item.name })" data-testid="less" @click="s.less(r.item)">−</button>
                <span class="so-step__qty" data-testid="qty">{{ r.plain.quantity }}</span>
                <button type="button" :disabled="locked" :aria-label="t('staffOrders.menu.more', { name: r.item.name })" data-testid="more" @click="s.add(r.item)">+</button>
              </span>
              <button
                v-else
                type="button"
                class="so-add"
                :disabled="r.item.outOfStock || locked"
                :aria-label="t(r.sheet ? 'staffOrders.menu.options' : 'staffOrders.menu.add', { name: r.item.name })"
                data-testid="add"
                @click="tap(r.item, section)"
              >+</button>
            </div>
            <p v-if="r.error" class="so-line-error" role="alert" data-testid="line-error">{{ r.error }}</p>
            <div v-for="c in r.configured" :key="c.line.key" class="so-cline" data-testid="configured-line">
              <button type="button" class="so-cline__main" :disabled="locked" :aria-label="t('staffOrders.menu.edit', { name: r.item.name })" data-testid="edit-line" @click="editLine(r.item, section, c.line)">
                <span class="so-cline__qty">{{ c.line.quantity }}×</span>
                <span class="so-cline__text">{{ c.text || r.item.name }}</span>
                <span class="so-cline__total">{{ money(c.total) }}</span>
              </button>
              <button type="button" class="so-cline__remove" :disabled="locked" :aria-label="t('staffOrders.menu.remove', { name: r.item.name })" data-testid="remove-line" @click="s.removeLine(c.line.key)">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18" /></svg>
              </button>
              <p v-if="c.error" class="so-line-error so-line-error--c" role="alert" data-testid="line-error">{{ c.error }}</p>
            </div>
          </template>
        </section>
      </template>
      <span class="so-foot">{{ t('staffOrders.menu.footnote') }}</span>
    </div>

    <div class="so-bar" data-testid="bar">
      <span v-if="!full" class="so-bar__empty" data-testid="cart-empty">{{ t('staffOrders.cart.empty') }}</span>
      <template v-else>
        <label class="so-note">{{ t('staffOrders.cart.note') }}
          <input :value="cart.note" type="text" :maxlength="NOTE_MAX" :disabled="locked" :placeholder="t('staffOrders.cart.notePh')" data-testid="note" @input="s.setNote($event.target.value)">
        </label>
        <div class="so-bar__line">
          <span class="so-bar__summary" data-testid="cart-line">{{ cartLine }}</span>
          <button type="button" class="so-bar__clear" :disabled="locked" data-testid="clear" @click="s.clearCart">{{ t('staffOrders.cart.clear') }}</button>
        </div>
        <p v-if="s.inDoubt.value" class="so-doubt" role="alert" data-testid="in-doubt">{{ t('staffOrders.cart.doubt') }}</p>
        <button type="button" class="so-send" :disabled="s.sending.value" data-testid="send" @click="s.send">
          <template v-if="s.sending.value">{{ t('staffOrders.cart.sending') }}</template>
          <template v-else-if="s.inDoubt.value">{{ t('staffOrders.cart.retry', { total: money(s.total.value) }) }}</template>
          <template v-else>{{ t('staffOrders.cart.send', { total: money(s.total.value) }) }}</template>
        </button>
      </template>
    </div>

    <OptionsSheet
      v-if="sheet"
      :item="sheet.item"
      :section-name="sheet.section.name"
      :kicker="sheet.section.name"
      :timing="false"
      :mode="sheet.mode"
      :initial="sheet.initial"
      @save="saveSheet"
      @close="sheet = null"
    />
  </div>
</template>
