import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import SuppliesApp from './SuppliesApp.vue'

const supply = (over) => ({
  id: 1, name: 'Ντομάτες', note: 'Κρήτης', groupId: 1, unit: 'kg', price: 1.5, vatRate: 13, isActive: true,
  supplierId: 1, backupSupplierIds: [3], previousPrice: null, ...over,
})
const supplier = (over) => ({
  id: 1, name: 'Αγρός', contactPerson: 'Μανώλης', telephone: '2821000000', email: 'agros@example.gr', deliveryDays: [1, 3, 5], note: 'Ελάχιστη €80',
  preferredCount: 2, backupCount: 1, invoiceCount: 0, ...over,
})

function data() {
  return {
    groups: [
      { id: 1, name: 'Λαχανικά', position: 1, count: 2 },
      { id: 2, name: 'Γαλακτοκομικά', position: 2, count: 2 },
    ],
    supplies: [
      supply(),
      supply({ id: 2, name: 'Αγγούρια', note: null, isActive: false, backupSupplierIds: [], price: 0 }),
      supply({ id: 3, name: 'Τυρί φέτα', note: 'ΠΟΠ', groupId: 2, unit: 'kg', price: 9, supplierId: 2, backupSupplierIds: [3] }),
      supply({ id: 4, name: 'Γάλα', note: null, groupId: 2, unit: 'item', price: 0, supplierId: null, backupSupplierIds: [] }),
    ],
    suppliers: [
      supplier(),
      supplier({ id: 2, name: 'Βουνό', contactPerson: null, telephone: null, email: null, deliveryDays: [1, 2, 3, 4, 5, 6], note: null, preferredCount: 1, backupCount: 0, invoiceCount: 3 }),
      supplier({ id: 3, name: 'Γαία', contactPerson: null, telephone: null, email: null, deliveryDays: [], note: null, preferredCount: 0, backupCount: 2 }),
    ],
    units: [{ id: 'kg', label: 'Κιλό' }, { id: 'item', label: 'Τεμάχιο' }],
  }
}

const props = () => ({ data: data() })

const mounted = []
function mountApp(p = props()) {
  const w = mount(SuppliesApp, { props: p, attachTo: document.body })
  mounted.push(w)
  return w
}
const rows = (w) => w.findAll('.bo-table__row')
const names = (w) => rows(w).map((r) => r.find('[data-test="name"]').text())
const catNames = (w) => w.findAll('.bo-cats--list .bo-cats__row:not([data-test="cat-all"]) .bo-cats__name').map((n) => n.text())
const pressEscape = async () => { window.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' })); await flushPromises() }
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))

describe('SuppliesApp', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    document.body.innerHTML = ''
    window.history.replaceState(null, '', '/admin/supplies')
    window.scrollTo = vi.fn() // jsdom has none; choosing a category scrolls the page to the top
    useToast().message.value = ''
  })

  afterEach(() => {
    // An open drawer stays on the shared overlay stack until it unmounts, which would swallow the next test's Escape.
    while (mounted.length > 0) mounted.pop().unmount()
  })

  it('renders the header summary, the tabs and the categories', () => {
    const w = mountApp()
    expect(w.find('.bo-header__summary').text()).toBe('4 προμήθειες σε 2 κατηγορίες · 3 προμηθευτές · 1 χωρίς προμηθευτή')
    expect(w.find('[data-test="shopping-link"]').exists()).toBe(false)
    const tabs = w.findAll('.bo-tab')
    expect(tabs.map((x) => x.text())).toEqual(['Προμήθειες', 'Προμηθευτές'])
    expect(tabs[0].classes()).toContain('is-active')
    expect(w.find('.bo-cats__head').text()).toBe('Κατηγορίες · 2')
    expect(w.find('[data-test="cat-all"] .bo-cats__count').text()).toBe('4')
    expect(w.find('[data-test="cat-2"] .bo-cats__count').text()).toBe('2')
    expect(w.find('[data-test="list-title"]').text()).toBe('Όλες οι προμήθειες · 4')
    expect(w.find('[data-test="add-supply"]').text()).toBe('Προσθήκη προμήθειας')
    expect(w.find('[data-test="add-supplier"]').exists()).toBe(false)
    expect(names(w)).toEqual(['Γάλα', 'Ντομάτες', 'Τυρί φέτα']) // inactive Αγγούρια hidden by default
  })

  it('renders every supply cell: category, unit, preferred supplier, price, back-ups, faded when inactive', async () => {
    const w = mountApp()
    await w.find('[data-test="toggle-inactive-supplies"]').trigger('click')
    const [milk, tomatoes, , cucumbers] = rows(w)
    expect(tomatoes.find('[data-test="sub"]').text()).toBe('Κρήτης')
    expect(tomatoes.find('[data-test="cat"]').text()).toBe('Λαχανικά')
    expect(tomatoes.find('[data-test="unit"]').text()).toBe('Κιλό')
    expect(tomatoes.find('[data-test="preferred"]').text()).toBe('Αγρός')
    expect(tomatoes.find('[data-test="price"]').text()).toBe('€1,50 / Κιλό')
    expect(tomatoes.find('[data-test="also"]').text()).toBe('Γαία')
    expect(tomatoes.classes()).not.toContain('is-faded')
    expect(cucumbers.classes()).toContain('is-faded')
    expect(cucumbers.find('[data-test="sub"]').text()).toBe('Ανενεργή')
    expect(cucumbers.find('[data-test="price"]').exists()).toBe(false)
    expect(cucumbers.find('[data-test="also"]').text()).toBe('—')
    expect(milk.find('[data-test="preferred"]').text()).toBe('Χωρίς προμηθευτή')
    expect(milk.find('[data-test="unit"]').text()).toBe('Τεμάχιο')
    expect(milk.find('[data-test="sub"]').exists()).toBe(false)
  })

  it('selecting a category filters the rows and sets the title', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-2"]').trigger('click')
    expect(names(w)).toEqual(['Γάλα', 'Τυρί φέτα'])
    expect(w.find('[data-test="list-title"]').text()).toBe('Γαλακτοκομικά · 2')
    expect(w.find('[data-test="cat-2"]').classes()).toContain('is-selected')
    expect(params()).toEqual({ cat: '2' })
  })

  it('searching ignores accents, clears the category and shows the group in the sub-line', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-1"]').trigger('click')
    await w.find('[data-test="search"]').setValue('τυρ')
    expect(w.find('[data-test="list-title"]').text()).toBe('Αποτελέσματα για «τυρ» · 1')
    expect(names(w)).toEqual(['Τυρί φέτα'])
    expect(rows(w)[0].find('[data-test="sub"]').text()).toBe('Γαλακτοκομικά')
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
    expect(params()).toEqual({})
    await w.find('[data-test="search"]').setValue('zzz')
    expect(w.find('.bo-empty').text()).toBe('Δεν βρέθηκε τίποτα για «zzz».')
  })

  it('shows the empty prompts for an empty category and for a new category', async () => {
    api.post.mockResolvedValueOnce({ group: { id: 3, name: 'Γλυκά', position: 3, count: 0 } })
    const w = mountApp()
    await w.find('[data-test="new-cat"]').setValue('Γλυκά')
    await w.find('.bo-cats__add').trigger('submit')
    await flushPromises()
    expect(w.find('.bo-empty').text()).toBe('Τίποτα στην κατηγορία Γλυκά ακόμη. Προσθέστε μια προμήθεια.')
  })

  it('renders the suppliers table from ?tab=suppliers', () => {
    window.history.replaceState(null, '', '/admin/supplies?tab=suppliers')
    const w = mountApp()
    expect(w.findAll('.bo-tab')[1].classes()).toContain('is-active')
    expect(w.find('.bo-cats').exists()).toBe(false)
    expect(w.find('[data-test="list-title"]').text()).toBe('3 προμηθευτές')
    expect(names(w)).toEqual(['Αγρός', 'Βουνό', 'Γαία'])
    const [agros, vouno, gaia] = rows(w)
    expect(agros.find('[data-test="delivers"]').text()).toBe('Δευ, Τετ, Παρ')
    expect(agros.find('[data-test="preferred-for"]').text()).toBe('2 προμήθειες')
    expect(agros.find('[data-test="groups"]').text()).toBe('Λαχανικά')
    expect(agros.find('[data-test="contact"]').text()).toBe('Μανώλης2821000000 · agros@example.gr')
    expect(vouno.find('[data-test="delivers"]').text()).toBe('Δευ–Σάβ')
    expect(vouno.find('[data-test="preferred-for"]').text()).toBe('1 προμήθεια')
    expect(vouno.find('[data-test="groups"]').text()).toBe('Γαλακτοκομικά')
    expect(gaia.find('[data-test="delivers"]').text()).toBe('Χωρίς παράδοση · παραλαβή')
    expect(gaia.find('[data-test="preferred-for"]').text()).toBe('0 προμήθειες')
    expect(gaia.find('[data-test="groups"]').text()).toBe('—')
  })

  it('puts the show-inactive toggle below and outside the suppliers card, and it reveals inactive suppliers', async () => {
    window.history.replaceState(null, '', '/admin/supplies?tab=suppliers')
    const p = props()
    p.data.suppliers[1].isActive = false
    const w = mountApp(p)
    expect(names(w)).toEqual(['Αγρός', 'Γαία'])
    const toggle = w.find('[data-test="toggle-inactive"]')
    expect(toggle.exists()).toBe(true)
    expect(toggle.element.closest('.bo-card')).toBeNull()
    expect(toggle.text()).toBe('Εμφάνιση ανενεργών (1)')
    await toggle.trigger('click')
    expect(names(w)).toEqual(['Αγρός', 'Γαία', 'Βουνό']) // inactive Βουνό sinks to the bottom
    expect(toggle.text()).toBe('Απόκρυψη ανενεργών')
  })

  it('switching tabs clears the search so a supplies query does not pre-filter the suppliers', async () => {
    const w = mountApp()
    await w.find('[data-test="search"]').setValue('τυρ')
    await w.findAll('.bo-tab')[1].trigger('click')
    expect(w.find('[data-test="search"]').element.value).toBe('')
    expect(w.find('[data-test="search"]').attributes('placeholder')).toBe('Αναζήτηση προμηθευτή')
    expect(names(w)).toEqual(['Αγρός', 'Βουνό', 'Γαία'])
    await w.find('[data-test="search"]').setValue('2821')
    expect(names(w)).toEqual(['Αγρός'])
    expect(params()).toEqual({ tab: 'suppliers' })
    await w.findAll('.bo-tab')[0].trigger('click')
    expect(w.find('[data-test="search"]').element.value).toBe('')
    expect(names(w)).toHaveLength(3)
  })

  it('hides inactive supplies by default; the toggle sits outside the card, reveals them with the count, inactive at the bottom', async () => {
    const w = mountApp()
    expect(names(w)).toEqual(['Γάλα', 'Ντομάτες', 'Τυρί φέτα'])
    const toggle = w.find('[data-test="toggle-inactive-supplies"]')
    expect(toggle.exists()).toBe(true)
    expect(w.find('[data-test="toggle-inactive"]').exists()).toBe(false)
    expect(toggle.element.closest('.bo-card')).toBeNull()
    expect(toggle.text()).toBe('Εμφάνιση ανενεργών (1)')
    await toggle.trigger('click')
    expect(names(w)).toEqual(['Γάλα', 'Ντομάτες', 'Τυρί φέτα', 'Αγγούρια'])
    expect(toggle.text()).toBe('Απόκρυψη ανενεργών')
    await toggle.trigger('click')
    expect(names(w)).toEqual(['Γάλα', 'Ντομάτες', 'Τυρί φέτα'])
  })

  it('opens the supply drawer from ?supply= with the supply name', () => {
    window.history.replaceState(null, '', '/admin/supplies?supply=1')
    const w = mountApp()
    expect(w.find('.bo-drawer').exists()).toBe(true)
    expect(w.find('.bo-drawer [data-test="name"]').element.value).toBe('Ντομάτες')
    expect(w.find('.bo-drawer__title').text()).toBe('Ντομάτες')
  })

  it('saving from the drawer replaces the row, closes the drawer and toasts', async () => {
    const w = mountApp()
    await rows(w)[1].find('[data-test="name"]').trigger('click')
    expect(params()).toEqual({ supply: '1' })
    await w.find('.bo-drawer [data-test="name"]').setValue('Ντομάτες βιολογικές')
    api.put.mockResolvedValueOnce({ supply: supply({ name: 'Ντομάτες βιολογικές' }) })
    await w.find('.bo-drawer [data-test="save"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledTimes(1)
    expect(api.put.mock.calls[0][0]).toBe('/admin/api/supplies/1')
    expect(api.put.mock.calls[0][1]).toMatchObject({ name: 'Ντομάτες βιολογικές', groupId: 1, unit: 'kg', price: 1.5, supplierId: 1, backupSupplierIds: [3] })
    expect(names(w)).toEqual(['Γάλα', 'Ντομάτες βιολογικές', 'Τυρί φέτα'])
    expect(w.find('.bo-drawer').exists()).toBe(false)
    expect(params()).toEqual({})
    expect(w.find('.bo-toast').text()).toBe('Αποθηκεύτηκε · Ντομάτες βιολογικές')
  })

  it('shows a refused save inside the drawer and keeps it open', async () => {
    const w = mountApp()
    await rows(w)[2].find('[data-test="edit"]').trigger('click')
    api.put.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Υπάρχει ήδη', { name: 'Υπάρχει ήδη προμήθεια με αυτό το όνομα' }))
    await w.find('.bo-drawer [data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('.bo-drawer').exists()).toBe(true)
    expect(w.find('.bo-drawer .bo-field.is-error .bo-field__hint').text()).toBe('Υπάρχει ήδη προμήθεια με αυτό το όνομα')
  })

  it('adding a supply while a category is selected pre-selects that category', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-2"]').trigger('click')
    await w.find('[data-test="add-supply"]').trigger('click')
    expect(w.find('.bo-drawer__title').text()).toBe('Νέα προμήθεια')
    expect(w.find('.bo-drawer__kicker').text()).toBe('Στην κατηγορία Γαλακτοκομικά')
    expect(w.find('.bo-drawer select[data-test="group"]').element.value).toBe('2')
    api.post.mockResolvedValueOnce({ supply: supply({ id: 9, name: 'Γιαούρτι', note: null, groupId: 2, supplierId: null, backupSupplierIds: [] }) })
    await w.find('.bo-drawer [data-test="name"]').setValue('Γιαούρτι')
    await w.find('.bo-drawer [data-test="save"]').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][0]).toBe('/admin/api/supplies')
    expect(api.post.mock.calls[0][1]).toMatchObject({ name: 'Γιαούρτι', groupId: 2, supplierId: null })
    expect(names(w)).toEqual(['Γάλα', 'Γιαούρτι', 'Τυρί φέτα'])
    expect(w.find('.bo-drawer').exists()).toBe(false)
    expect(w.find('.bo-toast').text()).toBe('Προστέθηκε · Γιαούρτι')
    expect(w.find('[data-test="cat-2"] .bo-cats__count').text()).toBe('3')
  })

  it('each tab shows only its own add button', async () => {
    const w = mountApp()
    expect(w.find('[data-test="add-supply"]').exists()).toBe(true)
    expect(w.find('[data-test="add-supplier"]').exists()).toBe(false)
    await w.findAll('.bo-tab')[1].trigger('click')
    expect(w.find('[data-test="add-supplier"]').exists()).toBe(true)
    expect(w.find('[data-test="add-supply"]').exists()).toBe(false)
  })

  it('adding a supplier from the suppliers tab opens the supplier drawer', async () => {
    window.history.replaceState(null, '', '/admin/supplies?tab=suppliers')
    const w = mountApp()
    await w.find('[data-test="add-supplier"]').trigger('click')
    expect(w.findAll('.bo-tab')[1].classes()).toContain('is-active')
    expect(w.find('.bo-drawer__title').text()).toBe('Νέος προμηθευτής')
    api.post.mockResolvedValueOnce({ supplier: supplier({ id: 8, name: 'Ζέφυρος', contactPerson: null, telephone: null, email: null, deliveryDays: [2], note: null, preferredCount: 0, backupCount: 0 }) })
    await w.find('.bo-drawer [data-test="company"]').setValue('Ζέφυρος')
    await w.find('.bo-drawer [data-test="save"]').trigger('click')
    await flushPromises()
    expect(api.post.mock.calls[0][0]).toBe('/admin/api/suppliers')
    expect(names(w)).toEqual(['Αγρός', 'Βουνό', 'Γαία', 'Ζέφυρος'])
    expect(w.find('.bo-header__summary').text()).toBe('4 προμήθειες σε 2 κατηγορίες · 4 προμηθευτές · 1 χωρίς προμηθευτή')
  })

  it('deleting a supplier from its drawer turns its supplies into "Χωρίς προμηθευτή" and updates the summary', async () => {
    window.history.replaceState(null, '', '/admin/supplies?tab=suppliers')
    const w = mountApp()
    await rows(w)[0].find('[data-test="name"]').trigger('click')
    expect(w.find('.bo-drawer__title').text()).toBe('Αγρός')
    api.delete.mockResolvedValueOnce({})
    await w.find('.bo-drawer [data-test="delete"]').trigger('click')
    await w.findAll('.bo-confirm__actions .bo-btn')[0].trigger('click')
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/suppliers/1')
    expect(w.find('.bo-drawer').exists()).toBe(false)
    expect(names(w)).toEqual(['Βουνό', 'Γαία'])
    expect(w.find('.bo-header__summary').text()).toBe('4 προμήθειες σε 2 κατηγορίες · 2 προμηθευτές · 3 χωρίς προμηθευτή')
    expect(w.find('.bo-toast').text()).toBe('Διαγράφηκε · Αγρός')
    await w.findAll('.bo-tab')[0].trigger('click')
    const byName = Object.fromEntries(rows(w).map((r) => [r.find('[data-test="name"]').text(), r.find('[data-test="preferred"]').text()]))
    expect(byName).toEqual({ Γάλα: 'Χωρίς προμηθευτή', Ντομάτες: 'Χωρίς προμηθευτή', 'Τυρί φέτα': 'Βουνό' })
  })

  it('the pencil on the selected category opens its drawer, where a rename conflict shows under the name', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-1"]').trigger('click')
    expect(w.find('[data-test="cat-name"]').exists()).toBe(false)
    await w.find('[data-test="cat-settings"]').trigger('click')
    expect(w.find('[data-test="cat-name"]').element.value).toBe('Λαχανικά')
    expect(w.find('[data-test="delete-blocked"]').text()).toBe('Μετακινήστε ή διαγράψτε πρώτα τις προμήθειες')
    await w.find('[data-test="cat-name"]').setValue('Γαλακτοκομικά')
    api.put.mockRejectedValueOnce(new ApiError(409, 'conflict', 'Υπάρχει ήδη', { name: 'Υπάρχει ήδη κατηγορία με αυτό το όνομα' }))
    await w.find('.bo-drawer [data-test="save"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/supply-groups/1', { name: 'Γαλακτοκομικά' })
    expect(w.find('.bo-drawer').text()).toContain('Υπάρχει ήδη κατηγορία με αυτό το όνομα')
    expect(catNames(w)).toEqual(['Λαχανικά', 'Γαλακτοκομικά'])
  })

  it('renames a category through the API', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-1"]').trigger('click')
    await w.find('[data-test="cat-settings"]').trigger('click')
    await w.find('[data-test="cat-name"]').setValue('Φρέσκα')
    api.put.mockResolvedValueOnce({ group: { id: 1, name: 'Φρέσκα', position: 1, count: 2 } })
    await w.find('.bo-drawer [data-test="save"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="cat-name"]').exists()).toBe(false)
    expect(catNames(w)).toEqual(['Φρέσκα', 'Γαλακτοκομικά'])
    expect(w.find('[data-test="list-title"]').text()).toBe('Φρέσκα · 2')
    expect(w.find('.bo-toast').text()).toBe('Μετονομάστηκε · Φρέσκα')
  })

  it('Escape closes the drawer first and leaves the tab and category alone', async () => {
    const w = mountApp()
    await w.find('[data-test="cat-2"]').trigger('click')
    await rows(w)[1].find('[data-test="name"]').trigger('click')
    expect(w.find('.bo-drawer').exists()).toBe(true)
    expect(params()).toEqual({ cat: '2', supply: '3' })
    await pressEscape()
    expect(w.find('.bo-drawer').exists()).toBe(false)
    expect(params()).toEqual({ cat: '2' })
    expect(w.find('[data-test="cat-2"]').classes()).toContain('is-selected')
    expect(names(w)).toEqual(['Γάλα', 'Τυρί φέτα'])
  })

  it('choosing another category scrolls the page back to the top; the one already chosen does not', async () => {
    const scrollTo = window.scrollTo
    const w = mountApp()
    await w.find('[data-test="cat-2"]').trigger('click')
    expect(scrollTo).toHaveBeenCalledTimes(1)
    expect(scrollTo).toHaveBeenLastCalledWith({ top: 0 })
    await w.find('[data-test="cat-2"]').trigger('click')
    expect(scrollTo).toHaveBeenCalledTimes(1)
    await w.find('[data-test="cat-all"]').trigger('click')
    expect(scrollTo).toHaveBeenCalledTimes(2)
    // Moving a category or opening its settings is not a change of list.
    await w.find('[data-test="cat-1"]').trigger('click')
    scrollTo.mockClear()
    await w.find('[data-test="cat-settings"]').trigger('click')
    expect(scrollTo).not.toHaveBeenCalled()
  })

  it('the add-cat button creates a category and selects it', async () => {
    api.post.mockResolvedValueOnce({ group: { id: 3, name: 'Γλυκά', position: 3, count: 0 } })
    const w = mountApp()
    await w.find('[data-test="new-cat"]').setValue('Γλυκά')
    await w.find('[data-test="add-cat"]').trigger('click')
    await flushPromises()
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(api.post).toHaveBeenCalledWith('/admin/api/supply-groups', { name: 'Γλυκά' })
    expect(catNames(w)).toEqual(['Λαχανικά', 'Γαλακτοκομικά', 'Γλυκά'])
    expect(w.find('[data-test="cat-3"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="list-title"]').text()).toBe('Γλυκά · 0')
    expect(w.find('.bo-header__summary').text()).toBe('4 προμήθειες σε 3 κατηγορίες · 3 προμηθευτές · 1 χωρίς προμηθευτή')
    expect(w.find('.bo-toast').text()).toBe('Προστέθηκε · Γλυκά')
  })

  it('deletes an empty category from its drawer and falls back to all supplies', async () => {
    api.post.mockResolvedValueOnce({ group: { id: 3, name: 'Γλυκά', position: 3, count: 0 } })
    const w = mountApp()
    await w.find('[data-test="new-cat"]').setValue('Γλυκά')
    await w.find('.bo-cats__add').trigger('submit')
    await flushPromises()
    api.delete.mockResolvedValueOnce({})
    await w.find('[data-test="cat-settings"]').trigger('click')
    await w.find('.bo-drawer [data-test="delete"]').trigger('click')
    await w.find('[data-test="cat-confirm"] .bo-btn--danger').trigger('click')
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/supply-groups/3')
    expect(w.find('[data-test="cat-name"]').exists()).toBe(false)
    expect(catNames(w)).toEqual(['Λαχανικά', 'Γαλακτοκομικά'])
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
    expect(w.find('[data-test="list-title"]').text()).toBe('Όλες οι προμήθειες · 4')
  })

  it('reorders a category optimistically and restores the order when the server refuses', async () => {
    let rejectOrder
    api.put.mockImplementationOnce(() => new Promise((resolve, reject) => { rejectOrder = reject }))
    const w = mountApp()
    await w.find('[data-test="cat-1"]').trigger('click')
    await w.find('[data-test="cat-1"] .bo-reorder__btn:last-child').trigger('click')
    expect(api.put).toHaveBeenCalledWith('/admin/api/supply-groups/order', { ids: [2, 1] })
    expect(catNames(w)).toEqual(['Γαλακτοκομικά', 'Λαχανικά'])
    rejectOrder(new ApiError(500, 'server', 'Δεν αποθηκεύτηκε η σειρά'))
    await flushPromises()
    expect(catNames(w)).toEqual(['Λαχανικά', 'Γαλακτοκομικά'])
    expect(w.find('.bo-toast').text()).toBe('Δεν αποθηκεύτηκε η σειρά')
  })

  it('an unknown ?cat= shows every supply and adds into the first category', async () => {
    window.history.replaceState(null, '', '/admin/supplies?cat=99')
    const w = mountApp()
    expect(names(w)).toHaveLength(3)
    expect(w.find('[data-test="cat-all"]').classes()).toContain('is-selected')
    await w.find('[data-test="add-supply"]').trigger('click')
    expect(w.find('.bo-drawer select[data-test="group"]').element.value).toBe('1')
  })

  it('disables adding a supply until a category exists', () => {
    const p = props()
    p.data.groups = []
    p.data.supplies = []
    const w = mountApp(p)
    expect(w.find('[data-test="add-supply"]').attributes('disabled')).toBeDefined()
    expect(w.find('.bo-empty').text()).toBe('Δεν υπάρχουν προμήθειες ακόμη.')
    expect(w.find('.bo-header__summary').text()).toBe('0 προμήθειες σε 0 κατηγορίες · 3 προμηθευτές')
  })
})
