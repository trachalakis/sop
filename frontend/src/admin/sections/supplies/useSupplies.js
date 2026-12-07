import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { moveInList } from '../../lib/list.js'
import { activeFirst, searchSupplies, searchSuppliers, sortByName, summaryText } from './supplies.js'

const BASE = '/admin/api'

function toId(value) {
  const n = Number(value)
  return value !== null && value !== undefined && value !== '' && Number.isInteger(n) && n > 0 ? n : null
}

function byPosition(list) { return [...list].sort((a, b) => a.position - b.position || a.id - b.id) }

/** Puts the records that existed before back at their old positions; keeps everything changed or added since. */
function restorePositions(current, positions) {
  return current.map((x) => (positions.has(x.id) ? { ...x, position: positions.get(x.id) } : x))
}

/** Replaces the record with the same id, or inserts it, then keeps the list in name order. */
function upsertByName(list, record) {
  return sortByName([...list.filter((x) => x.id !== record.id), record])
}

/** State and API calls for the Supplies page. props = { data: {groups, supplies, suppliers, units} } */
export function useSupplies(props) {
  const groups = ref(byPosition(props.data.groups))
  const supplies = ref(sortByName(props.data.supplies))
  const suppliers = ref(sortByName(props.data.suppliers))
  const units = ref(props.data.units)
  const url = useUrlState(['tab', 'cat', 'supply', 'supplier'])
  const { show } = useToast()

  const q = ref('')
  const newKind = ref(null)
  const inFlight = ref(0)
  const busy = computed(() => inFlight.value > 0)

  const tab = computed({ get: () => (url.tab.value === 'suppliers' ? 'suppliers' : 'supplies'), set: (v) => { url.tab.value = v === 'suppliers' ? 'suppliers' : null } })
  const catId = computed({ get: () => toId(url.cat.value), set: (v) => { url.cat.value = v === null ? null : String(v) } })
  const supplyId = computed({
    get: () => toId(url.supply.value),
    set: (v) => { url.supply.value = v === null ? null : String(v); if (v !== null) newKind.value = null },
  })
  const supplierId = computed({
    get: () => toId(url.supplier.value),
    set: (v) => { url.supplier.value = v === null ? null : String(v); if (v !== null) newKind.value = null },
  })

  const sortedGroups = computed(() => byPosition(groups.value))
  const currentGroup = computed(() => groups.value.find((g) => g.id === catId.value) || null)
  const visibleSupplies = computed(() => {
    if (q.value.trim() !== '') return activeFirst(searchSupplies(supplies.value, q.value, { groups: groups.value, suppliers: suppliers.value }))
    const group = currentGroup.value
    return activeFirst(group ? supplies.value.filter((s) => s.groupId === group.id) : supplies.value)
  })
  const visibleSuppliers = computed(() => activeFirst(searchSuppliers(suppliers.value, q.value)))
  const openSupply = computed(() => (supplyId.value === null ? null : supplies.value.find((s) => s.id === supplyId.value) || null))
  const openSupplier = computed(() => (supplierId.value === null ? null : suppliers.value.find((s) => s.id === supplierId.value) || null))
  const countsByGroup = computed(() => {
    const counts = {}
    for (const s of supplies.value) counts[s.groupId] = (counts[s.groupId] || 0) + 1
    return counts
  })
  const noSupplierCount = computed(() => supplies.value.filter((s) => s.supplierId === null || s.supplierId === undefined).length)
  const summary = computed(() => summaryText({ supplies: supplies.value, groups: groups.value, suppliers: suppliers.value }))

  async function run(fn) {
    inFlight.value++
    try { return await fn() } finally { inFlight.value-- }
  }

  /**
   * The server answers a write with the changed record only, not the knock-on counts, so after anything that
   * moves supplies between groups or suppliers the group counts and the suppliers' preferred/backup counts are
   * recomputed here from the supplies (the server counts exactly these rows). invoiceCount is server-only.
   */
  function recount() {
    const perGroup = countsByGroup.value
    const preferred = {}
    const backup = {}
    for (const s of supplies.value) {
      if (s.supplierId !== null && s.supplierId !== undefined) preferred[s.supplierId] = (preferred[s.supplierId] || 0) + 1
      for (const id of s.backupSupplierIds) backup[id] = (backup[id] || 0) + 1
    }
    groups.value = groups.value.map((g) => ((perGroup[g.id] || 0) === g.count ? g : { ...g, count: perGroup[g.id] || 0 }))
    suppliers.value = suppliers.value.map((s) => {
      const preferredCount = preferred[s.id] || 0
      const backupCount = backup[s.id] || 0
      return s.preferredCount === preferredCount && s.backupCount === backupCount ? s : { ...s, preferredCount, backupCount }
    })
  }

  /* ---- navigation & filters ---- */

  function closeDrawers() {
    supplyId.value = null
    supplierId.value = null
    newKind.value = null
  }

  function setTab(next) {
    tab.value = next
    closeDrawers()
  }

  function selectCat(id) {
    catId.value = id
    q.value = ''
  }

  function setSearch(text) {
    q.value = text
    if (text.trim() !== '') catId.value = null
  }

  function openNew(kind) {
    supplyId.value = null
    supplierId.value = null
    newKind.value = kind
  }

  /* ---- supplies ---- */

  /** Throws ApiError (422/409 fields) for the drawer to render. */
  async function saveSupply(input, id = null) {
    const { supply } = await run(() => (id === null ? api.post(`${BASE}/supplies`, input) : api.put(`${BASE}/supplies/${id}`, input)))
    supplies.value = upsertByName(supplies.value, supply)
    recount()
    show(t(id === null ? 'supplies.supply.toast.added' : 'supplies.supply.toast.saved', { name: supply.name }))
    return supply
  }

  /** Throws (409 when the supply is referenced). */
  async function deleteSupply(id) {
    const victim = supplies.value.find((s) => s.id === id)
    await run(() => api.delete(`${BASE}/supplies/${id}`))
    supplies.value = supplies.value.filter((s) => s.id !== id)
    if (supplyId.value === id) supplyId.value = null
    recount()
    show(t('supplies.supply.toast.deleted', { name: victim ? victim.name : '' }))
  }

  /* ---- groups ---- */

  async function createGroup(name) {
    try {
      const { group } = await run(() => api.post(`${BASE}/supply-groups`, { name }))
      groups.value = [...groups.value, group]
      show(t('supplies.cats.added', { name: group.name }))
      return group
    } catch (e) {
      show(e.message)
      return null
    }
  }

  /** Throws (409 fields.name on a duplicate). Only the name is taken from the answer: a reorder may be in flight. */
  async function renameGroup(id, name) {
    const { group } = await run(() => api.put(`${BASE}/supply-groups/${id}`, { name }))
    groups.value = groups.value.map((g) => (g.id === group.id ? { ...g, name: group.name } : g))
    show(t('supplies.cats.renamed', { name: group.name }))
    return group
  }

  /** Throws (409 while the group has supplies). */
  async function deleteGroup(id) {
    const victim = groups.value.find((g) => g.id === id)
    await run(() => api.delete(`${BASE}/supply-groups/${id}`))
    groups.value = groups.value.filter((g) => g.id !== id)
    if (catId.value === id) catId.value = null
    show(t('supplies.cats.deleted', { name: victim ? victim.name : '' }))
  }

  async function moveGroup(id, dir) {
    if (busy.value) return
    const ordered = sortedGroups.value
    const index = ordered.findIndex((g) => g.id === id)
    const swapped = moveInList(ordered, index, dir)
    if (index === -1 || swapped === ordered) return
    const positions = new Map(ordered.map((g) => [g.id, g.position]))
    groups.value = swapped.map((g, i) => ({ ...g, position: i + 1 }))
    try {
      await run(() => api.put(`${BASE}/supply-groups/order`, { ids: swapped.map((g) => g.id) }))
    } catch (e) {
      groups.value = restorePositions(groups.value, positions)
      show(e.message)
    }
  }

  /* ---- suppliers ---- */

  /** Throws (422/409 fields). */
  async function saveSupplier(input, id = null) {
    const { supplier } = await run(() => (id === null ? api.post(`${BASE}/suppliers`, input) : api.put(`${BASE}/suppliers/${id}`, input)))
    suppliers.value = upsertByName(suppliers.value, supplier)
    recount()
    show(t(id === null ? 'supplies.supplier.toast.added' : 'supplies.supplier.toast.saved', { name: supplier.name }))
    return supplier
  }

  /** Throws (409 when the supplier has invoices). The database nulls the preferred supplier and drops the backup rows. */
  async function deleteSupplier(id) {
    const victim = suppliers.value.find((s) => s.id === id)
    await run(() => api.delete(`${BASE}/suppliers/${id}`))
    supplies.value = supplies.value.map((s) => {
      if (s.supplierId !== id && !s.backupSupplierIds.includes(id)) return s
      return { ...s, supplierId: s.supplierId === id ? null : s.supplierId, backupSupplierIds: s.backupSupplierIds.filter((x) => x !== id) }
    })
    suppliers.value = suppliers.value.filter((s) => s.id !== id)
    if (supplierId.value === id) supplierId.value = null
    recount()
    show(t('supplies.supplier.toast.deleted', { name: victim ? victim.name : '' }))
  }

  return {
    groups, supplies, suppliers, units, tab, catId, q, supplyId, supplierId, newKind, busy,
    sortedGroups, visibleSupplies, visibleSuppliers, currentGroup, openSupply, openSupplier, countsByGroup, noSupplierCount, summary,
    setTab, selectCat, setSearch, openNew, closeDrawers,
    saveSupply, deleteSupply, createGroup, renameGroup, deleteGroup, moveGroup, saveSupplier, deleteSupplier,
  }
}
