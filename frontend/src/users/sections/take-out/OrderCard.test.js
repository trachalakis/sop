import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import OrderCard from './OrderCard.vue'
import { orderRow, iso } from './fixtures.js'
import { waitingMinutes, isLate, LATE_AFTER_MINUTES } from './waiting.js'

const card = (order = orderRow(12, 7), serverNow = iso(20, 50)) => mount(OrderCard, { props: { order, serverNow } })
const tid = (w, id) => w.find(`[data-testid="${id}"]`)

afterEach(() => vi.useRealTimers())

describe('OrderCard', () => {
  it('renders the number, the items, the total and the pay button with the total', () => {
    const w = card()
    expect(tid(w, 'order-number').text()).toBe('7')
    expect(tid(w, 'order-items').text()).toBe('2× Γύρος χοιρινός, Cola')
    expect(tid(w, 'order-total').text().replace(/\s/g, ' ')).toMatch(/12,50\s?€/)
    expect(tid(w, 'order-pay').text()).toMatch(/Σήμανση ως πληρωμένη · 12,50/)
  })

  it('says when it was taken and how long ago, from serverNow minus createdAt', () => {
    const w = card(orderRow(12, 7, { createdAt: iso(20, 12) }), iso(20, 50))
    expect(tid(w, 'order-due').text()).toBe('ελήφθη 20:12 · πριν 38 λεπτά')
  })

  it('uses the singular for one minute and "just now" for none', () => {
    expect(tid(card(orderRow(1, 1, { createdAt: iso(20, 49) }), iso(20, 50)), 'order-due').text()).toBe('ελήφθη 20:49 · πριν 1 λεπτό')
    expect(tid(card(orderRow(1, 1, { createdAt: iso(20, 50) }), iso(20, 50)), 'order-due').text()).toBe('ελήφθη 20:50 · μόλις τώρα')
  })

  it('flags the card past 20 minutes (the design threshold) and not at 20', () => {
    expect(LATE_AFTER_MINUTES).toBe(20)
    expect(card(orderRow(1, 1, { createdAt: iso(20, 30) }), iso(20, 50)).find('section').attributes('data-late')).toBe('false') // 20 min
    const late = card(orderRow(1, 1, { createdAt: iso(20, 29) }), iso(20, 50)) // 21 min
    expect(late.find('section').attributes('data-late')).toBe('true')
    expect(late.find('section').classes()).toContain('to-card--late')
  })

  it('takes its time from the payload, never the device clock: advancing the fake clock changes nothing', async () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2026-10-31T18:50:00Z'))
    const w = card(orderRow(1, 1, { createdAt: iso(20, 40) }), iso(20, 50))
    const before = tid(w, 'order-due').text()
    vi.setSystemTime(new Date('2026-10-31T23:00:00Z'))
    vi.advanceTimersByTime(3 * 3600 * 1000)
    await w.setProps({ order: { ...w.props('order') } })
    expect(tid(w, 'order-due').text()).toBe(before)
    expect(w.find('section').attributes('data-late')).toBe('false')
    // a new payload (a later serverNow) is what moves it
    await w.setProps({ serverNow: iso(21, 10) })
    expect(tid(w, 'order-due').text()).toBe('ελήφθη 20:40 · πριν 30 λεπτά')
    expect(w.find('section').attributes('data-late')).toBe('true')
  })

  it('shows the note and the online request customer when there are ones', () => {
    const w = card(orderRow(14, 9, { note: 'χωρίς κρεμμύδι', fromRequest: true, customerName: 'Μαρία Κ.' }))
    expect(tid(w, 'order-note').text()).toBe('χωρίς κρεμμύδι')
    expect(tid(w, 'order-online').text()).toBe('Online · Μαρία Κ.')
    const plain = card()
    expect(tid(plain, 'order-note').exists()).toBe(false)
    expect(tid(plain, 'order-online').exists()).toBe(false)
  })

  it('shows a dash for an order without a ticket number', () => {
    expect(tid(card(orderRow(15, null)), 'order-number').text()).toBe('—')
  })

  it('emits pay and more with the order', async () => {
    const order = orderRow(12, 7)
    const w = card(order)
    await tid(w, 'order-pay').trigger('click')
    await tid(w, 'order-more').trigger('click')
    expect(w.emitted('pay')[0]).toEqual([order])
    expect(w.emitted('more')[0]).toEqual([order])
  })
})

describe('waiting.js', () => {
  it('floors whole minutes and never goes negative', () => {
    expect(waitingMinutes('2026-10-31T20:50:59+02:00', '2026-10-31T20:12:00+02:00')).toBe(38)
    expect(waitingMinutes('2026-10-31T20:00:00+02:00', '2026-10-31T20:05:00+02:00')).toBe(0)
    expect(isLate('2026-10-31T20:50:00+02:00', '2026-10-31T20:29:00+02:00')).toBe(true)
  })
})
