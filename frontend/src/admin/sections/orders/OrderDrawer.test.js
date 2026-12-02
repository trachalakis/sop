import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OrderDrawer from './OrderDrawer.vue'

const order = (o = {}) => ({
  no: '#12', where: 'Τραπέζι 4', status: 'unpaid', waiter: 'Νίκος', opened: '2026-12-02T20:15:00+02:00', closed: '—', sizeLabel: 'Άτομα', sizeValue: '2',
  lines: [{ qty: 2, name: 'Μπύρα', note: 'κρύα', money: '€6.00' }, { qty: 1, name: 'Σαλάτα', note: '', money: '€5.00' }],
  total: '€11.00', history: [{ at: '2026-12-02T20:15:00+02:00', text: 'Άνοιξε', tone: 'ok' }, { at: '2026-12-02T20:40:00+02:00', text: 'Ακυρώθηκε γραμμή', tone: 'warn' }], ...o,
})
const mountIt = (props) => mount(OrderDrawer, { props: { orderId: '12', order: order(), loading: false, ...props }, attachTo: document.body })

describe('OrderDrawer', () => {
  it('shows where, the number, details, lines with notes, total and history', () => {
    const w = mountIt()
    const text = document.body.textContent
    expect(text).toContain('Τραπέζι 4')
    expect(text).toContain('#12')
    expect(document.body.querySelector('[data-test="details"]').textContent).toContain('Νίκος')
    expect(document.body.querySelectorAll('[data-test="line"]')).toHaveLength(2)
    expect(text).toContain('κρύα')
    expect(document.body.querySelector('[data-test="total"]').textContent).toContain('€11.00')
    expect(document.body.querySelectorAll('[data-test="history"]')).toHaveLength(2)
    expect(document.body.querySelector('[data-test="details"]').textContent).toContain('20:15')
    expect(text).not.toContain('2026-12-02T')
    expect(document.body.querySelectorAll('[data-test="history"]')[1].textContent).toContain('20:40')
    w.unmount()
  })
  it('emits reprint and close', async () => {
    const w = mountIt()
    document.body.querySelector('[data-test="reprint"]').click()
    document.body.querySelector('[data-test="close"]').click()
    expect(w.emitted('reprint')).toHaveLength(1)
    expect(w.emitted('close').length).toBeGreaterThan(0)
    w.unmount()
  })
  it('renders a loading state and an error state when there is no payload', () => {
    let w = mountIt({ order: null, loading: true })
    expect(document.body.querySelector('[data-test="drawer-loading"]')).not.toBeNull()
    expect(document.body.querySelector('[data-test="reprint"]')).toBeNull()
    w.unmount()
    w = mountIt({ order: null, loading: false })
    expect(document.body.querySelector('[data-test="drawer-error"]')).not.toBeNull()
    expect(document.body.textContent).toContain('#12')
    w.unmount()
  })
})
