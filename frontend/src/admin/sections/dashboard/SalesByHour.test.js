import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import SalesByHour from './SalesByHour.vue'
import { payload } from './fixtures.js'

const mountChart = (chart = payload().chart) => mount(SalesByHour, { props: { chart } })
const bars = (w) => w.findAll('[data-test="bar"]')

describe('SalesByHour', () => {
  afterEach(() => vi.useRealTimers())

  it('draws one bar per hour of the payload with the total', () => {
    const w = mountChart()
    expect(bars(w)).toHaveLength(10)
    expect(w.find('[data-test="total"]').text()).toBe('€1.262')
    expect(w.findAll('[data-test="axis"]').map((a) => a.text()).slice(0, 3)).toEqual(['12', '13', '14'])
  })

  it('scales the bars against the biggest hour and labels only the peak', () => {
    const w = mountChart()
    const px = bars(w).map((b) => parseInt(b.find('[data-test="fill"]').attributes('style').match(/height:\s*(\d+)px/)[1], 10))
    expect(px[8]).toBe(132)
    expect(px[0]).toBeLessThan(px[8])
    expect(px[9]).toBe(2)
    expect(w.findAll('[data-test="peak"]').map((p) => p.text())).toEqual(['€350'])
  })

  it('shows the hour and amount of a hovered bar in the note, and the default note again when left', async () => {
    const w = mountChart()
    const idle = w.find('[data-test="note"]').text()
    await bars(w)[2].trigger('mouseenter')
    expect(w.find('[data-test="note"]').text()).toBe('14:00 · €186')
    await bars(w)[2].trigger('mouseleave')
    expect(w.find('[data-test="note"]').text()).toBe(idle)
  })

  it('answers a click and a focus as it answers a hover', async () => {
    const w = mountChart()
    await bars(w)[1].trigger('click')
    expect(w.find('[data-test="note"]').text()).toBe('13:00 · €118')
    await bars(w)[3].trigger('focus')
    expect(w.find('[data-test="note"]').text()).toBe('15:00 · €120')
  })

  it('does not change when the browser clock moves on: every figure is the payload\'s', async () => {
    vi.useFakeTimers()
    const w = mountChart()
    const before = w.html()
    await vi.advanceTimersByTimeAsync(3 * 60 * 60 * 1000)
    expect(w.html()).toBe(before)
  })

  it('says so when nothing has sold, instead of drawing an empty plot', () => {
    const w = mountChart({ bars: [], total: 0 })
    expect(bars(w)).toHaveLength(0)
    expect(w.find('[data-test="empty"]').text()).toBe('Δεν υπάρχουν πωλήσεις ακόμη.')
    expect(w.find('[data-test="total"]').text()).toBe('€0')
  })
})
