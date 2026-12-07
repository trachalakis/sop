import { describe, it, expect, vi, beforeEach, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'

vi.mock('../../lib/api.js', () => ({ api: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }))
vi.mock('../../lib/billPrinter.js', () => ({ graphql: vi.fn(), PRINTERS_QUERY: '{ printers { id, name, isUtilityPrinter, isActive } }' }))
vi.mock('./forecastTicket.js', () => ({ printForecast: vi.fn() }))

import { api } from '../../lib/api.js'
import { graphql } from '../../lib/billPrinter.js'
import PrinterPicker from '../../components/PrinterPicker.vue'
import { printForecast } from './forecastTicket.js'
import PredictApp from './PredictApp.vue'
import { payload, pastPayload, forecastDay } from './fixtures.js'

const empty = {
  forecast: null, actual: null, reservations: null, basedOn: [], trend: null, settings: null, sections: [],
}
let w
const mountIt = (props) => { w = mount(PredictApp, { props, attachTo: document.body }); return w }

describe('PredictApp', () => {
  beforeEach(() => {
    api.get.mockReset(); api.put.mockReset(); api.delete.mockReset(); graphql.mockReset(); printForecast.mockReset()
    window.history.replaceState(null, '', '/admin/predict')
  })
  afterEach(() => w?.unmount())

  it('renders the week strip, the day detail and the accuracy panel', () => {
    mountIt(payload())
    expect(w.findAll('[data-test="day"]')).toHaveLength(7)
    expect(w.find('[data-test="day"].is-selected').text()).toContain('Τρί 8/12')
    expect(w.find('[data-test="day-booked"]').text()).toContain('12')
    expect(w.find('[data-test="day-none"]').exists()).toBe(true)
    expect(w.find('[data-test="kpi-covers"]').text()).toContain('120')
    expect(w.find('[data-test="kpi-covers"]').text()).toContain('90–151')
    expect(w.findAll('[data-test="based-on"]')).toHaveLength(2)
    expect(w.find('[data-test="based-on"]').text()).toContain('67%')
    expect(w.find('[data-test="trend"]').text()).toContain('+8%')
    expect(w.find('[data-test="bookings"]').text()).toContain('+3')
    expect(w.find('[data-test="settings"]').text()).not.toMatch(/tun|ρυθμίστηκε/i)
    expect(w.findAll('[data-test="item"]')).toHaveLength(2)
    expect(w.findAll('[data-test="item"]')[1].text()).toContain('2,3 kg')
    expect(w.find('[data-test="accuracy-miss"]').text()).toContain('14,3%')
    expect(w.find('[data-test="accuracy-baseline"]').text()).toContain('24,8%')
    expect(w.findAll('[data-test="accuracy-day"]')).toHaveLength(1)
    // today: not past, so no exclusion control and no actuals
    expect(w.find('[data-test="exclusion"]').exists()).toBe(false)
    expect(w.find('[data-test="kpi-actual"]').exists()).toBe(false)
  })

  it('a past day shows its actuals beside the forecast, with the miss', () => {
    mountIt(pastPayload())
    expect(w.find('[data-test="kpi-covers"] [data-test="kpi-actual"]').text()).toContain('110')
    expect(w.find('[data-test="kpi-covers"] [data-test="kpi-actual"]').text()).toContain('9,5%')
    expect(w.find('[data-test="item-actual"]').text()).toBe('19')
    expect(w.find('[data-test="day-actual"]').text()).toContain('110')
    expect(w.find('[data-test="exclusion"]').exists()).toBe(true)
  })

  it('no forecast: the empty state, but the actual stays', () => {
    mountIt(pastPayload({ day: { ...empty, actual: { covers: 40, sales: 900, takeAway: 0, perCover: 22.5 } } }))
    expect(w.find('[data-test="empty"]').exists()).toBe(true)
    expect(w.find('[data-test="kpi-covers"] [data-test="kpi-actual"]').text()).toContain('40')
    expect(w.find('[data-test="how"]').exists()).toBe(false)
    expect(w.find('[data-test="print"]').attributes('disabled')).toBeDefined()
  })

  it('no forecast and no actual: only the empty state', () => {
    mountIt(payload({ day: empty }))
    expect(w.find('[data-test="empty"]').exists()).toBe(true)
    expect(w.find('[data-test="kpi-covers"]').exists()).toBe(false)
  })

  it('warns when the history is more than 14 days old', () => {
    mountIt(payload({ staleDays: 120 }))
    expect(w.find('[data-test="stale"]').text()).toContain('120 ημέρες')
    w.unmount()
    mountIt(payload({ staleDays: 14 }))
    expect(w.find('[data-test="stale"]').exists()).toBe(false)
  })

  it('a day card, the week arrows and Today navigate and keep ?date=', async () => {
    mountIt(payload())
    api.get.mockResolvedValue(pastPayload())
    await w.findAll('[data-test="day"]')[0].trigger('click')
    await flushPromises()
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/predict?date=2026-12-07')
    expect(window.location.search).toBe('?date=2026-12-07')
    expect(w.find('[data-test="date-label"]').text()).toBe('Δευτέρα 7 Δεκεμβρίου 2026')
    api.get.mockResolvedValue(payload({ date: '2026-11-30' }))
    await w.find('[data-test="prev-week"]').trigger('click')
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/predict?date=2026-12-01')
    await flushPromises()
    api.get.mockResolvedValue(payload())
    await w.find('[data-test="to-today"]').trigger('click')
    await flushPromises()
    expect(window.location.search).toBe('')
    const picker = w.find('[data-test="picker"]')
    picker.element.value = '2026-12-24'
    api.get.mockResolvedValue(payload({ date: '2026-12-24' }))
    await picker.trigger('change')
    expect(api.get).toHaveBeenLastCalledWith('/admin/api/predict?date=2026-12-24')
  })

  it('excludes a past day with a note, then re-includes it', async () => {
    mountIt(pastPayload())
    await w.find('[data-test="note"]').setValue('Γάμος')
    api.put.mockResolvedValue(pastPayload({
      week: payload().week.map((c) => (c.day === '2026-12-07' ? { ...c, excluded: true } : c)),
      excluded: [{ day: '2026-12-07', label: 'Δευ 7 Δεκ 2026', note: 'Γάμος' }],
    }))
    await w.find('[data-test="exclude"]').trigger('click')
    await flushPromises()
    expect(api.put).toHaveBeenCalledWith('/admin/api/predict/excluded/2026-12-07?date=2026-12-07', { note: 'Γάμος' })
    expect(w.find('[data-test="excluded-mark"]').exists()).toBe(true)
    expect(w.find('[data-test="excluded-note"]').text()).toBe('Γάμος')
    expect(w.find('[data-test="day-excluded"]').exists()).toBe(true)
    expect(w.find('[data-test="excluded-list"]').text()).toContain('Γάμος')

    api.delete.mockResolvedValue(pastPayload())
    await w.find('[data-test="include"]').trigger('click')
    await flushPromises()
    expect(api.delete).toHaveBeenCalledWith('/admin/api/predict/excluded/2026-12-07?date=2026-12-07')
    expect(w.find('[data-test="excluded-mark"]').exists()).toBe(false)
    expect(w.find('[data-test="exclude"]').exists()).toBe(true)
  })

  it("shows the server's 422 inline, without throwing", async () => {
    mountIt(pastPayload())
    api.put.mockRejectedValue(Object.assign(new Error('Μόνο μια περασμένη ημέρα μπορεί να εξαιρεθεί'), { status: 422, fields: { day: 'not_past' } }))
    await w.find('[data-test="exclude"]').trigger('click')
    await flushPromises()
    expect(w.find('[data-test="exclusion-error"]').text()).toBe('Μόνο μια περασμένη ημέρα μπορεί να εξαιρεθεί')
    expect(w.find('[data-test="exclude"]').exists()).toBe(true)
  })

  it('prints: offers active utility printers only, then queues and says so', async () => {
    graphql.mockResolvedValue({ printers: [
      { id: 1, name: 'Receipts', isActive: true, isUtilityPrinter: false },
      { id: 2, name: 'Office', isActive: true, isUtilityPrinter: true },
      { id: 3, name: 'Parked', isActive: false, isUtilityPrinter: true },
    ] })
    printForecast.mockResolvedValue({ ok: true })
    mountIt(payload())
    await w.find('[data-test="print"]').trigger('click')
    await flushPromises()
    const picker = w.findComponent(PrinterPicker)
    expect(picker.props('printers').map((p) => p.name)).toEqual(['Office'])
    picker.vm.$emit('choose', { id: 2, name: 'Office' })
    await flushPromises()
    expect(printForecast).toHaveBeenCalledWith({ id: 2, name: 'Office' }, expect.objectContaining({ date: '2026-12-08', day: forecastDay() }))
    expect(w.findComponent(PrinterPicker).exists()).toBe(false)
    expect(w.find('[data-test="print-status"]').text()).toContain('ουρά')
  })

  it('a failed print says so on the status line', async () => {
    graphql.mockResolvedValue({ printers: [{ id: 2, name: 'Office', isActive: true, isUtilityPrinter: true }] })
    printForecast.mockResolvedValue({ ok: false, reason: 'error' })
    mountIt(payload())
    await w.find('[data-test="print"]').trigger('click')
    await flushPromises()
    w.findComponent(PrinterPicker).vm.$emit('choose', { id: 2, name: 'Office' })
    await flushPromises()
    expect(w.find('[data-test="print-status"]').text()).toContain('δεν στάλθηκε')
  })
})
