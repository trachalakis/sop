<script setup>
import { computed, ref } from 'vue'
import { BoChip, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { errorMessage, foodCostBand, foodCostText, money } from './recipes.js'

const props = defineProps({
  // The open dish's menu items: [{id, name, menuName, price, foodCost}]; foodCost is the server's figure.
  links: { type: Array, required: true },
  // MenuItemRefs this recipe can take: [{id, name, menuName, price}]; only items with no recipe of their own.
  linkable: { type: Array, required: true },
  busy: { type: Boolean, default: false },
  // (itemId) => Promise; rejects with an ApiError the panel shows next to the select.
  onLink: { type: Function, required: true },
  onUnlink: { type: Function, required: true },
})

const choice = ref('')
const error = ref('')

// 'default' is BoChip's own neutral tone, which carries no modifier class; the three bands have one each.
const chipTone = (fraction) => {
  const band = foodCostBand(fraction)
  return band === 'default' ? band : `fc-${band}`
}

const rows = computed(() => props.links.map((link) => ({
  id: link.id,
  name: link.name,
  meta: t('recipes.panels.menu.sold', { menu: link.menuName, price: money(link.price) }),
  fc: foodCostText(link.foodCost),
  tone: chipTone(link.foodCost),
})))

const optionText = (item) => t('recipes.panels.menu.linkOption', { name: item.name, menu: item.menuName, price: money(item.price) })

/** Links the chosen item and puts the select back on its placeholder, so the next pick reads as a new one. */
async function link() {
  const id = Number(choice.value)
  choice.value = ''
  // Cleared before the early return too: going back to the placeholder must not leave a previous refusal on screen.
  error.value = ''
  if (!Number.isInteger(id) || id <= 0) return
  try {
    await props.onLink(id)
  } catch (e) {
    error.value = errorMessage(e)
  }
}

async function unlink(id) {
  error.value = ''
  try {
    await props.onUnlink(id)
  } catch (e) {
    error.value = errorMessage(e)
  }
}
</script>

<template>
  <section class="bo-panel" :aria-label="t('recipes.panels.menu.title')">
    <span class="bo-panel__title">{{ t('recipes.panels.menu.title') }}</span>

    <div v-for="row in rows" :key="row.id" class="bo-panel__row" :data-test="`link-${row.id}`">
      <span class="bo-panel__text">
        <span class="bo-panel__name" data-test="link-name">{{ row.name }}</span>
        <span class="bo-panel__meta" data-test="link-meta">{{ row.meta }}</span>
      </span>
      <BoChip :tone="row.tone" :data-test="`fc-${row.id}`">{{ row.fc }}</BoChip>
      <button
        type="button"
        class="bo-btn bo-btn--icon bo-btn--round bo-btn--sm"
        :data-test="`unlink-${row.id}`"
        :disabled="busy"
        :aria-label="t('recipes.panels.menu.unlink', { name: row.name })"
        @click="unlink(row.id)"
      ><BoIcon name="close" :size="14" /></button>
    </div>

    <span v-if="rows.length === 0" class="bo-panel__none" data-test="link-empty">{{ t('recipes.panels.menu.none') }}</span>

    <select v-model="choice" class="bo-select" data-test="link-select" :disabled="busy" :aria-label="t('recipes.panels.menu.linkLabel')" :aria-describedby="error ? 'bo-recipe-link-error' : undefined" @change="link">
      <option value="">{{ t('recipes.panels.menu.link') }}</option>
      <option v-for="item in linkable" :key="item.id" :value="String(item.id)">{{ optionText(item) }}</option>
    </select>
    <span v-if="error" id="bo-recipe-link-error" class="bo-error" role="alert" data-test="link-error">{{ error }}</span>

    <span class="bo-panel__note" data-test="fc-note">{{ t('recipes.fc.note') }}</span>
  </section>
</template>
