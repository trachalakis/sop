import { describe, it, expect, afterEach, vi } from 'vitest'
import { mount } from '@vue/test-utils'
import OpenTables from './OpenTables.vue'

// The live panel: `{count, total, guests, rows}`, each row `{id, table, waiter, guests, minutes, total}`. The fixture is
// the shape this install really answers:
//  - rows 901 and 902 are TWO open orders on the SAME table, so `table` cannot be the key and `id` must be;
//  - 904 has been open since May: 230.000 minutes, which has to read as days, while 902 is under an hour, 901 is over one
//    and 905 is a whole number of hours (so the minutes are padded);
//  - `table` and `waiter` are both null on 903, and `waiter` is '' (a deleted waiter) on 904: an ORDER's id is not a
//    waiter's, so it must not be printed as one;
//  - 903 has no guests and nothing ordered yet.
const rows = [
  { id: 901, table: '7', waiter: 'Μαρία', guests: 6, minutes: 70, total: 84 },
  { id: 902, table: '7', waiter: 'Νίκος', guests: 2, minutes: 34, total: 46 },
  { id: 903, table: null, waiter: null, guests: 0, minutes: 5, total: 0 },
  { id: 904, table: '2', waiter: '', guests: 1, minutes: 230000, total: 12345.5 },
  { id: 905, table: '12', waiter: 'Ελένη', guests: 5, minutes: 120, total: 144 },
]
const data = { count: 5, total: 12619.5, guests: 14, rows }

let wrapper
afterEach(() => wrapper?.unmount())
const mountOpen = (over = {}) => {
  wrapper = mount(OpenTables, { props: { data, ...over } })
  return wrapper
}
const tiles = (w) => w.findAll('[data-test="tile"]')
const lines = (w) => w.findAll('[data-test="row"]')
const part = (row, name) => row.find(`[data-test="${name}"]`).text()

describe('OpenTables', () => {
  describe('the three tiles', () => {
    it('renders open, on the tables and guests, each with its own figure', () => {
      const w = mountOpen()
      expect(tiles(w)).toHaveLength(3)
      expect(tiles(w).map((t) => part(t, 'tile-label'))).toEqual(['Ανοιχτές παραγγελίες', 'Στα τραπέζια', 'Πελάτες'])
      expect(tiles(w).map((t) => part(t, 'tile-value'))).toEqual(['5', '€12.619,50', '14'])
    })

    it('agrees in Greek: the label is the plural noun the tile counts, and the value is only the number', () => {
      // "Ανοιχτά" (neuter, agreeing with τραπέζια) over "10 παραγγελίες" (feminine) disagreed with itself.
      const w = mountOpen({ data: { count: 1, total: 84, guests: 6, rows: [rows[0]] } })
      expect(part(tiles(w)[0], 'tile-label')).toBe('Ανοιχτές παραγγελίες')
      expect(part(tiles(w)[0], 'tile-value')).toBe('1')
    })

    it('reads its three tiles from the API\'s figures and never from the rows: a list that is capped must not change them', () => {
      // Nothing here equals a sum over `rows` (two rows, 130 in total, 8 guests): a tile derived from them would say
      // 2, €130,00 and 8, and the API's own 11, €4.321,50 and 37 would be lost.
      const w = mountOpen({ data: { count: 11, total: 4321.5, guests: 37, rows: [rows[0], rows[1]] } })
      expect(tiles(w).map((t) => part(t, 'tile-value'))).toEqual(['11', '€4.321,50', '37'])
      expect(lines(w)).toHaveLength(2)
      // And each is read on its own: a count is not the guests, and the total is not either.
      const w2 = mountOpen({ data: { count: 0, total: 99.5, guests: 3, rows: [rows[0]] } })
      expect(tiles(w2).map((t) => part(t, 'tile-value'))).toEqual(['0', '€99,50', '3'])
    })

    it('counts ORDERS and never calls them tables: two open orders share table 7, so five orders are on three named tables', () => {
      const w = mountOpen()
      expect(new Set(rows.filter((r) => r.table !== null).map((r) => r.table)).size).toBe(3)
      expect(part(tiles(w)[0], 'tile-label')).toBe('Ανοιχτές παραγγελίες')
      expect(part(tiles(w)[0], 'tile-label')).not.toContain('τραπέζ')
      // The tile agrees with the list under it, which has a row per order.
      expect(lines(w)).toHaveLength(data.count)
    })

    it('notes that the guests are a head count, not the sales guests, beside the tiles', () => {
      const w = mountOpen()
      expect(w.find('[data-test="guests-note"]').text()).toBe('Όσοι κάθονται τώρα· δεν είναι το ίδιο μέτρο με τους πελάτες των πωλήσεων')
    })

    it('says it is live in its title, and adds nothing to it for the whole restaurant', () => {
      const w = mountOpen()
      expect(w.find('h2').text()).toBe('Ανοιχτά τραπέζια τώρα')
      expect(w.find('[data-test="live"]').exists()).toBe(false)
    })

    it('says whose tables they are when it is handed a waiter\'s name', () => {
      const w = mountOpen({ waiterName: 'Μαρία' })
      expect(w.find('[data-test="live"]').text()).toBe('Μόνο Μαρία')
    })
  })

  describe('the rows', () => {
    it('renders a row per open order, with its table and its total', () => {
      const w = mountOpen()
      expect(lines(w)).toHaveLength(5)
      expect(lines(w).map((r) => part(r, 'table'))).toEqual(['7', '7', 'Χωρίς τραπέζι', '2', '12'])
      expect(lines(w).map((r) => part(r, 'total'))).toEqual(['€84,00', '€46,00', '€0,00', '€12.345,50', '€144,00'])
    })

    it('says guests, waiter and how long on the second line, and agrees the noun with the head count', () => {
      const w = mountOpen()
      expect(part(lines(w)[0], 'sub')).toBe('6 πελάτες · Μαρία · 1ω 10λ')
      expect(part(lines(w)[1], 'sub')).toBe('2 πελάτες · Νίκος · 34λ')
      expect(part(lines(w)[3], 'sub')).toContain('1 πελάτης ·')
      expect(part(lines(w)[2], 'sub')).toContain('0 πελάτες ·')
    })

    it('renders a stay of months as days, not as a number of minutes nobody reads', () => {
      const w = mountOpen()
      expect(part(lines(w)[3], 'sub')).toBe('1 πελάτης · Διαγραμμένος σερβιτόρος · 159ημ 17ω')
      expect(part(lines(w)[3], 'sub')).not.toContain('230')
      // And a whole number of hours keeps its zero minutes.
      expect(part(lines(w)[4], 'sub')).toBe('5 πελάτες · Ελένη · 2ω 00λ')
    })

    it('keeps the two absent waiters apart, and prints neither an order id nor a made-up one', () => {
      const w = mountOpen()
      expect(part(lines(w)[2], 'sub')).toBe('0 πελάτες · Χωρίς σερβιτόρο · 5λ')
      expect(part(lines(w)[3], 'sub')).toContain('Διαγραμμένος σερβιτόρος')
      // 904 is the ORDER's id: it is nobody's waiter id, and must never read as one.
      expect(w.text()).not.toContain('#')
      expect(w.text()).not.toContain('904')
    })

    it('keys each row by the order\'s id: two open orders on one table stay two rows with their own DOM', async () => {
      const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
      try {
        const w = mountOpen()
        const second = lines(w)[1].element
        // The first of the two orders on table 7 is paid: the second must keep ITS row, not inherit the first's.
        await w.setProps({ data: { ...data, count: 4, rows: rows.slice(1) } })
        expect(lines(w)).toHaveLength(4)
        expect(lines(w)[0].element).toBe(second)
        expect(part(lines(w)[0], 'sub')).toContain('Νίκος')
        expect(warn.mock.calls.flat().join(' ')).not.toMatch(/duplicate key/i)
      } finally {
        warn.mockRestore()
      }
    })
  })

  describe('when no table is open', () => {
    it('renders the design\'s sentence, and not three zero tiles with nothing under them', () => {
      const w = mountOpen({ data: { count: 0, total: 0, guests: 0, rows: [] } })
      expect(w.find('[data-test="empty"]').text()).toBe('Κανένα ανοιχτό τραπέζι αυτή τη στιγμή')
      expect(tiles(w)).toHaveLength(0)
      expect(lines(w)).toHaveLength(0)
      expect(w.find('[data-test="guests-note"]').exists()).toBe(false)
    })

    it('still says what it is, and whose when it is one waiter\'s', () => {
      const w = mountOpen({ data: { count: 0, total: 0, guests: 0, rows: [] }, waiterName: 'Μαρία' })
      expect(w.find('h2').text()).toBe('Ανοιχτά τραπέζια τώρα')
      expect(w.find('[data-test="live"]').text()).toBe('Μόνο Μαρία')
    })
  })
})
