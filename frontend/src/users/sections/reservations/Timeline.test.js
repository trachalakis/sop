import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import Timeline from './Timeline.vue'
import { payloadFixture, isoAt } from './fixtures.js'
import { overlapFlags } from './overlap.js'

// jsdom has no layout: every track is 720px wide and starts at x=100, so a dinner window (360 min) is 2 px per minute.
const TRACK = { left: 100, width: 720 }
let restoreRect
beforeEach(() => {
  const original = Element.prototype.getBoundingClientRect
  Element.prototype.getBoundingClientRect = function () {
    return this.hasAttribute && this.hasAttribute('data-track')
      ? { left: TRACK.left, right: TRACK.left + TRACK.width, width: TRACK.width, top: 0, bottom: 44, height: 44, x: TRACK.left, y: 0 }
      : original.call(this)
  }
  restoreRect = () => { Element.prototype.getBoundingClientRect = original }
})
afterEach(() => restoreRect())

let mounted
function open(over = {}) {
  const p = payloadFixture()
  mounted = mount(Timeline, {
    props: { date: p.date, serverNow: p.serverNow, tables: p.tables, reservations: p.reservations, range: 'dinner', commitResize: vi.fn(() => Promise.resolve()), ...over },
    attachTo: document.body,
  })
  return mounted
}
afterEach(() => { mounted?.unmount(); mounted = undefined })

const block = (w, id) => w.find(`[data-testid="block"][data-id="${id}"]`)
const track = (w, table) => w.find(`[data-testid="track"][data-table="${table}"]`)
const pct = (el, prop) => parseFloat(el.element.style[prop])
const fire = (type, clientX) => window.dispatchEvent(new MouseEvent(type, { clientX, buttons: 1 }))

describe('Timeline: geometry', () => {
  it('positions a block by its start and duration on the window (Dinner 18-24: 19:00 for 2h is 1/6 in, 1/3 wide)', () => {
    const b = block(open(), 1)
    expect(pct(b, 'left')).toBeCloseTo((60 / 360) * 100, 3)
    expect(pct(b, 'width')).toBeCloseTo((120 / 360) * 100 - 0.4, 3)
  })

  it('puts each booking on its own table\'s row and leaves closed (cancelled/no-show) ones off the grid', () => {
    const w = open()
    expect(track(w, '3').find('[data-id="1"]').exists()).toBe(true)   // 1 arrived, table 3, 19:00
    expect(track(w, '2').find('[data-id="8"]').exists()).toBe(true)   // 8 pending, table 2, 23:30
    expect(block(w, 6).exists()).toBe(false)                          // 6 cancelled
    expect(block(w, 5).exists()).toBe(false)                          // 5 no-show
  })

  it('keeps a no-show (and a cancelled) booking off the grid entirely, incl. the no-table row', () => {
    const base = payloadFixture().reservations[0]
    const w = open({ reservations: [
      { ...base, id: 91, status: 'no_show', tables: [], name: 'NoShow' },
      { ...base, id: 92, status: 'cancelled', tables: [], name: 'Cancelled' },
    ] })
    expect(w.find('[data-id="91"]').exists()).toBe(false)
    expect(w.find('[data-id="92"]').exists()).toBe(false)
    expect(w.find('[data-testid="unassigned-row"]').exists()).toBe(false)
  })

  it('draws a joined booking on every table it holds', () => {
    const w = open()
    expect(track(w, '4').find('[data-id="3"]').exists()).toBe(true)
    expect(track(w, '5').find('[data-id="3"]').exists()).toBe(true)
    expect(block(w, 3).text()).toContain('+ 5')
  })

  it('gives a booking with no table a "Χωρίς τραπέζι ακόμα" row, not a table row', () => {
    const w = open()
    const row = w.find('[data-testid="unassigned-row"]')
    expect(row.text()).toContain('Χωρίς τραπέζι ακόμα')
    expect(row.find('[data-id="4"]').exists()).toBe(true)
    expect(w.findAll('[data-testid="track"]')).toHaveLength(8)
  })

  it('shows no unassigned row when every booking has a table', () => {
    const p = payloadFixture()
    expect(open({ reservations: p.reservations.filter((r) => r.id !== 4) }).find('[data-testid="unassigned-row"]').exists()).toBe(false)
  })

  it('treats a booking whose tables are all unknown (a deactivated table) as unassigned instead of losing it', () => {
    const p = payloadFixture()
    const w = open({ reservations: p.reservations.map((r) => (r.id === 1 ? { ...r, tables: ['99'] } : r)) })
    expect(w.find('[data-testid="unassigned-row"]').find('[data-id="1"]').exists()).toBe(true)
  })

  it('formats times in el-GR 24 h and names the stay in Greek', () => {
    const b = block(open(), 1)
    expect(b.text()).toContain('19:00')
    expect(b.attributes('aria-label')).toBe('Παπαδάκης, 2 άτομα στις 19:00, 2ω, Έφτασε')
  })
})

describe('Timeline: the now line', () => {
  it('stands where serverNow says, not where the browser clock says', () => {
    vi.useFakeTimers()
    vi.setSystemTime(new Date('2031-06-01T04:00:00Z'))
    try {
      const w = open()
      const line = w.find('[data-testid="now-line"]')
      expect(pct(line, 'left')).toBeCloseTo((65 / 360) * 100, 3)
      expect(w.find('[data-testid="now-label"]').text()).toBe('19:05')
    } finally {
      vi.useRealTimers()
    }
  })

  it('moves when a poll brings a newer serverNow', async () => {
    const w = open()
    await w.setProps({ serverNow: isoAt('2026-11-05', 20, 30) })
    expect(pct(w.find('[data-testid="now-line"]'), 'left')).toBeCloseTo((150 / 360) * 100, 3)
  })

  it('is absent on another day and outside the window', async () => {
    const w = open({ date: '2026-11-06' })
    expect(w.find('[data-testid="now-line"]').exists()).toBe(false)
    const lunch = open({ range: 'lunch' })
    expect(lunch.find('[data-testid="now-line"]').exists()).toBe(false)
  })

  it('crosses midnight with the trading day: 00:20 on the next date is still tonight', () => {
    const w = open({ range: 'all', serverNow: '2026-11-06T00:20:00+02:00' })
    expect(pct(w.find('[data-testid="now-line"]'), 'left')).toBeCloseTo(((1460 - 720) / 840) * 100, 3)
    expect(w.find('[data-testid="now-label"]').text()).toBe('00:20')
  })
})

describe('Timeline: the axis and after-midnight bookings', () => {
  it('Dinner stops at midnight and holds no 00:30 booking', () => {
    const w = open()
    expect(block(w, 9).exists()).toBe(false)
    expect(w.findAll('[data-testid="tick"]')).toHaveLength(12)
  })

  it('All-day runs to 02:00, so a 00:30 booking is drawn at its place past midnight', () => {
    const w = open({ range: 'all' })
    const ticks = w.findAll('[data-testid="tick"]')
    expect(ticks).toHaveLength(28)
    expect(ticks[ticks.length - 2].text()).toBe('01:00')
    const after = block(w, 9)
    expect(after.exists()).toBe(true)
    expect(pct(after, 'left')).toBeCloseTo(((1470 - 720) / 840) * 100, 3)
    // 23:30 for 2h30 ends exactly at 02:00, the right edge of the axis
    const late = block(w, 8)
    expect(pct(late, 'left') + pct(late, 'width') + 0.4).toBeCloseTo(100, 3)
  })

  it('Lunch draws only lunchtime bookings', () => {
    const w = open({ range: 'lunch' })
    expect(block(w, 10).exists()).toBe(true)
    expect(block(w, 1).exists()).toBe(false)
  })
})

describe('Timeline: clicks', () => {
  it('opens a booking when its block is clicked', async () => {
    const w = open()
    await block(w, 2).trigger('click')
    expect(w.emitted('open')).toEqual([[2]])
    expect(w.emitted('create')).toBeUndefined()
  })

  it('opens a new booking at that table and time when an empty slot is clicked (30 minute slots)', async () => {
    const w = open()
    // x = left + 150 min * 2 px/min = 400 -> 18:00 + 150 min = 20:30
    await track(w, '6').trigger('click', { clientX: 400 })
    expect(w.emitted('create')).toEqual([[{ minutes: 20 * 60 + 30, table: '6' }]])
    await track(w, '6').trigger('click', { clientX: 100 + 59 })
    expect(w.emitted('create')[1]).toEqual([{ minutes: 18 * 60, table: '6' }])
  })

  it('past midnight, an empty slot books on the next calendar date\'s minutes', async () => {
    const w = open({ range: 'all' })
    await track(w, '1').trigger('click', { clientX: 100 + 720 - 1 })
    expect(w.emitted('create')[0][0].minutes).toBe(25 * 60 + 30)
  })

  it('marks the selected booking', () => {
    expect(block(open({ selectedId: 2 }), 2).classes()).toContain('rv-block--selected')
  })
})

describe('Timeline: overlap', () => {
  it('shows the soft warning on flagged blocks only', () => {
    const w = open()
    expect(block(w, 2).find('[data-testid="overlap"]').exists()).toBe(true)
    expect(block(w, 3).find('[data-testid="overlap"]').exists()).toBe(true)
    expect(block(w, 1).find('[data-testid="overlap"]').exists()).toBe(false)
    expect(block(w, 2).attributes('aria-label')).toContain('επικάλυψη')
  })
})

describe('Timeline: dragging the right edge', () => {
  const grip = (w, id) => block(w, id).find('[data-testid="grip"]')

  it('previews the new length with a 15-minute snap and calls the commit on drop', async () => {
    const commit = vi.fn(() => Promise.resolve())
    const w = open({ commitResize: commit })
    await grip(w, 1).trigger('pointerdown', { clientX: 500 })
    // +100 px = +50 min -> 120 + 50 = 170, snapped to 165
    fire('pointermove', 600)
    await w.vm.$nextTick()
    expect(block(w, 1).text()).toContain('19:00–21:45')
    expect(block(w, 1).text()).toContain('2ω 45λ')
    expect(pct(block(w, 1), 'width')).toBeCloseTo((165 / 360) * 100 - 0.4, 3)
    fire('pointerup', 600)
    await w.vm.$nextTick()
    expect(commit).toHaveBeenCalledWith(1, 165)
  })

  it('clamps the preview to 30 minutes at the short end and to 02:00 at the long end', async () => {
    const w = open({ range: 'all' })
    await grip(w, 1).trigger('pointerdown', { clientX: 500 })
    fire('pointermove', -5000)
    await w.vm.$nextTick()
    expect(block(w, 1).text()).toContain('19:00–19:30')
    fire('pointermove', 9000)
    await w.vm.$nextTick()
    expect(block(w, 1).text()).toContain('19:00–02:00')
    fire('pointerup', 9000)
  })

  it('does not call the commit when the edge has not moved a step', async () => {
    const commit = vi.fn(() => Promise.resolve())
    const w = open({ commitResize: commit })
    await grip(w, 1).trigger('pointerdown', { clientX: 500 })
    fire('pointermove', 503)
    fire('pointerup', 503)
    await w.vm.$nextTick()
    expect(commit).not.toHaveBeenCalled()
  })

  it('swallows the click that follows a drag, so a resize does not also open the drawer', async () => {
    vi.useFakeTimers()
    try {
      const w = open()
      await grip(w, 1).trigger('pointerdown', { clientX: 500 })
      fire('pointermove', 600)
      fire('pointerup', 600)
      await block(w, 1).trigger('click')
      expect(w.emitted('open')).toBeUndefined()
      vi.runAllTimers()
      await block(w, 1).trigger('click')
      expect(w.emitted('open')).toEqual([[1]])
    } finally {
      vi.useRealTimers()
    }
  })

  it('re-runs the overlap rule live: stretching Παπαδάκης (table 3) into Λαμπέρ at 21:30 flags both while dragging', async () => {
    const p = payloadFixture()
    const w = open()
    expect(block(w, 1).find('[data-testid="overlap"]').exists()).toBe(false)
    expect(block(w, 7).find('[data-testid="overlap"]').exists()).toBe(false)
    await grip(w, 1).trigger('pointerdown', { clientX: 500 })
    fire('pointermove', 500 + 2 * 90) // +90 min -> 210: ends 22:30, past Λαμπέρ's 21:30 start
    await w.vm.$nextTick()
    const drafted = p.reservations.map((r) => (r.id === 1 ? { ...r, durationMinutes: 210 } : r))
    const expected = overlapFlags(drafted)
    for (const r of p.reservations) {
      expect(block(w, r.id).exists() ? block(w, r.id).find('[data-testid="overlap"]').exists() : null, `reservation ${r.id}`).toBe(
        block(w, r.id).exists() ? expected[r.id] : null,
      )
    }
    expect(expected[1] && expected[7]).toBe(true)
    // shrinking back withdraws the warning
    fire('pointermove', 500)
    await w.vm.$nextTick()
    expect(block(w, 1).find('[data-testid="overlap"]').exists()).toBe(false)
    expect(block(w, 7).find('[data-testid="overlap"]').exists()).toBe(false)
    fire('pointerup', 500)
  })
})
