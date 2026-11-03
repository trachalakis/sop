import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import DayBar from './DayBar.vue'
import { payload } from './fixtures.js'

const days = () => payload().days
const mountBar = (d = days()) => mount(DayBar, { props: { days: d } })
const bars = (w) => w.findAll('[data-test="bar"]')

describe('DayBar', () => {
  it('draws one bar per day, the longest day at full height and a day with nothing at the 2px floor', () => {
    const w = mountBar()
    expect(bars(w)).toHaveLength(5)
    const heights = bars(w).map((b) => b.find('[data-test="fill"]').attributes('style'))
    // 810 min is the peak (112px), 580 -> 80px, 360 -> 50px; the day off and the running shift (counted 0) are 2px
    expect(heights[3]).toContain('height: 112px')
    expect(heights[2]).toContain('height: 80px')
    expect(heights[1]).toContain('height: 50px')
    expect(heights[0]).toContain('height: 2px')
    expect(heights[4]).toContain('height: 2px')
  })

  it('names every bar for a screen reader in Greek, with its hours', () => {
    const w = mountBar()
    expect(bars(w)[3].attributes('aria-label')).toBe('Τετ 4 Νοε · 13ω 30λ')
    expect(bars(w)[0].attributes('aria-label')).toBe('Κυρ 1 Νοε · ρεπό')
  })

  it('marks a day by the worst thing in it: red for a long or wrong shift, amber for a missing check-out, grey for a day off', () => {
    const w = mountBar()
    const cls = (i) => bars(w)[i].find('[data-test="fill"]').classes()
    expect(cls(0)).toContain('is-off')
    expect(cls(1)).toContain('is-warn')
    expect(cls(2)).not.toContain('is-warn')
    expect(cls(3)).toContain('is-bad')
  })

  it('says the longest day until a bar is hovered, then that day', async () => {
    const w = mountBar()
    expect(w.find('[data-test="note"]').text()).toContain('Μεγαλύτερη ημέρα Τετ 4 Νοε · 13ω 30λ')
    await bars(w)[2].trigger('mouseenter')
    expect(w.find('[data-test="note"]').text()).toBe('Τρί 3 Νοε · 9ω 40λ · €62,83')
    expect(bars(w)[2].find('[data-test="fill"]').classes()).toContain('is-hover')
    await bars(w)[0].trigger('click')
    expect(w.find('[data-test="note"]').text()).toBe('Κυρ 1 Νοε · ρεπό')
  })

  it('numbers the days, weekends in bold', () => {
    const w = mountBar()
    const ticks = w.findAll('[data-test="tick"]')
    expect(ticks.map((t) => t.text())).toEqual(['1', '2', '3', '4', '5'])
    expect(ticks[0].classes()).toContain('is-weekend')
    expect(ticks[1].classes()).not.toContain('is-weekend')
  })

  it('copes with a month where nobody worked: no peak to name, no division by zero', () => {
    const w = mountBar(days().map((d) => ({ ...d, shifts: [], dayMinutes: 0, dayPay: 0 })))
    expect(w.find('[data-test="note"]').text()).toContain('Καμία καταγραφή')
    expect(bars(w)).toHaveLength(5)
  })
})
