import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useSupplies } from './useSupplies.js'

const supply = (over) => ({
  id: 1, name: 'Ντομάτες', note: null, groupId: 1, unit: 'kg', price: 1.5, vatRate: 13, isActive: true,
  supplierId: 1, backupSupplierIds: [3], previousPrice: null, ...over,
})
const supplier = (over) => ({
  id: 1, name: 'Αγρός', contactPerson: null, telephone: null, email: null, deliveryDays: [1, 3], note: null,
  preferredCount: 1, backupCount: 1, invoiceCount: 0, ...over,
})

function data() {
  return {
    groups: [
      { id: 1, name: 'Λαχανικά', position: 1, count: 2 },
      { id: 2, name: 'Γαλακτοκομικά', position: 2, count: 2 },
    ],
    supplies: [
      supply(),
      supply({ id: 2, name: 'Αγγούρια', supplierId: 2, backupSupplierIds: [] }),
      supply({ id: 3, name: 'Φέτα', groupId: 2, supplierId: 2, backupSupplierIds: [1] }),
      supply({ id: 4, name: 'Γάλα', groupId: 2, supplierId: 3, backupSupplierIds: [2] }),
    ],
    suppliers: [
      supplier(),
      supplier({ id: 2, name: 'Βουνό', preferredCount: 2, backupCount: 1, invoiceCount: 3 }),
      supplier({ id: 3, name: 'Γαία', preferredCount: 1, backupCount: 1 }),
    ],
    units: [{ id: 'kg', label: 'Κιλό' }, { id: 'item', label: 'Τεμάχιο' }],
  }
}

const props = () => ({ data: data(), shoppingUrl: '/shopping-lists-app/update' })
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))

describe('useSupplies', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    window.history.replaceState(null, '', '/admin/supplies')
    useToast().message.value = ''
  })

  it('mirrors tab, cat and drawers to the url', async () => {
    const m = useSupplies(props())
    expect(m.tab.value).toBe('supplies')
    expect(m.visibleSupplies.value.map((s) => s.name)).toEqual(['Αγγούρια', 'Γάλα', 'Ντομάτες', 'Φέτα'])
    m.selectCat(2)
    m.supplyId.value = 3
    await nextTick()
    expect(params()).toEqual({ cat: '2', supply: '3' })
    expect(m.currentGroup.value.name).toBe('Γαλακτοκομικά')
    expect(m.openSupply.value.id).toBe(3)
    expect(m.visibleSupplies.value.map((s) => s.name)).toEqual(['Γάλα', 'Φέτα'])
    m.setTab('suppliers')
    m.supplierId.value = 2
    await nextTick()
    expect(params()).toEqual({ cat: '2', tab: 'suppliers', supplier: '2' })
    expect(m.openSupplier.value.id).toBe(2)
    m.closeDrawers()
    m.setTab('supplies')
    await nextTick()
    expect(params()).toEqual({ cat: '2' })
    expect(m.countsByGroup.value).toEqual({ 1: 2, 2: 2 })
    expect(m.noSupplierCount.value).toBe(0)
    expect(m.summary.value).toBe('4 προμήθειες σε 2 κατηγορίες · 3 προμηθευτές')
  })

  it('reads the initial state from the url', () => {
    window.history.replaceState(null, '', '/admin/supplies?tab=suppliers&cat=1&supplier=3')
    const m = useSupplies(props())
    expect(m.tab.value).toBe('suppliers')
    expect(m.catId.value).toBe(1)
    expect(m.openSupplier.value.id).toBe(3)
    expect(m.openSupply.value).toBeNull()
  })

  it('search ignores the category and clears it', () => {
    const m = useSupplies(props())
    m.selectCat(1)
    expect(m.visibleSupplies.value.map((s) => s.id)).toEqual([2, 1])
    m.setSearch('φετα')
    expect(m.catId.value).toBeNull()
    expect(m.visibleSupplies.value.map((s) => s.id)).toEqual([3])
    m.setSearch('γαια')
    expect(m.visibleSupplies.value.map((s) => s.id)).toEqual([4])
    m.selectCat(2)
    expect(m.q.value).toBe('')
    m.setSearch('   ')
    expect(m.catId.value).toBe(2)
    m.setTab('suppliers')
    m.setSearch('βουν')
    expect(m.visibleSuppliers.value.map((s) => s.id)).toEqual([2])
  })

  it('setTab closes an open drawer', async () => {
    const m = useSupplies(props())
    m.supplyId.value = 1
    m.setTab('suppliers')
    expect(m.supplyId.value).toBeNull()
    m.openNew('supplier')
    expect(m.newKind.value).toBe('supplier')
    m.setTab('supplies')
    expect(m.newKind.value).toBeNull()
    expect(m.supplierId.value).toBeNull()
    await nextTick()
    expect(params()).toEqual({})
  })

  it('openNew replaces an open drawer and opening a record replaces the new form', () => {
    const m = useSupplies(props())
    m.supplyId.value = 1
    m.openNew('supply')
    expect(m.supplyId.value).toBeNull()
    expect(m.newKind.value).toBe('supply')
    m.supplyId.value = 2
    expect(m.newKind.value).toBeNull()
  })

  it('saveSupply inserts a new supply in name order, recounts and toasts', async () => {
    const m = useSupplies(props())
    const created = supply({ id: 9, name: 'Βασιλικός', groupId: 1, supplierId: 1, backupSupplierIds: [3], price: 0 })
    api.post.mockResolvedValueOnce({ supply: created })
    const input = { name: 'Βασιλικός', note: null, groupId: 1, unit: 'kg', price: 0, vatRate: null, isActive: true, supplierId: 1, backupSupplierIds: [3] }
    const saved = await m.saveSupply(input, null)
    expect(api.post).toHaveBeenCalledWith('/admin/api/supplies', input)
    expect(saved).toEqual(created)
    expect(m.supplies.value.map((s) => s.name)).toEqual(['Αγγούρια', 'Βασιλικός', 'Γάλα', 'Ντομάτες', 'Φέτα'])
    expect(m.countsByGroup.value).toEqual({ 1: 3, 2: 2 })
    expect(m.groups.value.find((g) => g.id === 1).count).toBe(3)
    expect(m.suppliers.value.find((s) => s.id === 1)).toMatchObject({ preferredCount: 2, backupCount: 1 })
    expect(m.suppliers.value.find((s) => s.id === 3)).toMatchObject({ preferredCount: 1, backupCount: 2 })
    expect(useToast().message.value).toBe('Προστέθηκε · Βασιλικός')
  })

  it('saveSupply on an existing supply replaces it, moves its group count and toasts', async () => {
    const m = useSupplies(props())
    const updated = supply({ id: 1, name: 'Ντομάτες βιολογικές', groupId: 2, supplierId: 2, backupSupplierIds: [], previousPrice: { price: 1.2, until: '2026-10-01' } })
    api.put.mockResolvedValueOnce({ supply: updated })
    await m.saveSupply({ name: 'Ντομάτες βιολογικές' }, 1)
    expect(api.put).toHaveBeenCalledWith('/admin/api/supplies/1', { name: 'Ντομάτες βιολογικές' })
    expect(m.supplies.value.filter((s) => s.id === 1)).toEqual([updated])
    expect(m.supplies.value.map((s) => s.name)).toEqual(['Αγγούρια', 'Γάλα', 'Ντομάτες βιολογικές', 'Φέτα'])
    expect(m.countsByGroup.value).toEqual({ 1: 1, 2: 3 })
    expect(m.groups.value.map((g) => g.count)).toEqual([1, 3])
    expect(m.suppliers.value.map((s) => [s.preferredCount, s.backupCount])).toEqual([[0, 1], [3, 1], [1, 0]])
    expect(useToast().message.value).toBe('Αποθηκεύτηκε · Ντομάτες βιολογικές')
  })

  it('saveSupply rethrows a validation error without touching state', async () => {
    const m = useSupplies(props())
    api.post.mockRejectedValueOnce(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { name: 'Δώστε όνομα.' }))
    await expect(m.saveSupply({ name: '' }, null)).rejects.toMatchObject({ status: 422, fields: { name: 'Δώστε όνομα.' } })
    expect(m.supplies.value).toHaveLength(4)
    expect(useToast().message.value).toBe('')
    expect(m.busy.value).toBe(false)
  })

  it('deleteSupply removes the supply, closes its drawer, recounts and toasts; rethrows a 409', async () => {
    const m = useSupplies(props())
    m.supplyId.value = 3
    api.delete.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Χρησιμοποιείται'))
    await expect(m.deleteSupply(3)).rejects.toMatchObject({ status: 409 })
    expect(m.supplies.value).toHaveLength(4)
    expect(m.supplyId.value).toBe(3)
    api.delete.mockResolvedValueOnce(null)
    await m.deleteSupply(3)
    expect(api.delete).toHaveBeenLastCalledWith('/admin/api/supplies/3')
    expect(m.supplies.value.map((s) => s.id)).not.toContain(3)
    expect(m.supplyId.value).toBeNull()
    expect(m.countsByGroup.value).toEqual({ 1: 2, 2: 1 })
    expect(m.groups.value.map((g) => g.count)).toEqual([2, 1])
    expect(m.suppliers.value.find((s) => s.id === 2)).toMatchObject({ preferredCount: 1, backupCount: 1 })
    expect(m.suppliers.value.find((s) => s.id === 1)).toMatchObject({ preferredCount: 1, backupCount: 0 })
    expect(useToast().message.value).toBe('Διαγράφηκε · Φέτα')
  })

  it('deleteSupplier patches dependants', async () => {
    const m = useSupplies(props())
    m.setTab('suppliers')
    m.supplierId.value = 2
    api.delete.mockResolvedValueOnce(null)
    await m.deleteSupplier(2)
    expect(api.delete).toHaveBeenCalledWith('/admin/api/suppliers/2')
    expect(m.suppliers.value.map((s) => s.id)).toEqual([1, 3])
    expect(m.supplierId.value).toBeNull()
    const byId = Object.fromEntries(m.supplies.value.map((s) => [s.id, s]))
    expect(byId[2].supplierId).toBeNull()
    expect(byId[3].supplierId).toBeNull()
    expect(byId[3].backupSupplierIds).toEqual([1])
    expect(byId[4].supplierId).toBe(3)
    expect(byId[4].backupSupplierIds).toEqual([])
    expect(byId[1].supplierId).toBe(1)
    expect(m.noSupplierCount.value).toBe(2)
    expect(m.suppliers.value.map((s) => [s.preferredCount, s.backupCount])).toEqual([[1, 1], [1, 1]])
    expect(m.summary.value).toBe('4 προμήθειες σε 2 κατηγορίες · 2 προμηθευτές · 2 χωρίς προμηθευτή')
    expect(useToast().message.value).toBe('Διαγράφηκε · Βουνό')
  })

  it('deleteSupplier rethrows a 409 and keeps everything', async () => {
    const m = useSupplies(props())
    api.delete.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Έχει τιμολόγια'))
    await expect(m.deleteSupplier(2)).rejects.toMatchObject({ status: 409 })
    expect(m.suppliers.value).toHaveLength(3)
    expect(m.supplies.value.find((s) => s.id === 2).supplierId).toBe(2)
  })

  it('saveSupplier inserts in name order and replaces an existing supplier', async () => {
    const m = useSupplies(props())
    const created = supplier({ id: 8, name: 'Αλφα', preferredCount: 0, backupCount: 0 })
    api.post.mockResolvedValueOnce({ supplier: created })
    await m.saveSupplier({ name: 'Αλφα' }, null)
    expect(api.post).toHaveBeenCalledWith('/admin/api/suppliers', { name: 'Αλφα' })
    expect(m.suppliers.value.map((s) => s.name)).toEqual(['Αγρός', 'Αλφα', 'Βουνό', 'Γαία'])
    expect(useToast().message.value).toBe('Προστέθηκε · Αλφα')
    const renamed = supplier({ id: 2, name: 'Ζέφυρος', preferredCount: 2, backupCount: 1, invoiceCount: 3 })
    api.put.mockResolvedValueOnce({ supplier: renamed })
    await m.saveSupplier({ name: 'Ζέφυρος' }, 2)
    expect(api.put).toHaveBeenCalledWith('/admin/api/suppliers/2', { name: 'Ζέφυρος' })
    expect(m.suppliers.value.map((s) => s.name)).toEqual(['Αγρός', 'Αλφα', 'Γαία', 'Ζέφυρος'])
    expect(m.suppliers.value.find((s) => s.id === 2).invoiceCount).toBe(3)
    expect(m.suppliers.value.find((s) => s.id === 2).preferredCount).toBe(2)
    expect(useToast().message.value).toBe('Αποθηκεύτηκε · Ζέφυρος')
  })

  it('saveSupplier rethrows a conflict', async () => {
    const m = useSupplies(props())
    api.post.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Υπάρχει ήδη', { name: 'Υπάρχει ήδη' }))
    await expect(m.saveSupplier({ name: 'Αγρός' }, null)).rejects.toMatchObject({ fields: { name: 'Υπάρχει ήδη' } })
    expect(m.suppliers.value).toHaveLength(3)
  })

  it('createGroup appends the group and toasts; a failure toasts and returns null', async () => {
    const m = useSupplies(props())
    api.post.mockResolvedValueOnce({ group: { id: 5, name: 'Κρέατα', position: 3, count: 0 } })
    const group = await m.createGroup('Κρέατα')
    expect(api.post).toHaveBeenCalledWith('/admin/api/supply-groups', { name: 'Κρέατα' })
    expect(group.id).toBe(5)
    expect(m.sortedGroups.value.map((g) => g.name)).toEqual(['Λαχανικά', 'Γαλακτοκομικά', 'Κρέατα'])
    expect(useToast().message.value).toBe('Προστέθηκε · Κρέατα')
    api.post.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Υπάρχει ήδη', { name: 'Υπάρχει ήδη' }))
    expect(await m.createGroup('Κρέατα')).toBeNull()
    expect(useToast().message.value).toBe('Υπάρχει ήδη')
    expect(m.groups.value).toHaveLength(3)
  })

  it('renameGroup renames and toasts', async () => {
    const m = useSupplies(props())
    api.put.mockResolvedValueOnce({ group: { id: 1, name: 'Φρέσκα', position: 1, count: 2 } })
    await m.renameGroup(1, 'Φρέσκα')
    expect(api.put).toHaveBeenCalledWith('/admin/api/supply-groups/1', { name: 'Φρέσκα' })
    expect(m.groups.value.find((g) => g.id === 1).name).toBe('Φρέσκα')
    expect(useToast().message.value).toBe('Μετονομάστηκε · Φρέσκα')
  })

  it('renameGroup rethrows a 409', async () => {
    const m = useSupplies(props())
    api.put.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Υπάρχει ήδη', { name: 'Υπάρχει ήδη' }))
    await expect(m.renameGroup(1, 'Γαλακτοκομικά')).rejects.toMatchObject({ status: 409, fields: { name: 'Υπάρχει ήδη' } })
    expect(m.groups.value.find((g) => g.id === 1).name).toBe('Λαχανικά')
    expect(useToast().message.value).toBe('')
  })

  it('deleteGroup clears a selected cat', async () => {
    const m = useSupplies(props())
    m.groups.value = [...m.groups.value, { id: 5, name: 'Κενή', position: 3, count: 0 }]
    m.selectCat(5)
    await nextTick()
    api.delete.mockResolvedValueOnce(null)
    await m.deleteGroup(5)
    expect(api.delete).toHaveBeenCalledWith('/admin/api/supply-groups/5')
    expect(m.catId.value).toBeNull()
    expect(m.groups.value.map((g) => g.id)).toEqual([1, 2])
    await nextTick()
    expect(params()).toEqual({})
    expect(useToast().message.value).toBe('Διαγράφηκε · Κενή')
  })

  it('deleteGroup keeps another selected cat and rethrows a 409', async () => {
    const m = useSupplies(props())
    m.selectCat(1)
    api.delete.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Έχει προμήθειες'))
    await expect(m.deleteGroup(2)).rejects.toMatchObject({ status: 409 })
    expect(m.groups.value).toHaveLength(2)
    expect(m.catId.value).toBe(1)
  })

  it('moveGroup sends the full order and keeps it on success', async () => {
    const m = useSupplies(props())
    api.put.mockResolvedValueOnce(null)
    await m.moveGroup(2, -1)
    expect(api.put).toHaveBeenCalledWith('/admin/api/supply-groups/order', { ids: [2, 1] })
    expect(m.sortedGroups.value.map((g) => [g.id, g.position])).toEqual([[2, 1], [1, 2]])
    await m.moveGroup(2, -1)
    expect(api.put).toHaveBeenCalledTimes(1)
  })

  it('moveGroup is optimistic and restores positions onto current records', async () => {
    const m = useSupplies(props())
    let rejectOrder
    api.put.mockImplementationOnce(() => new Promise((resolve, reject) => { rejectOrder = reject }))
    const moving = m.moveGroup(1, 1)
    expect(m.sortedGroups.value.map((g) => g.id)).toEqual([2, 1])
    expect(m.busy.value).toBe(true)
    api.put.mockResolvedValueOnce({ group: { id: 1, name: 'Φρέσκα', position: 1, count: 2 } })
    await m.renameGroup(1, 'Φρέσκα')
    expect(m.sortedGroups.value.map((g) => g.id)).toEqual([2, 1])
    rejectOrder(new ApiError(500, 'error', 'Σφάλμα'))
    await moving
    expect(api.put).toHaveBeenCalledWith('/admin/api/supply-groups/order', { ids: [2, 1] })
    expect(m.sortedGroups.value.map((g) => [g.id, g.name, g.position])).toEqual([[1, 'Φρέσκα', 1], [2, 'Γαλακτοκομικά', 2]])
    expect(useToast().message.value).toBe('Σφάλμα')
    expect(m.busy.value).toBe(false)
  })
})
