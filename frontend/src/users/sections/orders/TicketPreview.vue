<script setup>
import { t } from '../../lib/i18n.js'
import { money } from './labels.js'

// The on-screen rendering of a `billTicket.ticketsFor` model — the same rows `drawBill` paints, in the same order.
defineProps({
  ticket: { type: Object, required: true },
  siteName: { type: String, default: '' },
  wide: { type: Boolean, default: false },
})
</script>

<template>
  <div class="ord-pb__ticket" :class="{ 'ord-pb__ticket--wide': wide }" :aria-label="t('orders.bill.previewAria')" data-testid="ticket-preview">
    <div v-if="siteName" class="ord-pb__tcenter ord-pb__tsite">{{ siteName }}</div>
    <div class="ord-pb__tcenter ord-pb__tstrong">{{ t('orders.ticket.heading') }}</div>
    <div class="ord-pb__trule" />
    <div class="ord-pb__tpair"><span data-testid="ticket-title">{{ ticket.title }}</span><span>{{ ticket.date }}</span></div>
    <div class="ord-pb__tpair ord-pb__tmuted"><span>{{ ticket.waiter ? t('orders.ticket.waiter', { name: ticket.waiter }) : '' }}</span><span>{{ ticket.time }}</span></div>
    <div v-if="ticket.guestsLine" class="ord-pb__tmuted">{{ ticket.guestsLine }}</div>
    <div class="ord-pb__trule" />
    <template v-for="(b, bi) in ticket.blocks" :key="bi">
      <div v-if="b.heading" class="ord-pb__thead" data-testid="ticket-heading">{{ b.heading }}</div>
      <div v-for="(ln, li) in b.lines" :key="li" class="ord-pb__titem" data-testid="ticket-line"><span>{{ ln.qty }}×</span><span>{{ ln.name }}</span><span>{{ money(ln.total) }}</span></div>
      <div v-if="b.subtotal != null" class="ord-pb__tpair ord-pb__tmuted" data-testid="ticket-subtotal"><span>{{ b.subtotalLabel }}</span><span>{{ money(b.subtotal) }}</span></div>
    </template>
    <div class="ord-pb__trule" />
    <div class="ord-pb__tpair ord-pb__ttotal"><span>{{ t('orders.ticket.total') }}</span><span data-testid="ticket-total">{{ money(ticket.total) }}</span></div>
    <div v-for="(p, pi) in ticket.payments" :key="`p${pi}`" class="ord-pb__tpair ord-pb__tmuted" data-testid="ticket-payment"><span>{{ t('orders.ticket.paidLine', { label: p.label, time: p.time }) }}</span><span>−{{ money(p.amount) }}</span></div>
    <div v-if="ticket.toPay != null && ticket.toPay > 0" class="ord-pb__tpair ord-pb__tstrong" data-testid="ticket-topay"><span>{{ t('orders.ticket.toPay') }}</span><span>{{ money(ticket.toPay) }}</span></div>
    <div v-else-if="ticket.toPay != null" class="ord-pb__tcenter ord-pb__tstrong" data-testid="ticket-topay">{{ t('orders.ticket.paidInFull') }}</div>
    <div class="ord-pb__trule" />
    <div v-for="(f, fi) in ticket.footer" :key="`f${fi}`" class="ord-pb__tcenter ord-pb__tmuted">{{ f }}</div>
  </div>
  <div class="ord-pb__tear" :class="{ 'ord-pb__tear--wide': wide }" aria-hidden="true" />
</template>
