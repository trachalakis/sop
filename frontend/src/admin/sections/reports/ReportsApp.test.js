import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => {
  class MockApiError extends Error {
    constructor(status, code, message, fields = {}) { super(message); this.status = status; this.code = code; this.fields = fields }
  }
  return { ApiError: MockApiError, api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }
})

import { api, ApiError } from '../../lib/api.js'
import { useToast } from '../../lib/toast.js'
import ReportsApp from './ReportsApp.vue'
import PeriodBar from './PeriodBar.vue'
import KpiRow from './KpiRow.vue'
import HourChart from './HourChart.vue'
import CategoryBars from './CategoryBars.vue'
import WaiterTable from './WaiterTable.vue'
import CancellationList from './CancellationList.vue'
import OpenTables from './OpenTables.vue'
import WaiterDetail from './WaiterDetail.vue'

// ---- fixtures -------------------------------------------------------------------------------------------------------
// Nothing coincides with anything else it could be mistaken for. Each KPI's delta is a different percentage (+17, +14,
// +4, +11, +110), so a card wired to another card's comparison prints another string. The waiters are not in id order
// and the selected one (12) is neither first nor last. The overview and the per-waiter payloads carry different sales
// (4.111,70 against 1.320,50), so which view is drawn can be read off the figures.

const PERIOD = {
  period: 'today',
  start: '2026-10-20T05:00:00+03:00',
  end: '2026-10-21T02:00:00+03:00',
  comparisonStart: '2026-10-13T05:00:00+03:00',
  comparisonEnd: '2026-10-14T02:00:00+03:00',
  label: 'Τρί 20 Οκτ 2026 · μέχρι τώρα',
  comparisonLabel: 'έναντι της προηγούμενης Τρίτης',
  truncatedAt: null,
  reportable: true,
  formatChangedAt: '2024-01-01',
}
const period = (over = {}) => ({ ...PERIOD, ...over })
const WEEK = { period: 'week', start: '2026-10-19T05:00:00+03:00', end: '2026-10-26T02:00:00+03:00', label: 'Δευ 19 – Κυρ 25 Οκτ 2026', comparisonLabel: 'έναντι της προηγούμενης εβδομάδας' }
const YESTERDAY = { period: 'yesterday', label: 'Δευ 19 Οκτ 2026', comparisonLabel: 'έναντι της Δευτέρας της προηγούμενης εβδομάδας' }

const kpis = {
  sales: { value: 4111.7, comparison: 3500 },
  tableSales: { value: 3900.2, comparison: 3300 },
  tables: { value: 57, comparison: 50 },
  guestSales: { value: 3700, comparison: 2800 },
  guests: { value: 166, comparison: 140 },
  cancelledAmount: { value: 210.4, comparison: 100 },
}
const hours = [
  { hour: 12, sales: 100, tables: 2, guests: 6, days: 1 },
  { hour: 13, sales: 300, tables: 5, guests: 14, days: 1 },
  { hour: 14, sales: 0, tables: 0, guests: 0, days: 1 },
]
const categories = [
  { id: 3, name: 'Κρέατα', sales: 700, share: 0.53 },
  { id: 5, name: 'Ποτά', sales: 620.5, share: 0.47 },
]
const waiterRows = [
  { id: 7, name: 'Μαρία', tables: 24, guests: 70, sales: 1780, perTable: 74.17, perGuest: 25.43, cancelledCount: 2 },
  { id: 12, name: 'Νίκος', tables: 17, guests: 52, sales: 1320.5, perTable: 77.68, perGuest: 25.39, cancelledCount: 1 },
  { id: 31, name: 'Ελένη', tables: 15, guests: 43, sales: 1010, perTable: 67.33, perGuest: 23.49, cancelledCount: 0 },
]
const cancellations = {
  rows: [{ time: '2026-10-20T21:14:00+03:00', item: 'Μπριζόλα', table: '12', waiter: 'Νίκος', reason: 'Λάθος παραγγελία', amount: 18.5 }],
  reasons: [{ reason: 'Λάθος παραγγελία', count: 1 }],
  otherCount: 0,
  totalCount: 3001,
}
const openTables = {
  count: 2,
  total: 96.5,
  guests: 5,
  rows: [
    { id: 901, table: '7', waiter: 'Νίκος', guests: 2, minutes: 34, total: 40 },
    { id: 902, table: '9', waiter: 'Μαρία', guests: 3, minutes: 65, total: 56.5 },
  ],
}

const overviewBody = (over = {}) => ({ kpis, hours, categories, waiters: waiterRows, cancellations, openTables, ...over })
const overviewPayload = (over = {}, per = {}, filters = {}) => ({
  period: period(per),
  filters: { view: 'overview', menu: null, waiter: null, from: null, to: null, ...filters },
  overview: overviewBody(over),
})

const selected = {
  id: 12,
  name: 'Νίκος',
  kpis: {
    sales: { value: 1320.5, team: 4111.7, kind: 'share' },
    tables: { value: 17, team: 57, kind: 'share' },
    guests: { value: 52, team: 166, kind: 'share' },
    perTable: { value: 77.68, team: 72.1, kind: 'average' },
    perGuest: { value: 25.39, team: 24.8, kind: 'average' },
    cancelledAmount: { value: 18.5, team: 210.4, kind: 'share' },
  },
  hours,
  pace: {
    tableMinutes: { value: 62, team: 58, sampleSize: 14, teamSampleSize: 41 },
    itemsPerGuest: { value: 3.2, team: 3.0 },
    drinksShare: { value: 0.31, team: 0.29 },
  },
  categories,
  cancellations,
  openTables: { count: 1, total: 40, guests: 2, rows: [openTables.rows[0]] },
}
const wlist = [
  { id: 7, name: 'Μαρία', sales: 1780, tables: 24, guests: 70, share: 0.4329 },
  { id: 12, name: 'Νίκος', sales: 1320.5, tables: 17, guests: 52, share: 0.3212 },
  { id: 31, name: 'Ελένη', sales: 1010, tables: 15, guests: 43, share: 0.2456 },
]
const waitersPayload = (waiterId = 12, per = {}, sel = selected) => ({
  period: period(per),
  filters: { view: 'waiters', menu: null, waiter: waiterId, from: null, to: null },
  waiters: { list: wlist, team: { sales: 4111.7, tables: 57, guests: 166, cancelledAmount: 210.4 }, selected: sel },
})

// A period before the cutoff, as the API answers it: zeroes everywhere except the live panel.
const EMPTY_KPIS = Object.fromEntries(Object.keys(kpis).map((k) => [k, { value: 0, comparison: null }]))
const unreportablePayload = () => overviewPayload(
  { kpis: EMPTY_KPIS, hours: [], categories: [], waiters: [], cancellations: { rows: [], reasons: [], otherCount: 0, totalCount: 0 } },
  { period: 'custom', label: '5 – 9 Μαΐ 2023', comparisonLabel: '', reportable: false, formatChangedAt: '2024-01-01', truncatedAt: null },
  { from: '2023-05-05', to: '2023-05-09' },
)

// ---- harness --------------------------------------------------------------------------------------------------------

function deferred() {
  let resolve, reject
  const promise = new Promise((res, rej) => { resolve = res; reject = rej })
  return { promise, resolve, reject }
}

let wrapper
function mountApp(data = overviewPayload(), url = '/admin/reports', menus = [{ id: 3, name: 'À la carte' }, { id: 5, name: 'Take-away' }]) {
  // useUrlState reads window.location when it is constructed, so the URL is set first.
  window.history.replaceState(null, '', url)
  wrapper = mount(ReportsApp, { props: { data, menus } })
  return wrapper
}
const lastUrl = () => api.get.mock.calls[api.get.mock.calls.length - 1][0]
const queryOf = (url) => Object.fromEntries(new URLSearchParams(url.split('?')[1]))
const tab = (text) => wrapper.findAll('[role="tab"]').find((b) => b.text() === text)
const text = () => wrapper.text()

describe('ReportsApp', () => {
  beforeEach(() => {
    vi.clearAllMocks()
    api.get.mockReset() // clearAllMocks leaves a failed test's unused mockReturnValueOnce queue to the next test
    window.history.replaceState(null, '', '/admin/reports')
    useToast().message.value = ''
  })
  afterEach(() => {
    wrapper?.unmount()
    vi.restoreAllMocks()
  })

  // ---- the mount --------------------------------------------------------------------------------------------------

  it('draws the overview from the page payload without fetching, with one heading and the period text on screen', () => {
    mountApp()
    expect(api.get).not.toHaveBeenCalled()
    expect(wrapper.findAll('h1')).toHaveLength(1)
    expect(wrapper.find('h1').text()).toBe('Αναφορές')
    expect(wrapper.find('[data-test="period-text"]').text()).toBe('Τρί 20 Οκτ 2026 · μέχρι τώρα')
    for (const c of [PeriodBar, KpiRow, HourChart, CategoryBars, WaiterTable, CancellationList, OpenTables]) expect(wrapper.findAllComponents(c), c.__name).toHaveLength(1)
    expect(wrapper.findComponent(WaiterDetail).exists()).toBe(false)
  })

  it('mounts the per-waiter view instead, and none of the overview panels, when the payload is the waiters one', () => {
    mountApp(waitersPayload(12), '/admin/reports?view=waiters&waiter=12')
    expect(wrapper.findComponent(WaiterDetail).exists()).toBe(true)
    expect(wrapper.findComponent(WaiterTable).exists()).toBe(false)
    // The overview's own tiles and the detail's would both print the figure; the title is the detail's.
    expect(wrapper.find('[data-test="title"]').text()).toBe('Νίκος')
    expect(wrapper.find('[data-test="overview"]').exists()).toBe(false)
    expect(wrapper.find('[data-test="waiters"]').exists()).toBe(true)
  })

  it('gives every named region and group on the page a name of its own, in either view', () => {
    // Found on the rendered page: "Ακυρώσεις μετά την αποστολή" twice (a KPI card and the panel), and "Σερβιτόροι" and
    // "Πωλήσεις ανά ώρα" once as a panel and again as the table or the bars inside it.
    const names = () => wrapper.find('.bo-rep-page').findAll('section[aria-label], [role="region"][aria-label], [role="group"][aria-label], [role="table"][aria-label]').map((e) => e.attributes('aria-label'))
    mountApp()
    expect(names().length).toBeGreaterThan(5)
    expect(new Set(names()).size).toBe(names().length)
    wrapper.unmount()
    mountApp(waitersPayload(12), '/admin/reports?view=waiters&waiter=12')
    expect(names().length).toBeGreaterThan(5)
    expect(new Set(names()).size).toBe(names().length)
  })

  it('draws every bar inside the one element the print stylesheet turns background printing on for', () => {
    // components.css sets `print-color-adjust: exact` on `.bo-rep-page`. A fill outside it prints as white space again,
    // with Chrome's and Safari's default of "Background graphics" off. Every fill of both views is inside.
    const fills = '.bo-hours__fill, .bo-rep-cats__bar'
    mountApp()
    expect(wrapper.findAll(fills).length).toBeGreaterThan(0)
    expect(wrapper.find('.bo-rep-page').findAll(fills)).toHaveLength(wrapper.findAll(fills).length)
    wrapper.unmount()
    mountApp(waitersPayload(12), '/admin/reports?view=waiters&waiter=12')
    const all = `${fills}, .bo-rep-wd__fill`
    expect(wrapper.findAll('.bo-rep-wd__fill').length).toBeGreaterThan(0)
    expect(wrapper.find('.bo-rep-page').findAll(all)).toHaveLength(wrapper.findAll(all).length)
  })

  it('composes five cards, each delta naming the period it compares with and each figure its own population', () => {
    mountApp()
    const cards = wrapper.findAll('[data-test="kpi"]')
    expect(cards.map((c) => c.find('[data-test="label"]').text())).toEqual([
      'Πωλήσεις', 'Τραπέζια', 'Μέσος όρος ανά τραπέζι', 'Πωλήσεις ανά πελάτη', 'Ακυρώσεις μετά την αποστολή',
    ])
    expect(cards.map((c) => c.find('[data-test="value"]').text())).toEqual(['€4.111,70', '57', '€68,42', '€22,29', '€210,40'])
    expect(cards.map((c) => c.find('[data-test="delta"]').text())).toEqual(['+17%', '+14%', '+4%', '+11%', '+110%'])
    for (const c of cards) expect(c.find('[data-test="vs"]').text()).toContain('έναντι της προηγούμενης Τρίτης')
    const vs = cards.map((c) => c.find('[data-test="vs"]').text())
    expect(vs[1]).toContain('παραγγελίες με τραπέζι')
    expect(vs[2]).toContain('σε 57 τραπέζια με παραγγελία')
    expect(vs[3]).toContain('166 πελάτες σε τραπέζια με φαγητό · 2,9 ανά τραπέζι')
    expect(vs[4]).toContain('5,1% των πωλήσεων')
    // A rise in cancellations is bad news, and the tone says so.
    expect(cards[4].find('[data-test="delta"]').classes().join(' ')).toMatch(/red/)
    expect(cards[0].find('[data-test="delta"]').classes().join(' ')).toMatch(/success/)
  })

  it('puts the sales-per-guest hint under the grid and names the card it explains', () => {
    mountApp()
    const note = wrapper.find('[data-test="note"]').text()
    expect(note.startsWith('Πωλήσεις ανά πελάτη: Πωλήσεις των τραπεζιών με φαγητό')).toBe(true)
  })

  it('names no comparison where the answer has none, rather than a delta against nothing', () => {
    mountApp(overviewPayload({ kpis: Object.fromEntries(Object.entries(kpis).map(([k, v]) => [k, { value: v.value, comparison: null }])) }, { period: 'custom', comparisonLabel: '' }))
    const cards = wrapper.findAll('[data-test="kpi"]')
    expect(cards.map((c) => c.find('[data-test="delta"]').text())).toEqual(Array(5).fill('χωρίς σύγκριση'))
    // No comparison does not empty the line: every card names the population of its figure, the sales card too, so the row
    // is not four lines and a hole.
    expect(cards[0].find('[data-test="vs"]').text()).toBe('όλες οι παραγγελίες')
    expect(cards.map((c) => c.find('[data-test="vs"]').text())).not.toContain('')
  })

  it('does not tell the Cancelled card it has nothing to compare with when it has a comparison and a +325% badge beside it', () => {
    // An order whose every line was cancelled: sales of nothing, with cancellations. The comparison label is NOT empty
    // here, on purpose: with '' the two halves of the join coincide and the contradiction cannot show.
    const k = { ...kpis, sales: { value: 0, comparison: 100 }, cancelledAmount: { value: 42.5, comparison: 10 } }
    mountApp(overviewPayload({ kpis: k }))
    const card = wrapper.findAll('[data-test="kpi"]')[4]
    expect(card.find('[data-test="delta"]').text()).toBe('+325%')
    expect(card.find('[data-test="vs"]').text()).toBe('έναντι της προηγούμενης Τρίτης')
    expect(card.text()).not.toContain('χωρίς σύγκριση')
  })

  it('names the menu the figures cover beside the period text, as text, for the paper that hides the chips', () => {
    mountApp(overviewPayload({}, {}, { menu: 5 }), '/admin/reports?menu=5')
    expect(wrapper.find('[data-test="print-menu"]').text()).toBe('Μενού: Take-away')
    expect(wrapper.find('[data-test="print-menu"]').element.previousElementSibling).toBe(wrapper.find('[data-test="period-text"]').element)
    expect(wrapper.find('[data-test="print-menu"]').element.tagName).toBe('SPAN')
    wrapper.unmount()
    mountApp()
    expect(wrapper.find('[data-test="print-menu"]').text()).toBe('Μενού: Όλα τα μενού')
  })

  it('names the menu of the FIGURES, not of the chips, after a fetch for another menu failed', async () => {
    api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'boom'))
    mountApp(overviewPayload({}, {}, { menu: 3 }), '/admin/reports?menu=3')
    await wrapper.findAll('[data-test="menu-chips"] button')[2].trigger('click') // Take-away
    await flushPromises()
    expect(queryOf(lastUrl()).menu).toBe('5')
    expect(wrapper.find('[data-test="print-menu"]').text()).toBe('Μενού: À la carte')
  })

  it('says the hour chart is a total for a day and a per-day average for longer', () => {
    mountApp()
    expect(wrapper.find('.bo-hours [data-test="note"]').text()).toBe('Σύνολο ανά ώρα')
    wrapper.unmount()
    mountApp(overviewPayload({}, WEEK), '/admin/reports?period=week')
    expect(wrapper.find('.bo-hours [data-test="note"]').text()).toBe('Μέσος όρος ανά ώρα και ημέρα')
  })

  it('passes the cancellation total, not the capped list length, so the panel says 200-of-3.001', () => {
    mountApp()
    expect(wrapper.findComponent(CancellationList).props('totalCount')).toBe(3001)
    expect(wrapper.find('.bo-rep-cancels [data-test="summary"]').text()).toBe('3.001 είδη · €210,40')
  })

  it('names a range that begins before the cutoff, from the payload', () => {
    mountApp(overviewPayload({}, { period: 'custom', truncatedAt: '2024-01-01T00:00:00+02:00', label: '1 Δεκ 2023 – 31 Ιαν 2024' }))
    expect(wrapper.find('[data-test="period-text"]').text()).toBe('1 Δεκ 2023 – 31 Ιαν 2024 · μετρά από 01/01/2024')
    expect(wrapper.find('[data-test="truncated"]').text()).toContain('Τα στοιχεία πριν από 01/01/2024 δεν περιλαμβάνονται')
    expect(wrapper.find('[data-test="truncated"]').classes()).not.toContain('bo-rep-note--pending')
  })

  it('names the period, instead of drawing zeroes, when a reportable period has no order in it', () => {
    mountApp(overviewPayload({ kpis: EMPTY_KPIS, hours: [], categories: [], waiters: [], cancellations: { rows: [], reasons: [], otherCount: 0, totalCount: 0 } }))
    expect(wrapper.find('[data-test="no-orders"]').text()).toBe('Καμία παραγγελία · Τρί 20 Οκτ 2026 · μέχρι τώρα')
    expect(wrapper.find('[data-test="unreportable"]').exists()).toBe(false)
  })

  it('still draws the five KPI cards, at zero, beside the empty sentence: an empty period is a measurement, an unpriced one is not', () => {
    mountApp(overviewPayload({ kpis: EMPTY_KPIS, hours: [], categories: [], waiters: [], cancellations: { rows: [], reasons: [], otherCount: 0, totalCount: 0 } }))
    expect(wrapper.find('[data-test="no-orders"]').exists()).toBe(true)
    const cards = wrapper.findAll('[data-test="kpi"]')
    expect(cards).toHaveLength(5)
    expect(cards.map((c) => c.find('[data-test="value"]').text())).toEqual(['€0,00', '0', '€0,00', '€0,00', '€0,00'])
    for (const c of [HourChart, CategoryBars, WaiterTable, CancellationList]) expect(wrapper.findComponent(c).exists(), c.__name).toBe(true)
  })

  // ---- the obligation no component can meet for itself ----------------------------------------------------------------

  describe('a period before the cutoff', () => {
    it('says the era cannot be priced, with the year from the payload, and not that the data is gone', () => {
      mountApp(unreportablePayload(), '/admin/reports?period=custom&from=2023-05-05&to=2023-05-09')
      const sentence = wrapper.find('[data-test="unreportable"]').text()
      expect(sentence).toContain('(2024)')
      expect(sentence).toBe('Η περίοδος είναι πριν από την αλλαγή στη μορφή των παραγγελιών (2024) και δεν έχει αξιόπιστα στοιχεία. Δεν σημαίνει ότι δεν έγιναν παραγγελίες.')
      // The three panels that would have said "no cancellations", "no sales by category" and "no sales by hour" are not
      // there to say it, and neither are the cards that would print €0,00 as a measurement.
      expect(text()).not.toContain('Καμία ακύρωση')
      expect(text()).not.toContain('Δεν υπάρχουν πωλήσεις ανά κατηγορία')
      expect(text()).not.toContain('Δεν υπάρχουν πωλήσεις ανά ώρα')
      for (const c of [KpiRow, HourChart, CategoryBars, WaiterTable, CancellationList]) expect(wrapper.findComponent(c).exists(), c.__name).toBe(false)
      expect(wrapper.find('[data-test="no-orders"]').exists()).toBe(false)
    })

    it('names no year, rather than "( )", when the payload has no cutoff to name', () => {
      for (const missing of [undefined, null, '']) {
        const data = unreportablePayload()
        if (missing === undefined) delete data.period.formatChangedAt
        else data.period.formatChangedAt = missing
        mountApp(data, '/admin/reports?period=custom&from=2023-05-05&to=2023-05-09')
        const sentence = wrapper.find('[data-test="unreportable"]').text()
        expect(sentence, String(missing)).toBe('Η περίοδος είναι πριν από την αλλαγή στη μορφή των παραγγελιών και δεν έχει αξιόπιστα στοιχεία. Δεν σημαίνει ότι δεν έγιναν παραγγελίες.')
        expect(sentence).not.toContain('( )')
        wrapper.unmount()
      }
    })

    it('keeps the live open tables, which are not a figure of the period', () => {
      mountApp(unreportablePayload(), '/admin/reports?period=custom&from=2023-05-05&to=2023-05-09')
      expect(wrapper.findComponent(OpenTables).exists()).toBe(true)
      expect(wrapper.findAll('.bo-rep-open [data-test="row"]')).toHaveLength(2)
    })

    it('takes the year from the cutoff the payload names, so the copy cannot drift from the server', () => {
      const data = unreportablePayload()
      data.period.formatChangedAt = '2031-06-01'
      mountApp(data, '/admin/reports?period=custom&from=2023-05-05&to=2023-05-09')
      expect(wrapper.find('[data-test="unreportable"]').text()).toContain('(2031)')
    })

    it('says it in the per-waiter view too, and keeps that waiter\'s live tables', () => {
      const data = waitersPayload(12, { period: 'custom', reportable: false, label: '5 – 9 Μαΐ 2023' })
      data.waiters = { list: [], team: { sales: 0, tables: 0, guests: 0, cancelledAmount: 0 }, selected: { ...selected, hours: [], categories: [], cancellations: { rows: [], reasons: [], otherCount: 0, totalCount: 0 } } }
      mountApp(data, '/admin/reports?view=waiters&waiter=12&period=custom&from=2023-05-05&to=2023-05-09')
      expect(wrapper.find('[data-test="unreportable"]').text()).toContain('(2024)')
      expect(wrapper.findComponent(WaiterDetail).exists()).toBe(false)
      expect(text()).not.toContain('Δεν υπάρχουν πωλήσεις σερβιτόρων')
      expect(wrapper.find('.bo-rep-open [data-test="live"]').text()).toBe('Μόνο Νίκος')
    })

    it('and a reportable period with empty panels says what those panels say, never the unreportable sentence', () => {
      mountApp(overviewPayload({ kpis: { ...kpis }, hours: [], categories: [], waiters: [], cancellations: { rows: [], reasons: [], otherCount: 0, totalCount: 0 } }))
      expect(wrapper.find('[data-test="unreportable"]').exists()).toBe(false)
      expect(wrapper.find('.bo-rep-cancels [data-test="empty"]').text()).toBe('Καμία ακύρωση σε αυτή την περίοδο')
      expect(wrapper.find('.bo-rep-cats [data-test="empty"]').text()).toBe('Δεν υπάρχουν πωλήσεις ανά κατηγορία')
    })

    it('gates on the answer, not on the tab: after a fetch for such a period lands, the sentence replaces the figures', async () => {
      mountApp()
      expect(wrapper.find('[data-test="unreportable"]').exists()).toBe(false)
      api.get.mockResolvedValueOnce(unreportablePayload())
      await wrapper.find('[data-test="custom"]').trigger('click')
      wrapper.findComponent(PeriodBar).vm.$emit('update:range', { from: '2023-05-05', to: '2023-05-09' })
      await flushPromises()
      expect(wrapper.find('[data-test="unreportable"]').exists()).toBe(true)
      expect(wrapper.findComponent(KpiRow).exists()).toBe(false)
    })
  })

  // ---- the controls drive one fetch each ---------------------------------------------------------------------------

  describe('the period bar', () => {
    it('asks once for a new period, and shows the answer under that period\'s own heading', async () => {
      api.get.mockResolvedValueOnce(overviewPayload({ kpis: { ...kpis, sales: { value: 999, comparison: 500 } } }, YESTERDAY))
      mountApp()
      await tab('Χθες').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(queryOf(lastUrl())).toEqual({ view: 'overview', period: 'yesterday' })
      expect(lastUrl().startsWith('/admin/api/reports?')).toBe(true)
      expect(wrapper.find('[data-test="period-text"]').text()).toBe('Δευ 19 Οκτ 2026')
      expect(wrapper.find('[data-test="value"]').text()).toBe('€999,00')
    })

    it('asks once, with both dates, when a range is applied', async () => {
      api.get.mockResolvedValueOnce(overviewPayload({}, { period: 'custom', label: '16 – 17 Φεβ 2026', comparisonLabel: '' }, { from: '2026-02-16', to: '2026-02-17' }))
      mountApp()
      await wrapper.find('[data-test="custom"]').trigger('click')
      // Choosing the tab alone is not a question.
      expect(api.get).not.toHaveBeenCalled()
      await wrapper.find('[data-test="from"]').setValue('2026-02-16')
      await wrapper.find('[data-test="to"]').setValue('2026-02-17')
      expect(api.get).not.toHaveBeenCalled()
      await wrapper.find('[data-test="apply"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(queryOf(lastUrl())).toEqual({ view: 'overview', period: 'custom', from: '2026-02-16', to: '2026-02-17' })
    })

    it('asks once for a menu, and presses its chip from the number it was given', async () => {
      api.get.mockResolvedValueOnce(overviewPayload({}, {}, { menu: 5 }))
      mountApp()
      const chip = () => wrapper.findAll('[data-test="menu-chips"] button').find((b) => b.text() === 'Take-away')
      expect(chip().attributes('aria-pressed')).toBe('false')
      await chip().trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(queryOf(lastUrl())).toEqual({ view: 'overview', period: 'today', menu: '5' })
      expect(chip().attributes('aria-pressed')).toBe('true')
    })

    it('asks once for the other view', async () => {
      api.get.mockResolvedValueOnce(waitersPayload(null))
      mountApp()
      await tab('Ανά σερβιτόρο').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(queryOf(lastUrl())).toEqual({ view: 'waiters', period: 'today' })
      expect(wrapper.findComponent(WaiterDetail).exists()).toBe(true)
      expect(wrapper.findComponent(WaiterTable).exists()).toBe(false)
    })
  })

  describe('picking a waiter', () => {
    it('switches to the per-waiter view AND selects that waiter in ONE fetch', async () => {
      api.get.mockResolvedValueOnce(waitersPayload(12))
      mountApp()
      const rows = wrapper.findAll('.bo-rep-waiters [data-test="row"]')
      // Not the first row, so a click that took the top waiter would ask for 7.
      await rows[1].find('[data-test="open"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(queryOf(lastUrl())).toEqual({ view: 'waiters', period: 'today', waiter: '12' })
      expect(wrapper.find('[data-test="title"]').text()).toBe('Νίκος')
      expect(wrapper.findComponent(WaiterTable).exists()).toBe(false)
      expect(window.location.search).toContain('waiter=12')
    })

    it('opens the per-waiter view on the top waiter from the table\'s own button, in one fetch with no waiter', async () => {
      api.get.mockResolvedValueOnce(waitersPayload(null, {}, { ...selected, id: 7, name: 'Μαρία' }))
      mountApp(overviewPayload(), '/admin/reports?waiter=31')
      await wrapper.find('.bo-rep-waiters [data-test="all"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(queryOf(lastUrl())).toEqual({ view: 'waiters', period: 'today' })
      expect(wrapper.find('[data-test="title"]').text()).toBe('Μαρία')
    })

    it('picks another waiter from the picker, in one fetch, and the list stays', async () => {
      api.get.mockResolvedValueOnce(waitersPayload(31, {}, { ...selected, id: 31, name: 'Ελένη' }))
      mountApp(waitersPayload(12), '/admin/reports?view=waiters&waiter=12')
      const who = wrapper.findAll('[data-test="who"]')
      expect(who).toHaveLength(3)
      await who[2].trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(queryOf(lastUrl())).toEqual({ view: 'waiters', period: 'today', waiter: '31' })
      expect(wrapper.find('[data-test="title"]').text()).toBe('Ελένη')
      expect(wrapper.findAll('[data-test="who"]')).toHaveLength(3)
    })
  })

  // ---- the lifecycle ------------------------------------------------------------------------------------------------

  describe('the lifecycle', () => {
    const salesOn = () => wrapper.find('[data-test="value"]').text()
    const answer = (marker, per) => overviewPayload({ kpis: { ...kpis, sales: { value: marker, comparison: null } } }, per)

    it('does not let a slow answer for the period the owner left land over the newer one', async () => {
      const yesterday = deferred()
      const week = deferred()
      api.get.mockReturnValueOnce(yesterday.promise).mockReturnValueOnce(week.promise)
      mountApp()
      await tab('Χθες').trigger('click')
      await tab('Αυτή την εβδομάδα').trigger('click')
      expect(api.get).toHaveBeenCalledTimes(2)

      // The newer answer lands first, then the older one limps in.
      week.resolve(answer(777, WEEK))
      await flushPromises()
      expect(salesOn()).toBe('€777,00')
      yesterday.resolve(answer(111, YESTERDAY))
      await flushPromises()
      expect(salesOn()).toBe('€777,00')
      expect(wrapper.find('[data-test="period-text"]').text()).toBe('Δευ 19 – Κυρ 25 Οκτ 2026')
      expect(tab('Αυτή την εβδομάδα').attributes('aria-selected')).toBe('true')
    })

    it('and the other way round: the older answer landing first is replaced, not kept', async () => {
      const yesterday = deferred()
      const week = deferred()
      api.get.mockReturnValueOnce(yesterday.promise).mockReturnValueOnce(week.promise)
      mountApp()
      await tab('Χθες').trigger('click')
      await tab('Αυτή την εβδομάδα').trigger('click')
      yesterday.resolve(answer(111, YESTERDAY))
      await flushPromises()
      // Superseded, so it never lands: the old figures stay, dimmed, until the newer one arrives.
      expect(salesOn()).toBe('€4.111,70')
      expect(wrapper.find('[data-test="overview"]').classes()).toContain('is-loading')
      week.resolve(answer(777, WEEK))
      await flushPromises()
      expect(salesOn()).toBe('€777,00')
      expect(wrapper.find('[data-test="overview"]').classes()).not.toContain('is-loading')
    })

    it('does not let an answer for a waiter the owner has since left land over the newer pick', async () => {
      const first = deferred()
      const second = deferred()
      api.get.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise)
      mountApp(waitersPayload(12), '/admin/reports?view=waiters&waiter=12')
      const who = () => wrapper.findAll('[data-test="who"]')
      await who()[0].trigger('click')
      await who()[2].trigger('click')
      second.resolve(waitersPayload(31, {}, { ...selected, id: 31, name: 'Ελένη' }))
      await flushPromises()
      first.resolve(waitersPayload(7, {}, { ...selected, id: 7, name: 'Μαρία' }))
      await flushPromises()
      expect(wrapper.find('[data-test="title"]').text()).toBe('Ελένη')
    })

    it('dims the old figures while an answer is pending and does not blank them', async () => {
      const pending = deferred()
      api.get.mockReturnValueOnce(pending.promise)
      mountApp()
      await tab('Χθες').trigger('click')
      expect(wrapper.find('[data-test="overview"]').classes()).toContain('is-loading')
      expect(wrapper.find('[data-test="loading"]').text()).toBe('Φόρτωση αναφοράς…')
      // The one notice print hides by class: the truncation note shares `bo-rep-note` and must print.
      expect(wrapper.find('[data-test="loading"]').classes()).toContain('bo-rep-note--pending')
      expect(salesOn()).toBe('€4.111,70')
      // The tabs move at once; the heading text is still the figures' own.
      expect(tab('Χθες').attributes('aria-selected')).toBe('true')
      expect(wrapper.find('[data-test="period-text"]').text()).toBe('Τρί 20 Οκτ 2026 · μέχρι τώρα')
      pending.resolve(answer(5, YESTERDAY))
      await flushPromises()
      expect(wrapper.find('[data-test="loading"]').exists()).toBe(false)
    })

    it('keeps the previous figures on screen after a failed fetch, with a toast, and says they are not the ones asked for', async () => {
      api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'Κάτι πήγε στραβά'))
      mountApp()
      await tab('Χθες').trigger('click')
      await flushPromises()
      expect(salesOn()).toBe('€4.111,70')
      expect(useToast().message.value).toBe('Κάτι πήγε στραβά')
      expect(wrapper.find('.bo-toast').text()).toBe('Κάτι πήγε στραβά')
      // The tab says yesterday and the figures are today's: the heading text is the figures'.
      expect(tab('Χθες').attributes('aria-selected')).toBe('true')
      expect(wrapper.find('[data-test="period-text"]').text()).toBe('Τρί 20 Οκτ 2026 · μέχρι τώρα')
      expect(wrapper.find('[data-test="stale"]').text()).toContain('Δεν ήταν δυνατή η φόρτωση της αναφοράς')
    })

    it('retries the same question from a visible button, and the banner goes when it succeeds', async () => {
      api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'boom')).mockResolvedValueOnce(answer(222, YESTERDAY))
      mountApp()
      await tab('Χθες').trigger('click')
      await flushPromises()
      await wrapper.find('[data-test="retry"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(2)
      expect(api.get.mock.calls[1][0]).toBe(api.get.mock.calls[0][0])
      expect(salesOn()).toBe('€222,00')
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(false)
    })

    it('shows no failure for a URL the server corrected: the page loaded, and nothing was asked', async () => {
      // /admin/reports?period=custom&from=junk&to=...: the server drops the range and answers today's figures.
      mountApp(overviewPayload(), '/admin/reports?period=custom&from=junk&to=2026-02-17')
      await flushPromises()
      expect(api.get).not.toHaveBeenCalled()
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(false)
      expect(wrapper.find('[data-test="retry"]').exists()).toBe(false)
      expect(tab('Σήμερα').attributes('aria-selected')).toBe('true')
      expect(window.location.search).toBe('')
      expect(salesOn()).toBe('€4.111,70')
    })

    it('shows no failure when the custom-dates button is pressed: half a range is not a question, and nothing failed', async () => {
      // The most ordinary path on the screen. The tab moves, no date is chosen, nothing is asked, and the figures are
      // today's: a "could not load" alert here is announced to a screen reader and its retry button fetches nothing.
      mountApp()
      await wrapper.find('[data-test="custom"]').trigger('click')
      await flushPromises()
      expect(window.location.search).toBe('?period=custom')
      expect(api.get).not.toHaveBeenCalled()
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(false)
      expect(wrapper.find('[data-test="retry"]').exists()).toBe(false)
      expect(wrapper.find('[role="alert"]').exists()).toBe(false)
      // One date is still not a question.
      await wrapper.find('[data-test="from"]').setValue('2026-02-16')
      await wrapper.find('[data-test="apply"]').trigger('click')
      expect(api.get).not.toHaveBeenCalled()
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(false)
    })

    it('shows no failure on a bookmarked ?period=custom that is missing a date, with or without a date given', async () => {
      for (const url of ['/admin/reports?period=custom', '/admin/reports?period=custom&from=2026-02-16']) {
        mountApp(overviewPayload(), url)
        await flushPromises()
        expect(api.get).not.toHaveBeenCalled()
        expect(wrapper.find('[data-test="stale"]').exists()).toBe(false)
        expect(wrapper.find('[role="alert"]').exists()).toBe(false)
        wrapper.unmount()
      }
    })

    it('does say so when a COMPLETE custom range fails: the exemption is for half a range only', async () => {
      api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'boom'))
      mountApp()
      await wrapper.find('[data-test="custom"]').trigger('click')
      await wrapper.find('[data-test="from"]').setValue('2026-02-16')
      await wrapper.find('[data-test="to"]').setValue('2026-02-17')
      await wrapper.find('[data-test="apply"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(1)
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(true)
    })

    it('says so when a fetch for another menu fails: the chips moved and the figures are the previous menu\'s', async () => {
      // The menu is part of the question. Without its clause in `stale`, another menu's figures stay on screen under the
      // new chip with no banner and no retry.
      api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'boom')).mockResolvedValueOnce(overviewPayload({}, {}, { menu: 5 }))
      mountApp()
      const chip = () => wrapper.findAll('[data-test="menu-chips"] button').find((b) => b.text() === 'Take-away')
      await chip().trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(true)
      await wrapper.find('[data-test="retry"]').trigger('click')
      await flushPromises()
      expect(api.get).toHaveBeenCalledTimes(2)
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(false)
    })

    it('shows no failure for a waiter the server dropped', async () => {
      mountApp(waitersPayload(null, {}, null), '/admin/reports?view=waiters&waiter=999')
      await flushPromises()
      expect(api.get).not.toHaveBeenCalled()
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(false)
      expect(window.location.search).toBe('?view=waiters')
    })

    it('shows no banner for figures that are the ones asked for', () => {
      mountApp()
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(false)
    })

    it('keeps drawing the view the figures belong to while a switch to the other one is pending, and after it fails', async () => {
      const pending = deferred()
      api.get.mockReturnValueOnce(pending.promise).mockRejectedValueOnce(new ApiError(500, 'error', 'boom'))
      mountApp()
      await tab('Ανά σερβιτόρο').trigger('click')
      // The tab moved at once; the figures are still the overview's, so the overview is what is drawn.
      expect(tab('Ανά σερβιτόρο').attributes('aria-selected')).toBe('true')
      expect(wrapper.findComponent(WaiterTable).exists()).toBe(true)
      expect(wrapper.findComponent(WaiterDetail).exists()).toBe(false)
      pending.resolve(waitersPayload(null))
      await flushPromises()
      expect(wrapper.findComponent(WaiterTable).exists()).toBe(false)
      expect(wrapper.findComponent(WaiterDetail).exists()).toBe(true)

      // And the way back, when it fails: the per-waiter figures stay, with the notice, under the overview's tab.
      await tab('Επισκόπηση').trigger('click')
      await flushPromises()
      expect(wrapper.findComponent(WaiterDetail).exists()).toBe(true)
      expect(wrapper.findComponent(WaiterTable).exists()).toBe(false)
      expect(wrapper.find('[data-test="stale"]').exists()).toBe(true)
    })

    it('shows the nothing-to-show state for a page rendered without a payload, and recovers when asked', async () => {
      api.get.mockResolvedValueOnce(overviewPayload())
      mountApp(null)
      expect(wrapper.find('[data-test="nothing"]').exists()).toBe(true)
      await tab('Χθες').trigger('click')
      await flushPromises()
      expect(wrapper.find('[data-test="nothing"]').exists()).toBe(false)
      expect(wrapper.findComponent(KpiRow).exists()).toBe(true)
    })
  })

  // ---- the hour chart's one interaction -----------------------------------------------------------------------------

  describe('the hovered hour', () => {
    const bar = (hour) => wrapper.findAll('.bo-hours [data-test="bar"]').find((b) => b.attributes('aria-label').startsWith(`${hour}:00`))
    const on = () => wrapper.findAll('.bo-hours__bar--on')

    it('follows the pointer, and is an hour, not a position', async () => {
      mountApp()
      expect(on()).toHaveLength(0)
      await bar(13).trigger('mouseenter')
      expect(on()).toHaveLength(1)
      expect(on()[0].attributes('aria-label')).toContain('13:00')
    })

    it('is cleared when the question changes, before the answer arrives', async () => {
      api.get.mockReturnValueOnce(deferred().promise)
      mountApp()
      await bar(13).trigger('mouseenter')
      await tab('Χθες').trigger('click')
      expect(on()).toHaveLength(0)
    })

    it('is cleared when an answer lands, even one for the same question (a retry asks what was asked before)', async () => {
      api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'boom')).mockResolvedValueOnce(overviewPayload({}, YESTERDAY))
      mountApp()
      await tab('Χθες').trigger('click')
      await flushPromises()
      // The fetch failed: the old figures are still there, and the owner hovers one of them.
      await bar(13).trigger('mouseenter')
      expect(on()).toHaveLength(1)
      await wrapper.find('[data-test="retry"]').trigger('click')
      await flushPromises()
      expect(on()).toHaveLength(0)
    })

    it('is cleared in the per-waiter view when the waiter changes', async () => {
      api.get.mockResolvedValueOnce(waitersPayload(31, {}, { ...selected, id: 31, name: 'Ελένη' }))
      mountApp(waitersPayload(12), '/admin/reports?view=waiters&waiter=12')
      await bar(13).trigger('mouseenter')
      expect(on()).toHaveLength(1)
      await wrapper.findAll('[data-test="who"]')[2].trigger('click')
      await flushPromises()
      expect(on()).toHaveLength(0)
    })
  })

  // ---- the header's two buttons -------------------------------------------------------------------------------------

  describe('export and print', () => {
    it('opens the CSV for the question the state asks, built from the composable\'s query', async () => {
      const open = vi.spyOn(window, 'open').mockReturnValue(null)
      mountApp(overviewPayload({}, WEEK, { menu: 3 }), '/admin/reports?period=week&menu=3')
      await wrapper.find('[data-test="export"]').trigger('click')
      expect(open).toHaveBeenCalledTimes(1)
      expect(open.mock.calls[0][0]).toBe('/admin/api/reports/export?view=overview&period=week&menu=3')
    })

    it('does not send the leftover waiter on the overview view', async () => {
      const open = vi.spyOn(window, 'open').mockReturnValue(null)
      mountApp(overviewPayload(), '/admin/reports?waiter=12')
      await wrapper.find('[data-test="export"]').trigger('click')
      expect(open.mock.calls[0][0]).toBe('/admin/api/reports/export?view=overview&period=today')
      expect(open.mock.calls[0][0]).not.toContain('waiter')
    })

    it('sends the waiter on the per-waiter view, and the custom range on a custom period', async () => {
      const open = vi.spyOn(window, 'open').mockReturnValue(null)
      const answered = waitersPayload(12, { period: 'custom' })
      answered.filters = { ...answered.filters, from: '2026-02-16', to: '2026-02-17' } // what the server echoes for this URL
      mountApp(answered, '/admin/reports?view=waiters&waiter=12&period=custom&from=2026-02-16&to=2026-02-17')
      await wrapper.find('[data-test="export"]').trigger('click')
      expect(open.mock.calls[0][0]).toBe('/admin/api/reports/export?view=waiters&period=custom&from=2026-02-16&to=2026-02-17&waiter=12')
    })

    it('exports what the state asks, not what the stale figures answer', async () => {
      const open = vi.spyOn(window, 'open').mockReturnValue(null)
      api.get.mockRejectedValueOnce(new ApiError(500, 'error', 'boom'))
      mountApp()
      await tab('Χθες').trigger('click')
      await flushPromises()
      await wrapper.find('[data-test="export"]').trigger('click')
      expect(open.mock.calls[0][0]).toBe('/admin/api/reports/export?view=overview&period=yesterday')
    })

    it('prints through the browser, against the page\'s own print rules', async () => {
      const print = vi.spyOn(window, 'print').mockImplementation(() => {})
      mountApp()
      await wrapper.find('[data-test="print"]').trigger('click')
      expect(print).toHaveBeenCalledTimes(1)
    })
  })
})
