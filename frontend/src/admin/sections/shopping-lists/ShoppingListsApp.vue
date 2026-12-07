<script setup>
import { t } from '../../lib/i18n.js'
import { BoToast } from '../../components/index.js'
import { useShoppingLists } from './useShoppingLists.js'
import { costText, moreLabel, shownNote } from './shoppingLists.js'
import ListDrawer from './ListDrawer.vue'

const props = defineProps({ rows: Array, total: Number, limit: Number, offset: Number })
const s = useShoppingLists(props)
</script>

<template>
  <div class="sl-page">
    <header class="sl-head">
      <h1>{{ t('shoppingLists.title') }}</h1>
      <p class="sl-lede">{{ t('shoppingLists.lede') }}</p>
    </header>
    <div class="sl-body">
      <div class="sl-card">
        <div class="sl-cardhead">
          <span class="sl-shown" data-test="shown">{{ shownNote(s.rows.value.length, s.total.value) }}</span>
        </div>
        <p v-if="s.failed.value" class="sl-note" role="alert" data-test="failed">{{ t('shoppingLists.failed') }}</p>
        <div v-if="s.rows.value.length" class="sl-table">
          <div class="sl-thead sl-grid">
            <span>{{ t('shoppingLists.cols.date') }}</span>
            <span class="sl-right">{{ t('shoppingLists.cols.items') }}</span>
            <span class="sl-right">{{ t('shoppingLists.cols.cost') }}</span>
          </div>
          <button v-for="r in s.rows.value" :key="r.id" type="button" class="sl-row sl-grid" data-test="row"
            @click="s.openList(r.id)">
            <span class="sl-date" data-test="date">{{ r.dateLabel }}</span>
            <span class="sl-right" data-test="items">{{ r.itemCount }}</span>
            <span class="sl-right sl-cost" data-test="cost">{{ costText(r.totalCost, r.hasUnknown) }}</span>
          </button>
        </div>
        <div v-else class="sl-empty" data-test="empty">{{ t('shoppingLists.empty') }}</div>
        <div v-if="s.hasMore.value" class="sl-more">
          <button type="button" class="bo-btn" data-test="more" :disabled="s.loading.value" @click="s.showMore()">
            {{ moreLabel(s.total.value, s.rows.value.length, s.limit.value || undefined) }}</button>
        </div>
      </div>
    </div>
    <ListDrawer v-if="s.listId.value" :list-id="s.listId.value" :detail="s.detail.value" :loading="s.detailLoading.value"
      @close="s.closeList" />
    <BoToast />
  </div>
</template>
