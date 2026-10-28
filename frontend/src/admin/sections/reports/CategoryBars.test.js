import { describe, it, expect, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import CategoryBars from './CategoryBars.vue'

// The API publishes EVERY section, biggest first, uncapped (28 in a busy month, 43 over the whole era): the cap is this
// panel's, and it must still add up. The fixture has eleven sections, so the cap is exercised, and the four dropped
// ones carry cents that only survive if the "everything else" row sums them BEFORE rounding: 140,40 + 90,40 + 50,40 +
// 20 + 10 = 311,20 prints "€311", where rounding each one first (140 + 90 + 50 + 20 + 10) would print "€310".
const SALES = [1240, 860, 520, 410, 380, 300, 260, 140.4, 90.4, 50.4, 20, 10]
const NAMES = ['Ψητά', 'Μπέργκερ', 'Κρασί', 'Μπύρα', 'Καφές', 'Επιδόρπια', 'Ορεκτικά', 'Σαλάτες', 'Νερά', 'Διάφορα', 'Τσάι', 'Πάγος']
const total = SALES.reduce((a, b) => a + b, 0)
const rows = SALES.map((sales, i) => ({ id: 100 + i, name: NAMES[i], sales, share: sales / total }))

let wrapper
afterEach(() => wrapper?.unmount())
const mountBars = (over = {}) => {
  wrapper = mount(CategoryBars, { props: { rows, title: 'Πωλήσεις ανά κατηγορία', subtitle: 'μερίδιο πωλήσεων', ...over } })
  return wrapper
}
const lines = (w) => w.findAll('[data-test="row"]')
const part = (row, name) => row.find(`[data-test="${name}"]`).text()
const width = (row) => row.find('[data-test="bar"]').attributes('style')
// "€1.240" -> 1240
const euros = (text) => Number(text.replace('€', '').replaceAll('.', '').replace(',', '.'))

describe('CategoryBars', () => {
  it('names itself with the title and the subtitle it is handed', () => {
    const w = mountBars()
    expect(w.find('h2').text()).toBe('Πωλήσεις ανά κατηγορία')
    expect(w.find('[data-test="subtitle"]').text()).toBe('μερίδιο πωλήσεων')
    expect(w.find('section').attributes('aria-label')).toBe('Πωλήσεις ανά κατηγορία')
  })

  it('shows the seven biggest sections and gathers the other five under one row, last', () => {
    const w = mountBars()
    expect(lines(w)).toHaveLength(8)
    expect(lines(w).map((r) => part(r, 'name'))).toEqual([...NAMES.slice(0, 7), 'Όλα τα υπόλοιπα'])
    // None of the five dropped names is printed.
    for (const dropped of NAMES.slice(7)) expect(w.text()).not.toContain(dropped)
  })

  it('makes the "everything else" row the SUM of what it dropped, so the rows still total the headline', () => {
    const w = mountBars()
    const printed = lines(w).map((r) => euros(part(r, 'amount')))
    expect(printed.slice(0, 7)).toEqual([1240, 860, 520, 410, 380, 300, 260])
    // 311,20 summed and then rounded: "€311". Each rounded first would be 310, and a truncation would be 0.
    expect(part(lines(w)[7], 'amount')).toBe('€311')
    // And the whole panel adds up to the headline the API's rows add up to.
    expect(printed.reduce((a, b) => a + b, 0)).toBe(Math.round(total))
  })

  it('gives the "everything else" row the dropped sections\' own share of the whole, not a recomputation or a count', () => {
    const w = mountBars()
    // 311,20 of 4.281,20: 7,3%, which prints as 7%. The seven above print 29% 20% 12% 10% 9% 7% 6%.
    expect(lines(w).map((r) => part(r, 'pct'))).toEqual(['29%', '20%', '12%', '10%', '9%', '7%', '6%', '7%'])
    // The printed shares are the seven and the rest of one whole: they sum to 100 up to rounding.
    const sum = lines(w).reduce((a, r) => a + Number(part(r, 'pct').replace('%', '')), 0)
    expect(Math.abs(sum - 100)).toBeLessThanOrEqual(2)
  })

  it('draws each bar relative to the biggest row on screen: the top one is full width', () => {
    const w = mountBars()
    expect(lines(w).map(width)).toEqual([
      'width: 100%;', 'width: 69%;', 'width: 42%;', 'width: 33%;', 'width: 31%;', 'width: 24%;', 'width: 21%;', 'width: 25%;',
    ])
  })

  it('scales to the biggest row on screen even when that is "everything else", so no bar is clipped against another', () => {
    // Twelve sections of 100: nine dropped gather 500 (five rows), which is bigger than any single section.
    const many = Array.from({ length: 12 }, (_, i) => ({ id: i + 1, name: `Κατηγορία ${i + 1}`, sales: 100, share: 100 / 1200 }))
    const w = mountBars({ rows: many })
    expect(lines(w)).toHaveLength(8)
    expect(part(lines(w)[7], 'amount')).toBe('€500')
    expect(width(lines(w)[7])).toBe('width: 100%;')
    expect(lines(w).slice(0, 7).map(width)).toEqual(Array(7).fill('width: 20%;'))
  })

  it('does not gather anything at seven rows or fewer: every section is named and there is no "everything else"', () => {
    const w = mountBars({ rows: rows.slice(0, 7) })
    expect(lines(w)).toHaveLength(7)
    expect(w.text()).not.toContain('Όλα τα υπόλοιπα')
    expect(lines(w).map((r) => part(r, 'name'))).toEqual(NAMES.slice(0, 7))
  })

  it('renders a single row as a full-width bar', () => {
    const w = mountBars({ rows: [{ id: 1, name: 'Ψητά', sales: 12.5, share: 1 }] })
    expect(lines(w)).toHaveLength(1)
    expect(width(lines(w)[0])).toBe('width: 100%;')
    expect(part(lines(w)[0], 'pct')).toBe('100%')
    expect(part(lines(w)[0], 'amount')).toBe('€13')
  })

  it('draws a section with no sales as an empty bar and a zero, not NaN and not a stub', () => {
    const w = mountBars({ rows: [{ id: 1, name: 'Ψητά', sales: 50, share: 1 }, { id: 2, name: 'Δωρεάν', sales: 0, share: 0 }] })
    expect(width(lines(w)[1])).toBe('width: 0%;')
    expect(part(lines(w)[1], 'amount')).toBe('€0')
    expect(part(lines(w)[1], 'pct')).toBe('0%')
    expect(w.text()).not.toContain('NaN')
  })

  it('never prints a share that sold something as "0%" beside its amount: a decimal under half a percent, "<0,1%" under 0,05%', () => {
    const w = mountBars({
      rows: [
        { id: 1, name: 'Ψητά', sales: 9000, share: 0.9955 },
        { id: 2, name: 'Μισό τοις εκατό', sales: 45, share: 0.0049 },
        { id: 3, name: 'Δέκατο', sales: 9, share: 0.001 },
        { id: 4, name: 'Σχεδόν τίποτα', sales: 0.4, share: 0.00004 },
        { id: 5, name: 'Δωρεάν', sales: 0, share: 0 },
      ],
    })
    expect(lines(w).map((r) => part(r, 'pct'))).toEqual(['100%', '0,5%', '0,1%', '<0,1%', '0%'])
    // Only a section with NO share prints a flat zero.
    expect(lines(w).filter((r) => part(r, 'pct') === '0%').map((r) => part(r, 'name'))).toEqual(['Δωρεάν'])
  })

  it('applies the same rule to the "everything else" row, whose share is a sum', () => {
    const named = Array.from({ length: 7 }, (_, i) => ({ id: i + 1, name: `Κατηγορία ${i + 1}`, sales: 1000, share: 0.14 }))
    const tail = [{ id: 8, name: 'Α', sales: 1, share: 0.00001 }, { id: 9, name: 'Β', sales: 1, share: 0.00002 }]
    const w = mountBars({ rows: [...named, ...tail] })
    expect(part(lines(w)[7], 'name')).toBe('Όλα τα υπόλοιπα')
    expect(part(lines(w)[7], 'pct')).toBe('<0,1%')
  })

  it('formats with the Greek thousands separator', () => {
    const w = mountBars({ rows: [{ id: 1, name: 'Ψητά', sales: 269322.8, share: 1 }] })
    expect(part(lines(w)[0], 'amount')).toBe('€269.323')
  })

  it('keeps every figure inside its row: the name, the bar, the percentage and the amount are all there once per row', () => {
    const w = mountBars()
    for (const r of lines(w)) {
      for (const name of ['name', 'bar', 'pct', 'amount']) expect(r.findAll(`[data-test="${name}"]`)).toHaveLength(1)
    }
  })

  it('renders the empty state, and no rows, for an empty list', () => {
    const w = mountBars({ rows: [] })
    expect(lines(w)).toHaveLength(0)
    expect(w.find('[data-test="empty"]').text()).toBe('Δεν υπάρχουν πωλήσεις ανά κατηγορία')
    expect(w.find('h2').text()).toBe('Πωλήσεις ανά κατηγορία')
  })
})
