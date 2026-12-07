<script setup>
import { BoDrawer } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { money } from './shoppingLists.js'

const props = defineProps({
  listId: { type: String, required: true },
  detail: { type: Object, default: null },
  loading: { type: Boolean, default: false },
})
const emit = defineEmits(['close'])
</script>

<template>
  <BoDrawer :open="true" :title="detail ? detail.dateLabel : `#${listId}`" :kicker="t('shoppingLists.drawer.kicker')" @close="emit('close')">
    <p v-if="!detail && loading" class="sl-note" data-test="drawer-loading">{{ t('shoppingLists.drawer.loading') }}</p>
    <p v-else-if="!detail" class="sl-note" role="alert" data-test="drawer-error">{{ t('shoppingLists.drawer.error') }}</p>
    <template v-else>
      <p v-if="detail.notes" class="sl-notes" data-test="notes">{{ detail.notes }}</p>
      <p v-if="!detail.groups.length" class="sl-note" data-test="drawer-empty">{{ t('shoppingLists.drawer.empty') }}</p>
      <section v-for="g in detail.groups" :key="g.supplierId ?? 'none'" class="sl-group" data-test="group">
        <div class="sl-grouphead">
          <span class="sl-h">{{ g.supplierName }}</span>
          <span class="sl-subtotal" data-test="subtotal">{{ money(g.subtotal) }}</span>
        </div>
        <div class="sl-lines">
          <div v-for="(l, i) in g.items" :key="i" class="sl-line" data-test="line">
            <span class="sl-qty">{{ l.quantity }} {{ l.unit }}</span>
            <span class="sl-name"><span>{{ l.name }}</span><span v-if="l.note" class="sl-linenote">{{ l.note }}</span></span>
            <span class="sl-unitcost" data-test="unitcost">{{ money(l.unitCost) }}</span>
            <span class="sl-right" data-test="linetotal">{{ money(l.lineTotal) }}</span>
          </div>
        </div>
      </section>
      <div class="sl-total" data-test="total">
        <span>{{ t('shoppingLists.drawer.total') }}</span>
        <span class="sl-right">{{ money(detail.total) }}</span>
      </div>
      <p v-if="detail.hasUnknown" class="sl-unknown" data-test="unknown-hint">{{ t('shoppingLists.drawer.unknownHint') }}</p>
    </template>
    <template #footer>
      <button type="button" class="bo-btn" data-test="close" @click="emit('close')">{{ t('shoppingLists.drawer.close') }}</button>
    </template>
  </BoDrawer>
</template>
