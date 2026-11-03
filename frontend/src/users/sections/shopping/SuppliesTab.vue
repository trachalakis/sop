<script setup>
import { computed, ref } from 'vue'
import { t } from '../../lib/i18n.js'
import { euros, searchKey } from './format.js'

// Read only: the catalogue is owned by the back office (`/admin/supplies`), and a phone in the kitchen is a place to look
// something up (who supplies this, what did it last cost), not to change it.
const props = defineProps({
  catalogue: { type: Array, default: () => [] },
})

const query = ref('')
const picked = ref(null)
const searching = computed(() => query.value.trim() !== '')
const activeGroup = computed(() => (props.catalogue.some((g) => g.groupId === picked.value) ? picked.value : props.catalogue[0]?.groupId ?? null))

const rows = computed(() => {
  const needle = searchKey(query.value.trim())
  const out = []
  for (const group of props.catalogue) {
    if (!searching.value && group.groupId !== activeGroup.value) continue
    for (const s of group.supplies) {
      if (searching.value && !searchKey(`${s.name} ${group.groupName} ${s.preferredSupplierName || ''}`).includes(needle)) continue
      out.push({ ...s, groupName: group.groupName })
    }
  }
  return out
})
const price = (s) => (s.lastPrice > 0 ? t('shopping.suppliesTab.lastPrice', { price: euros(s.lastPrice), unit: s.unit }) : t('shopping.suppliesTab.noPrice'))
const alternates = (s) => (s.alternates?.length ? t('shopping.suppliesTab.alternates', { names: s.alternates.join(', ') }) : t('shopping.suppliesTab.noAlternates'))
</script>

<template>
  <section class="sh-browse" data-testid="tab-supplies" :aria-label="t('shopping.tabs.supplies')">
    <div class="sh-browse__head">
      <input v-model="query" class="sh-search" data-testid="search" type="search" :placeholder="t('shopping.pick.search')" :aria-label="t('shopping.pick.search')">
      <div class="sh-chips" role="group" :aria-label="t('shopping.pick.categories')">
        <button
          v-for="group in catalogue"
          :key="group.groupId"
          type="button"
          class="sh-chip"
          data-testid="cat"
          :aria-pressed="!searching && group.groupId === activeGroup ? 'true' : 'false'"
          @click="picked = group.groupId; query = ''"
        >{{ group.groupName }}</button>
      </div>
      <p class="sh-browse__hint">{{ t('shopping.suppliesTab.readOnly') }}</p>
    </div>

    <div class="sh-browse__body">
      <article v-for="s in rows" :key="s.id" class="sh-card" :data-supply="s.id">
        <div class="sh-card__top">
          <span class="sh-card__name" data-testid="supply-name">{{ s.name }}</span>
          <span class="sh-card__tag">{{ s.unit }}</span>
        </div>
        <span class="sh-card__line" :class="{ 'sh-card__line--warn': s.preferredSupplierId == null }" data-testid="supply-supplier">{{ s.preferredSupplierName || t('shopping.noSupplier') }}</span>
        <span class="sh-card__line sh-card__line--dim" data-testid="supply-price">{{ price(s) }}</span>
        <span v-if="s.note" class="sh-card__line sh-card__line--dim" data-testid="supply-note">{{ s.note }}</span>
        <span class="sh-card__line sh-card__line--dim" data-testid="supply-alternates">{{ alternates(s) }}</span>
        <span v-if="searching" class="sh-card__line sh-card__line--dim">{{ s.groupName }}</span>
      </article>
      <p v-if="rows.length === 0" class="sh-browse__empty" data-testid="empty">{{ t('shopping.pick.empty') }}</p>
    </div>
  </section>
</template>
