import { describe, it, expect, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import HourChart from './HourChart.vue'

// A trading day runs 05:00 to 02:00, so a bucket is `{hour, sales, tables, guests, days}`: TOTALS, and the number of
// days the bucket covers. The chart divides by `days`. The fixture is built so that every rule is observable:
//  - `days` is 1 on some and 2 on others (a single trading day; a week's buckets carry about 7 and a month's 30 or 31,
//    which is what the `days: 31` fixtures further down are for), and the 13:00 raw total (1.800) would put the axis at 2K where its per-day
//    average (900) puts it at 1K, so a chart that forgot to divide shows a different axis AND a different label;
//  - two buckets are zero (10:00 and 00:00), at the start and at the end of the list, and 15:00 is the 2px case;
//  - the peak (13:00) and the bar the tests hover (14:00) are different bars, each with its own label;
//  - 12:00 averages to 3,5 tables and 7,5 guests (rounded up) and 15:00 to 0,5 of each (one decimal, plural);
//  - 23:00 averages to exactly one table and one guest, so the singular forms show, and 00:00 comes after 23:00 in
//    the list, so the hour after 23 is 00 and the list is not sorted by the component.
const buckets = [
  { hour: 10, sales: 0, tables: 0, guests: 0, days: 2 },
  { hour: 11, sales: 90, tables: 2, guests: 3, days: 1 },
  { hour: 12, sales: 700, tables: 7, guests: 15, days: 2 },
  { hour: 13, sales: 1800, tables: 14, guests: 30, days: 2 },
  { hour: 14, sales: 500, tables: 5, guests: 9, days: 1 },
  { hour: 15, sales: 1, tables: 1, guests: 1, days: 2 },
  { hour: 23, sales: 120, tables: 2, guests: 2, days: 2 },
  { hour: 0, sales: 0, tables: 0, guests: 0, days: 1 },
]

let wrapper
afterEach(() => wrapper?.unmount())

const mountChart = (over = {}) => {
  wrapper = mount(HourChart, {
    attachTo: document.body,
    props: { buckets, note: 'Μέσος όρος ανά ώρα και ημέρα', hovered: null, emptyLabel: 'Δεν υπάρχουν πωλήσεις', ...over },
  })
  return wrapper
}
const bars = (w) => w.findAll('[data-test="bar"]')
const fill = (bar) => bar.find('[data-test="fill"]')
const status = (w) => w.find('[role="status"]')
const ticks = (w) => w.findAll('[data-test="tick"]')
const labels = (w) => w.findAll('[data-test="value"]')

describe('HourChart', () => {
  describe('the bars', () => {
    it('renders one button per bucket, in the order handed over, each named by its hour and its per-day amount', () => {
      const w = mountChart()
      expect(bars(w)).toHaveLength(8)
      expect(bars(w).every((b) => b.element.tagName === 'BUTTON' && b.attributes('type') === 'button')).toBe(true)
      expect(bars(w).map((b) => b.attributes('aria-label'))).toEqual([
        '10:00 έως 11:00, €0,00',
        '11:00 έως 12:00, €90,00',
        '12:00 έως 13:00, €350,00',
        '13:00 έως 14:00, €900,00',
        '14:00 έως 15:00, €500,00',
        '15:00 έως 16:00, €0,50',
        '23:00 έως 00:00, €60,00',
        '00:00 έως 01:00, €0,00',
      ])
    })

    it('divides each bucket by the days it covers: the bar is a per-day average, not a total', () => {
      const w = mountChart()
      // Axis top is 1000 (the tallest average is 900), 180px plot: 900 -> 162, 500 -> 90, 350 -> 63, 90 -> 16, 60 -> 11.
      expect(bars(w).map((b) => fill(b).attributes('style'))).toEqual([
        'height: 0px;',
        'height: 16px;',
        'height: 63px;',
        'height: 162px;',
        'height: 90px;',
        'height: 2px;',
        'height: 11px;',
        'height: 0px;',
      ])
    })

    it('draws an hour with no sales as a zero-height fill inside a full-height button, not as a stub and not as a gap', () => {
      const w = mountChart()
      const zero = bars(w)[0]
      expect(fill(zero).attributes('style')).toContain('height: 0px')
      // The button is what is hovered, clicked and focused, so a closed hour must still have one. Its height is the
      // stylesheet's business (pinned in styles.test.js); what a component test can say is that it is rendered, and
      // that the *button* carries no inline height of its own that could collapse it.
      expect(zero.attributes('style')).toBeUndefined()
      expect(bars(w)[7].attributes('style')).toBeUndefined()
      // And the 2px floor is for a non-zero hour only: 15:00 (one euro) is 2px, 00:00 (none) is not.
      expect(fill(bars(w)[5]).attributes('style')).toContain('height: 2px')
      expect(fill(bars(w)[7]).attributes('style')).toContain('height: 0px')
    })

    it('lets a zero hour be hovered and clicked like any other', async () => {
      const w = mountChart()
      await bars(w)[0].trigger('mouseenter')
      await bars(w)[7].trigger('click')
      expect(w.emitted('update:hovered')).toEqual([[10], [0]])
    })

    it('formats an amount past a thousand with the Greek separator', () => {
      const w = mountChart({
        buckets: [
          { hour: 12, sales: 1235, tables: 3, guests: 5, days: 1 },
          { hour: 13, sales: 100, tables: 1, guests: 1, days: 1 },
        ],
      })
      expect(bars(w)[0].attributes('aria-label')).toBe('12:00 έως 13:00, €1.235,00')
      expect(labels(w).map((l) => l.text())).toEqual(['€1.235'])
    })

    it('treats a missing or zero days as one day rather than dividing by it', () => {
      const w = mountChart({
        buckets: [
          { hour: 12, sales: 300, tables: 3, guests: 5, days: 0 },
          { hour: 13, sales: 100, tables: 1, guests: 1 },
        ],
      })
      expect(bars(w).map((b) => b.attributes('aria-label'))).toEqual(['12:00 έως 13:00, €300,00', '13:00 έως 14:00, €100,00'])
    })
  })

  describe('the axis', () => {
    it('shows the top, the middle and zero, from the per-day maximum', () => {
      const w = mountChart()
      expect(w.findAll('[data-test="y"]').map((s) => s.text())).toEqual(['1K', '500', '0'])
    })

    it('chooses the step from the data: a quiet day tops out at 100, a busy one at 1,5K', () => {
      const quiet = mountChart({ buckets: [{ hour: 12, sales: 60, tables: 1, guests: 1, days: 1 }, { hour: 13, sales: 20, tables: 1, guests: 1, days: 1 }] })
      expect(quiet.findAll('[data-test="y"]').map((s) => s.text())).toEqual(['100', '50', '0'])
      quiet.unmount()
      const busy = mountChart({ buckets: [{ hour: 12, sales: 2900, tables: 9, guests: 20, days: 2 }, { hour: 13, sales: 100, tables: 1, guests: 1, days: 1 }] })
      expect(busy.findAll('[data-test="y"]').map((s) => s.text())).toEqual(['1,5K', '750', '0'])
    })

    it('starts thinning at the thirteenth bar, not the twelfth', () => {
      const make = (n) => Array.from({ length: n }, (_, i) => ({ hour: 8 + i, sales: 10 * (i + 1), tables: 1, guests: 1, days: 1 }))
      const twelve = mountChart({ buckets: make(12) })
      expect(twelve.find('[data-test="ticks"]').classes()).not.toContain('bo-hours__ticks--dense')
      twelve.unmount()
      const thirteen = mountChart({ buckets: make(13) })
      expect(thirteen.find('[data-test="ticks"]').classes()).toContain('bo-hours__ticks--dense')
    })

    it('labels the hour under each bar and thins them only when there are more than twelve', () => {
      const w = mountChart()
      expect(ticks(w).map((s) => s.text())).toEqual(['10:00', '11:00', '12:00', '13:00', '14:00', '15:00', '23:00', '00:00'])
      expect(w.find('[data-test="ticks"]').classes()).not.toContain('bo-hours__ticks--dense')
      w.unmount()
      const day = Array.from({ length: 21 }, (_, i) => ({ hour: (5 + i) % 24, sales: 10 * (i + 1), tables: 1, guests: 1, days: 1 }))
      const dense = mountChart({ buckets: day })
      expect(ticks(dense)).toHaveLength(21)
      expect(dense.find('[data-test="ticks"]').classes()).toContain('bo-hours__ticks--dense')
      // The stylesheet hides the minor ones (pinned in styles.test.js): the second, fourth... the odd positions.
      const minor = ticks(dense).map((s, i) => (s.classes().includes('bo-hours__tick--minor') ? i : null)).filter((i) => i !== null)
      expect(minor).toEqual([1, 3, 5, 7, 9, 11, 13, 15, 17, 19])
      expect(ticks(dense)[0].text()).toBe('05:00')
      expect(ticks(dense)[2].text()).toBe('07:00')
      // Every bar keeps its own aria-label whatever the tick shows.
      expect(bars(dense)[1].attributes('aria-label')).toContain('06:00 έως 07:00')
    })
  })

  describe('the labels on the bars', () => {
    it('labels the peak bar, and only the peak, when nothing is hovered', () => {
      const w = mountChart()
      const labelled = bars(w).filter((b) => b.find('[data-test="value"]').exists())
      expect(labelled).toHaveLength(1)
      expect(labelled[0].attributes('aria-label')).toContain('13:00')
      expect(labels(w).map((l) => l.text())).toEqual(['€900'])
    })

    it('labels the hovered bar as well as the peak, for two different reasons', () => {
      const w = mountChart({ hovered: 14 })
      const labelled = bars(w).filter((b) => b.find('[data-test="value"]').exists())
      expect(labelled.map((b) => b.attributes('aria-label'))).toEqual(['13:00 έως 14:00, €900,00', '14:00 έως 15:00, €500,00'])
      expect(labels(w).map((l) => l.text())).toEqual(['€900', '€500'])
    })

    it('shows a single label when the hovered bar is the peak', () => {
      const w = mountChart({ hovered: 13 })
      expect(labels(w).map((l) => l.text())).toEqual(['€900'])
    })

    it('marks the hovered bar and its hour, and no other', () => {
      const w = mountChart({ hovered: 14 })
      expect(bars(w).map((b) => b.classes().includes('bo-hours__bar--on'))).toEqual([false, false, false, false, true, false, false, false])
      expect(ticks(w).map((s) => s.classes().includes('bo-hours__tick--on'))).toEqual([false, false, false, false, true, false, false, false])
    })

    it('puts the peak on the first of two equal tallest bars and never on a zero hour', () => {
      const tie = mountChart({
        buckets: [
          { hour: 11, sales: 50, tables: 1, guests: 1, days: 1 },
          { hour: 12, sales: 300, tables: 3, guests: 5, days: 1 },
          { hour: 13, sales: 300, tables: 3, guests: 5, days: 1 },
        ],
      })
      expect(bars(tie).map((b) => b.find('[data-test="value"]').exists())).toEqual([false, true, false])
      tie.unmount()
      const flat = mountChart({ buckets: [{ hour: 11, sales: 0, tables: 0, guests: 0, days: 1 }, { hour: 12, sales: 0, tables: 0, guests: 0, days: 1 }] })
      expect(labels(flat)).toHaveLength(0)
      expect(bars(flat)).toHaveLength(2)
    })
  })

  describe('the status line', () => {
    it('says how to use the chart until a bar is picked', () => {
      const w = mountChart()
      expect(status(w).text()).toContain('Περάστε το ποντίκι πάνω από μια ώρα ή χρησιμοποιήστε τα βέλη')
      expect(status(w).text()).not.toContain('€')
    })

    it('says the hour, the per-day amount, and the tables and guests counted out one by one', () => {
      const w = mountChart({ hovered: 14 })
      expect(status(w).find('[data-test="status-title"]').text()).toBe('14:00 έως 15:00')
      expect(status(w).find('[data-test="status-text"]').text()).toBe('€500,00 · 5 τραπέζια · 9 πελάτες')
    })

    it('averages the tables and the guests too, and says the singular where the average is one', () => {
      const w = mountChart({ hovered: 23 })
      expect(status(w).find('[data-test="status-title"]').text()).toBe('23:00 έως 00:00')
      expect(status(w).find('[data-test="status-text"]').text()).toBe('€60,00 · 1 τραπέζι · 1 πελάτης')
    })

    it('rounds an average to the figure it prints and picks the noun for that figure', () => {
      const twelve = mountChart({ hovered: 12 })
      expect(twelve.find('[role="status"] [data-test="status-text"]').text()).toBe('€350,00 · 4 τραπέζια · 8 πελάτες')
      twelve.unmount()
      // Half a table a day is under one, so it keeps its decimal and is plural: "0,5 τραπέζια".
      const half = mountChart({ hovered: 15 })
      expect(half.find('[role="status"] [data-test="status-text"]').text()).toBe('€0,50 · 0,5 τραπέζια · 0,5 πελάτες')
    })

    it('says "the busiest hour" on the peak and only on the peak', () => {
      const peak = mountChart({ hovered: 13 })
      expect(status(peak).find('[data-test="status-text"]').text()).toBe('€900,00 · 7 τραπέζια · 15 πελάτες · η ώρα αιχμής')
      peak.unmount()
      const other = mountChart({ hovered: 14 })
      expect(status(other).text()).not.toContain('αιχμής')
    })

    it('answers a zero hour with zeroes, in the plural', () => {
      const w = mountChart({ hovered: 10 })
      expect(status(w).find('[data-test="status-text"]').text()).toBe('€0,00 · 0 τραπέζια · 0 πελάτες')
    })

    it('falls back to the hint for an hour that is not in the list', () => {
      const w = mountChart({ hovered: 3 })
      expect(status(w).text()).toContain('Περάστε το ποντίκι')
    })

    it('says which population the guests are, always', () => {
      const w = mountChart()
      expect(w.find('[data-test="guests-note"]').text()).toBe('Στους πελάτες μετρούν μόνο τα τραπέζια με φαγητό')
    })
  })

  // A week's buckets carry ~7 days and a month's ~30-31 (ReportService::daysPerHour), so an average can be a small
  // fraction: with `days` of 1 or 2 any non-zero average is at least 0,5, which is why the fixture above cannot reach this.
  describe('a non-zero average that would print as zero, over a month', () => {
    const month = [
      { hour: 19, sales: 3100, tables: 62, guests: 124, days: 31 },
      { hour: 20, sales: 9, tables: 1, guests: 1, days: 31 },
      { hour: 21, sales: 1550, tables: 15, guests: 30, days: 31 },
    ]
    const text = (w) => status(w).find('[data-test="status-text"]').text()

    it('prints "<€1" on the chart and the real figure to the cent in the status line and the aria-label', () => {
      const w = mountChart({ buckets: month, hovered: 20 })
      expect(labels(w).map((l) => l.text())).toEqual(['€100', '<€1'])
      expect(bars(w)[1].attributes('aria-label')).toBe('20:00 έως 21:00, €0,29')
      expect(text(w).startsWith('€0,29 · ')).toBe(true)
    })

    it('prints "<0,1" for a count under a twentieth, and it takes the plural', () => {
      const w = mountChart({ buckets: month, hovered: 20 })
      expect(text(w)).toBe('€0,29 · <0,1 τραπέζια · <0,1 πελάτες')
    })

    it('prints one decimal for a count under one, and a whole number from one up', () => {
      const w = mountChart({ buckets: month, hovered: 21 })
      // 15/31 = 0,48 -> "0,5"; 30/31 = 0,97 prints as "1", singular, and not as "1,0".
      expect(text(w)).toBe('€50,00 · 0,5 τραπέζια · 1 πελάτης')
      w.unmount()
      const peak = mountChart({ buckets: month, hovered: 19 })
      expect(text(peak)).toBe('€100,00 · 2 τραπέζια · 4 πελάτες · η ώρα αιχμής')
    })

    it('draws the lines at their thresholds: 0,05 is "0,1" and 0,04 is "<0,1"; half a euro is "€1" and less is "<€1"', () => {
      // A second, much busier hour takes the peak, so the hour under test is the hovered one and not the peak.
      const edge = (days, tables, sales) =>
        mountChart({ buckets: [{ hour: 12, sales, tables, guests: tables, days }, { hour: 13, sales: 5000, tables: 50, guests: 50, days: 1 }], hovered: 12 })
      const atFiftieth = edge(20, 1, 20)
      expect(text(atFiftieth)).toBe('€1,00 · 0,1 τραπέζια · 0,1 πελάτες')
      atFiftieth.unmount()
      const under = edge(25, 1, 12)
      expect(text(under)).toBe('€0,48 · <0,1 τραπέζια · <0,1 πελάτες')
      expect(labels(under).map((l) => l.text())).toEqual(['<€1', '€5.000'])
      under.unmount()
      const half = edge(20, 1, 10)
      expect(labels(half).map((l) => l.text())).toEqual(['€1', '€5.000'])
    })

    it('says "<€1" on the peak too, when the whole month was a few euros', () => {
      const w = mountChart({ buckets: [{ hour: 12, sales: 9, tables: 1, guests: 1, days: 31 }] })
      expect(labels(w).map((l) => l.text())).toEqual(['<€1'])
    })

    it('leaves a true zero as "€0" on the chart, "€0,00" in prose and "0" for the counts', () => {
      const w = mountChart({ buckets: [...month, { hour: 22, sales: 0, tables: 0, guests: 0, days: 31 }], hovered: 22 })
      expect(labels(w).map((l) => l.text())).toEqual(['€100', '€0'])
      expect(text(w)).toBe('€0,00 · 0 τραπέζια · 0 πελάτες')
    })
  })

  describe('the card', () => {
    it('carries its title and the note it is handed, as visible text', () => {
      const w = mountChart()
      expect(w.find('h2').text()).toBe('Πωλήσεις ανά ώρα')
      expect(w.find('[data-test="note"]').text()).toBe('Μέσος όρος ανά ώρα και ημέρα')
      expect(w.find('section').attributes('aria-label')).toBe('Πωλήσεις ανά ώρα')
    })

    it('hides the axis and the hour row from assistive technology: every bar already says its own hour', () => {
      const w = mountChart()
      expect(w.find('[data-test="ticks"]').attributes('aria-hidden')).toBe('true')
      expect(w.find('.bo-hours__y').attributes('aria-hidden')).toBe('true')
      // Nothing inside a bar is hidden, and the ticks are not reachable through any other ancestor that is not.
      expect(bars(w).every((b) => b.attributes('aria-hidden') === undefined)).toBe(true)
      expect(w.find('[role="group"]').attributes('aria-hidden')).toBeUndefined()
      // And it is not named like the card around it: two landmarks of one name cannot be told apart.
      expect(w.find('[role="group"]').attributes('aria-label')).toBe('Ράβδοι ανά ώρα')
      expect(w.find('[role="group"]').attributes('aria-label')).not.toBe(w.find('section').attributes('aria-label'))
    })

    it('renders the empty label and no chart when there are no buckets', () => {
      const w = mountChart({ buckets: [] })
      expect(w.text()).toContain('Δεν υπάρχουν πωλήσεις')
      expect(bars(w)).toHaveLength(0)
      expect(w.findAll('[data-test="y"]')).toHaveLength(0)
      expect(w.find('[role="status"]').exists()).toBe(false)
      expect(w.find('h2').text()).toBe('Πωλήσεις ανά ώρα')
    })
  })

  describe('hover, click and focus', () => {
    it('emits update:hovered with the bucket\'s hour on hover, not its position', async () => {
      const w = mountChart()
      await bars(w)[4].trigger('mouseenter')
      expect(w.emitted('update:hovered')).toEqual([[14]])
    })

    it('emits the same on click, which is how a touch screen picks a bar', async () => {
      const w = mountChart()
      await bars(w)[6].trigger('click')
      expect(w.emitted('update:hovered')).toEqual([[23]])
    })

    it('emits on focus, so the status line follows the keyboard as it follows the pointer', async () => {
      const w = mountChart()
      bars(w)[3].element.focus()
      expect(w.emitted('update:hovered')).toEqual([[13]])
    })
  })

  describe('the keyboard', () => {
    const press = (bar, key) => bar.trigger('keydown', { key })
    const active = (w) => bars(w).findIndex((b) => b.element === document.activeElement)

    it('moves focus to the next bar on ArrowRight and the previous on ArrowLeft', async () => {
      const w = mountChart()
      bars(w)[2].element.focus()
      await press(bars(w)[2], 'ArrowRight')
      expect(active(w)).toBe(3)
      await press(bars(w)[3], 'ArrowRight')
      expect(active(w)).toBe(4)
      await press(bars(w)[4], 'ArrowLeft')
      expect(active(w)).toBe(3)
    })

    it('reaches the zero hours too, because their buttons are as tall as the others', async () => {
      const w = mountChart()
      bars(w)[1].element.focus()
      await press(bars(w)[1], 'ArrowLeft')
      expect(active(w)).toBe(0)
      bars(w)[6].element.focus()
      await press(bars(w)[6], 'ArrowRight')
      expect(active(w)).toBe(7)
    })

    it('stops at the ends instead of wrapping or losing focus', async () => {
      const w = mountChart()
      bars(w)[0].element.focus()
      await press(bars(w)[0], 'ArrowLeft')
      expect(active(w)).toBe(0)
      bars(w)[7].element.focus()
      await press(bars(w)[7], 'ArrowRight')
      expect(active(w)).toBe(7)
    })

    it('jumps to the first and last bar on Home and End', async () => {
      const w = mountChart()
      bars(w)[3].element.focus()
      await press(bars(w)[3], 'End')
      expect(active(w)).toBe(7)
      await press(bars(w)[7], 'Home')
      expect(active(w)).toBe(0)
    })

    it('announces each bar it lands on through update:hovered', async () => {
      const w = mountChart()
      bars(w)[2].element.focus()
      await press(bars(w)[2], 'ArrowRight')
      await press(bars(w)[3], 'ArrowRight')
      expect(w.emitted('update:hovered')).toEqual([[12], [13], [14]])
    })

    it('leaves other keys alone', async () => {
      const w = mountChart()
      bars(w)[2].element.focus()
      await press(bars(w)[2], 'a')
      await press(bars(w)[2], 'ArrowUp')
      expect(active(w)).toBe(2)
    })

    it('prevents the page from scrolling on the keys it handles, and only those', async () => {
      const w = mountChart()
      bars(w)[2].element.focus()
      const handled = new KeyboardEvent('keydown', { key: 'ArrowRight', cancelable: true, bubbles: true })
      bars(w)[2].element.dispatchEvent(handled)
      expect(handled.defaultPrevented).toBe(true)
      const other = new KeyboardEvent('keydown', { key: 'Tab', cancelable: true, bubbles: true })
      bars(w)[3].element.dispatchEvent(other)
      expect(other.defaultPrevented).toBe(false)
    })

    it('lets a key with Alt, Ctrl or Meta through: Alt+Left is the browser\'s Back, not a bar', async () => {
      const w = mountChart()
      bars(w)[2].element.focus()
      for (const modifier of ['altKey', 'ctrlKey', 'metaKey']) {
        for (const key of ['ArrowLeft', 'ArrowRight', 'Home', 'End']) {
          const event = new KeyboardEvent('keydown', { key, [modifier]: true, cancelable: true, bubbles: true })
          bars(w)[2].element.dispatchEvent(event)
          expect(event.defaultPrevented, `${modifier} ${key}`).toBe(false)
          expect(active(w), `${modifier} ${key}`).toBe(2)
        }
      }
      // Shift alone is not one of them.
      const shifted = new KeyboardEvent('keydown', { key: 'ArrowRight', shiftKey: true, cancelable: true, bubbles: true })
      bars(w)[2].element.dispatchEvent(shifted)
      expect(shifted.defaultPrevented).toBe(true)
    })

    it('is one tab stop: the hovered bar, or the first when none is', () => {
      const none = mountChart()
      expect(bars(none).map((b) => b.attributes('tabindex'))).toEqual(['0', '-1', '-1', '-1', '-1', '-1', '-1', '-1'])
      none.unmount()
      const picked = mountChart({ hovered: 14 })
      expect(bars(picked).map((b) => b.attributes('tabindex'))).toEqual(['-1', '-1', '-1', '-1', '0', '-1', '-1', '-1'])
      picked.unmount()
      const stale = mountChart({ hovered: 3 })
      expect(bars(stale)[0].attributes('tabindex')).toBe('0')
    })
  })
})
