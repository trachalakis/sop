<script setup>
import { computed, onBeforeUnmount, onMounted } from 'vue'
import OrderTab from './OrderTab.vue'
import HistoryTab from './HistoryTab.vue'
import SentView from './SentView.vue'
import { useStaffOrders } from './useStaffOrders.js'
import { useUrlState } from '../../lib/urlState.js'
import { siteNameOf } from '../../lib/labels.js'
import { t } from '../../lib/i18n.js'
import './staff-orders.css'

// My orders (design/07-employee-apps/StaffOrders.dc.html): one phone screen, two tabs. The Order tab is the empty URL
// state; `?tab=history` the history, `&month=YYYY-MM` the month opened there.
const props = defineProps({
  serverNow: { type: String, required: true },
  user: { type: Object, default: () => ({ name: '' }) },
  menu: { type: Object, default: () => ({ sections: [] }) },
  printers: { type: Array, default: () => [] },
  thisMonth: { type: Object, required: true },
  months: { type: Array, default: () => [] },
  allTime: { type: Object, default: () => ({ total: 0, since: null }) },
})

const s = useStaffOrders(props)
onMounted(s.start)
onBeforeUnmount(s.stop)

const url = useUrlState(['tab', 'month'])
const tab = computed(() => (url.tab.value === 'history' ? 'history' : 'order'))
function pick(name) {
  if (name === 'history') {
    url.tab.value = 'history'
  } else {
    url.tab.value = null
    url.month.value = null
    s.backToMenu()
  }
}
function seeHistory() {
  s.backToMenu()
  pick('history')
}

const site = siteNameOf()
const kicker = site ? t('staffOrders.kicker', { site }) : t('staffOrders.kickerNoSite')
const tabs = computed(() => [
  { key: 'order', label: t('staffOrders.tabs.order') },
  { key: 'history', label: t('staffOrders.tabs.history') },
])
</script>

<template>
  <div class="so-app">
    <header class="so-top">
      <div class="so-top__row">
        <div class="so-top__text">
          <span class="so-top__kicker" data-testid="kicker">{{ kicker }}</span>
          <h1>{{ t('staffOrders.title') }}</h1>
        </div>
        <a href="/users-app/" class="so-top__apps" :aria-label="t('staffOrders.allApps')" data-testid="all-apps">
          <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5" /><rect x="14" y="3" width="7" height="7" rx="1.5" /><rect x="3" y="14" width="7" height="7" rx="1.5" /><rect x="14" y="14" width="7" height="7" rx="1.5" /></svg>
        </a>
      </div>
      <div role="tablist" :aria-label="t('staffOrders.tabs.label')" class="so-tabs">
        <button
          v-for="x in tabs"
          :key="x.key"
          type="button"
          role="tab"
          class="so-tab"
          :class="{ 'so-tab--on': tab === x.key }"
          :aria-selected="tab === x.key ? 'true' : 'false'"
          :data-testid="`tab-${x.key}`"
          @click="pick(x.key)"
        >{{ x.label }}</button>
      </div>
    </header>

    <div v-if="s.toast.value" class="so-toast" :class="`so-toast--${s.toast.value.tone}`" role="status" data-testid="toast">{{ s.toast.value.text }}</div>

    <template v-if="tab === 'order'">
      <SentView
        v-if="s.view.value === 'sent' && s.sent.value"
        :order="s.sent.value"
        :print-state="s.printState.value"
        :failures="s.failures.value"
        @again="s.backToMenu"
        @history="seeHistory"
        @dismiss="s.dismiss"
      />
      <OrderTab v-else :s="s" />
    </template>
    <HistoryTab
      v-else
      :this-month="s.data.value.thisMonth"
      :months="s.data.value.months"
      :all-time="s.data.value.allTime"
      :month="url.month.value"
      @month="url.month.value = $event"
    />
  </div>
</template>
