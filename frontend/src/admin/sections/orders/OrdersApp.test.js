import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import OrdersApp from './OrdersApp.vue'

const mk = (n, start = 1) => Array.from({ length: n }, (_, i) => ({
  id: start + i, no: `#${start + i}`, kind: 'table', where: 'Τραπέζι 1', waiter: 'Νίκος', items: 2, total: 10, status: 'paid',
  createdAt: '2026-10-31T20:00:00+02:00', tradingDay: '2026-10-31',
}))
const kpis = { orders: 90, sales: 900, paidCount: 90, averageOrder: 10, unpaidCount: 0, notPaid: 0, voidedCount: 0 }
const props = (o = {}) => ({
  serverNow: '2026-10-31T21:30:00+02:00', date: '2026-10-31', today: '2026-10-31', minDate: '2026-01-01', menu: null, menus: [{ id: null, name: null, count: 90 }, { id: 10, name: 'Default', count: 80 }, { id: 11, name: 'Take Out', count: 10 }],
  kpis, rows: mk(40), total: 90, limit: 40, offset: 0, ...o,
})
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))

describe('OrdersApp', () => {
  beforeEach(() => { api.get.mockReset(); api.delete.mockReset(); window.history.replaceState(null, '', '/admin/orders') })

  it('renders KPI cards, a tab per active menu with its count, and the table', () => {
    const w = mount(OrdersApp, { props: props() })
    expect(w.findAll('[data-test="kpi"]')).toHaveLength(4)
    expect(w.find('[data-test="menu-10"]').text()).toContain('80')
    expect(w.findAll('[role="tab"]').map((b) => b.text())).toEqual(['Όλες90', 'Default80', 'Take Out10'])
    expect(w.find('[data-test="menu-all"]').attributes('aria-selected')).toBe('true')
    expect(w.findAll('[data-test="row"]')).toHaveLength(40)
  })
  it('shows the day between the arrows in the header, with no period presets or range inputs', () => {
    const w = mount(OrdersApp, { props: props() })
    expect(w.find('header [data-test="daybar"]').exists()).toBe(true)
    expect(w.find('[data-test="daybar"] [role="group"]').findAll('[data-test="prev"], [data-test="label"], [data-test="next"]').map((e) => e.attributes('data-test')))
      .toEqual(['prev', 'label', 'next'])
    expect(w.find('[data-test="label"]').text()).toBe('Σάββατο 31 Οκτωβρίου 2026')
    expect(w.find('[data-test="is-today"]').exists()).toBe(false) // no «Σήμερα» label: the day's name says it
    expect(w.find('[data-test="next"]').attributes('disabled')).toBeDefined() // no orders after today
    expect(w.find('[data-test="prev"]').attributes('disabled')).toBeUndefined()
    expect(w.findAll('[data-test^="preset-"], [data-test="from"], [data-test="to"]')).toHaveLength(0)
    expect(w.findAll('[data-test="daybar"] button')).toHaveLength(3)
  })
  it('the arrows move one day at a time and keep the day in the URL', async () => {
    api.get.mockResolvedValue({ ...props({ date: '2026-10-30', rows: mk(2), total: 2 }) })
    const w = mount(OrdersApp, { props: props() })
    await w.find('[data-test="prev"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders?date=2026-10-30')
    expect(params().date).toBe('2026-10-30')
    expect(w.find('[data-test="label"]').text()).toContain('30 Οκτωβρίου 2026')
    expect(w.find('[data-test="is-today"]').exists()).toBe(false)
    expect(w.findAll('[data-test="row"]')).toHaveLength(2)
    expect(w.findAll('[data-test="kpi"]')[0].text()).toContain('εκείνη την ημέρα')

    api.get.mockResolvedValue({ ...props() })
    await w.find('[data-test="next"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders')
    expect(params().date).toBeUndefined()
    expect(w.find('[data-test="is-today"]').exists()).toBe(false) // no «Σήμερα» label: the day's name says it
  })
  it('the previous arrow stops at the day of the first order', () => {
    const w = mount(OrdersApp, { props: props({ date: '2026-01-01' }) })
    expect(w.find('[data-test="prev"]').attributes('disabled')).toBeDefined()
    expect(w.find('[data-test="next"]').attributes('disabled')).toBeUndefined()
  })
  it('the day label opens the date picker, and a picked day is loaded', async () => {
    const w = mount(OrdersApp, { props: props() })
    const picker = w.find('[data-test="picker"]')
    expect(picker.attributes('min')).toBe('2026-01-01')
    expect(picker.attributes('max')).toBe('2026-10-31')
    picker.element.showPicker = vi.fn()
    await w.find('[data-test="label"]').trigger('click')
    expect(picker.element.showPicker).toHaveBeenCalledTimes(1)

    await picker.setValue('')
    expect(api.get).not.toHaveBeenCalled()
    expect(picker.element.value).toBe('2026-10-31')

    api.get.mockResolvedValue({ ...props({ date: '2026-08-15', rows: mk(1), total: 1 }) })
    await picker.setValue('2026-08-15')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders?date=2026-08-15')
    expect(w.find('[data-test="label"]').text()).toContain('15 Αυγούστου 2026')
  })
  it('shows the empty state by tab', async () => {
    const w = mount(OrdersApp, { props: props({ rows: [], total: 0 }) })
    expect(w.find('[data-test="empty"]').text()).toContain('Δεν καταγράφηκε')
    api.get.mockResolvedValue({ ...props({ menu: 10, rows: [], total: 0 }) })
    await w.find('[data-test="menu-10"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="empty"]').text()).toContain('Δοκιμάστε')
  })
  it('show more appends the next page', async () => {
    api.get.mockResolvedValue({ ...props({ rows: mk(40, 41), offset: 40 }) })
    const w = mount(OrdersApp, { props: props() })
    await w.find('[data-test="more"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders?offset=40')
    expect(w.findAll('[data-test="row"]')).toHaveLength(80)
  })
  it('a row click opens the drawer and sets ?order=; close clears it', async () => {
    api.get.mockResolvedValue({ no: '#1', where: 'Τραπέζι 1', status: 'paid', waiter: 'Νίκος', opened: '2026-10-31T20:00:00+02:00', closed: '20:30', sizeLabel: 'Άτομα', sizeValue: '2', lines: [], total: '€10.00', history: [] })
    const w = mount(OrdersApp, { props: props(), attachTo: document.body })
    await w.find('[data-test="open"]').trigger('click')
    await flushPromises()
    expect(params().order).toBe('1')
    expect(document.body.querySelector('[data-test="details"]')).not.toBeNull()
    document.body.querySelector('[data-test="close"]').click()
    await flushPromises()
    expect(params().order).toBeUndefined()
    w.unmount()
  })
  it('deletes an order from its row only after the confirmation', async () => {
    const w = mount(OrdersApp, { props: props({ date: '2026-10-30' }), attachTo: document.body })
    await w.findAll('[data-test="delete"]')[1].trigger('click')
    expect(api.delete).not.toHaveBeenCalled()
    expect(document.body.textContent).toContain('Διαγραφή παραγγελίας #2;')
    document.body.querySelector('[data-test="keep"]').click()
    await flushPromises()
    expect(document.body.querySelector('[data-test="confirm"]')).toBeNull()
    expect(api.delete).not.toHaveBeenCalled()

    api.delete.mockResolvedValue({ ...props({ date: '2026-10-30', rows: mk(1), total: 1 }) })
    await w.findAll('[data-test="delete"]')[1].trigger('click')
    document.body.querySelector('[data-test="confirm"]').click()
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/orders/2?date=2026-10-30')
    expect(w.findAll('[data-test="row"]')).toHaveLength(1)
    expect(document.body.querySelector('[data-test="confirm"]')).toBeNull()
    expect(document.body.textContent).toContain('Η παραγγελία #2 διαγράφηκε')
    w.unmount()
  })
  it('deletes from the drawer, which then closes', async () => {
    api.get.mockResolvedValue({ no: '#1', where: 'Τραπέζι 1', status: 'paid', waiter: 'Νίκος', opened: '2026-10-31T20:00:00+02:00', closed: '20:30', sizeLabel: 'Άτομα', sizeValue: '2', lines: [], total: '€10.00', history: [] })
    const w = mount(OrdersApp, { props: props(), attachTo: document.body })
    await w.find('[data-test="open"]').trigger('click')
    await flushPromises()
    document.body.querySelector('[data-test="drawer-delete"]').click()
    await flushPromises()
    expect(document.body.textContent).toContain('Διαγραφή παραγγελίας #1;')
    api.delete.mockResolvedValue({ ...props({ rows: mk(3, 2), total: 3 }) })
    document.body.querySelector('[data-test="confirm"]').click()
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/orders/1')
    expect(params().order).toBeUndefined()
    expect(document.body.querySelector('[data-test="details"]')).toBeNull()
    w.unmount()
  })
  it('an order someone else already deleted just re-reads the day; another failure keeps the list', async () => {
    const w = mount(OrdersApp, { props: props(), attachTo: document.body })
    api.delete.mockRejectedValueOnce({ status: 404, message: 'x' })
    api.get.mockResolvedValue({ ...props({ rows: mk(5, 2), total: 5 }) })
    await w.find('[data-test="delete"]').trigger('click')
    document.body.querySelector('[data-test="confirm"]').click()
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders')
    expect(w.findAll('[data-test="row"]')).toHaveLength(5)

    api.delete.mockRejectedValueOnce({ status: 500, message: 'Σφάλμα' })
    await w.find('[data-test="delete"]').trigger('click')
    document.body.querySelector('[data-test="confirm"]').click()
    await flushPromises()
    expect(w.findAll('[data-test="row"]')).toHaveLength(5)
    w.unmount()
  })
})
