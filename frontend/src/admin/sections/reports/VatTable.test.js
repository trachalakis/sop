import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import VatTable from './VatTable.vue'

const data = (o = {}) => ({
  rows: [
    { id: 1, name: 'Φαγητό', rate: 13, gross: 1130, net: 1000, vat: 130 },
    { id: 2, name: 'Ποτά', rate: 24, gross: 248, net: 200, vat: 48 },
    { id: 3, name: 'Νησιά', rate: 9.5, gross: 10.95, net: 10, vat: 0.95 },
  ],
  totals: { gross: 1388.95, net: 1210, vat: 178.95 },
  unrated: { gross: 0, items: 0 },
  ...o,
})
const mountTable = (o) => mount(VatTable, { props: { data: data(o) } })
const cells = (row) => ['vat-name', 'vat-gross', 'vat-net', 'vat-amount'].map((k) => row.find(`[data-test="${k}"]`).text())

describe('VatTable', () => {
  it('lists one row per rate, in the order given, with the sales, the net value and the VAT to the cent', () => {
    const w = mountTable()
    expect(w.findAll('[data-test="vat-row"]').map(cells)).toEqual([
      ['Φαγητό 13%', '€1.130,00', '€1.000,00', '€130,00'],
      ['Ποτά 24%', '€248,00', '€200,00', '€48,00'],
      ['Νησιά 9,5%', '€10,95', '€10,00', '€0,95'],
    ])
    expect(w.find('[data-test="vat-note"]').text()).toContain('περιλαμβάνουν ΦΠΑ')
  })

  it('totals the three money columns as the server summed them', () => {
    const w = mountTable()
    expect(w.find('[data-test="vat-total-gross"]').text()).toBe('€1.388,95')
    expect(w.find('[data-test="vat-total-net"]').text()).toBe('€1.210,00')
    expect(w.find('[data-test="vat-total-amount"]').text()).toBe('€178,95')
    expect(w.find('[data-test="vat-unrated"]').exists()).toBe(false)
  })

  it('says apart what was sold without a rate, and where to set one', () => {
    const w = mountTable({ unrated: { gross: 412.5, items: 37 } })
    expect(w.find('[data-test="vat-unrated"]').text()).toContain('Χωρίς συντελεστή όταν πουλήθηκαν: €412,50 από 37 προϊόντα — δεν υπολογίζεται ΦΠΑ.')
    expect(w.find('[data-test="vat-menus"]').attributes('href')).toBe('/admin/menus')
    expect(w.findAll('[data-test="vat-row"]')).toHaveLength(3) // never a 0% row
    const one = mountTable({ unrated: { gross: 5, items: 1 } })
    expect(one.find('[data-test="vat-unrated"]').text()).toContain('από 1 προϊόν —')
  })

  it('with nothing sold under any rate there is no table, only the empty state and the unrated line', () => {
    const w = mountTable({ rows: [], totals: { gross: 0, net: 0, vat: 0 }, unrated: { gross: 900, items: 80 } })
    expect(w.find('[data-test="vat-empty"]').text()).toBe('Δεν υπάρχουν πωλήσεις με συντελεστή ΦΠΑ σε αυτή την περίοδο.')
    expect(w.find('[role="table"]').exists()).toBe(false)
    expect(w.find('[data-test="vat-unrated"]').exists()).toBe(true)
  })

  it('a rate re-priced inside the period is two rows, and a rate since deleted is its percentage alone', () => {
    const w = mountTable({
      rows: [
        { id: 1, name: 'Φαγητό', rate: 13, gross: 113, net: 100, vat: 13 },
        { id: 1, name: 'Φαγητό', rate: 17, gross: 117, net: 100, vat: 17 },
        { id: null, name: '', rate: 24, gross: 124, net: 100, vat: 24 },
      ],
      totals: { gross: 354, net: 300, vat: 54 },
    })
    expect(w.findAll('[data-test="vat-row"]').map((r) => r.find('[data-test="vat-name"]').text())).toEqual(['Φαγητό 13%', 'Φαγητό 17%', '24%'])
    expect(w.find('[data-test="vat-note"]').text()).toContain('όταν πουλήθηκε')
  })

  it('is a table to a screen reader', () => {
    const w = mountTable()
    expect(w.find('[role="table"]').attributes('aria-label')).toBe('ΦΠΑ ανά συντελεστή')
    expect(w.findAll('[role="columnheader"]').map((c) => c.text())).toEqual(['Συντελεστής', 'Πωλήσεις με ΦΠΑ', 'Καθαρή αξία', 'ΦΠΑ'])
  })
})
