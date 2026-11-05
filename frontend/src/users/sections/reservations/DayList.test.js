import { describe, it, expect, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import DayList from './DayList.vue'
import { payloadFixture, payloadFor, reservationRow } from './fixtures.js'

const p = payloadFixture()
let mounted
const open = (props = {}) => (mounted = mount(DayList, { props: { date: p.date, serverNow: p.serverNow, reservations: p.reservations, ...props }, attachTo: document.body }))
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const ids = (w) => w.findAll('[data-testid="row"]').map((r) => Number(r.attributes('data-id')))
const pick = async (w, key) => tid(w, `filter-${key}`).trigger('click')
afterEach(() => { mounted?.unmount(); mounted = undefined })

describe('DayList: the filters partition the day', () => {
  it('All shows every booking, cancelled and no-show included, sorted by time (ties by id)', () => {
    const w = open()
    // 10 13:30 · 5 18:30 · 1 19:00 · 2 20:00 · 6 20:30 · 3,4 21:00 · 7 21:30 · 8 23:30 · 9 00:30 (next calendar date)
    expect(ids(w)).toEqual([10, 5, 1, 2, 6, 3, 4, 7, 8, 9])
  })

  it('Pending is the pending status only', async () => {
    const w = open()
    await pick(w, 'pending')
    expect(ids(w)).toEqual([2, 3, 4, 7, 8, 9])
    expect(tid(w, 'filter-pending').attributes('aria-pressed')).toBe('true')
    expect(tid(w, 'filter-all').attributes('aria-pressed')).toBe('false')
  })

  it('Arrived is the arrived status only', async () => {
    const w = open()
    await pick(w, 'arrived')
    expect(ids(w)).toEqual([10, 1])
  })

  it('No table is pending/arrived bookings holding no table: a cancelled or no-show one never needs a table', async () => {
    const rows = [
      reservationRow(1, 'Α', ['2026-11-05', 19, 0], 90, [], 'pending'),
      reservationRow(2, 'Β', ['2026-11-05', 19, 30], 90, [], 'arrived'),
      reservationRow(3, 'Γ', ['2026-11-05', 20, 0], 90, [], 'cancelled'),
      reservationRow(4, 'Δ', ['2026-11-05', 20, 30], 90, [], 'no_show'),
      reservationRow(5, 'Ε', ['2026-11-05', 21, 0], 90, ['3'], 'pending'),
    ]
    const w = open({ reservations: rows })
    await pick(w, 'noTable')
    expect(ids(w)).toEqual([1, 2])
    await pick(w, 'all')
    expect(ids(w)).toEqual([1, 2, 3, 4, 5])
  })

  it('counts every chip from the day, and Pending + Arrived + the dead statuses add up to All', () => {
    const w = open()
    const text = (k) => tid(w, `filter-${k}`).text()
    expect(text('all')).toBe('Όλες · 10')
    expect(text('pending')).toBe('Εκκρεμούν · 6')
    expect(text('arrived')).toBe('Έφτασαν · 2')
    expect(text('noTable')).toBe('Χωρίς τραπέζι · 1')
    // 6 + 2 + no_show (1) + cancelled (1) = 10
  })

  it('offers the four filters and no Finished one (there is no such status)', () => {
    const w = open()
    expect(w.findAll('.rv-fchip').map((b) => b.text().split(' · ')[0])).toEqual(['Όλες', 'Εκκρεμούν', 'Έφτασαν', 'Χωρίς τραπέζι'])
  })
})

describe('DayList: the no-table banner and the empty states', () => {
  it('banners the bookings still needing a table, and tapping it opens the No table filter, where it goes away', async () => {
    const w = open()
    expect(tid(w, 'no-table-banner').text()).toContain('1 κράτηση χρειάζεται ακόμα τραπέζι')
    await tid(w, 'no-table-banner').trigger('click')
    expect(ids(w)).toEqual([4])
    expect(tid(w, 'no-table-banner').exists()).toBe(false)
  })

  it('has no banner when every live booking holds a table', () => {
    const w = open({ reservations: p.reservations.filter((r) => r.id !== 4) })
    expect(tid(w, 'no-table-banner').exists()).toBe(false)
  })

  it('says the day is empty when it has no bookings at all', () => {
    const w = open({ reservations: [] })
    expect(tid(w, 'empty').text()).toBe('Δεν υπάρχουν κρατήσεις αυτή τη μέρα.')
    expect(ids(w)).toEqual([])
  })

  it('says the filter is empty when the day has bookings but none match', async () => {
    const w = open({ reservations: p.reservations.filter((r) => r.id !== 4) })
    await pick(w, 'noTable')
    expect(tid(w, 'empty').text()).toBe('Καμία κράτηση σε αυτό το φίλτρο.')
  })
})

describe('DayList: due bookings and events', () => {
  it('outlines a pending booking within 15 minutes of the SERVER now on today, and only then', () => {
    // now 19:05: 20:00 is more than 15 min away; make one at 19:15 (due), one at 19:21 (not), an arrived at 19:00 (not: not pending)
    const rows = [
      reservationRow(1, 'Α', ['2026-11-05', 19, 15], 90, ['1'], 'pending'),
      reservationRow(2, 'Β', ['2026-11-05', 19, 21], 90, ['2'], 'pending'),
      reservationRow(3, 'Γ', ['2026-11-05', 19, 0], 90, ['3'], 'arrived'),
      reservationRow(4, 'Δ', ['2026-11-05', 18, 0], 90, ['4'], 'pending'),
    ]
    const w = open({ reservations: rows })
    const due = (id) => w.find(`[data-testid="row"][data-id="${id}"]`).classes().includes('rv-card--due')
    expect([1, 2, 3, 4].map(due)).toEqual([true, false, false, true])
  })

  it('never outlines a booking on another day, whatever the hour', () => {
    const rows = [reservationRow(1, 'Α', ['2026-11-06', 12, 0], 90, ['1'], 'pending')]
    const w = open({ date: '2026-11-06', reservations: rows })
    expect(w.find('.rv-card--due').exists()).toBe(false)
  })

  it('emits open with the booking id when a row is tapped', async () => {
    const w = open()
    await w.find('[data-testid="row"][data-id="2"]').trigger('click')
    expect(w.emitted('open')).toEqual([[2]])
  })

  it('draws an empty payload for a quiet day', () => {
    const q = payloadFor('2026-11-07')
    const w = open({ date: q.date, serverNow: q.serverNow, reservations: q.reservations })
    expect(ids(w)).toEqual([])
  })
})
