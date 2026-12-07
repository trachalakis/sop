import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import ShoppingListsApp from './ShoppingListsApp.vue'

const mk = (n, start = 1) => Array.from({ length: n }, (_, i) => ({
  id: start + i, date: '2026-12-01', dateLabel: `Λίστα ${start + i}`, itemCount: 3, totalCost: 10, hasUnknown: false,
}))
const props = (o = {}) => ({ rows: mk(50), total: 90, limit: 50, offset: 0, ...o })

const detail = (o = {}) => ({
  id: 1, date: '2026-12-01', dateLabel: 'Τρι 1 Δεκ', notes: 'μην ξεχάσεις τα αυγά',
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
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))

describe('ShoppingListsApp', () => {
  beforeEach(() => { api.get.mockReset(); window.history.replaceState(null, '', '/admin/shopping-lists') })

  it('renders the index rows newest-first with date, items and total cost', () => {
    const w = mount(ShoppingListsApp, { props: props() })
    const rows = w.findAll('[data-test="row"]')
    expect(rows).toHaveLength(50)
    expect(rows[0].find('[data-test="date"]').text()).toBe('Λίστα 1')
    expect(rows[0].find('[data-test="items"]').text()).toBe('3')
    expect(rows[0].find('[data-test="cost"]').text()).toBe('€10,00')
  })

  it('marks a row whose cost excludes unknown lines with "≥"', () => {
    const w = mount(ShoppingListsApp, { props: props({ rows: [{ id: 9, date: '2026-12-01', dateLabel: 'Λίστα 9', itemCount: 2, totalCost: 7, hasUnknown: true }], total: 1 }) })
    expect(w.find('[data-test="cost"]').text()).toContain('≥')
  })

  it('shows the empty state when there are no lists', () => {
    const w = mount(ShoppingListsApp, { props: props({ rows: [], total: 0 }) })
    expect(w.find('[data-test="empty"]').exists()).toBe(true)
    expect(w.find('[data-test="row"]').exists()).toBe(false)
  })

  it('show more appends the next page', async () => {
    api.get.mockResolvedValue(props({ rows: mk(40, 51), offset: 50 }))
    const w = mount(ShoppingListsApp, { props: props() })
    await w.find('[data-test="more"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/shopping-lists?offset=50')
    expect(w.findAll('[data-test="row"]')).toHaveLength(90)
  })

  it('a row click opens the detail which fetches and renders supplier groups, costs and total', async () => {
    api.get.mockResolvedValue(detail())
    const w = mount(ShoppingListsApp, { props: props(), attachTo: document.body })
    await w.find('[data-test="row"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/admin/api/shopping-lists/1')
    expect(params().list).toBe('1')
    const body = document.body
    expect(body.querySelector('[data-test="notes"]').textContent).toContain('αυγά')
    expect(body.querySelectorAll('[data-test="group"]')).toHaveLength(2)
    const lines = body.querySelectorAll('[data-test="line"]')
    expect(lines).toHaveLength(3)
    // recorded costs
    const unitCosts = [...body.querySelectorAll('[data-test="unitcost"]')].map((n) => n.textContent)
    expect(unitCosts).toContain('€3,25')
    // null cost → "—", excluded from the subtotal
    const lineTotals = [...body.querySelectorAll('[data-test="linetotal"]')].map((n) => n.textContent)
    expect(lineTotals).toContain('—')
    expect(body.querySelector('[data-test="total"]').textContent).toContain('€18,00')
    expect(body.querySelector('[data-test="unknown-hint"]')).not.toBeNull()
    w.unmount()
  })

  it('closing the detail clears ?list=', async () => {
    api.get.mockResolvedValue(detail())
    const w = mount(ShoppingListsApp, { props: props(), attachTo: document.body })
    await w.find('[data-test="row"]').trigger('click')
    await flushPromises()
    document.body.querySelector('[data-test="close"]').click()
    await flushPromises()
    expect(params().list).toBeUndefined()
    w.unmount()
  })

  it('offers no control that mutates a list', async () => {
    api.get.mockResolvedValue(detail())
    const w = mount(ShoppingListsApp, { props: props(), attachTo: document.body })
    await w.find('[data-test="row"]').trigger('click')
    await flushPromises()
    const texts = [...document.body.querySelectorAll('button')].map((b) => (b.textContent || '').trim())
    for (const banned of ['Αποθήκευση', 'Διαγραφή', 'Εκτύπωση', 'Επεξεργασία', 'Προσθήκη']) {
      expect(texts.some((tx) => tx.includes(banned))).toBe(false)
    }
    expect(api.post).not.toHaveBeenCalled()
    expect(api.put).not.toHaveBeenCalled()
    expect(api.delete).not.toHaveBeenCalled()
    w.unmount()
  })
})
