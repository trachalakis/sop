<script setup>
import { computed, ref } from 'vue'
import { BoHeader, BoTabs, BoToast, BoIcon } from '../../components/index.js'
import { t, plural } from '../../lib/i18n.js'
import { useSupplies } from './useSupplies.js'
import CategoryPane from './CategoryPane.vue'
import SuppliesTable from './SuppliesTable.vue'
import SuppliersTable from './SuppliersTable.vue'
import SupplyDrawer from './SupplyDrawer.vue'
import SupplierDrawer from './SupplierDrawer.vue'
import GroupDrawer from './GroupDrawer.vue'

const props = defineProps({
  data: { type: Object, required: true },
})

const {
  groups, supplies, suppliers, units, tab, q, busy, newKind, supplyId, supplierId,
  sortedGroups, visibleSupplies, visibleSuppliers, currentGroup, openSupply, openSupplier, countsByGroup, summary,
  setTab, selectCat, setSearch, openNew, closeDrawers,
  saveSupply, deleteSupply, createGroup, renameGroup, deleteGroup, moveGroup, saveSupplier, deleteSupplier,
} = useSupplies(props)

const tabs = computed(() => [
  { id: 'supplies', label: t('supplies.tabs.supplies') },
  { id: 'suppliers', label: t('supplies.tabs.suppliers') },
])
const searching = computed(() => q.value.trim() !== '')
const selectedGroupId = computed(() => (currentGroup.value ? currentGroup.value.id : null))
const catName = computed(() => (currentGroup.value ? currentGroup.value.name : ''))

const suppliesTitle = computed(() => {
  const n = visibleSupplies.value.length
  if (searching.value) return t('supplies.list.searchTitle', { q: q.value.trim(), n })
  return currentGroup.value ? t('supplies.list.catTitle', { cat: catName.value, n }) : t('supplies.list.allTitle', { n })
})
const suppliesEmpty = computed(() => {
  if (searching.value) return t('supplies.list.emptySearch', { q: q.value.trim() })
  return currentGroup.value ? t('supplies.list.emptyCat', { cat: catName.value }) : t('supplies.list.emptyAll')
})
// Inactive suppliers are hidden until asked for; the toggle lives below the card, so the state lives here.
const showInactive = ref(false)
const showInactiveSupplies = ref(false)
const inactiveSuppliesCount = computed(() => visibleSupplies.value.filter((s) => s.isActive === false).length)
const inactiveCount = computed(() => visibleSuppliers.value.filter((s) => s.isActive === false).length)
const suppliersTitle = computed(() => plural('supplies.summary.suppliers', visibleSuppliers.value.length))
const suppliersEmpty = computed(() => (searching.value ? t('supplies.list.emptySearch', { q: q.value.trim() }) : t('supplies.list.emptySuppliers')))

const supplyDrawerOpen = computed(() => newKind.value === 'supply' || openSupply.value !== null)
const supplyDrawerKey = computed(() => (newKind.value === 'supply' ? 'new' : openSupply.value ? openSupply.value.id : 'none'))
const supplierDrawerOpen = computed(() => newKind.value === 'supplier' || openSupplier.value !== null)
const supplierDrawerKey = computed(() => (newKind.value === 'supplier' ? 'new' : openSupplier.value ? openSupplier.value.id : 'none'))

/** Each tab has its own search field, so a query typed on one must not filter the other. */
function changeTab(next) {
  if (next === tab.value) return
  setTab(next)
  setSearch('')
}

function openSupplyRow(id) { supplyId.value = id }
function openSupplierRow(id) { supplierId.value = id }

function addNew(kind) {
  changeTab(kind === 'supply' ? 'supplies' : 'suppliers')
  openNew(kind)
}

/**
 * Choosing another category from the pane brings the page back to the top: the list that follows is a different one,
 * and after a long scroll it would otherwise open somewhere in its middle (or past its end).
 */
function pickCat(id) {
  const changed = id !== selectedGroupId.value
  selectCat(id)
  if (changed && typeof window.scrollTo === 'function') window.scrollTo({ top: 0 })
}

async function addGroup(name) {
  const group = await createGroup(name)
  if (group) selectCat(group.id)
}

// The category whose settings drawer is open (the pencil on its row); the drawer renames and deletes it.
const groupDrawerId = ref(null)
const drawerGroup = computed(() => groups.value.find((g) => g.id === groupDrawerId.value) || null)
</script>

<template>
  <BoHeader :title="t('supplies.title')" :summary="summary">
    <template #actions>
      <button v-if="tab === 'suppliers'" type="button" class="bo-btn bo-btn--primary" data-test="add-supplier" @click="addNew('supplier')"><BoIcon name="plus" :size="16" />{{ t('supplies.addSupplier') }}</button>
      <button v-if="tab === 'supplies'" type="button" class="bo-btn bo-btn--primary" data-test="add-supply" :disabled="groups.length === 0" @click="addNew('supply')"><BoIcon name="plus" :size="16" />{{ t('supplies.addSupply') }}</button>
    </template>
    <template #below>
      <BoTabs :tabs="tabs" :model-value="tab" @update:model-value="changeTab" />
    </template>
  </BoHeader>

  <div class="bo-page">
    <div v-if="tab === 'supplies'" class="bo-page--pane">
      <CategoryPane :groups="sortedGroups" :counts="countsByGroup" :total="supplies.length" :selected-id="selectedGroupId" :busy="busy" @select="pickCat" @move="moveGroup" @settings="groupDrawerId = $event" @add="addGroup" />

      <div class="bo-stack">
      <section class="bo-card">
        <div class="bo-toolbar">
          <span class="bo-toolbar__title" data-test="list-title">{{ suppliesTitle }}</span>
          <label class="bo-search">
            <BoIcon name="search" :size="16" />
            <input type="search" data-test="search" :value="q" :placeholder="t('supplies.list.search')" :aria-label="t('supplies.list.search')" @input="setSearch($event.target.value)" />
          </label>
        </div>
        <SuppliesTable :supplies="visibleSupplies" :groups="groups" :suppliers="suppliers" :units="units" :searching="searching" :show-inactive="showInactiveSupplies" :empty-text="suppliesEmpty" @open="openSupplyRow" />
      </section>
      <div v-if="inactiveSuppliesCount > 0" class="bo-people__more">
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="toggle-inactive-supplies" :aria-pressed="showInactiveSupplies ? 'true' : 'false'" @click="showInactiveSupplies = !showInactiveSupplies">
          {{ showInactiveSupplies ? t('supplies.supplies.hideInactive') : t('supplies.supplies.showInactive', { n: inactiveSuppliesCount }) }}
        </button>
      </div>
      </div>
    </div>

    <div v-else class="bo-stack">
      <section class="bo-card">
        <div class="bo-toolbar">
          <span class="bo-toolbar__title" data-test="list-title">{{ suppliersTitle }}</span>
          <label class="bo-search">
            <BoIcon name="search" :size="16" />
            <input type="search" data-test="search" :value="q" :placeholder="t('supplies.list.searchSuppliers')" :aria-label="t('supplies.list.searchSuppliers')" @input="setSearch($event.target.value)" />
          </label>
        </div>
        <SuppliersTable :suppliers="visibleSuppliers" :supplies="supplies" :groups="groups" :show-inactive="showInactive" :empty-text="suppliersEmpty" @open="openSupplierRow" />
      </section>
      <div v-if="inactiveCount > 0" class="bo-people__more">
        <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="toggle-inactive" :aria-pressed="showInactive ? 'true' : 'false'" @click="showInactive = !showInactive">
          {{ showInactive ? t('supplies.suppliers.hideInactive') : t('supplies.suppliers.showInactive', { n: inactiveCount }) }}
        </button>
      </div>
    </div>
  </div>

  <SupplyDrawer
    :key="`supply-${supplyDrawerKey}`"
    :open="supplyDrawerOpen"
    :supply="newKind === 'supply' ? null : openSupply"
    :group-id="selectedGroupId"
    :groups="sortedGroups"
    :suppliers="suppliers"
    :units="units"
    :busy="busy"
    :on-save="saveSupply"
    :on-delete="deleteSupply"
    @close="closeDrawers"
  />

  <SupplierDrawer
    :key="`supplier-${supplierDrawerKey}`"
    :open="supplierDrawerOpen"
    :supplier="newKind === 'supplier' ? null : openSupplier"
    :supplies="supplies"
    :busy="busy"
    :on-save="saveSupplier"
    :on-delete="deleteSupplier"
    @close="closeDrawers"
  />

  <GroupDrawer
    v-if="drawerGroup"
    :key="`group-${drawerGroup.id}`"
    open
    :group="drawerGroup"
    :count="countsByGroup[drawerGroup.id] || 0"
    :busy="busy"
    :on-rename="renameGroup"
    :on-delete="deleteGroup"
    @close="groupDrawerId = null"
  />

  <BoToast />
</template>
