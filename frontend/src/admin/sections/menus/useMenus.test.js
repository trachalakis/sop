import { describe, it, expect, vi, beforeEach } from 'vitest'
import { nextTick } from 'vue'
import { flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import { useMenus } from './useMenus.js'

const languages = [{ id: 2, code: 'el_GR', name: 'Ελληνικά' }, { id: 1, code: 'en_EN', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }]
const item = (over) => ({
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: true, isArchived: false,
  printerIds: [], optionGroups: [], translations: { 2: { name: 'Χωριάτικη', description: null }, 1: { name: '', description: null } }, ...over,
})
const section = (over) => ({ id: 10, menuId: 1, position: 1, isActive: true, translations: { 2: { name: 'Σαλάτες' }, 1: { name: '' } }, printerIds: [1], optionGroups: [], itemCount: 2, ...over })

function detail() {
  return {
    id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true,
    sections: [section(), section({ id: 20, position: 2, translations: { 2: { name: 'Κυρίως' }, 1: { name: '' } }, itemCount: 1 })],
    items: [
      item({ id: 1, sectionId: 10, position: 1 }),
      item({ id: 2, sectionId: 10, position: 2, isArchived: true }),
      item({ id: 3, sectionId: 10, position: 3 }),
      item({ id: 4, sectionId: 20, position: 1, translations: { 2: { name: 'Μπριζόλα', description: null }, 1: { name: 'Steak', description: null } } }),
    ],
  }
}

function props(over = {}) {
  return {
    list: {
      menus: [
        { id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true, sectionCount: 2, itemCount: 3, archivedCount: 1 },
        { id: 7, name: 'Stuff', note: null, menuType: 'stuff', isActive: true, sectionCount: 1, itemCount: 5, archivedCount: 0 },
      ],
      languages, printers, defaultLanguageId: 2,
    },
    menu: detail(),
    ...over,
  }
}

describe('useMenus', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    window.history.replaceState(null, '', '/admin/menus')
    useToast().message.value = ''
  })

  it('mirrors the selected menu to the url and derives the lists', async () => {
    const m = useMenus(props())
    await nextTick()
    expect(window.location.search).toBe('?menu=1')
    expect(m.sections.value.map((s) => s.id)).toEqual([10, 20])
    expect(m.sectionNames.value).toEqual({ 10: 'Σαλάτες', 20: 'Κυρίως' })
    expect(m.visible.value.map((x) => x.id)).toEqual([1, 3, 4])
    expect(m.countBySection.value).toEqual({ 10: 2, 20: 1 })
    expect(m.liveCount.value).toBe(3)
    expect(m.totalItems.value).toBe(8)
    expect(m.canReorder.value).toBe(false)
  })

  it('selectMenu fetches, resets filters and ignores a stale response', async () => {
    const m = useMenus(props())
    m.selectCat(10)
    m.toggleSelect(1)
    let resolveSeven
    api.get.mockImplementationOnce(() => new Promise((r) => { resolveSeven = r }))
    api.get.mockResolvedValueOnce({ menu: { ...detail(), id: 9, name: 'Nine', items: [], sections: [] } })
    const first = m.selectMenu(7)
    expect(m.loading.value).toBe(true)
    expect(m.catId.value).toBeNull()
    expect(m.selectedIds.value).toEqual([])
    const second = m.selectMenu(9)
    await second
    expect(m.menu.value.id).toBe(9)
    resolveSeven({ menu: { ...detail(), id: 7, name: 'Stuff' } })
    await first
    expect(m.menu.value.id).toBe(9)
    expect(m.loading.value).toBe(false)
    expect(window.location.search).toBe('?menu=9')
    expect(api.get).toHaveBeenCalledWith('/admin/api/menus/7')
    expect(api.get).toHaveBeenCalledWith('/admin/api/menus/9')
  })

  it('search clears the category and disables reorder; selecting a category clears the search', () => {
    const m = useMenus(props())
    m.selectCat(10)
    expect(m.canReorder.value).toBe(true)
    m.setSearch('steak')
    expect(m.catId.value).toBeNull()
    expect(m.visible.value.map((x) => x.id)).toEqual([4])
    expect(m.canReorder.value).toBe(false)
    m.selectCat(20)
    expect(m.q.value).toBe('')
    expect(m.visible.value.map((x) => x.id)).toEqual([4])
  })

  it('the archived chip reveals archived rows and openItem finds an archived item from the url', async () => {
    window.history.replaceState(null, '', '/admin/menus?menu=1&item=2')
    const m = useMenus(props())
    expect(m.openItem.value.id).toBe(2)
    expect(m.visible.value.map((x) => x.id)).toEqual([1, 3, 4])
    m.toggleArchived()
    await nextTick()
    expect(window.location.search).toContain('archived=1')
    expect(m.visible.value.map((x) => x.id)).toEqual([1, 2, 3, 4])
  })

  it('turning a filter off drops the hidden rows from the selection', async () => {
    const m = useMenus(props())
    m.toggleArchived()
    await nextTick()
    m.toggleSelectAll()
    expect(m.selectedIds.value).toEqual([1, 2, 3, 4])
    m.toggleArchived()
    await nextTick()
    expect(m.selectedIds.value).toEqual([1, 3, 4])
  })

  it('archiveItems resolves true on success and false after a failure', async () => {
    const m = useMenus(props())
    api.put.mockResolvedValueOnce(null)
    expect(await m.archiveItems([1], true)).toBe(true)
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    expect(await m.archiveItems([3], true)).toBe(false)
    expect(useToast().message.value).toBe('Σφάλμα')
  })

  it('moveItem swaps across a hidden archived row, sends the full category order and rolls back on failure', async () => {
    const m = useMenus(props())
    m.selectCat(10)
    api.put.mockResolvedValueOnce(null)
    await m.moveItem(1, 1)
    expect(api.put).toHaveBeenCalledWith('/admin/api/sections/10/items/order', { ids: [3, 2, 1] })
    expect(m.items.value.map((x) => [x.id, x.position])).toEqual([[3, 1], [2, 2], [1, 3], [4, 1]])
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    await m.moveItem(1, -1)
    await flushPromises()
    expect(m.items.value.map((x) => x.id)).toEqual([3, 2, 1, 4])
    expect(useToast().message.value).toBe('Σφάλμα')
  })

  it('saveItem replaces the row, re-sorts a moved item and refreshes the counts', async () => {
    const m = useMenus(props())
    api.put.mockResolvedValueOnce({ item: item({ id: 1, sectionId: 20, position: 2, price: 9 }) })
    const saved = await m.saveItem({ price: 9, sectionId: 20 }, 1)
    expect(saved.sectionId).toBe(20)
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/1', { price: 9, sectionId: 20 })
    expect(m.items.value.map((x) => x.id)).toEqual([2, 3, 4, 1])
    expect(useToast().message.value).toBe('Αποθηκεύτηκε · Χωριάτικη')
    api.post.mockResolvedValueOnce({ item: item({ id: 5, sectionId: 10, position: 4, translations: { 2: { name: 'Νέο' }, 1: { name: '' } } }) })
    await m.saveItem({ sectionId: 10 }, null)
    expect(api.post).toHaveBeenCalledWith('/admin/api/sections/10/items', { sectionId: 10 })
    expect(m.items.value.map((x) => x.id)).toEqual([2, 3, 5, 4, 1])
    expect(m.menus.value[0].itemCount).toBe(4)
    expect(useToast().message.value).toBe('Προστέθηκε · Νέο')
  })

  it('saveItem rethrows so the drawer can show field errors', async () => {
    const m = useMenus(props())
    api.put.mockRejectedValueOnce(new ApiError(422, 'validation', 'Μη έγκυρα στοιχεία', { name: 'Δώστε όνομα' }))
    await expect(m.saveItem({}, 1)).rejects.toMatchObject({ fields: { name: 'Δώστε όνομα' } })
  })

  it('checkbox toggles patch one item and toast', async () => {
    const m = useMenus(props())
    api.put.mockResolvedValueOnce({ item: item({ id: 1, isActive: false }) })
    await m.setActive(1, false)
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/1', { isActive: false })
    expect(m.items.value.find((x) => x.id === 1).isActive).toBe(false)
    expect(useToast().message.value).toBe('Κρυφό · Χωριάτικη')
    api.put.mockResolvedValueOnce({ item: item({ id: 1, inStock: false }) })
    await m.setInStock(1, false)
    expect(useToast().message.value).toBe('Μη διαθέσιμο · Χωριάτικη')
  })

  it('bulk stock patches locally after a 204 and archiving drops the rows from the selection', async () => {
    const m = useMenus(props())
    m.toggleSelectAll()
    expect(m.selectedIds.value).toEqual([1, 3, 4])
    expect(m.allVisibleSelected.value).toBe(true)
    api.put.mockResolvedValueOnce(null)
    await m.setStock([1, 3], false)
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/stock', { ids: [1, 3], inStock: false })
    expect(m.items.value.filter((x) => !x.inStock).map((x) => x.id)).toEqual([1, 3])
    expect(useToast().message.value).toBe('Εκτός διαθεσιμότητας · 2 προϊόντα')
    api.put.mockResolvedValueOnce(null)
    await m.archiveItems([1], true)
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/archive', { ids: [1], isArchived: true })
    expect(m.items.value[0].isArchived).toBe(true)
    expect(m.selectedIds.value).toEqual([3, 4])
    expect(m.menus.value[0]).toMatchObject({ itemCount: 2, archivedCount: 2 })
    m.toggleSelectAll()
    expect(m.selectedIds.value).toEqual([])
  })

  it('deleteItem removes the row and closes the drawer; a 409 is rethrown', async () => {
    window.history.replaceState(null, '', '/admin/menus?menu=1&item=3')
    const m = useMenus(props())
    api.delete.mockResolvedValueOnce(null)
    await m.deleteItem(3)
    expect(m.items.value.map((x) => x.id)).toEqual([1, 2, 4])
    expect(m.itemId.value).toBeNull()
    expect(useToast().message.value).toBe('Διαγράφηκε · Χωριάτικη')
    api.delete.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Το προϊόν υπάρχει σε παραγγελίες — αρχειοθετήστε το'))
    await expect(m.deleteItem(1)).rejects.toMatchObject({ status: 409 })
    expect(m.items.value).toHaveLength(3)
  })

  it('createSection appends and selects; moveSection is optimistic with rollback; deleteSection clears the url', async () => {
    const m = useMenus(props())
    api.post.mockResolvedValueOnce({ section: section({ id: 30, position: 3, translations: { 2: { name: 'Γλυκά' }, 1: { name: '' } }, itemCount: 0 }) })
    await m.createSection('Γλυκά')
    expect(api.post).toHaveBeenCalledWith('/admin/api/menus/1/sections', { translations: { 2: { name: 'Γλυκά' } } })
    expect(m.sections.value.map((s) => s.id)).toEqual([10, 20, 30])
    expect(m.catId.value).toBe(30)
    expect(m.menus.value[0].sectionCount).toBe(3)
    api.put.mockResolvedValueOnce(null)
    await m.moveSection(30, -1)
    expect(api.put).toHaveBeenCalledWith('/admin/api/menus/1/sections/order', { ids: [10, 30, 20] })
    expect(m.sections.value.map((s) => [s.id, s.position])).toEqual([[10, 1], [30, 2], [20, 3]])
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    await m.moveSection(30, -1)
    expect(m.sections.value.map((s) => s.id)).toEqual([10, 30, 20])
    api.delete.mockResolvedValueOnce(null)
    await m.deleteSection(30)
    expect(m.sections.value.map((s) => s.id)).toEqual([10, 20])
    expect(m.catId.value).toBeNull()
    expect(window.location.search).not.toContain('cat=')
  })

  it('saveSection replaces the section; applyDefaultGroups reloads the menu', async () => {
    const m = useMenus(props())
    api.put.mockResolvedValueOnce({ section: section({ printerIds: [] }) })
    await m.saveSection(10, { printerIds: [] })
    expect(api.put).toHaveBeenCalledWith('/admin/api/sections/10', { printerIds: [] })
    expect(m.sections.value[0].printerIds).toEqual([])
    api.post.mockResolvedValueOnce({ updated: 2 })
    api.get.mockResolvedValueOnce({ menu: { ...detail(), items: detail().items.map((x) => ({ ...x, optionGroups: [{ title: 'Σως' }] })) } })
    const updated = await m.applyDefaultGroups(10)
    expect(updated).toBe(2)
    expect(api.post).toHaveBeenCalledWith('/admin/api/sections/10/apply-default-groups', {})
    expect(m.items.value[0].optionGroups).toHaveLength(1)
    expect(useToast().message.value).toBe('Προστέθηκαν σε 2 προϊόντα')
  })

  it('createMenu switches to the new tab; updateMenu patches the summary and the open detail', async () => {
    const m = useMenus(props())
    api.post.mockResolvedValueOnce({ menu: { ...detail(), id: 12, name: 'Brunch', sections: [], items: [] } })
    await m.createMenu({ name: 'Brunch', menuType: 'a_la_carte' })
    expect(m.menu.value.id).toBe(12)
    expect(window.location.search).toBe('?menu=12')
    expect(m.menus.value.map((x) => x.name)).toEqual(['À la carte', 'Brunch', 'Stuff'])
    api.put.mockResolvedValueOnce({ menu: { id: 12, name: 'Brunch 2', note: 'Κυριακές', menuType: 'a_la_carte', isActive: false, sectionCount: 0, itemCount: 0, archivedCount: 0 } })
    await m.updateMenu(12, { name: 'Brunch 2', note: 'Κυριακές', isActive: false })
    expect(m.menu.value).toMatchObject({ name: 'Brunch 2', note: 'Κυριακές', isActive: false })
    expect(m.menus.value.map((x) => x.name)).toEqual(['À la carte', 'Stuff', 'Brunch 2'])
    expect(useToast().message.value).toBe('Αποθηκεύτηκε · Brunch 2')
  })

  it('copy toasts the result and refreshes the list counts', async () => {
    const m = useMenus(props())
    api.post.mockResolvedValueOnce({ copied: 2, skipped: 1 })
    api.get.mockResolvedValueOnce({ menus: [{ ...props().list.menus[0] }, { ...props().list.menus[1], itemCount: 7 }], languages, printers, defaultLanguageId: 2 })
    await m.copyItems([1, 3], [7], false)
    expect(api.post).toHaveBeenCalledWith('/admin/api/items/copy', { ids: [1, 3], targetMenuIds: [7], overwrite: false })
    expect(useToast().message.value).toBe('Αντιγράφηκαν 2, παραλείφθηκαν 1')
    expect(m.menus.value[1].itemCount).toBe(7)
    api.post.mockResolvedValueOnce({ copied: 3, skipped: 0 })
    api.get.mockResolvedValueOnce({ menus: props().list.menus, languages, printers, defaultLanguageId: 2 })
    await m.copySection(10, [7], true)
    expect(api.post).toHaveBeenCalledWith('/admin/api/sections/10/copy', { targetMenuIds: [7], overwrite: true })
  })

  it('moveSection re-orders the all-items list and the next save lands last in the moved category', async () => {
    const m = useMenus(props())
    api.put.mockResolvedValueOnce(null)
    await m.moveSection(20, -1)
    expect(m.sections.value.map((s) => s.id)).toEqual([20, 10])
    expect(m.items.value.map((x) => x.id)).toEqual([4, 1, 2, 3])
    api.post.mockResolvedValueOnce({ item: item({ id: 5, sectionId: 20, position: 2, translations: { 2: { name: 'Νέο' }, 1: { name: '' } } }) })
    await m.saveItem({ sectionId: 20 }, null)
    expect(m.items.value.map((x) => x.id)).toEqual([4, 5, 1, 2, 3])
    m.selectCat(10)
    api.put.mockResolvedValueOnce(null)
    await m.moveItem(3, -1)
    expect(api.put).toHaveBeenLastCalledWith('/admin/api/sections/10/items/order', { ids: [3, 2, 1] })
  })

  it('a write that resolves after switching menus does not touch the new menu', async () => {
    const m = useMenus(props())
    let resolveToggle
    api.put.mockImplementationOnce(() => new Promise((r) => { resolveToggle = r }))
    const toggled = m.setActive(1, false)
    api.get.mockResolvedValueOnce({ menu: { ...detail(), id: 7, name: 'Stuff' } })
    await m.selectMenu(7)
    const before = JSON.stringify(m.items.value)
    const counts = { ...m.menus.value[1] }
    resolveToggle({ item: item({ id: 1, isActive: false }) })
    await expect(toggled).resolves.toMatchObject({ id: 1 })
    expect(JSON.stringify(m.items.value)).toBe(before)
    expect(m.menu.value.id).toBe(7)
    expect(m.menus.value[1]).toEqual(counts)
  })

  it('a failed reorder rolls back to the old order without losing changes made in the meantime', async () => {
    const m = useMenus(props())
    m.selectCat(10)
    let rejectOrder
    api.put.mockImplementationOnce(() => new Promise((resolve, reject) => { rejectOrder = reject }))
    const moving = m.moveItem(1, 1)
    expect(m.items.value.map((x) => x.id)).toEqual([3, 2, 1, 4])
    api.put.mockResolvedValueOnce({ item: item({ id: 1, isActive: false, position: 3 }) })
    await m.setActive(1, false)
    rejectOrder(new ApiError(500, 'error', 'Σφάλμα'))
    await moving
    // Positions restore to 1,2,3; item 1 is now inactive so it sinks below the active rows.
    expect(m.items.value.map((x) => [x.id, x.position])).toEqual([[2, 2], [3, 3], [1, 1], [4, 1]])
    expect(m.items.value.find((x) => x.id === 1).isActive).toBe(false)
    expect(useToast().message.value).toBe('Σφάλμα')
  })

  it('a failed section reorder keeps a section created in the meantime', async () => {
    const m = useMenus(props())
    let rejectOrder
    api.put.mockImplementationOnce(() => new Promise((resolve, reject) => { rejectOrder = reject }))
    const moving = m.moveSection(20, -1)
    api.post.mockResolvedValueOnce({ section: section({ id: 30, position: 3, translations: { 2: { name: 'Γλυκά' }, 1: { name: '' } }, itemCount: 0 }) })
    await m.createSection('Γλυκά')
    rejectOrder(new ApiError(500, 'error', 'Σφάλμα'))
    await moving
    expect(m.sections.value.map((s) => [s.id, s.position])).toEqual([[10, 1], [20, 2], [30, 3]])
    expect(m.catId.value).toBe(30)
  })

  it('starts without a menu when the list is empty', () => {
    const m = useMenus(props({ list: { menus: [], languages, printers, defaultLanguageId: 2 }, menu: null }))
    expect(m.menu.value).toBeNull()
    expect(m.visible.value).toEqual([])
    expect(m.sections.value).toEqual([])
  })
})
