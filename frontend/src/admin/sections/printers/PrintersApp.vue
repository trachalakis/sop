<script setup>
import { BoHeader, BoToast, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { usePrinters } from './usePrinters.js'
import PrinterCard from './PrinterCard.vue'
import PrinterDrawer from './PrinterDrawer.vue'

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
 * Task 9 adds the routing matrix as a second tab around this body; there is one tab today, and one tab is not a tab.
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
</script>

<template>
  <BoHeader :title="t('printers.title')" :summary="summary">
    <template #actions>
      <button type="button" class="bo-btn bo-btn--outline" data-test="refresh" :disabled="loading" @click="reload">{{ t('printers.refresh') }}</button>
      <button type="button" class="bo-btn bo-btn--primary" data-test="add" :disabled="busy" @click="startAdd">
        <BoIcon name="plus" :size="16" />{{ t('printers.add') }}
      </button>
    </template>
  </BoHeader>

  <div class="bo-page">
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
