import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import ShoppingListsApp from './ShoppingListsApp.vue'

const list = (o = {}) => ({
  id: 1, date: '2026-12-10', dateLabel: 'Πέμπτη 10 Δεκεμβρίου', notes: 'μην ξεχάσεις τα αυγά',
  groups: [
    {
      supplierId: 5, supplierName: 'Προμηθευτής Α', count: 2, subtotal: 13, hasUnknown: true,
      items: [
        { supplyId: 1, name: 'Ντομάτες', note: 'ώριμες', unit: 'kg', quantity: 4, unitCost: 3.25, lineTotal: 13 },
        { supplyId: 2, name: 'Βασιλικός', note: '', unit: 'item', quantity: 2, unitCost: null, lineTotal: null },
      ],
    },
    {
      supplierId: null, supplierName: 'Χωρίς προμηθευτή', count: 1, subtotal: 5, hasUnknown: false,
      items: [{ supplyId: 3, name: 'Αλάτι', note: '', unit: 'kg', quantity: 1, unitCost: 5, lineTotal: 5 }],
    },
  ],
  total: 18, hasUnknown: true, ...o,
})
const day = (o = {}) => ({
  serverNow: '2026-12-10T09:00:00+02:00', date: '2026-12-10', dateLabel: 'Πέμπτη 10 Δεκεμβρίου', today: '2026-12-10',
  minDate: '2026-11-05', maxDate: '2026-12-10', list: list(), ...o,
})
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))

describe('ShoppingListsApp', () => {
  beforeEach(() => { api.get.mockReset(); window.history.replaceState(null, '', '/admin/shopping-lists') })

  it('opens on today\'s list, drawn on the page itself: no index, no drawer, no request', () => {
    const w = mount(ShoppingListsApp, { props: day() })
    expect(w.find('h1').text()).toBe('Λίστες αγορών')
    expect(w.find('[data-test="label"]').text()).toBe('Πέμπτη 10 Δεκεμβρίου 2026')
    expect(w.find('[data-test="count"]').text()).toBe('3 είδη')
    expect(w.find('[data-test="cost"]').text()).toBe('≥ €18,00')
    expect(w.find('[data-test="notes"]').text()).toBe('μην ξεχάσεις τα αυγά')
    expect(w.findAll('[data-test="group"]')).toHaveLength(2)
    expect(w.find('[data-test="row"]').exists()).toBe(false)
    expect(w.find('.bo-drawer').exists()).toBe(false)
    expect(api.get).not.toHaveBeenCalled()
    expect(params()).toEqual({})
  })

  it('groups the lines by supplier with the recorded cost, "—" for an unknown one, and the totals', () => {
    const w = mount(ShoppingListsApp, { props: day() })
    const groups = w.findAll('[data-test="group"]')
    expect(groups[0].find('.sl-h').text()).toBe('Προμηθευτής Α')
    expect(groups[0].find('[data-test="subtotal"]').text()).toBe('€13,00')
    const lines = groups[0].findAll('[data-test="line"]')
    expect(lines[0].text()).toContain('4 kg')
    expect(lines[0].text()).toContain('Ντομάτες')
    expect(lines[0].text()).toContain('ώριμες')
    expect(lines[0].find('[data-test="unitcost"]').text()).toBe('€3,25')
    expect(lines[0].find('[data-test="linetotal"]').text()).toBe('€13,00')
    expect(lines[1].find('[data-test="unitcost"]').text()).toBe('—')
    expect(lines[1].find('[data-test="linetotal"]').text()).toBe('—')
    expect(groups[1].find('.sl-h').text()).toBe('Χωρίς προμηθευτή')
    expect(w.find('[data-test="total"]').text()).toContain('€18,00')
    expect(w.find('[data-test="unknown-hint"]').exists()).toBe(true)
  })

  it('has the day controls in the header: arrows and the day\'s name as the date picker, stopped at the first and last day', async () => {
    const w = mount(ShoppingListsApp, { props: day() })
    const bar = w.find('.sl-head [data-test="daybar"]')
    expect(bar.findAll('button').map((b) => b.attributes('data-test'))).toEqual(['prev', 'label', 'next'])
    expect(bar.find('[data-test="next"]').attributes('disabled')).toBeDefined()
    expect(bar.find('[data-test="prev"]').attributes('disabled')).toBeUndefined()
    const picker = bar.find('[data-test="picker"]')
    expect(picker.attributes('min')).toBe('2026-11-05')
    expect(picker.attributes('max')).toBe('2026-12-10')
    const showPicker = vi.fn()
    picker.element.showPicker = showPicker
    await bar.find('[data-test="label"]').trigger('click')
    expect(showPicker).toHaveBeenCalledTimes(1)

    const first = mount(ShoppingListsApp, { props: day({ date: '2026-11-05' }) })
    expect(first.find('[data-test="prev"]').attributes('disabled')).toBeDefined()
    expect(first.find('[data-test="next"]').attributes('disabled')).toBeUndefined()
  })

  it('the previous arrow reads the day before and shows what the server answered', async () => {
    api.get.mockResolvedValueOnce(day({ date: '2026-12-09', list: null }))
    const w = mount(ShoppingListsApp, { props: day() })
    await w.find('[data-test="prev"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/shopping-lists?date=2026-12-09')
    expect(w.find('[data-test="label"]').text()).toBe('Τετάρτη 9 Δεκεμβρίου 2026')
    expect(params()).toEqual({ date: '2026-12-09' })
    expect(w.find('[data-test="empty"]').text()).toBe('Δεν υπάρχει λίστα αγορών για αυτή την ημέρα.')
    expect(w.find('[data-test="group"]').exists()).toBe(false)
    expect(w.find('[data-test="next"]').attributes('disabled')).toBeUndefined()
  })

  it('the picker goes straight to a day, and a cleared field asks nothing', async () => {
    api.get.mockResolvedValueOnce(day({ date: '2026-11-20', list: list({ id: 9, notes: '' }) }))
    const w = mount(ShoppingListsApp, { props: day() })
    const picker = w.find('[data-test="picker"]')
    picker.element.value = ''
    await picker.trigger('change')
    expect(api.get).not.toHaveBeenCalled()
    expect(picker.element.value).toBe('2026-12-10')
    picker.element.value = '2026-11-20'
    await picker.trigger('change')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/shopping-lists?date=2026-11-20')
    expect(w.find('[data-test="label"]').text()).toBe('Παρασκευή 20 Νοεμβρίου 2026')
    expect(w.find('[data-test="notes"]').exists()).toBe(false)
  })

  it('says so when today has no list, and when a list has no lines', () => {
    const none = mount(ShoppingListsApp, { props: day({ list: null }) })
    expect(none.find('[data-test="empty"]').text()).toBe('Δεν υπάρχει λίστα αγορών για σήμερα.')
    expect(none.find('[data-test="count"]').exists()).toBe(false)

    const bare = mount(ShoppingListsApp, { props: day({ list: list({ groups: [], total: 0, hasUnknown: false, notes: '' }) }) })
    expect(bare.find('[data-test="list-empty"]').text()).toBe('Η λίστα δεν έχει είδη.')
    expect(bare.find('[data-test="count"]').text()).toBe('0 είδη')
    expect(bare.find('[data-test="total"]').exists()).toBe(false)
  })

  it('keeps the day on screen and says the read failed', async () => {
    api.get.mockRejectedValueOnce(new Error('boom'))
    const w = mount(ShoppingListsApp, { props: day() })
    await w.find('[data-test="prev"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="failed"]').text()).toBe('Δεν ήταν δυνατή η φόρτωση της λίστας')
    expect(w.find('[data-test="label"]').text()).toBe('Πέμπτη 10 Δεκεμβρίου 2026')
    expect(w.findAll('[data-test="group"]')).toHaveLength(2)
  })
})
