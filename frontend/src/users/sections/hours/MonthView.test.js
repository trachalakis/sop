import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import HoursApp from './HoursApp.vue'
import el from '../../messages/el.js'
import { offPayload, onPayload, octoberDetail, oldMonthDetail, emptyMonthDetail } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
let mounted
const open = (props) => (mounted = mount(HoursApp, { props, attachTo: document.body }))
const at = (month) => window.history.replaceState(null, '', `/users-app/hours?month=${month}`)
const day = (w, date) => w.find(`[data-testid="day"][data-date="${date}"]`)
const cells = (d) => d.findAll('[data-testid="span"]').map((s) => ({
  text: plain(s.find('[data-testid="span-text"]').text()),
  flag: s.find('[data-testid="span-flag"]').exists() ? plain(s.find('[data-testid="span-flag"]').text()) : null,
  hours: plain(s.find('[data-testid="span-hours"]').text()),
  money: plain(s.find('[data-testid="span-money"]').text()),
}))
const octoberPayload = (over = {}) => offPayload({ detail: octoberDetail(), ...over })
/** A page that opens on October: the props carry October's detail and the re-read answers with the same. */
const openOctober = async (over = {}) => {
  at('2026-10')
  api.get.mockResolvedValue(octoberPayload(over))
  const w = open(octoberPayload(over))
  await flushPromises()
  return w
}

beforeEach(() => {
  vi.clearAllMocks()
  api.get.mockReset()
  api.post.mockReset()
  window.history.replaceState(null, '', '/users-app/hours')
  vi.useFakeTimers()
  vi.setSystemTime(new Date('2026-11-03T20:40:05+02:00'))
})
afterEach(() => {
  mounted?.unmount()
  mounted = undefined
  vi.useRealTimers()
})

describe('MonthView', () => {
  it('renders day rows with spans, money, and the still-open flag', async () => {
    const w = await openOctober()
    expect(w.find('[data-testid="month-view"] h1').text()).toBe('Οκτώβριος')
    expect(plain(w.find('[data-testid="month-sub"]').text())).toBe('24 βάρδιες · Τρέχον ωρομίσθιο: 12,00 € / ώρα')
    expect(plain(w.find('[data-testid="month-hours"]').text())).toBe('168ω 30λ')
    expect(plain(w.find('[data-testid="month-money"]').text())).toBe('1.517 €')
    expect(w.findAll('[data-testid="day"]').map((d) => d.attributes('data-date'))).toEqual(
      ['2026-10-31', '2026-10-30', '2026-10-29', '2026-10-28', '2026-10-27', '2026-10-26'])

    // a split day keeps both spans, each with its own hours and money
    expect(cells(day(w, '2026-10-30'))).toEqual([
      { text: '12:00 – 16:00', flag: null, hours: '4ω 00λ', money: '36,00 €' },
      { text: '19:10 – 23:25', flag: null, hours: '4ω 15λ', money: '38,25 €' },
    ])

    // an open span shows its start and no end, flagged, with no figures
    expect(cells(day(w, '2026-10-29'))).toEqual([{ text: '18:30 –', flag: 'Δεν έχει κλείσει ακόμη', hours: '—', money: '—' }])
    expect(day(w, '2026-10-29').attributes('data-flagged')).toBe('true')
    expect(day(w, '2026-10-30').attributes('data-flagged')).toBe('false')

    // unaccountable spans show zero money WITH the reason, in Greek
    expect(cells(day(w, '2026-10-28'))).toEqual([{ text: '18:00 – 17:00', flag: 'λανθασμένη καταγραφή — ενημερώστε τον διαχειριστή', hours: '0ω 00λ', money: '0,00 €' }])
    expect(cells(day(w, '2026-10-27'))).toEqual([{ text: '18:00 – 22:20', flag: 'χωρίς ωρομίσθιο — ενημερώστε τον διαχειριστή', hours: '4ω 20λ', money: '0,00 €' }])
    expect(cells(day(w, '2026-10-26'))[0].flag).toBe('λανθασμένη καταγραφή — ενημερώστε τον διαχειριστή')
    expect(cells(day(w, '2026-10-26'))[0].money).toBe('0,00 €')

    // a believable day carries no flag at all
    expect(w.findAll('[data-testid="span-flag"]')).toHaveLength(4)
    expect(w.find('[data-testid="totals-only"]').exists()).toBe(false)
    expect(plain(w.find('.hr-foot').text())).toBe(el.hours.monthView.footRows)
  })

  it('a midnight-spanning row reads 22:00 – 01:30 under its check-in day', async () => {
    const w = await openOctober()
    // the shift ended on 1 Nov, but it belongs to Saturday 31 Oct, and there is no 1 Nov row
    expect(plain(day(w, '2026-10-31').find('.hr-day__name').text())).toBe('Σάβ 31')
    expect(cells(day(w, '2026-10-31'))).toEqual([{ text: '22:00 – 01:30', flag: null, hours: '3ω 30λ', money: '31,50 €' }])
    expect(w.findAll('[data-testid="day"]').some((d) => d.attributes('data-date') === '2026-11-01')).toBe(false)
    expect(w.findAll('.hr-day__name').some((n) => plain(n.text()) === 'Κυρ 1')).toBe(false)
  })

  it('an old month shows totals and the three-month note, no rows', async () => {
    at('2025-12')
    const payload = offPayload({ detail: oldMonthDetail() })
    api.get.mockResolvedValue(payload)
    const w = open(payload)
    await flushPromises()
    expect(w.find('[data-testid="month-view"] h1').text()).toBe('Δεκέμβριος')
    expect(plain(w.find('[data-testid="month-hours"]').text())).toBe('33ω 20λ')
    expect(plain(w.find('[data-testid="month-money"]').text())).toBe('300 €')
    expect(w.findAll('[data-testid="day"]')).toHaveLength(0)
    expect(plain(w.find('[data-testid="totals-only"]').text())).toBe(el.hours.monthView.totalsOnly)
    expect(w.find('[data-testid="month-empty"]').exists()).toBe(false)
    // it never claims a payroll it does not have
    expect(w.text()).not.toMatch(/μισθοδοσ|payslip/i)
    expect(plain(w.find('.hr-foot').text())).toBe(el.hours.monthView.foot)
  })

  it.each(['2026-11', '2026-08'])('a month with no scans at all (%s) says so, and does NOT claim its days are hidden', async (month) => {
    at(month)
    const payload = offPayload({ detail: emptyMonthDetail(month) })
    api.get.mockResolvedValue(payload)
    const w = open(payload)
    await flushPromises()
    expect(w.find('[data-testid="month-view"]').attributes('data-month')).toBe(month)
    expect(plain(w.find('[data-testid="month-hours"]').text())).toBe('0ω 00λ')
    expect(plain(w.find('[data-testid="month-money"]').text())).toBe('0 €')
    expect(w.find('[data-testid="totals-only"]').exists()).toBe(false)
    expect(plain(w.find('[data-testid="month-empty"]').text())).toBe('Καμία βάρδια αυτόν τον μήνα.')
  })

  it('day names are Greek', async () => {
    const w = await openOctober()
    expect(w.findAll('.hr-day__name').map((n) => plain(n.text()))).toEqual(['Σάβ 31', 'Παρ 30', 'Πέμ 29', 'Τετ 28', 'Τρί 27', 'Δευ 26'])
    expect(w.text()).not.toMatch(/\b(Mon|Tue|Wed|Thu|Fri|Sat|Sun)\b/)
  })

  it('back returns home and clears ?month=', async () => {
    const w = open(offPayload())
    api.get.mockResolvedValue(octoberPayload())
    await w.find('[data-month="2026-10"]').trigger('click')
    await flushPromises()
    expect(window.location.search).toBe('?month=2026-10')
    await w.find('[data-testid="back"]').trigger('click')
    expect(w.find('[data-testid="month-view"]').exists()).toBe(false)
    expect(w.find('[data-testid="toggle"]').exists()).toBe(true)
    expect(window.location.search).toBe('')
    // the card's last shift survived the trip, with no second read: the home view kept the current month's detail
    expect(plain(w.find('[data-testid="sub"]').text())).toBe('Τελευταία βάρδια · Δευ 2 · 17:05 – 00:30')
    expect(api.get).toHaveBeenCalledTimes(1)
  })

  it('back from a page that opened on a month re-reads the home view', async () => {
    const w = await openOctober()
    api.get.mockClear()
    api.get.mockResolvedValue(offPayload())
    await w.find('[data-testid="back"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledWith('/users-app/api/hours')
    expect(window.location.search).toBe('')
    expect(plain(w.find('[data-testid="sub"]').text())).toBe('Τελευταία βάρδια · Δευ 2 · 17:05 – 00:30')
  })

  it('opening a month from the list reads it, and draws it only once the answer names that month', async () => {
    const w = open(offPayload())
    let answer
    api.get.mockReturnValueOnce(new Promise((r) => { answer = r }))
    await w.find('[data-month="2026-10"]').trigger('click')
    expect(api.get).toHaveBeenCalledWith('/users-app/api/hours?month=2026-10')
    // the detail on hand is November's: it must not be drawn under October's name
    expect(w.find('[data-testid="month-loading"]').exists()).toBe(true)
    expect(w.findAll('[data-testid="day"]')).toHaveLength(0)
    answer(octoberPayload())
    await flushPromises()
    expect(w.find('[data-testid="month-loading"]').exists()).toBe(false)
    expect(w.findAll('[data-testid="day"]')).toHaveLength(6)
  })

  it('a page that opens on ?month= re-reads it on mount', async () => {
    await openOctober()
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(api.get).toHaveBeenCalledWith('/users-app/api/hours?month=2026-10')
  })

  it('a failed read says so and offers a retry that works', async () => {
    const w = open(offPayload())
    api.get.mockRejectedValueOnce(new ApiError(0, 'network', 'x'))
    await w.find('[data-month="2026-10"]').trigger('click')
    await flushPromises()
    expect(plain(w.find('[data-testid="month-loading"]').text())).toContain(el.common.error.network)
    api.get.mockResolvedValue(octoberPayload())
    await w.find('[data-testid="retry"]').trigger('click')
    await flushPromises()
    expect(w.findAll('[data-testid="day"]')).toHaveLength(6)
  })

  it('a toggle that lands while a month is open keeps the month and re-reads it', async () => {
    const w = open(offPayload())
    // the Start request is in flight while the employee opens October
    let answer
    api.post.mockReturnValueOnce(new Promise((r) => { answer = r }))
    api.get.mockResolvedValue(octoberPayload())
    await w.find('[data-testid="toggle"]').trigger('click')
    await w.find('[data-month="2026-10"]').trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenCalledTimes(1)

    // the toggle answers with the CURRENT month's detail and the shift now open
    const started = onPayload({ openShift: { checkInAt: '2026-11-03T20:41:00+02:00', elapsedMinutes: 0, earnedSoFar: 0, stale: false, rate: 9 } })
    answer({ ...started, result: 'started', shift: { in: '2026-11-03T20:41:00+02:00' } })
    await flushPromises()
    expect(api.get).toHaveBeenCalledTimes(2)
    expect(api.get).toHaveBeenLastCalledWith('/users-app/api/hours?month=2026-10')
    expect(w.find('[data-testid="month-view"]').attributes('data-month')).toBe('2026-10')
    expect(window.location.search).toBe('?month=2026-10')
    expect(w.findAll('[data-testid="day"]')).toHaveLength(6)
    expect(plain(w.find('[data-testid="toast"]').text())).toBe('Η βάρδια ξεκίνησε στις 20:41')
  })
})
