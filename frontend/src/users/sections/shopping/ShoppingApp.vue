<script setup>
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue'
import ListTab from './ListTab.vue'
import PickPanel from './PickPanel.vue'
import SuppliesTab from './SuppliesTab.vue'
import SuppliersTab from './SuppliersTab.vue'
import PrintDialog from './PrintDialog.vue'
import { useShopping } from './useShopping.js'
import { useBreakpoint } from './useBreakpoint.js'
import { t } from '../../lib/i18n.js'
import './shopping.css'

// The payload of GET /shopping-lists-app/api/data, spread by main.js as props.
const props = defineProps({
  activeDate: { type: String, required: true },
  dateLabel: { type: String, default: '' },
  relative: { type: String, default: 'today' },
  serverNow: { type: String, default: '' },
  list: { type: Object, default: () => ({ note: '', entries: [] }) },
  groups: { type: Array, default: () => [] },
  estimateTotal: { type: Number, default: 0 },
  catalogue: { type: Array, default: () => [] },
  suppliers: { type: Array, default: () => [] },
  printers: { type: Array, default: () => [] },
})

const shop = useShopping(props)
const { wide } = useBreakpoint()
onMounted(shop.start)
onBeforeUnmount(shop.stop)

const TAB_KEYS = ['list', 'supplies', 'suppliers']
/** The phone shows the list or the pick panel, never both; the wide layout shows both and ignores this. */
const view = ref('list')
watch(shop.tab, () => { view.value = 'list' })
/** The print dialog, over whichever layout is showing; it only opens from the list. */
const printing = ref(false)
const onPrintToast = ({ text, tone }) => shop.showToast(text, tone)
const picking = computed(() => !wide.value && shop.tab.value === 'list' && view.value === 'pick')

const saveText = computed(() => {
  const state = shop.saveState.value
  if (state === 'pending' || state === 'saving') return t('shopping.save.saving')
  if (state === 'saved') return t('shopping.save.saved')
  if (state === 'error') return t('shopping.save.error')
  return ''
})
</script>

<template>
  <div class="sh-app" :data-layout="wide ? 'wide' : 'phone'">
    <template v-if="!picking">
      <header class="sh-top">
        <a class="sh-top__home" href="/users-app/" :aria-label="t('shopping.home')">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linejoin="round" aria-hidden="true"><rect x="3" y="3" width="7" height="7" rx="1.5"/><rect x="14" y="3" width="7" height="7" rx="1.5"/><rect x="3" y="14" width="7" height="7" rx="1.5"/><rect x="14" y="14" width="7" height="7" rx="1.5"/></svg>
        </a>
        <h1>{{ t('shopping.title') }}</h1>
        <span class="sh-top__save" :class="`sh-top__save--${shop.saveState.value}`" data-testid="save-state" role="status">{{ saveText }}</span>
      </header>
      <div class="sh-tabs" role="tablist" :aria-label="t('shopping.tabs.label')">
        <button
          v-for="key in TAB_KEYS"
          :key="key"
          type="button"
          role="tab"
          class="sh-tab"
          :aria-selected="shop.tab.value === key ? 'true' : 'false'"
          :data-tab="key"
          @click="shop.tab.value = key"
        >{{ t(`shopping.tabs.${key}`) }}</button>
      </div>
    </template>

    <div v-if="shop.toast.value" class="sh-toast" :class="`sh-toast--${shop.toast.value.tone}`" role="status" data-testid="toast">{{ shop.toast.value.text }}</div>

    <div v-if="shop.tab.value === 'list'" class="sh-panes">
      <PickPanel
        v-if="wide || view === 'pick'"
        :catalogue="shop.catalogue.value"
        :quantities="shop.quantities.value"
        :count="shop.itemCount.value"
        :layout="wide ? 'wide' : 'phone'"
        @set="shop.setQuantity"
        @done="view = 'list'"
      />
      <ListTab
        v-if="wide || view === 'list'"
        :date-label="shop.dateLabel.value"
        :relative="shop.relative.value"
        :groups="shop.groups.value"
        :item-count="shop.itemCount.value"
        :supplier-count="shop.supplierCount.value"
        :estimate-total="shop.estimateTotal.value"
        :note="shop.note.value"
        :layout="wide ? 'wide' : 'phone'"
        @set="shop.setQuantity"
        @remove="shop.removeSupply"
        @note="shop.setNote"
        @pick="view = 'pick'"
      >
        <template #actions>
          <button type="button" class="sh-primary sh-primary--print" data-testid="print" :disabled="shop.itemCount.value === 0" @click="printing = true">{{ t('shopping.print') }}</button>
        </template>
      </ListTab>
    </div>
    <SuppliesTab v-else-if="shop.tab.value === 'supplies'" :catalogue="shop.catalogue.value" />
    <SuppliersTab v-else :suppliers="shop.suppliers.value" />

    <PrintDialog
      v-if="printing"
      :printers="shop.printers.value"
      :date-label="shop.dateLabel.value"
      :note="shop.note.value"
      :groups="shop.groups.value"
      :suppliers="shop.suppliers.value"
      :layout="wide ? 'wide' : 'phone'"
      :save-now="shop.saveNow"
      @toast="onPrintToast"
      @close="printing = false"
    />
  </div>
</template>
