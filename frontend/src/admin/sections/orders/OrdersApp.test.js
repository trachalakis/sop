import { describe, it, expect, vi, beforeEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))

import { api } from '../../lib/api.js'
import OrdersApp from './OrdersApp.vue'

const mk = (n, start = 1) => Array.from({ length: n }, (_, i) => ({
  id: start + i, no: `#${start + i}`, kind: 'table', where: 'Τραπέζι 1', waiter: 'Νίκος', items: 2, total: 10, status: 'paid',
  createdAt: '2026-10-31T20:00:00+02:00', tradingDay: '2026-10-31',
}))
const period = (o = {}) => ({ preset: 'today', from: '2026-10-31', to: '2026-10-31', minDate: '2026-01-01', maxDate: '2026-10-31', days: 1, singleDay: true, toToday: true, reportable: true, ...o })
const kpis = { orders: 90, sales: 900, paidCount: 90, averageOrder: 10, salesPerDay: null, unpaidCount: 0, notPaid: 0, voidedCount: 0, tradingDays: 1 }
const props = (o = {}) => ({
  serverNow: '2026-10-31T21:30:00+02:00', period: period(), kinds: [{ key: 'all', count: 90 }, { key: 'table', count: 80 }, { key: 'takeaway', count: 10 }],
  kpis, rows: mk(40), total: 90, limit: 40, offset: 0, ...o,
})
const params = () => Object.fromEntries(new URLSearchParams(window.location.search))

describe('OrdersApp', () => {
  beforeEach(() => { api.get.mockReset(); window.history.replaceState(null, '', '/admin/orders') })

  it('renders KPI cards, kind tabs with counts and the table', () => {
    const w = mount(OrdersApp, { props: props() })
    expect(w.findAll('[data-test="kpi"]')).toHaveLength(4)
    expect(w.find('[data-test="kind-table"]').text()).toContain('80')
    expect(w.findAll('[data-test="row"]')).toHaveLength(40)
  })
  it('a preset re-reads; a date input drives a custom load', async () => {
    api.get.mockResolvedValue({ ...props(), period: period({ preset: 'yesterday' }), rows: mk(2) })
    const w = mount(OrdersApp, { props: props() })
    await w.find('[data-test="preset-yesterday"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/orders?period=yesterday')
    expect(w.findAll('[data-test="row"]')).toHaveLength(2)
    api.get.mockResolvedValue({ ...props(), period: period({ preset: 'custom', from: '2026-10-20', to: '2026-10-31', singleDay: false, days: 12 }), rows: mk(1) })
    const from = w.find('[data-test="from"]')
    from.element.value = '2026-10-20'
    await from.trigger('change')
    await flushPromises()
    expect(api.get.mock.calls.at(-1)[0]).toContain('from=2026-10-20')
  })
  it('Custom alone shows the hint and loads nothing', async () => {
    const w = mount(OrdersApp, { props: props() })
    await w.find('[data-test="preset-custom"]').trigger('click')
    expect(api.get).not.toHaveBeenCalled()
    expect(w.find('[data-test="status-line"]').exists()).toBe(true)
  })
  it('shows the clamped line when the server rewrites the range', async () => {
    window.history.replaceState(null, '', '/admin/orders?period=custom&from=2020-01-01&to=2026-10-31')
    api.get.mockResolvedValue({ ...props(), period: period({ preset: 'custom', from: '2026-01-01', singleDay: false }), rows: mk(1) })
    const w = mount(OrdersApp, { props: props() })
    await w.find('[data-test="kind-table"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="status-line"]').text()).toContain('προσαρμόστηκε')
  })
  it('shows the empty state by kind', async () => {
    const w = mount(OrdersApp, { props: props({ rows: [], total: 0 }) })
    expect(w.find('[data-test="empty"]').text()).toContain('Δεν καταγράφηκε')
    api.get.mockResolvedValue({ ...props({ rows: [], total: 0 }) })
    await w.find('[data-test="kind-table"]').trigger('click')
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
  it('a not-reportable period shows the notice, not zeroes', () => {
    const w = mount(OrdersApp, { props: props({ period: period({ reportable: false }) }) })
    expect(w.find('[data-test="unreportable"]').exists()).toBe(true)
    expect(w.findAll('[data-test="kpi"]')).toHaveLength(0)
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
})
