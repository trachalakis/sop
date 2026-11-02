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
import { offPayload, onPayload, stalePayload, noRatePayload, monthsFixture, span } from './fixtures.js'

const plain = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const mountApp = (props) => mount(HoursApp, { props, attachTo: document.body })
const card = (w) => w.find('[data-testid="toggle"]').element.closest('section')
const text = (w, id) => plain(w.find(`[data-testid="${id}"]`).text())
const button = (w) => w.find('[data-testid="toggle"]')

let mounted
const open = (props) => (mounted = mountApp(props))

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

describe('HoursApp', () => {
  it('shows the four card states: off, on with live money, stale-gated, no-rate', () => {
    // OFF: the last shift's length, its day and span, a green Start that works. No money line, no notes.
    const off = open(offPayload())
    expect(off.find('section[data-state="off"]').exists()).toBe(true)
    expect(text(off, 'pill')).toBe('Εκτός βάρδιας')
    expect(text(off, 'big')).toBe('7ω 25λ')
    expect(text(off, 'sub')).toBe('Τελευταία βάρδια · Δευ 2 · 17:05 – 00:30')
    expect(text(off, 'toggle')).toBe('Έναρξη βάρδιας')
    expect(button(off).attributes('disabled')).toBeUndefined()
    expect(card(off).textContent).not.toContain('κερδισμένα')
    expect(off.find('[data-testid="manager-line"]').exists()).toBe(false)
    expect(off.find('[data-testid="no-rate"]').exists()).toBe(false)
    off.unmount()

    // ON: a ticking figure from serverNow − checkIn, and the money so far at the shift's own rate (€9/h, not €12).
    const on = open(onPayload())
    expect(on.find('section[data-state="on"]').exists()).toBe(true)
    expect(text(on, 'pill')).toBe('Σε βάρδια από 18:30')
    expect(text(on, 'big')).toBe('2:10:05')
    expect(text(on, 'earned')).toBe('κερδισμένα ως τώρα 19,51 €')
    expect(text(on, 'toggle')).toBe('Λήξη βάρδιας')
    expect(button(on).attributes('disabled')).toBeUndefined()
    expect(on.find('[data-testid="manager-line"]').exists()).toBe(false)
    expect(on.find('[data-testid="no-rate"]').exists()).toBe(false)
    on.unmount()

    // STALE: the shift and its date, NO money anywhere on the card, the manager line, the button dead.
    const stale = open(stalePayload())
    expect(stale.find('section[data-state="stale"]').exists()).toBe(true)
    expect(text(stale, 'pill')).toBe('Ανοιχτή βάρδια από Δευ 2 Νοε')
    expect(text(stale, 'big')).toBe('Δευ 2 Νοε')
    expect(text(stale, 'sub')).toBe('Ξεκίνησε Δευ 2 στις 01:10')
    expect(text(stale, 'manager-line')).toBe(el.hours.card.staleManager)
    expect(button(stale).attributes('disabled')).toBeDefined()
    expect(card(stale).textContent).not.toMatch(/€|κερδισμένα/)
    expect(stale.find('[data-testid="earned"]').exists()).toBe(false)
    stale.unmount()

    // NO-RATE: works normally (End is enabled, the shift ticks) and says why there is no money.
    const noRate = open(noRatePayload())
    expect(noRate.find('section[data-state="on"]').exists()).toBe(true)
    expect(text(noRate, 'no-rate')).toBe('Δεν έχει οριστεί ωρομίσθιο — ενημερώστε τον διαχειριστή')
    expect(text(noRate, 'big')).toBe('0:12:05')
    expect(button(noRate).attributes('disabled')).toBeUndefined()
    expect(noRate.find('[data-testid="earned"]').exists()).toBe(false)
    expect(noRate.find('[data-testid="manager-line"]').exists()).toBe(false)
    // and the tiles' rate label says the same, instead of a rate it does not have
    expect(text(noRate, 'rate')).toBe('Δεν έχει οριστεί ωρομίσθιο')
  })

  it('the stale card names the year when the shift is not from this one', () => {
    // user 5's shape: a shift left open since 30 Sep 2024, seen in Nov 2026 — «30 Σεπ» alone reads as this September
    const old = open(stalePayload({ openShift: { checkInAt: '2024-09-30T10:00:00+03:00', elapsedMinutes: 1100000, stale: true, rate: 9 } }))
    expect(text(old, 'pill')).toBe('Ανοιχτή βάρδια από Δευ 30 Σεπ 2024')
    expect(text(old, 'big')).toBe('Δευ 30 Σεπ 2024')
    expect(text(old, 'sub')).toBe('Ξεκίνησε Δευ 30 στις 10:00')
    old.unmount()
  })

  it('a shift snapshotted at no rate shows the no-rate note, not «0,00 €», even though a rate is set now', () => {
    // rateNow is 12 and hasRate true (offPayload's me); the running shift itself was started at rate 0
    const w = open(onPayload({ openShift: { checkInAt: '2026-11-03T20:28:00+02:00', elapsedMinutes: 12, earnedSoFar: 0, stale: false, rate: 0 } }))
    expect(w.find('[data-testid="earned"]').exists()).toBe(false)
    expect(card(w).textContent).not.toContain('0,00')
    expect(text(w, 'no-rate')).toBe('Δεν έχει οριστεί ωρομίσθιο — ενημερώστε τον διαχειριστή')
  })

  it("the off card's last shift is the last REAL one, not a typo row after it", () => {
    const w = open(offPayload({
      detail: {
        month: '2026-11', minutes: 0, money: 0,
        days: [
          { date: '2026-11-03', spans: [
            span({ in: '2026-11-03T12:00:00+02:00', out: '2026-11-03T15:00:00+02:00', minutes: 180, money: 36 }),
            span({ in: '2026-11-03T18:00:00+02:00', out: '2026-11-03T17:00:00+02:00', minutes: 0, money: 0, reason: 'inverted' }),
          ], flagged: true },
        ],
      },
    }))
    expect(text(w, 'big')).toBe('3ω 00λ')
    expect(text(w, 'sub')).toBe('Τελευταία βάρδια · Τρί 3 · 12:00 – 15:00')
  })

  it('a stale shift never shows money, even if the payload wrongly carried earnedSoFar', () => {
    const w = open(stalePayload({ openShift: { ...stalePayload().openShift, earnedSoFar: 31.5 } }))
    expect(card(w).textContent).not.toMatch(/€|κερδισμένα|31/)
    expect(button(w).attributes('disabled')).toBeDefined()
  })

  it('ticks elapsed and earned from serverNow, not the client clock', async () => {
    // The phone believes it is 2031 — five years after the server. Anchoring on Date.now() would show ~1.8 million hours.
    vi.setSystemTime(new Date('2031-06-01T09:00:00Z'))
    const w = open(onPayload())
    await w.vm.$nextTick()
    expect(text(w, 'big')).toBe('2:10:05')
    expect(text(w, 'earned')).toBe('κερδισμένα ως τώρα 19,51 €')

    vi.advanceTimersByTime(5 * 60 * 1000)
    await w.vm.$nextTick()
    expect(text(w, 'big')).toBe('2:15:05')
    // 19.50 anchored at 130 min, growing at 19.50/130 per minute — NOT rateNow (12/h) × hours, which would read 27,02 €.
    expect(text(w, 'earned')).toBe('κερδισμένα ως τώρα 20,26 €')
    expect(text(w, 'earned')).not.toContain('27,')

    // and the second hand really moves
    vi.advanceTimersByTime(1000)
    await w.vm.$nextTick()
    expect(text(w, 'big')).toBe('2:15:06')
  })

  it('toggle disables while in flight and applies the answered payload', async () => {
    let finish
    api.post.mockReturnValue(new Promise((resolve) => { finish = resolve }))
    const w = open(offPayload())
    expect(button(w).attributes('disabled')).toBeUndefined()

    await button(w).trigger('click')
    expect(button(w).attributes('disabled')).toBeDefined()
    // a second tap while the request is out sends nothing
    await button(w).trigger('click')
    expect(api.post).toHaveBeenCalledTimes(1)
    expect(api.post).toHaveBeenCalledWith('/users-app/api/hours/toggle', {})

    finish({
      ...onPayload({ serverNow: '2026-11-03T20:41:00+02:00' }),
      result: 'started',
      shift: span({ in: '2026-11-03T20:41:00+02:00', out: null, minutes: null, money: null, open: true }),
    })
    await flushPromises()

    expect(w.find('section[data-state="on"]').exists()).toBe(true)
    expect(text(w, 'toggle')).toBe('Λήξη βάρδιας')
    expect(button(w).attributes('disabled')).toBeUndefined()
    expect(text(w, 'toast')).toBe('Η βάρδια ξεκίνησε στις 20:41')
  })

  it('a refused toggle toasts the server sentence, applies nothing, and re-reads', async () => {
    api.post.mockRejectedValue(new ApiError(409, 'conflict', el.hours.card.staleManager, { status: 'stale' }))
    api.get.mockResolvedValue(stalePayload())
    const w = open(onPayload())

    await button(w).trigger('click')
    await flushPromises()

    expect(text(w, 'toast')).toBe(el.hours.card.staleManager)
    expect(api.get).toHaveBeenCalledTimes(1)
    expect(api.get).toHaveBeenCalledWith('/users-app/api/hours')
    // the refetched payload is what is applied: the card is now the stale one
    expect(w.find('section[data-state="stale"]').exists()).toBe(true)
    expect(button(w).attributes('disabled')).toBeDefined()
  })

  it('the discarded toast shows the under-a-minute copy verbatim', async () => {
    api.post.mockResolvedValue({ ...offPayload(), result: 'discarded' })
    const w = open(onPayload({ openShift: { checkInAt: '2026-11-03T20:39:50+02:00', elapsedMinutes: 0, earnedSoFar: 0, stale: false, rate: 9 } }))

    await button(w).trigger('click')
    await flushPromises()

    expect(text(w, 'toast')).toBe('Δεν καταγράφηκε τίποτα — η βάρδια κράτησε λιγότερο από ένα λεπτό')
    expect(w.find('section[data-state="off"]').exists()).toBe(true)
  })

  it('ending a shift toasts its length and money; with no rate it says so instead of a zero', async () => {
    api.post.mockResolvedValueOnce({ ...offPayload(), result: 'ended', shift: span({ minutes: 130, money: 19.5 }) })
    const w = open(onPayload())
    await button(w).trigger('click')
    await flushPromises()
    expect(text(w, 'toast')).toBe('Η βάρδια αποθηκεύτηκε · 2ω 10λ · 19,50 €')
    w.unmount()

    api.post.mockResolvedValueOnce({ ...offPayload(), result: 'ended', shift: span({ minutes: 12, money: 0, reason: 'no_rate' }) })
    const n = open(noRatePayload())
    await button(n).trigger('click')
    await flushPromises()
    expect(text(n, 'toast')).toBe('Η βάρδια αποθηκεύτηκε · 0ω 12λ · χωρίς ωρομίσθιο — ενημερώστε τον διαχειριστή')
  })

  it('month tiles and the months list render Greek month names', () => {
    const w = open(offPayload())
    expect(text(w, 'month-tiles')).toContain('Νοέμβριος μέχρι τώρα')

    const rows = w.findAll('[data-testid="months"] .hr-row')
    expect(rows.map((r) => r.find('strong').text())).toEqual(['Νοέμβριος', 'Οκτώβριος', 'Σεπτέμβριος', 'Δεκέμβριος'])
    const row = (r) => [r.find('strong').text(), r.find('small').text(), r.findAll('strong')[1].text(), r.find('em').text()].map(plain)
    expect(row(rows[0])).toEqual(['Νοέμβριος', '3 βάρδιες · ως τώρα', '18ω 45λ', '169 €'])
    expect(row(rows[1])).toEqual(['Οκτώβριος', '24 βάρδιες', '168ω 30λ', '1.517 €'])
    // singular, and no «ως τώρα» on a past month
    expect(row(rows[2])).toEqual(['Σεπτέμβριος', '1 βάρδια', '8ω 00λ', '72 €'])
    // the whole page speaks no English month
    expect(w.text()).not.toMatch(/November|October|September|December/)
  })

  it('the year line is the calendar year to date, not the trailing twelve months', () => {
    const w = open(offPayload())
    // 2026: 1125 + 10110 + 480 min = 195ω 15λ; 168.75 + 1517.25 + 72 = 1.758 €. December 2025 is outside it.
    expect([w.find('[data-testid="year"] span').text(), plain(w.find('[data-testid="year"] strong').text())]).toEqual(['Σύνολο 2026', '195ω 15λ · 1.758 €'])
  })

  it('the running shift is not counted in the tiles', () => {
    const idle = open(offPayload())
    const tiles = (w) => w.findAll('.hr-tile').map((t) => `${plain(t.find('.hr-tile__label').text())} ${plain(t.find('.hr-tile__value').text())}`)
    const before = tiles(idle)
    expect(before).toEqual(['Ώρες 18ω 45λ', 'Βάρδιες 3', 'Κέρδη 169 €'])
    expect(text(idle, 'month-note')).toBe('Μέχρι και την τελευταία σας βάρδια.')
    idle.unmount()

    // Ten hours into a shift: the tiles are the closed shifts' figures, to the cent of the payload — the running
    // shift is in the card and nowhere else — and the note under them says so.
    const running = open(onPayload({ openShift: { checkInAt: '2026-11-03T10:40:00+02:00', elapsedMinutes: 600, earnedSoFar: 90, stale: false, rate: 9 } }))
    expect(tiles(running)).toEqual(before)
    expect(text(running, 'month-note')).toBe('Η βάρδια που τρέχει δεν μετράει ακόμη.')
  })

  it('shows the current rate, labelled as current', () => {
    const w = open(offPayload())
    expect(text(w, 'rate')).toBe('Τρέχον ωρομίσθιο: 12,00 € / ώρα')
  })

  it('a month with no scans yet still draws the tiles, as zeroes', () => {
    const months = monthsFixture().slice(1)
    const w = open(offPayload({ months, detail: { month: '2026-11', minutes: 0, money: 0, days: [] } }))
    expect(w.findAll('.hr-tile').map((t) => `${plain(t.find('.hr-tile__label').text())} ${plain(t.find('.hr-tile__value').text())}`)).toEqual(['Ώρες 0ω 00λ', 'Βάρδιες 0', 'Κέρδη 0 €'])
    expect(text(w, 'sub')).toBe('Καμία βάρδια αυτόν τον μήνα ακόμη')
    expect(text(w, 'big')).toBe('0ω 00λ')
  })

  it('a row opens its month through ?month=, and back clears it', async () => {
    const w = open(offPayload())
    expect(w.find('[data-testid="month-view"]').exists()).toBe(false)
    await w.find('[data-month="2026-10"]').trigger('click')
    expect(w.find('[data-testid="month-view"]').attributes('data-month')).toBe('2026-10')
    expect(w.find('[data-testid="month-view"] h1').text()).toBe('Οκτώβριος')
    expect(window.location.search).toBe('?month=2026-10')

    await w.find('[data-testid="back"]').trigger('click')
    expect(w.find('[data-testid="month-view"]').exists()).toBe(false)
    expect(w.find('[data-testid="toggle"]').exists()).toBe(true)
    expect(window.location.search).toBe('')
  })
})
