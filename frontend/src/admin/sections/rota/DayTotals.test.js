import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import DayTotals from './DayTotals.vue'

const mountTotals = (totals) => mount(DayTotals, { props: { totals } })
const base = { scheduledMinutes: 720, wage: 60, openCount: 1, doubledMinutes: 0 }

describe('DayTotals', () => {
  it('shows scheduled hours, wages and the open count', () => {
    const w = mountTotals(base)
    const text = w.text()
    expect(text).toContain('Προγραμματισμένες ώρες')
    expect(text).toContain('12ω 00λ')
    expect(text).toContain('Κόστος μισθοδοσίας')
    expect(text).toContain('€60,00')
    expect(w.find('[data-test="open"]').text()).toContain('1')
  })

  it('shows the double-cover note only when hours are covered twice', () => {
    expect(mountTotals(base).find('[data-test="doubled"]').exists()).toBe(false)
    const w = mountTotals({ ...base, doubledMinutes: 90 })
    expect(w.find('[data-test="doubled"]').text()).toContain('1ω 30λ')
  })

  it('links to the hours actually worked', () => {
    expect(mountTotals(base).find('a').attributes('href')).toBe('/admin/timesheets')
  })
})
