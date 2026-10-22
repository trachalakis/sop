import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t, plural } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { visibleItems, nameOf, insertItemInOrder, replaceSectionRun, sortMenus, summaryOf } from './menus.js'

const BASE = '/admin/api'

function toId(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 ? n : null
}

function clone(value) { return JSON.parse(JSON.stringify(value)) }

/** State and API calls for the Menus page. props = { list: {menus, languages, printers, defaultLanguage}, menu: detail|null } */
export function useMenus(props) {
  const menus = ref(sortMenus(props.list.menus))
  const languages = props.list.languages
  const printers = props.list.printers
  const defaultLanguage = props.list.defaultLanguage
  const menu = ref(props.menu ? clone(props.menu) : null)
  const url = useUrlState(['menu', 'cat', 'item', 'archived'])
  if (menu.value) url.menu.value = String(menu.value.id)
  const { show } = useToast()

  const inFlight = ref(0)
  const busy = computed(() => inFlight.value > 0)
  const loading = ref(false)
  const q = ref('')
  const selectedIds = ref([])

  const menuId = computed(() => (menu.value ? menu.value.id : null))
  const catId = computed({ get: () => toId(url.cat.value), set: (v) => { url.cat.value = v === null ? null : String(v) } })
  const itemId = computed({ get: () => toId(url.item.value), set: (v) => { url.item.value = v === null ? null : String(v) } })
  const showArchived = computed({ get: () => url.archived.value === '1', set: (v) => { url.archived.value = v ? '1' : null } })

  const sections = computed(() => (menu.value ? [...menu.value.sections].sort((a, b) => a.position - b.position || a.id - b.id) : []))
  const items = computed(() => (menu.value ? menu.value.items : []))
  const sectionNames = computed(() => Object.fromEntries(sections.value.map((s) => [s.id, nameOf(s, defaultLanguage)])))
  const currentSection = computed(() => sections.value.find((s) => s.id === catId.value) || null)
  const visible = computed(() => visibleItems(items.value, {
    catId: currentSection.value ? currentSection.value.id : null, q: q.value, showArchived: showArchived.value, sectionNames: sectionNames.value,
  }))
  const canReorder = computed(() => currentSection.value !== null && q.value.trim() === '')
  const openItem = computed(() => (itemId.value === null ? null : items.value.find((x) => x.id === itemId.value) || null))
  const countBySection = computed(() => {
    const counts = {}
    for (const i of items.value) if (!i.isArchived) counts[i.sectionId] = (counts[i.sectionId] || 0) + 1
    return counts
  })
  const liveCount = computed(() => items.value.filter((i) => !i.isArchived).length)
  const totalItems = computed(() => menus.value.reduce((n, m) => n + (m.itemCount || 0), 0))
  const allVisibleSelected = computed(() => visible.value.length > 0 && visible.value.every((x) => selectedIds.value.includes(x.id)))

  async function run(fn) {
    inFlight.value++
    try { return await fn() } finally { inFlight.value-- }
  }

  function itemName(item) { return nameOf(item, defaultLanguage) }

  function syncCounts() {
    if (!menu.value) return
    const summary = summaryOf(menu.value)
    menus.value = menus.value.map((m) => (m.id === summary.id ? { ...m, ...summary } : m))
  }

  function replaceItem(saved) { menu.value.items = insertItemInOrder(menu.value.items, saved, sections.value) }
  function patchItems(ids, patch) { menu.value.items = menu.value.items.map((x) => (ids.includes(x.id) ? { ...x, ...patch } : x)) }

  /* ---- navigation & filters ---- */

  function resetView() {
    catId.value = null
    itemId.value = null
    q.value = ''
    selectedIds.value = []
  }

  async function selectMenu(id) {
    if (id === menuId.value && !loading.value) return
    url.menu.value = String(id)
    resetView()
    loading.value = true
    try {
      const { menu: data } = await run(() => api.get(`${BASE}/menus/${id}`))
      if (url.menu.value !== String(id)) return
      menu.value = data
    } catch (e) {
      if (url.menu.value === String(id)) show(e.message)
    } finally {
      if (url.menu.value === String(id)) loading.value = false
    }
  }

  function setSearch(text) {
    q.value = text
    if (text.trim() !== '') catId.value = null
  }

  function selectCat(id) {
    catId.value = id
    q.value = ''
  }

  function toggleArchived() { showArchived.value = !showArchived.value }

  /* ---- selection ---- */

  function toggleSelect(id) {
    selectedIds.value = selectedIds.value.includes(id) ? selectedIds.value.filter((x) => x !== id) : [...selectedIds.value, id]
  }

  function toggleSelectAll() {
    selectedIds.value = allVisibleSelected.value ? [] : visible.value.map((x) => x.id)
  }

  function clearSelection() { selectedIds.value = [] }

  /* ---- items ---- */

  async function patchItem(id, patch, toastKey) {
    try {
      const { item } = await run(() => api.put(`${BASE}/items/${id}`, patch))
      replaceItem(item)
      show(t(toastKey, { name: itemName(item) }))
      return item
    } catch (e) {
      show(e.message)
      return null
    }
  }

  const setActive = (id, isActive) => patchItem(id, { isActive }, isActive ? 'menus.item.toast.active' : 'menus.item.toast.hidden')
  const setInStock = (id, inStock) => patchItem(id, { inStock }, inStock ? 'menus.item.toast.inStock' : 'menus.item.toast.outOfStock')

  /** Throws ApiError (422 fields, 404…) for the drawer to render. */
  async function saveItem(input, id = null) {
    const { item } = await run(() => (id === null ? api.post(`${BASE}/sections/${input.sectionId}/items`, input) : api.put(`${BASE}/items/${id}`, input)))
    replaceItem(item)
    syncCounts()
    show(t(id === null ? 'menus.item.toast.added' : 'menus.item.toast.saved', { name: itemName(item) }))
    return item
  }

  /** Throws (409 when the item is in orders). */
  async function deleteItem(id) {
    const victim = items.value.find((x) => x.id === id)
    await run(() => api.delete(`${BASE}/items/${id}`))
    menu.value.items = menu.value.items.filter((x) => x.id !== id)
    selectedIds.value = selectedIds.value.filter((x) => x !== id)
    if (itemId.value === id) itemId.value = null
    syncCounts()
    show(t('menus.item.toast.deleted', { name: victim ? itemName(victim) : '' }))
  }

  async function archiveItems(ids, isArchived) {
    try {
      await run(() => api.put(`${BASE}/items/archive`, { ids, isArchived }))
      patchItems(ids, { isArchived })
      if (isArchived) selectedIds.value = selectedIds.value.filter((x) => !ids.includes(x))
      syncCounts()
      const first = items.value.find((x) => x.id === ids[0])
      show(t(isArchived ? 'menus.item.toast.archived' : 'menus.item.toast.restored', { name: first ? itemName(first) : '' }))
    } catch (e) {
      show(e.message)
    }
  }

  async function setStock(ids, inStock) {
    try {
      await run(() => api.put(`${BASE}/items/stock`, { ids, inStock }))
      patchItems(ids, { inStock })
      show(plural(inStock ? 'menus.bulk.stockOn' : 'menus.bulk.stockOff', ids.length))
    } catch (e) {
      show(e.message)
    }
  }

  async function moveItem(id, dir) {
    if (busy.value || !canReorder.value) return
    const index = visible.value.findIndex((x) => x.id === id)
    const target = visible.value[index + dir]
    if (index === -1 || !target) return
    const section = currentSection.value
    const before = menu.value.items
    const run0 = before.filter((x) => x.sectionId === section.id)
    const a = run0.findIndex((x) => x.id === id)
    const b = run0.findIndex((x) => x.id === target.id)
    const swapped = run0.slice()
    ;[swapped[a], swapped[b]] = [swapped[b], swapped[a]]
    const renumbered = swapped.map((x, i) => ({ ...x, position: i + 1 }))
    menu.value.items = replaceSectionRun(before, section.id, renumbered)
    try {
      await run(() => api.put(`${BASE}/sections/${section.id}/items/order`, { ids: renumbered.map((x) => x.id) }))
    } catch (e) {
      menu.value.items = before
      show(e.message)
    }
  }

  /* ---- sections ---- */

  async function createSection(name) {
    try {
      const { section } = await run(() => api.post(`${BASE}/menus/${menuId.value}/sections`, { translations: { [defaultLanguage]: { name } } }))
      menu.value.sections = [...menu.value.sections, section]
      selectCat(section.id)
      syncCounts()
      show(t('menus.cats.added', { name: nameOf(section, defaultLanguage) }))
      return section
    } catch (e) {
      show(e.message)
      return null
    }
  }

  async function moveSection(id, dir) {
    if (busy.value) return
    const ordered = sections.value
    const index = ordered.findIndex((s) => s.id === id)
    const target = index + dir
    if (index === -1 || target < 0 || target >= ordered.length) return
    const before = menu.value.sections
    const swapped = ordered.slice()
    ;[swapped[index], swapped[target]] = [swapped[target], swapped[index]]
    menu.value.sections = swapped.map((s, i) => ({ ...s, position: i + 1 }))
    try {
      await run(() => api.put(`${BASE}/menus/${menuId.value}/sections/order`, { ids: swapped.map((s) => s.id) }))
    } catch (e) {
      menu.value.sections = before
      show(e.message)
    }
  }

  /** Throws for the drawer. */
  async function saveSection(id, input) {
    const { section } = await run(() => api.put(`${BASE}/sections/${id}`, input))
    menu.value.sections = menu.value.sections.map((s) => (s.id === section.id ? section : s))
    show(t('menus.cat.toast.saved', { name: nameOf(section, defaultLanguage) }))
    return section
  }

  /** Throws (409 while items exist). */
  async function deleteSection(id) {
    const victim = sections.value.find((s) => s.id === id)
    await run(() => api.delete(`${BASE}/sections/${id}`))
    menu.value.sections = menu.value.sections.filter((s) => s.id !== id)
    if (catId.value === id) catId.value = null
    syncCounts()
    show(t('menus.cat.toast.deleted', { name: victim ? nameOf(victim, defaultLanguage) : '' }))
  }

  /** Throws. Reloads the menu because many items change. */
  async function applyDefaultGroups(id) {
    const { updated } = await run(() => api.post(`${BASE}/sections/${id}/apply-default-groups`, {}))
    const { menu: data } = await run(() => api.get(`${BASE}/menus/${menuId.value}`))
    menu.value = data
    show(t('menus.cat.applied', { n: updated }))
    return updated
  }

  /* ---- menus ---- */

  /** Throws (422/409 fields.name). */
  async function createMenu(input) {
    const { menu: created } = await run(() => api.post(`${BASE}/menus`, input))
    menus.value = sortMenus([...menus.value, summaryOf(created)])
    url.menu.value = String(created.id)
    resetView()
    menu.value = created
    show(t('menus.menu.toast.created', { name: created.name }))
    return created
  }

  /** Throws (422/409 fields.name). */
  async function updateMenu(id, input) {
    const { menu: summary } = await run(() => api.put(`${BASE}/menus/${id}`, input))
    menus.value = sortMenus(menus.value.map((m) => (m.id === id ? { ...m, ...summary } : m)))
    if (menu.value && menu.value.id === id) {
      menu.value = { ...menu.value, name: summary.name, note: summary.note, menuType: summary.menuType, isActive: summary.isActive }
    }
    show(t('menus.menu.toast.saved', { name: summary.name }))
    return summary
  }

  async function refreshMenus() {
    try {
      const data = await api.get(`${BASE}/menus`)
      menus.value = sortMenus(data.menus)
    } catch (e) {
      show(e.message)
    }
  }

  /** Throws (422 fields.targetMenuIds). */
  async function copyItems(ids, targetMenuIds, overwrite) {
    const result = await run(() => api.post(`${BASE}/items/copy`, { ids, targetMenuIds, overwrite }))
    show(t('menus.copy.result', result))
    await refreshMenus()
    return result
  }

  /** Throws. */
  async function copySection(id, targetMenuIds, overwrite) {
    const result = await run(() => api.post(`${BASE}/sections/${id}/copy`, { targetMenuIds, overwrite }))
    show(t('menus.copy.result', result))
    await refreshMenus()
    return result
  }

  return {
    menus, languages, printers, defaultLanguage, menu, menuId, loading, busy, q, catId, itemId, showArchived, selectedIds,
    sections, items, sectionNames, currentSection, visible, canReorder, openItem, countBySection, liveCount, totalItems, allVisibleSelected,
    selectMenu, setSearch, selectCat, toggleArchived, toggleSelect, toggleSelectAll, clearSelection,
    setActive, setInStock, saveItem, deleteItem, archiveItems, setStock, moveItem,
    createSection, moveSection, saveSection, deleteSection, applyDefaultGroups,
    createMenu, updateMenu, refreshMenus, copyItems, copySection,
  }
}
