<script setup>
import { computed } from 'vue'
import { plural, t } from '../../lib/i18n.js'
import { count, money, money0 } from './dashboard.js'

/**
 * "Right now": four live rows, always all four, each quiet (a neutral badge and a plain sentence) when its count is
 * zero. A printer count above zero is the one red row. No delivery: the restaurant has none.
 */
const props = defineProps({ rightNow: { type: Object, required: true } })

const rows = computed(() => {
  const r = props.rightNow
  const res = r.reservations
  const tables = r.openTables
  const takeAway = r.takeAway
  const printers = r.printersOffline.count
  return [
    {
      key: 'tables',
      href: '/orders-app/',
      count: tables.count,
      tone: 'green',
      title: t('dashboard.now.tables.title'),
      sub: tables.count > 0 ? plural('dashboard.now.tables.sub', tables.guests) : t('dashboard.now.tables.none'),
      value: tables.count > 0 ? t('dashboard.now.tables.value', { total: money0(tables.total) }) : '',
    },
    {
      key: 'reservations',
      href: '/reservations-app/',
      count: res.count,
      tone: 'blue',
      title: t('dashboard.now.reservations.title'),
      sub: res.count === 0
        ? t('dashboard.now.reservations.none')
        : res.next
          ? t('dashboard.now.reservations.next', { time: res.next.time, name: res.next.name, size: res.next.size })
          : plural('dashboard.now.reservations.later', res.count),
      value: res.count > 0 ? plural('dashboard.now.reservations.value', res.guests) : '',
    },
    {
      key: 'takeaway',
      href: '/take-out/',
      count: takeAway.count,
      tone: 'amber',
      title: t('dashboard.now.takeAway.title'),
      sub: takeAway.count > 0 ? t('dashboard.now.takeAway.sub') : t('dashboard.now.takeAway.none'),
      value: takeAway.count > 0 ? money(takeAway.total) : '',
    },
    {
      key: 'printers',
      href: '/admin/printers',
      count: printers,
      tone: printers > 0 ? 'red' : 'green',
      title: t('dashboard.now.printers.title'),
      sub: printers > 0 ? t('dashboard.now.printers.sub') : t('dashboard.now.printers.none'),
      value: printers > 0 ? t('dashboard.now.printers.value') : '',
    },
  ]
})
</script>

<template>
  <section class="bo-db-card bo-db-now" :aria-label="t('dashboard.now.title')">
    <h2 class="bo-db-card__title bo-db-now__title">{{ t('dashboard.now.title') }}</h2>
    <a v-for="r in rows" :key="r.key" class="bo-db-live" :href="r.href" :data-test="`row-${r.key}`">
      <span class="bo-db-live__badge" :class="`is-${r.count > 0 ? r.tone : 'none'}`" data-test="badge">{{ count(r.count) }}</span>
      <span class="bo-db-live__text">
        <span class="bo-db-live__title">{{ r.title }}</span>
        <span class="bo-db-live__sub" data-test="sub">{{ r.sub }}</span>
      </span>
      <span v-if="r.value" class="bo-db-live__value" :class="{ 'is-red': r.tone === 'red' }" data-test="value">{{ r.value }}</span>
    </a>
  </section>
</template>
