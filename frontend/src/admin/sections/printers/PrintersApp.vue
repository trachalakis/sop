<script setup>
import { computed } from 'vue'
import { BoHeader, BoTabs, BoToast, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { useUrlState } from '../../lib/urlState.js'
import { usePrinters } from './usePrinters.js'
import PrinterCard from './PrinterCard.vue'
import PrinterDrawer from './PrinterDrawer.vue'
import RoutingMatrix from './RoutingMatrix.vue'

/**
 * The Printers page's shell (spec 2026-10-30-printers-page-design 1.2, 1.8).
 *
 * The props ARE the `GET /admin/api/printers` payload, which `Admin\Printers` embeds, so the first paint and the
 * first read cannot disagree about a single figure.
 *
 * The header counts the four health states and never "N online · M offline": that binary is the anti-goal the status
 * chip was fixed to avoid, and on this install it would read "0 online · 4 offline" about four printers that have
 * never been heard from — which claims each of them was once online.
 *
 * The second tab is the routing matrix, which is **read on demand**: these props are the printers payload and carry
 * no grid, so a page that never leaves tab 1 costs no query. `?tab=` is the only thing the shell owns here --
 * `?printer=` belongs to `usePrinters()` and `?menu=` to the matrix, each written by the thing that knows it.
 */
const props = defineProps({
  printers: { type: Array, required: true },
  endpointKeyed: { type: Boolean, default: false },
})

const {
  printers,
  endpointKeyed,
  summary,
  selected,
  adding,
  busy,
  loading,
  select,
  startAdd,
  close,
  reload,
  create,
  save,
  remove,
  test,
  retry,
  discard,
} = usePrinters(props)

/** `?tab=routing` or nothing: the printers tab is the page's front door, so it leaves no parameter behind. */
const { tab: tabParam } = useUrlState(['tab'])
const tab = computed({
  get: () => (tabParam.value === 'routing' ? 'routing' : 'printers'),
  set: (value) => { tabParam.value = value === 'routing' ? 'routing' : null },
})
const tabs = [
  { id: 'printers', label: t('printers.tabs.printers') },
  { id: 'routing', label: t('printers.tabs.routing') },
]
</script>

<template>
  <BoHeader :title="t('printers.title')" :summary="summary">
    <template v-if="tab === 'printers'" #actions>
      <button type="button" class="bo-btn bo-btn--outline" data-test="refresh" :disabled="loading" @click="reload">{{ t('printers.refresh') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="add" :disabled="busy" @click="startAdd">
        <BoIcon name="plus" :size="16" />{{ t('printers.add') }}
      </button>
    </template>
    <template #below>
      <BoTabs :tabs="tabs" :model-value="tab" @update:model-value="tab = $event" />
    </template>
  </BoHeader>

  <!-- Mounted only while its tab is showing, so the grid is re-read on every entry: routing can also be changed
       from the Menus page, and a cached grid would be the one thing on this screen that could be out of date. -->
  <RoutingMatrix v-if="tab === 'routing'" />

  <div v-else class="bo-page">
    <p class="bo-printers__intro">{{ t('printers.intro') }}</p>

    <div v-if="printers.length" class="bo-printers">
      <PrinterCard
        v-for="printer in printers"
        :key="printer.id"
        :printer="printer"
        :endpoint-keyed="endpointKeyed"
        :busy="busy"
        :on-test="test"
        :on-retry="retry"
        :on-discard="discard"
        @edit="select"
      />
    </div>
    <BoEmpty v-else dashed>{{ t('printers.empty') }}</BoEmpty>
  </div>

  <PrinterDrawer
    v-if="selected || adding"
    :key="selected ? selected.id : 'new'"
    :printer="selected"
    :busy="busy"
    :on-save="save"
    :on-create="create"
    :on-remove="remove"
    @close="close"
  />

  <BoToast />
</template>
