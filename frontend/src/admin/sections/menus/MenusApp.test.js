import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import MenusApp from './MenusApp.vue'

const languages = [{ id: 2, code: 'el', name: 'Ελληνικά' }, { id: 1, code: 'en', name: 'English' }]
const printers = [{ id: 1, name: 'Κουζίνα' }]
const item = (over) => ({
  id: 1, sectionId: 10, position: 1, price: 8.5, priceUnit: 'item', isActive: true, inStock: true, isArchived: false, printerIds: [], optionGroups: [],
  translations: { el: { name: 'Χωριάτικη', description: null }, en: { name: 'Greek salad', description: null } }, ...over,
})
const section = (over) => ({ id: 10, menuId: 1, position: 1, isActive: true, translations: { el: { name: 'Σαλάτες' }, en: { name: 'Salads' } }, printerIds: [1], optionGroups: [], itemCount: 3, ...over })

function detail() {
  return {
    id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true,
    sections: [section(), section({ id: 20, position: 2, translations: { el: { name: 'Κυρίως' }, en: { name: '' } }, itemCount: 1 })],
    items: [
      item({ id: 1 }),
      item({ id: 2, position: 2, isArchived: true, translations: { el: { name: 'Παλιό', description: null }, en: { name: '', description: null } } }),
      item({ id: 3, position: 3, translations: { el: { name: 'Ντάκος', description: 'Με ντομάτα' }, en: { name: '', description: null } } }),
      item({ id: 4, sectionId: 20, translations: { el: { name: 'Μπριζόλα', description: null }, en: { name: 'Steak', description: null } } }),
    ],
  }
}

function props(over = {}) {
  return {
    list: {
      menus: [
        { id: 1, name: 'À la carte', note: null, menuType: 'a_la_carte', isActive: true, sectionCount: 2, itemCount: 3, archivedCount: 1 },
        { id: 7, name: 'Stuff', note: 'Κουζίνα', menuType: 'stuff', isActive: true, sectionCount: 1, itemCount: 5, archivedCount: 0 },
      ],
      languages, printers, defaultLanguage: 'el',
    },
    menu: detail(),
    printUrl: '/admin/menu/print?menu={id}&template=menu&lang=el',
    ...over,
  }
}

function mountApp(p = props()) { return mount(MenusApp, { props: p, attachTo: document.body }) }
const rows = (w) => w.findAll('.bo-table__row')
const names = (w) => rows(w).map((r) => r.find('[data-test="name"]').text())

describe('MenusApp', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    document.body.innerHTML = ''
    window.history.replaceState(null, '', '/admin/menus')
    useToast().message.value = ''
  })

  it('renders header, tabs, categories and rows from the props', () => {
    const w = mountApp()
    expect(w.find('.bo-header__summary').text()).toBe('2 μενού · 8 προϊόντα συνολικά')
    expect(w.find('[data-test="print"]').attributes('href')).toBe('/admin/menu/print?menu=1&template=menu&lang=el')
    expect(w.findAll('.bo-tab')).toHaveLength(2)
    expect(w.findAll('.bo-tab')[0].classes()).toContain('is-active')
    expect(w.find('.bo-cats__head').text()).toBe('Κατηγορίες · 2')
    expect(w.find('[data-test="cat-10"] .bo-cats__count').text()).toBe('2')
    expect(w.find('[data-test="list-title"]').text()).toBe('À la carte · όλα τα 3 προϊόντα')
    expect(names(w)).toEqual(['Χωριάτικη', 'Ντάκος', 'Μπριζόλα'])
    expect(w.find('[data-test="copy-cat"]').exists()).toBe(false)
    expect(w.find('[data-test="bulk"]').exists()).toBe(false)
  })

  it('switches tab: fetches the menu, resets the category and shows the new rows', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    api.get.mockResolvedValueOnce({ menu: { ...detail(), id: 7, name: 'Stuff', sections: [section({ id: 70, menuId: 7 })], items: [item({ id: 70, sectionId: 70, translations: { el: { name: 'Φαγητό προσωπικού' }, en: { name: '' } } })] } })
    await w.findAll('.bo-tab')[1].trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/menus/7')
    expect(window.location.search).toBe('?menu=7')
    expect(names(w)).toEqual(['Φαγητό προσωπικού'])
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="list-title"]').text()).toBe('Stuff · όλα τα 1 προϊόντα')
  })

  it('selects a category, then search clears it and disables reorder', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    expect(names(w)).toEqual(['Χωριάτικη', 'Ντάκος'])
    expect(w.find('[data-test="list-title"]').text()).toBe('Σαλάτες · 2')
    expect(w.find('[data-test="copy-cat"]').exists()).toBe(true)
    expect(rows(w)[0].find('.bo-reorder__btn:last-child').attributes('disabled')).toBeUndefined()
    await w.find('[data-test="search"]').setValue('steak')
    expect(w.find('[data-test="list-title"]').text()).toBe('Αποτελέσματα για «steak» · 1')
    expect(names(w)).toEqual(['Μπριζόλα'])
    expect(rows(w)[0].find('[data-test="sub"]').text()).toBe('Κυρίως · —')
    expect(rows(w)[0].find('.bo-reorder__btn:last-child').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="copy-cat"]').exists()).toBe(false)
    await w.find('[data-test="search"]').setValue('zzz')
    expect(w.find('.bo-empty').text()).toBe('Δεν βρέθηκαν προϊόντα για «zzz» στο μενού À la carte.')
  })

  it('toggles the active and stock checkboxes through the API', async () => {
    const w = mountApp()
    api.put.mockResolvedValueOnce({ item: item({ id: 1, isActive: false }) })
    await rows(w)[0].find('[data-test="active"]').setValue(false)
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/1', { isActive: false })
    expect(rows(w)[0].classes()).toContain('is-inactive')
    expect(w.find('.bo-toast').text()).toBe('Κρυφό · Χωριάτικη')
    api.put.mockResolvedValueOnce({ item: item({ id: 3, inStock: false, translations: { el: { name: 'Ντάκος' }, en: { name: '' } } }) })
    await rows(w)[1].find('[data-test="stock"]').setValue(false)
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/3', { inStock: false })
    expect(rows(w)[1].classes()).toContain('is-out')
  })

  it('keeps the checkboxes where they were when the save fails', async () => {
    const w = mountApp()
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    const active = rows(w)[0].find('[data-test="active"]')
    await active.setValue(false)
    await flushPromises()
    expect(active.element.checked).toBe(true)
    expect(w.find('.bo-toast').text()).toBe('Σφάλμα')
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    const stock = rows(w)[1].find('[data-test="stock"]')
    await stock.setValue(false)
    await flushPromises()
    expect(stock.element.checked).toBe(true)
    expect(rows(w)[1].classes()).not.toContain('is-out')
  })

  it('reorders inside a category and restores the order when the server fails', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    api.put.mockResolvedValueOnce(null)
    await rows(w)[0].find('.bo-reorder__btn:last-child').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/sections/10/items/order', { ids: [3, 2, 1] })
    expect(names(w)).toEqual(['Ντάκος', 'Χωριάτικη'])
    api.put.mockRejectedValueOnce(new ApiError(500, 'error', 'Σφάλμα'))
    await rows(w)[1].find('.bo-reorder__btn:first-child').trigger('click')
    await flushPromises()
    expect(names(w)).toEqual(['Ντάκος', 'Χωριάτικη'])
    expect(w.find('.bo-toast').text()).toBe('Σφάλμα')
  })

  it('select-all shows the bulk bar and bulk stock patches the visible rows', async () => {
    const w = mountApp()
    await w.find('[data-test="select-all"]').trigger('change')
    expect(w.find('[data-test="bulk"] .bo-bulkbar__text').text()).toBe('3 προϊόντα επιλεγμένα')
    api.put.mockResolvedValueOnce(null)
    await w.find('[data-test="bulk-out"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/stock', { ids: [1, 3, 4], inStock: false })
    expect(rows(w).every((r) => r.classes().includes('is-out'))).toBe(true)
    expect(w.find('.bo-toast').text()).toBe('Εκτός διαθεσιμότητας · 3 προϊόντα')
    await w.find('[data-test="bulk-clear"]').trigger('click')
    expect(w.find('[data-test="bulk"]').exists()).toBe(false)
  })

  it('bulk actions skip rows a filter has hidden since they were selected', async () => {
    const w = mountApp()
    await w.find('[data-test="archived-chip"]').trigger('click')
    await w.find('[data-test="select-all"]').trigger('change')
    expect(w.find('[data-test="bulk"] .bo-bulkbar__text').text()).toBe('4 προϊόντα επιλεγμένα')
    await w.find('[data-test="archived-chip"]').trigger('click')
    expect(w.find('[data-test="bulk"] .bo-bulkbar__text').text()).toBe('3 προϊόντα επιλεγμένα')
    api.put.mockResolvedValueOnce(null)
    await w.find('[data-test="bulk-out"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/items/stock', { ids: [1, 3, 4], inStock: false })
  })

  it('treats an unknown ?cat= as all items and adds into the first category', async () => {
    window.history.replaceState(null, '', '/admin/menus?menu=1&cat=99')
    const w = mountApp()
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
    await w.find('[data-test="add-item"]').trigger('click')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Νέο προϊόν · À la carte · Σαλάτες')
    expect(w.find('[data-test="section"]').element.value).toBe('10')
  })

  it('opens the drawer from ?item= even for an archived item', () => {
    window.history.replaceState(null, '', '/admin/menus?menu=1&item=2')
    const w = mountApp()
    expect(w.find('.bo-drawer__title').text()).toBe('Παλιό')
    expect(w.find('[data-test="archive"]').text()).toBe('Επαναφορά')
  })

  it('saving from the drawer replaces the row and closes', async () => {
    const w = mountApp()
    await rows(w)[0].find('[data-test="name"]').trigger('click')
    expect(window.location.search).toContain('item=1')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Επεξεργασία προϊόντος · À la carte · Σαλάτες')
    await w.find('.bo-drawer [data-test="price"]').setValue('9,90')
    api.put.mockResolvedValueOnce({ item: item({ id: 1, price: 9.9 }) })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(api.put.mock.calls[0][0]).toBe('/admin/api/items/1')
    expect(api.put.mock.calls[0][1]).toMatchObject({ price: 9.9, sectionId: 10 })
    expect(Object.keys(api.put.mock.calls[0][1])).not.toContain('barcode')
    expect(rows(w)[0].find('[data-test="price"]').text()).toBe('€9,90')
    expect(w.find('.bo-drawer').exists()).toBe(false)
    expect(w.find('.bo-toast').text()).toBe('Αποθηκεύτηκε · Χωριάτικη')
  })

  it('adds a new item into the selected category', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-20"]').trigger('click')
    await w.find('[data-test="add-item"]').trigger('click')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Νέο προϊόν · À la carte · Κυρίως')
    await w.find('[data-test="name-default"]').setValue('Σουβλάκι')
    await w.find('.bo-drawer [data-test="price"]').setValue('4')
    api.post.mockResolvedValueOnce({ item: item({ id: 9, sectionId: 20, position: 2, price: 4, translations: { el: { name: 'Σουβλάκι' }, en: { name: '' } } }) })
    await w.find('[data-test="save"]').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][0]).toBe('/admin/api/sections/20/items')
    expect(names(w)).toEqual(['Μπριζόλα', 'Σουβλάκι'])
    expect(w.find('.bo-toast').text()).toBe('Προστέθηκε · Σουβλάκι')
  })

  it('copies the selection to another menu and toasts the result', async () => {
    const w = mountApp()
    await rows(w)[0].find('[data-test="select"]').trigger('change')
    await rows(w)[1].find('[data-test="select"]').trigger('change')
    await w.find('[data-test="bulk-copy"]').trigger('click')
    expect(w.find('.bo-modal__title').text()).toBe('Αντιγραφή 2 προϊόντα')
    await w.find('[data-test="target-7"]').setValue(true)
    api.post.mockResolvedValueOnce({ copied: 2, skipped: 0 })
    api.get.mockResolvedValueOnce({ menus: props().list.menus.map((m) => (m.id === 7 ? { ...m, itemCount: 7 } : m)), languages, printers, defaultLanguage: 'el' })
    await w.find('[data-test="submit"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/items/copy', { ids: [1, 3], targetMenuIds: [7], overwrite: false })
    expect(w.find('.bo-toast').text()).toBe('Αντιγράφηκαν 2, παραλείφθηκαν 0')
    expect(w.find('.bo-modal').exists()).toBe(false)
    expect(w.find('[data-test="bulk"]').exists()).toBe(false)
    expect(w.findAll('.bo-tab')[1].find('.bo-tab__note').text()).toBe('Κουζίνα · 7 προϊόντα')
  })

  it('copies the selected category from the toolbar', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    await w.find('[data-test="copy-cat"]').trigger('click')
    expect(w.find('.bo-modal__title').text()).toBe('Αντιγραφή Σαλάτες (2 προϊόντα)')
    await w.find('[data-test="target-7"]').setValue(true)
    api.post.mockResolvedValueOnce({ copied: 2, skipped: 0 })
    api.get.mockResolvedValueOnce({ menus: props().list.menus, languages, printers, defaultLanguage: 'el' })
    await w.find('[data-test="submit"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/sections/10/copy', { targetMenuIds: [7], overwrite: false })
  })

  it('creates a menu and switches to its tab; the gear edits the current menu', async () => {
    const w = mountApp()
    await w.find('[data-test="menu-create"]').trigger('click')
    await w.find('[data-test="menu-name"]').setValue('Brunch')
    api.post.mockResolvedValueOnce({ menu: { ...detail(), id: 12, name: 'Brunch', sections: [], items: [] } })
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/menus', { name: 'Brunch', note: null, menuType: 'a_la_carte' })
    expect(w.findAll('.bo-tab').map((tab) => tab.find('.bo-tab__label').text())).toEqual(['À la carte', 'Brunch', 'Stuff'])
    expect(w.findAll('.bo-tab')[1].classes()).toContain('is-active')
    expect(window.location.search).toBe('?menu=12')
    expect(w.find('.bo-empty').text()).toContain('δεν έχει ακόμη προϊόντα')
    await w.find('[data-test="menu-settings"]').trigger('click')
    expect(w.find('[data-test="menu-name"]').element.value).toBe('Brunch')
    api.put.mockResolvedValueOnce({ menu: { id: 12, name: 'Brunch', note: 'Κυριακές', menuType: 'a_la_carte', isActive: true, sectionCount: 0, itemCount: 0, archivedCount: 0 } })
    await w.find('[data-test="menu-note"]').setValue('Κυριακές')
    await w.find('[data-test="menu-submit"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/menus/12', { name: 'Brunch', note: 'Κυριακές', menuType: 'a_la_carte', isActive: true })
    expect(w.findAll('.bo-tab')[1].find('.bo-tab__note').text()).toBe('Κυριακές · 0 προϊόντα')
  })

  it('the archived chip reveals faded archived rows', async () => {
    const w = mountApp()
    await w.find('[data-test="archived-chip"]').trigger('click')
    await flushPromises()
    expect(window.location.search).toContain('archived=1')
    expect(names(w)).toEqual(['Χωριάτικη', 'Παλιό', 'Ντάκος', 'Μπριζόλα'])
    expect(rows(w)[1].classes()).toContain('is-archived')
    expect(w.find('[data-test="archived-chip"]').attributes('aria-pressed')).toBe('true')
  })

  it('opens the category drawer from the pane and adds a category from the field', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-10"]').trigger('click')
    await w.find('[data-test="cat-settings"]').trigger('click')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Κατηγορία · À la carte')
    expect(w.find('[data-test="footer-count"]').text()).toBe('2 προϊόντα στην κατηγορία')
    await w.find('.bo-drawer__header .bo-btn--round').trigger('click')
    expect(w.find('.bo-drawer').exists()).toBe(false)
    api.post.mockResolvedValueOnce({ section: section({ id: 30, position: 3, translations: { el: { name: 'Γλυκά' }, en: { name: '' } }, itemCount: 0 }) })
    await w.find('[data-test="new-cat"]').setValue('Γλυκά')
    await w.find('.bo-cats__add').trigger('submit')
    await flushPromises()
    expect(api.post).toHaveBeenCalledWith('/admin/api/menus/1/sections', { translations: { el: { name: 'Γλυκά' } } })
    expect(w.find('[data-test="cat-30"]').classes()).toContain('is-selected')
    expect(w.find('.bo-empty').text()).toContain('Δεν υπάρχουν ακόμη προϊόντα σε αυτή την κατηγορία')
  })

  it('Escape closes the copy dialog first and leaves the item drawer open', async () => {
    const w = mountApp()
    await rows(w)[0].find('[data-test="name"]').trigger('click')
    await w.find('[data-test="copy"]').trigger('click')
    expect(w.find('.bo-modal').exists()).toBe(true)
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(w.find('.bo-modal').exists()).toBe(false)
    expect(w.find('.bo-drawer').exists()).toBe(true)
    expect(window.location.search).toContain('item=')
    window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
    await flushPromises()
    expect(w.find('.bo-drawer').exists()).toBe(false)
  })

  it('shows the empty prompt when there are no menus', () => {
    const w = mountApp(props({ list: { menus: [], languages, printers, defaultLanguage: 'el' }, menu: null }))
    expect(w.find('.bo-card--dashed').text()).toContain('Δημιουργήστε το πρώτο')
    expect(w.find('[data-test="print"]').exists()).toBe(false)
    expect(w.find('[data-test="menu-create"]').exists()).toBe(true)
  })
})
