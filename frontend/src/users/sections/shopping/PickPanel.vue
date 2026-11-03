<script setup>
import { computed, ref } from 'vue'
import { t, plural } from '../../lib/i18n.js'
import { qty, searchKey } from './format.js'

const props = defineProps({
  catalogue: { type: Array, default: () => [] },
  /** supply id -> the quantity on the list */
  quantities: { type: Object, default: () => ({}) },
  /** how many items the list holds */
  count: { type: Number, default: 0 },
  layout: { type: String, default: 'phone' },
})
const emit = defineEmits(['set', 'done'])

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
      const supplier = s.preferredSupplierName || t('shopping.noSupplier')
      if (searching.value && !searchKey(`${s.name} ${group.groupName} ${s.preferredSupplierName || ''}`).includes(needle)) continue
      out.push({ ...s, quantity: props.quantities[s.id] || 0, sub: searching.value ? `${supplier} · ${group.groupName}` : supplier })
    }
  }
  return out
})
const countText = computed(() => plural('shopping.inList', props.count))
</script>

<template>
  <section class="sh-pick" :class="`sh-pick--${layout}`" data-testid="pick-panel" :aria-label="t('shopping.pick.title')">
    <div class="sh-pick__head">
      <div v-if="layout === 'phone'" class="sh-pick__title">
        <button type="button" class="sh-round" data-testid="back" :aria-label="t('shopping.pick.back')" @click="emit('done')">‹</button>
        <div class="sh-pick__titletext">
          <h1>{{ t('shopping.pick.title') }}</h1>
          <span data-testid="pick-count">{{ countText }}</span>
        </div>
      </div>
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
    </div>

    <div class="sh-pick__rows">
      <div v-for="row in rows" :key="row.id" class="sh-prow" :class="{ 'sh-prow--in': row.quantity > 0 }" :data-supply="row.id">
        <button type="button" class="sh-prow__name" data-testid="pick-name-button" @click="emit('set', row.id, row.quantity + 1)">
          <span class="sh-row__name" data-testid="pick-name">{{ row.name }}</span>
          <span class="sh-row__sub">{{ row.sub }}</span>
        </button>
        <span v-if="row.quantity > 0" class="sh-stepper sh-stepper--pick">
          <button type="button" class="sh-stepper__btn" :aria-label="t('shopping.qty.less')" @click="emit('set', row.id, row.quantity - 1)">−</button>
          <span class="sh-stepper__qty" data-testid="qty">{{ qty(row.quantity) }} {{ row.unit }}</span>
          <button type="button" class="sh-stepper__btn" :aria-label="t('shopping.qty.more')" @click="emit('set', row.id, row.quantity + 1)">+</button>
        </span>
        <button v-else type="button" class="sh-add" data-testid="add" :aria-label="t('shopping.pick.add', { name: row.name })" @click="emit('set', row.id, 1)">+</button>
      </div>
      <span v-if="rows.length === 0" class="sh-pick__empty" data-testid="pick-empty">{{ t('shopping.pick.empty') }}</span>
    </div>

    <div v-if="layout === 'phone'" class="sh-pick__foot">
      <button type="button" class="sh-primary" data-testid="done" @click="emit('done')">{{ t('shopping.pick.done', { count: countText }) }}</button>
    </div>
  </section>
</template>
