import { ref, computed } from 'vue'
import { api } from '../../lib/api.js'
import { t } from '../../lib/i18n.js'
import { useToast } from '../../lib/toast.js'
import { useUrlState } from '../../lib/urlState.js'
import { nextTableNumber, moveInList } from './tables.js'

const BASE = '/admin/api/tables'

export function useTables(initial) {
  const tables = ref(initial.map((x) => ({ ...x })))
  const { table: selectedParam } = useUrlState(['table'])
  const { show } = useToast()
  const busy = ref(false)

  const selected = computed(() => tables.value.find((x) => String(x.id) === selectedParam.value) || null)
  const hiddenCount = computed(() => tables.value.filter((x) => !x.isActive).length)

  function select(id) { selectedParam.value = id === null ? null : String(id) }

  function replace(updated) {
    tables.value = tables.value.map((x) => (x.id === updated.id ? { ...updated } : x))
  }

  async function run(fn) {
    busy.value = true
    try { return await fn() } finally { busy.value = false }
  }

  async function rename(id, name) {
    const { table } = await run(() => api.put(`${BASE}/${id}`, { name }))
    replace(table)
    show(t('tables.toast.saved', { name: table.name }))
    return table
  }

  async function setActive(id, isActive) {
    try {
      const { table } = await run(() => api.put(`${BASE}/${id}`, { isActive }))
      replace(table)
      show(t(isActive ? 'tables.toast.shown' : 'tables.toast.hidden', { name: table.name }))
    } catch (e) {
      show(e.message)
    }
  }

  async function move(id, dir) {
    const index = tables.value.findIndex((x) => x.id === id)
    const before = tables.value
    const after = moveInList(before, index, dir)
    if (after === before) return
    tables.value = after
    try {
      await run(() => api.put(`${BASE}/order`, { ids: after.map((x) => x.id) }))
      tables.value = after.map((x, i) => ({ ...x, position: i + 1 }))
    } catch (e) {
      tables.value = before
      show(e.message)
    }
  }

  async function add() {
    const name = t('tables.newName', { n: nextTableNumber(tables.value.map((x) => x.name)) })
    try {
      const { table } = await run(() => api.post(BASE, { name, isActive: true }))
      tables.value = [...tables.value, { ...table }]
      select(table.id)
      show(t('tables.toast.added', { name: table.name }))
      return table
    } catch (e) {
      show(e.message)
      return null
    }
  }

  async function remove(id) {
    const victim = tables.value.find((x) => x.id === id)
    await run(() => api.delete(`${BASE}/${id}`))
    tables.value = tables.value.filter((x) => x.id !== id)
    if (selectedParam.value === String(id)) select(null)
    show(t('tables.toast.deleted', { name: victim ? victim.name : '' }))
  }

  return { tables, selected, hiddenCount, busy, select, rename, setActive, move, add, remove }
}
