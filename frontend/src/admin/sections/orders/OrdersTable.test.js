import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OrdersTable from './OrdersTable.vue'

const row = (o = {}) => ({ id: 1, no: '#1', kind: 'table', where: 'Τραπέζι 4', waiter: 'Νίκος', items: 3, total: 12.5, status: 'paid', createdAt: '2026-10-31T20:15:00+02:00', tradingDay: '2026-10-31', ...o })

describe('OrdersTable', () => {
  it('renders the six columns and one row per order', () => {
    const w = mount(OrdersTable, { props: { rows: [row(), row({ id: 2, no: '#2' })]} })
    expect(w.find('.ord-thead').findAll('span').map((s) => s.text())).toEqual(['Παραγγελία', 'Σερβιτόρος', 'Είδη', 'Σύνολο', 'Πληρωμή', 'Ώρα', ''])
    expect(w.findAll('[data-test="row"]')).toHaveLength(2)
    expect(w.text()).toContain('€12.50')
  })
  it('tints unpaid rows and greys a voided total', () => {
    const w = mount(OrdersTable, { props: { rows: [row({ status: 'unpaid' }), row({ id: 2, status: 'voided' }), row({ id: 3 })]} })
    const rows = w.findAll('[data-test="row"]')
    expect(rows[0].classes()).toContain('is-tint')
    expect(rows[2].classes()).not.toContain('is-tint')
    expect(rows[1].find('[data-test="total"]').classes()).toContain('is-muted')
    expect(rows[2].find('[data-test="total"]').classes()).not.toContain('is-muted')
  })
  it('marks waiter/items/time as hideable columns and carries the short when-line', () => {
    const w = mount(OrdersTable, { props: { rows: [row()]} })
    expect(w.findAll('.wcol').length).toBeGreaterThan(0)
    expect(w.findAll('.icol').length).toBeGreaterThan(0)
    expect(w.findAll('.tcol').length).toBeGreaterThan(0)
    expect(w.find('.sm').text()).toContain('20:15')
    expect(w.find('[data-test="time"]').text()).toBe('20:15')
  })
  it('marks an order rung up after midnight with +1', () => {
    const w = mount(OrdersTable, { props: { rows: [row({ createdAt: '2026-11-01T00:30:00+02:00' })] } })
    expect(w.find('[data-test="time"]').text()).toBe('00:30+1')
    expect(w.find('.sm').text()).toBe('00:30 +1')
  })
  it('the trash button asks to delete that order and does not open it', async () => {
    const w = mount(OrdersTable, { props: { rows: [row({ id: 7, no: '#7' })] } })
    const btn = w.find('[data-test="delete"]')
    expect(btn.find('svg').exists()).toBe(true)
    expect(btn.attributes('aria-label')).toContain('#7')
    await btn.trigger('click')
    expect(w.emitted('delete')[0]).toEqual([{ id: 7, no: '#7' }])
    expect(w.emitted('open')).toBeUndefined()
  })
  it('emits open with the id on a row click', async () => {
    const w = mount(OrdersTable, { props: { rows: [row({ id: 7 })]} })
    await w.find('[data-test="open"]').trigger('click')
    expect(w.emitted('open')[0]).toEqual([7])
  })
})
