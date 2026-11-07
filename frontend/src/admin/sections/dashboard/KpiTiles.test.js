import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import KpiTiles from './KpiTiles.vue'
import { payload, emptyPayload } from './fixtures.js'

const tiles = (w) => w.findAll('[data-test="kpi"]')

describe('KpiTiles', () => {
  it('renders the four KPIs with their figures', () => {
    const w = mount(KpiTiles, { props: { kpis: payload().kpis } })
    expect(tiles(w)).toHaveLength(4)
    expect(tiles(w).map((k) => k.find('[data-test="label"]').text())).toEqual(['Πωλήσεις', 'Πελάτες', 'Ανά πελάτη', 'Παραγγελίες'])
    expect(tiles(w).map((k) => k.find('[data-test="value"]').text())).toEqual(['€1.262', '96', '€13,15', '42'])
  })

  it('shows a delta chip on a KPI that carries one, green up and red down', () => {
    const w = mount(KpiTiles, { props: { kpis: payload().kpis } })
    const chips = w.findAll('[data-test="delta"]')
    expect(chips.map((c) => c.text())).toEqual(['+14%', '+9%', '-4%'])
    expect(chips[0].classes()).toContain('is-up')
    expect(chips[2].classes()).toContain('is-down')
  })

  it('shows no chip when the comparison is absent', () => {
    const w = mount(KpiTiles, { props: { kpis: emptyPayload().kpis } })
    expect(w.findAll('[data-test="delta"]')).toHaveLength(0)
    expect(tiles(w)).toHaveLength(4)
  })

  it('prints the orders sub as "N at table · M take-away" and nothing about delivery', () => {
    const w = mount(KpiTiles, { props: { kpis: payload().kpis } })
    const sub = tiles(w)[3].find('[data-test="sub"]').text()
    expect(sub).toBe('33 στο τραπέζι · 9 take-away')
    expect(w.text()).not.toMatch(/delivery|παράδοση|ντελίβερι/i)
  })
})
