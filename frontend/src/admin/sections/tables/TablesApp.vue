<script setup>
import { ref, computed, nextTick } from 'vue'
import { BoHeader, BoToast, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { useTables } from './useTables.js'
import TableList from './TableList.vue'
import TableCard from './TableCard.vue'

const props = defineProps({ tables: { type: Array, required: true } })

const { tables, selected, hiddenCount, busy, select, rename, setActive, move, add, remove } = useTables(props.tables)
const card = ref(null)

const summary = computed(() => t('tables.summary', { n: tables.value.length, m: hiddenCount.value }))

async function onAdd() {
  const table = await add()
  if (!table) return
  await nextTick() // the card mounts after the selection changes
  if (card.value) card.value.focusName()
}
</script>

<template>
  <BoHeader :title="t('tables.title')" :summary="summary">
    <template #actions>
      <button type="button" class="bo-btn bo-btn--primary" data-test="add" :disabled="busy" @click="onAdd"><BoIcon name="plus" :size="16" />{{ t('tables.add') }}</button>
    </template>
  </BoHeader>

  <div class="bo-page bo-page--split">
    <TableList :tables="tables" :busy="busy" :selected-id="selected ? selected.id : null" @select="select" @toggle="setActive" @move="move" />

    <aside class="bo-sticky" :aria-label="t('tables.selectedTitle')">
      <TableCard v-if="selected" ref="card" :key="selected.id" :table="selected" :busy="busy" :on-rename="rename" :on-remove="remove" @toggle="setActive" @close="select(null)" />
      <BoEmpty v-else dashed>{{ t('tables.selectPrompt') }}</BoEmpty>
    </aside>
  </div>

  <BoToast />
</template>
