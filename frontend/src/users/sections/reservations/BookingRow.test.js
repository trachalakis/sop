import { describe, it, expect, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import BookingRow from './BookingRow.vue'
import { payloadFixture } from './fixtures.js'

const p = payloadFixture()
const byId = (id) => p.reservations.find((r) => r.id === id)
let mounted
const open = (id, props = {}) => (mounted = mount(BookingRow, { props: { reservation: byId(id), ...props }, attachTo: document.body }))
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
afterEach(() => { mounted?.unmount(); mounted = undefined })

describe('BookingRow', () => {
  it('draws time, until, name, party with children, status chip, table and the customer request', () => {
    const w = open(2)
    expect(tid(w, 'row-time').text()).toBe('20:00')
    expect(tid(w, 'row-until').text()).toBe('ως 22:00')
    expect(tid(w, 'row-name').text()).toContain('Ανδρέου')
    expect(tid(w, 'row-guests').text()).toBe('6 άτομα (4 + 2 παιδιά)')
    expect(tid(w, 'row-status').text()).toBe('Εκκρεμεί')
    expect(tid(w, 'row-status').classes()).toContain('rv-st--pending')
    expect(tid(w, 'row-table').text()).toBe('4')
    expect(tid(w, 'row-requests').text()).toBe('Δύο καρεκλάκια')
  })

  it('joins several tables with +, shows the arrived colours and a plain party count', () => {
    const w = open(3)
    expect(tid(w, 'row-table').text()).toBe('4 + 5')
    const a = open(1)
    expect(tid(a, 'row-status').classes()).toContain('rv-st--arrived')
    expect(tid(a, 'row-status').text()).toBe('Έφτασε')
    expect(tid(a, 'row-guests').text()).toBe('2 άτομα')
    expect(tid(a, 'row-requests').exists()).toBe(false)
  })

  it('says "Χωρίς τραπέζι" for a booking with none, in the warning tag', () => {
    const w = open(4)
    expect(tid(w, 'row-table').text()).toBe('Χωρίς τραπέζι')
    expect(tid(w, 'row-table').classes()).toContain('rv-tag--none')
  })

  it('draws the soft overlap mark only for an overlapping booking', () => {
    expect(tid(open(2), 'overlap').exists()).toBe(true)
    expect(tid(open(1), 'overlap').exists()).toBe(false)
  })

  it('dims a cancelled / no-show booking and shows their status', () => {
    expect(open(6).classes()).toContain('rv-card--dim')
    expect(tid(open(5), 'row-status').text()).toBe('Δεν ήρθε')
    expect(open(5).classes()).toContain('rv-card--dim')
    expect(open(1).classes()).not.toContain('rv-card--dim')
  })

  it('is a button that emits open with the id, and is labelled for a screen reader', async () => {
    const w = open(2)
    expect(w.element.tagName).toBe('BUTTON')
    expect(w.attributes('aria-label')).toBe('Ανδρέου στις 20:00 — άνοιγμα ενεργειών')
    await w.trigger('click')
    expect(w.emitted('open')).toEqual([[2]])
  })

  it('formats times as el-GR 24 h on Athens, whatever the viewer zone', () => {
    expect(tid(open(9), 'row-time').text()).toBe('00:30')
  })
})
