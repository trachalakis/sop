import { describe, it, expect, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import WaiterTable from './WaiterTable.vue'

// Rows are the API's own: `{id, name, tables, guests, sales, perTable, perGuest, cancelledCount}`. Every row differs from
// every other in every field, and their ids are not their positions, so an `open` that carried the position, the
// first row's id, or another row's id is visible. Four rows have sales (the clicked ones are neither first nor last);
// the fifth is a waiter whose `users` row is gone (`name: ''`, and the id IS in this payload, so it prints as #54).
const rows = [
  { id: 7, name: 'Μαρία', tables: 24, guests: 70, sales: 1780, perTable: 74.1666, perGuest: 25.4286, cancelledCount: 2 },
  { id: 12, name: 'Νίκος', tables: 19, guests: 55, sales: 1320.5, perTable: 69.5, perGuest: 24, cancelledCount: 1 },
  { id: 31, name: 'Ελένη', tables: 15, guests: 43, sales: 1010, perTable: 67.33, perGuest: 23.49, cancelledCount: 0 },
  { id: 54, name: '', tables: 3, guests: 9, sales: 269322.8, perTable: 89774.27, perGuest: 29924.76, cancelledCount: 1204 },
  { id: 61, name: 'Γιώργος', tables: 1, guests: 0, sales: 0, perTable: 0, perGuest: 0, cancelledCount: 0 },
]

let wrapper
afterEach(() => wrapper?.unmount())
const mountTable = (over = {}) => {
  wrapper = mount(WaiterTable, { props: { rows, ...over } })
  return wrapper
}
const lines = (w) => w.findAll('[data-test="row"]')
const opener = (row) => row.find('[data-test="open"]')
const cell = (row, name) => row.find(`[data-test="${name}"]`).text()

describe('WaiterTable', () => {
  it('renders one row per waiter, in the order handed over, with the six columns the design names', () => {
    const w = mountTable()
    expect(w.findAll('[data-test="column"]').map((c) => c.text())).toEqual(['Σερβιτόρος', 'Τραπέζια', 'Πωλήσεις', 'Ανά τραπέζι', 'Ανά πελάτη', 'Ακυρώσεις'])
    expect(lines(w)).toHaveLength(5)
    expect(lines(w).map((r) => cell(r, 'name'))).toEqual(['Μαρία', 'Νίκος', 'Ελένη', '#54', 'Γιώργος'])
  })

  it('prints each waiter\'s figures in their own columns, formatted for Greek', () => {
    const w = mountTable()
    const figures = (r) => ['tables', 'sales', 'perTable', 'perGuest', 'cancelled'].map((c) => cell(r, c))
    expect(figures(lines(w)[0])).toEqual(['24', '€1.780', '€74,17', '€25,43', '2 είδη'])
    expect(figures(lines(w)[1])).toEqual(['19', '€1.321', '€69,50', '€24,00', '1 είδος'])
    expect(figures(lines(w)[2])).toEqual(['15', '€1.010', '€67,33', '€23,49', '0 είδη'])
    // A month's worth of a busy waiter keeps its separators, and a count of cancelled rows is never money.
    expect(figures(lines(w)[3])).toEqual(['3', '€269.323', '€89.774,27', '€29.924,76', '1.204 είδη'])
    expect(figures(lines(w)[4])).toEqual(['1', '€0', '€0,00', '€0,00', '0 είδη'])
    expect(w.text()).not.toContain('NaN')
  })

  it('does not format the cancelled count as euros', () => {
    const w = mountTable()
    expect(cell(lines(w)[0], 'cancelled')).not.toContain('€')
  })

  it('shows a waiter whose users row is gone as #id, because here the id is in the payload', () => {
    const w = mountTable()
    expect(cell(lines(w)[3], 'name')).toBe('#54')
    expect(opener(lines(w)[3]).attributes('aria-label')).toBe('Άνοιγμα: #54')
  })

  it('emits open ONCE with the clicked waiter\'s id: the id, not the position, and not the first row\'s', () => {
    const w = mountTable()
    opener(lines(w)[2]).trigger('click')
    expect(w.emitted('open')).toHaveLength(1)
    expect(w.emitted('open')[0]).toEqual([31])
  })

  it('emits each row\'s own id, whichever row is clicked', async () => {
    const w = mountTable()
    for (const index of [4, 1, 3, 0]) await opener(lines(w)[index]).trigger('click')
    expect(w.emitted('open').map((e) => e[0])).toEqual([61, 12, 54, 7])
  })

  it('keeps the whole list on screen: a click navigates nowhere and hides nothing', async () => {
    const w = mountTable()
    await opener(lines(w)[1]).trigger('click')
    expect(lines(w)).toHaveLength(5)
  })

  it('puts one real button in each row, named for the waiter it opens', () => {
    const w = mountTable()
    expect(lines(w).every((r) => r.findAll('button').length === 1 && opener(r).element.tagName === 'BUTTON' && opener(r).attributes('type') === 'button')).toBe(true)
    expect(lines(w).map((r) => opener(r).attributes('aria-label'))).toEqual(['Άνοιγμα: Μαρία', 'Άνοιγμα: Νίκος', 'Άνοιγμα: Ελένη', 'Άνοιγμα: #54', 'Άνοιγμα: Γιώργος'])
  })

  it('is a table to a screen reader: one table, a header row of six column headers, and rows of six cells', () => {
    const w = mountTable()
    const table = w.find('[role="table"]')
    expect(table.exists()).toBe(true)
    expect(table.attributes('aria-label')).toBe('Πίνακας σερβιτόρων')
    expect(table.attributes('aria-label')).not.toBe(w.find('section').attributes('aria-label'))
    const rowEls = table.findAll('[role="row"]')
    expect(rowEls).toHaveLength(1 + rows.length)
    expect(rowEls[0].findAll('[role="columnheader"]')).toHaveLength(6)
    expect(rowEls[0].findAll('[role="cell"]')).toHaveLength(0)
    for (const r of lines(w)) {
      expect(r.attributes('role')).toBe('row')
      expect(r.findAll('[role="cell"]')).toHaveLength(6)
      expect(r.findAll('[role="columnheader"]')).toHaveLength(0)
    }
  })

  it('shares ONE grid between the header and every row, so the columns line up', () => {
    const w = mountTable()
    expect(w.find('.bo-rep-waiters__header').classes()).toContain('bo-rep-waiters__grid')
    for (const r of lines(w)) expect(r.classes()).toContain('bo-rep-waiters__grid')
  })

  it('has a header button that opens the per-waiter view without choosing anyone: open(null)', async () => {
    const w = mountTable()
    const all = w.find('[data-test="all"]')
    expect(all.text()).toBe('Ανά σερβιτόρο →')
    await all.trigger('click')
    expect(w.emitted('open')).toEqual([[null]])
  })

  it('is titled, as a labelled region', () => {
    const w = mountTable()
    expect(w.find('h2').text()).toBe('Σερβιτόροι')
    expect(w.find('section').attributes('aria-label')).toBe('Σερβιτόροι')
  })

  it('renders the empty state for no rows, and no column header over nothing', () => {
    const w = mountTable({ rows: [] })
    expect(lines(w)).toHaveLength(0)
    expect(w.find('[data-test="empty"]').text()).toBe('Δεν υπάρχουν πωλήσεις σερβιτόρων για αυτή την περίοδο')
    expect(w.findAll('[data-test="column"]')).toHaveLength(0)
  })
})
