<script setup>
import { t } from '../../lib/i18n.js'
import { money0 } from './dashboard.js'

/** What is selling today: the top items by money, in the payload's order. Quantity hides on a phone (the CSS). */
defineProps({ items: { type: Array, required: true } })
</script>

<template>
  <section class="bo-db-card bo-db-top" :aria-label="t('dashboard.top.title')">
    <div class="bo-db-card__head bo-db-top__head">
      <h2 class="bo-db-card__title">{{ t('dashboard.top.title') }}</h2>
      <span class="bo-db-card__note bo-db-top__note">{{ t('dashboard.top.note') }}</span>
      <a class="bo-db-card__aside bo-db-link" href="/admin/reports" data-test="all-reports">{{ t('dashboard.top.all') }}</a>
    </div>
    <p v-if="!items.length" class="bo-db-empty bo-db-empty--row" data-test="empty">{{ t('dashboard.top.empty') }}</p>
    <div v-for="item in items" :key="item.rank" class="bo-db-sell" data-test="item">
      <span class="bo-db-sell__rank" data-test="rank">{{ item.rank }}</span>
      <span class="bo-db-sell__main">
        <span class="bo-db-sell__name" data-test="name">{{ item.name }}</span>
        <span class="bo-db-sell__cat" data-test="category">{{ item.category }}</span>
      </span>
      <span class="bo-db-sell__qty" data-test="qty">{{ t('dashboard.top.qty', { n: item.quantity }) }}</span>
      <span class="bo-db-sell__money" data-test="money">{{ money0(item.money) }}</span>
    </div>
  </section>
</template>
