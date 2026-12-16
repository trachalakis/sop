<script setup>
import { ref, computed } from 'vue'
import { BoHeader, BoToast, BoEmpty, BoIcon } from '../../components/index.js'
import { t } from '../../lib/i18n.js'
import { useMenus } from './useMenus.js'
import { nameOf, catalogueText } from './menus.js'
import MenuTabs from './MenuTabs.vue'
import CategoryPane from './CategoryPane.vue'
import ItemsTable from './ItemsTable.vue'
import BulkBar from './BulkBar.vue'
import ItemDrawer from './ItemDrawer.vue'
import CategoryDrawer from './CategoryDrawer.vue'
import CopyDialog from './CopyDialog.vue'
import MenuDialog from './MenuDialog.vue'

const props = defineProps({
  list: { type: Object, required: true },
  menu: { type: Object, default: null },
})

const {
  menus, languages, printers, vatRates, defaultLanguageId, menu, menuId, loading, busy, catId, itemId, selectedIds,
  sections, items, sectionNames, currentSection, visible, canReorder, openItem, countBySection, liveCount, totalItems,
  selectMenu, selectCat, toggleSelect, toggleSelectAll, clearSelection,
  saveItem, deleteItem, setStock, moveItem,
  createSection, moveSection, saveSection, deleteSection, applyDefaultGroups,
  createMenu, updateMenu, copyItems, copySection,
} = useMenus(props)

const newItem = ref(false)
const catDrawerId = ref(null)
const copy = ref(null)
const menuDialog = ref(null)

const summary = computed(() => t('menus.summary', { menus: menus.value.length, items: totalItems.value }))
const menuName = computed(() => (menu.value ? menu.value.name : ''))
const catName = computed(() => (currentSection.value ? nameOf(currentSection.value, defaultLanguageId) : null))
// The count names the live (active) rows, matching the category pane and what the table shows by default; inactive
// rows are revealed behind the table's own toggle and are not in this total.
const showInactive = ref(false)
const inactiveCount = computed(() => visible.value.filter((i) => i.isActive === false).length)
const visibleActiveCount = computed(() => visible.value.filter((i) => i.isActive !== false).length)
const listTitle = computed(() => catalogueText({ catName: catName.value, menuName: menuName.value, n: visibleActiveCount.value }))
const emptyText = computed(() => {
  if (currentSection.value) return t('menus.list.emptyCat', { menu: menuName.value })
  return t('menus.list.emptyMenu', { menu: menuName.value })
})
const ctx = computed(() => ({ languages, defaultLanguageId, printers, sections: sections.value, sectionNames: sectionNames.value }))
const itemDrawerOpen = computed(() => newItem.value || openItem.value !== null)
const drawerItem = computed(() => (newItem.value ? null : openItem.value))
const drawerKey = computed(() => (newItem.value ? 'new' : openItem.value ? openItem.value.id : 'none'))
const catDrawerSection = computed(() => sections.value.find((s) => s.id === catDrawerId.value) || null)
const editingMenu = computed(() => menus.value.find((x) => x.id === menuId.value) || null)

function openItemDrawer(id) { newItem.value = false; itemId.value = id }
function addItem() { itemId.value = null; newItem.value = true }
function closeItem() { newItem.value = false; itemId.value = null }

function openCopyForItems(ids) {
  const only = ids.length === 1 ? items.value.find((x) => x.id === ids[0]) : null
  copy.value = { kind: 'items', ids: [...ids], what: only ? nameOf(only, defaultLanguageId) : t('menus.copy.itemsWhat', { n: ids.length }) }
}
function openCopyForSection(section) {
  const s = section || currentSection.value
  if (!s) return
  copy.value = { kind: 'section', sectionId: s.id, what: t('menus.copy.catWhat', { cat: nameOf(s, defaultLanguageId), n: countBySection.value[s.id] || 0 }) }
}
function copyCatFromDrawer() {
  const s = catDrawerSection.value
  if (!s) return
  catDrawerId.value = null
  openCopyForSection(s)
}
async function onCopy(targetIds, overwrite) {
  if (copy.value.kind === 'section') {
    await copySection(copy.value.sectionId, targetIds, overwrite)
  } else {
    await copyItems(copy.value.ids, targetIds, overwrite)
    clearSelection()
  }
}
function onMenuSubmit(input) {
  return menuDialog.value.mode === 'create' ? createMenu(input) : updateMenu(menuId.value, input)
}
</script>

<template>
  <BoHeader :title="t('menus.title')" :summary="summary">
    <template #actions>
      <button type="button" class="bo-btn bo-btn--primary" data-test="menu-create" @click="menuDialog = { mode: 'create' }"><BoIcon name="plus" :size="16" />{{ t('menus.newMenu') }}</button>
    </template>
    <template #below>
      <MenuTabs :menus="menus" :model-value="menuId" :busy="busy" @update:model-value="selectMenu" @settings="menuDialog = { mode: 'edit' }" />
    </template>
  </BoHeader>

  <div class="bo-page">
    <BoEmpty v-if="!menu && !loading" dashed>{{ t('menus.noMenu') }}</BoEmpty>
    <div v-else class="bo-page--pane" :aria-busy="loading ? 'true' : 'false'">
      <CategoryPane :sections="sections" :counts="countBySection" :total="liveCount" :selected-id="currentSection ? currentSection.id : null" :busy="busy" :default-language-id="defaultLanguageId" @select="selectCat" @move="moveSection" @settings="catDrawerId = $event" @add="createSection" />

      <div class="bo-stack">
        <section class="bo-card">
          <div class="bo-toolbar">
            <span class="bo-toolbar__title" data-test="list-title">{{ listTitle }}</span>
            <button type="button" class="bo-btn bo-btn--primary" data-test="add-item" :disabled="sections.length === 0 || busy" @click="addItem"><BoIcon name="plus" :size="16" />{{ t('menus.list.addItem') }}</button>
          </div>
          <ItemsTable :items="visible" :selected-ids="selectedIds" :can-reorder="canReorder" :busy="busy" :ctx="ctx" :empty-text="emptyText" :show-inactive="showInactive" @toggle-select="toggleSelect" @toggle-all="toggleSelectAll" @move="moveItem" @open="openItemDrawer" />
        </section>
        <div v-if="inactiveCount > 0" class="bo-people__more">
          <button type="button" class="bo-btn bo-btn--outline bo-btn--sm" data-test="toggle-inactive" :aria-pressed="showInactive ? 'true' : 'false'" @click="showInactive = !showInactive">
            {{ showInactive ? t('menus.hideInactive') : t('menus.showInactive', { n: inactiveCount }) }}
          </button>
        </div>
      </div>
    </div>

    <BulkBar v-if="selectedIds.length > 0" :count="selectedIds.length" :busy="busy" @copy="openCopyForItems(selectedIds)" @stock="setStock(selectedIds, $event)" @clear="clearSelection" />
  </div>

  <ItemDrawer
    v-if="menu"
    :key="drawerKey"
    :open="itemDrawerOpen"
    :item="drawerItem"
    :section-id="currentSection ? currentSection.id : null"
    :menu-name="menuName"
    :sections="sections"
    :languages="languages"
    :default-language-id="defaultLanguageId"
    :printers="printers"
    :vat-rates="vatRates"
    :busy="busy"
    :on-save="saveItem"
    :on-delete="deleteItem"
    @close="closeItem"
    @copy="openCopyForItems([$event])"
  />

  <CategoryDrawer
    v-if="catDrawerSection && menu"
    :key="catDrawerSection.id"
    open
    :section="catDrawerSection"
    :menu="menu"
    :languages="languages"
    :default-language-id="defaultLanguageId"
    :printers="printers"
    :busy="busy"
    :on-save="saveSection"
    :on-delete="deleteSection"
    :on-apply="applyDefaultGroups"
    @close="catDrawerId = null"
    @copy="copyCatFromDrawer"
  />

  <CopyDialog :open="copy !== null" :what="copy ? copy.what : ''" :menus="menus" :current-menu-id="menuId" :busy="busy" :on-copy="onCopy" @close="copy = null" />
  <MenuDialog :open="menuDialog !== null" :mode="menuDialog ? menuDialog.mode : 'create'" :menu="editingMenu" :menus="menus" :busy="busy" :on-submit="onMenuSubmit" @close="menuDialog = null" />

  <BoToast />
</template>
