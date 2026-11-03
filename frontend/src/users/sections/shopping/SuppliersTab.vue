<script setup>
import { t, plural } from '../../lib/i18n.js'

// Read only: suppliers are owned by the back office (`/admin/suppliers`). Contact details are here so the person at the
// market can ring one; what to order from whom is decided on the Supplies side.
defineProps({
  suppliers: { type: Array, default: () => [] },
})

const clean = (v) => String(v ?? '').trim()
const tel = (phone) => `tel:${clean(phone).replace(/[^\d+]/g, '')}`
const days = (s) =>
  s.deliveryDays?.length
    ? t('shopping.suppliersTab.delivers', { days: s.deliveryDays.map((d) => t(`shopping.weekdays.${d}`)).join(', ') })
    : t('shopping.suppliersTab.noDelivery')
const preferred = (s) => (s.preferredCount > 0 ? plural('shopping.suppliersTab.preferredFor', s.preferredCount) : t('shopping.suppliersTab.notPreferred'))
</script>

<template>
  <section class="sh-browse" data-testid="tab-suppliers" :aria-label="t('shopping.tabs.suppliers')">
    <div class="sh-browse__head">
      <p class="sh-browse__hint">{{ t('shopping.suppliersTab.readOnly') }}</p>
    </div>
    <div class="sh-browse__body">
      <article v-for="s in suppliers" :key="s.id" class="sh-card" :data-supplier="s.id">
        <div class="sh-card__top">
          <span class="sh-card__name" data-testid="supplier-name">{{ s.name }}</span>
        </div>
        <span v-if="clean(s.contact)" class="sh-card__line" data-testid="supplier-contact">{{ clean(s.contact) }}</span>
        <a v-if="clean(s.phone)" class="sh-card__line sh-card__link" data-testid="supplier-phone" :href="tel(s.phone)">{{ clean(s.phone) }}</a>
        <a v-if="clean(s.email)" class="sh-card__line sh-card__link" data-testid="supplier-email" :href="`mailto:${clean(s.email)}`">{{ clean(s.email) }}</a>
        <span class="sh-card__line sh-card__line--dim" data-testid="supplier-days">{{ days(s) }}</span>
        <span v-if="clean(s.note)" class="sh-card__line sh-card__line--dim" data-testid="supplier-note">{{ clean(s.note) }}</span>
        <span class="sh-card__line sh-card__line--dim" data-testid="supplier-preferred">{{ preferred(s) }}</span>
      </article>
      <p v-if="suppliers.length === 0" class="sh-browse__empty" data-testid="empty">{{ t('shopping.suppliersTab.empty') }}</p>
    </div>
  </section>
</template>
