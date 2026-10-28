import { describe, it, expect, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import CancellationList from './CancellationList.vue'

// The rows are the API's own and carry NO id, only a time, an item, a table, a waiter, a reason and an amount. They are
// built so that every absence is present at once and no two rows could be mistaken for each other:
//  - `waiter` is a name, `''` (the person who keyed it was deleted) AND `null` (nobody keyed it): two rows, two meanings;
//  - `reason` is verbatim in a different case from its chip (the chip is the folded group's commonest spelling), and one
//    row has no reason at all;
//  - `table` and `item` are null on one row each;
//  - times carry the restaurant's own offset, and one is just after midnight.
const rows = [
  { time: '2026-10-27T21:40:00+03:00', item: 'Καλαμαράκια τηγανητά', table: '7', waiter: 'Μαρία', reason: 'Άργησε', amount: 9.5 },
  { time: '2026-10-27T00:35:00+03:00', item: '2× Αναψυκτικό', table: '3', waiter: '', reason: 'ΛΑΘΟΣ ΚΑΤΑΧΩΡΗΣΗ', amount: 5 },
  { time: '2026-10-26T19:50:00+03:00', item: 'Παϊδάκια', table: '12', waiter: null, reason: 'Εξαντλήθηκε', amount: 18 },
  { time: '2026-10-26T14:20:00+02:00', item: null, table: null, waiter: 'Νίκος', reason: '', amount: 1234.5 },
]
const reasons = [
  { reason: 'Λάθος καταχώρηση', count: 1204 },
  { reason: 'Εξαντλήθηκε', count: 530 },
  { reason: '', count: 2 },
  { reason: 'Άργησε', count: 31 },
  { reason: 'Παράπονο ποιότητας', count: 12 },
  { reason: 'Άλλαξε γνώμη', count: 3 },
]

let wrapper
afterEach(() => wrapper?.unmount())
const mountList = (over = {}) => {
  wrapper = mount(CancellationList, {
    props: { rows, reasons, otherCount: 1219, totalCount: rows.length, summary: '4 είδη · €1.267,00', ...over },
  })
  return wrapper
}
const chips = (w) => w.findAll('[data-test="chip"]').map((c) => c.text())
const lines = (w) => w.findAll('[data-test="row"]')
const part = (row, name) => row.find(`[data-test="${name}"]`).text()

// A list as long as the API's cap, every row distinct enough to be told apart.
const bulk = (n) => Array.from({ length: n }, (_, i) => ({
  time: '2026-10-27T12:00:00+03:00', item: `Είδος ${i}`, table: String(i), waiter: 'Μαρία', reason: 'Άργησε', amount: 1,
}))

describe('CancellationList', () => {
  it('shows the summary beside the title', () => {
    const w = mountList()
    expect(w.find('h2').text()).toBe('Ακυρώσεις μετά την αποστολή')
    expect(w.find('[data-test="summary"]').text()).toBe('4 είδη · €1.267,00')
  })

  describe('the reason chips', () => {
    it('renders the folded reasons in the order handed over, each with its count, then an "everything else" chip', () => {
      const w = mountList()
      expect(chips(w)).toEqual([
        'Λάθος καταχώρηση · 1.204',
        'Εξαντλήθηκε · 530',
        'Χωρίς αιτιολογία · 2',
        'Άργησε · 31',
        'Παράπονο ποιότητας · 12',
        'Άλλαξε γνώμη · 3',
        'Όλα τα υπόλοιπα · 1.219',
      ])
    })

    it('labels the group with an empty reason, which is a group like any other', () => {
      const w = mountList({ reasons: [{ reason: '', count: 2 }], otherCount: 0 })
      expect(chips(w)).toEqual(['Χωρίς αιτιολογία · 2'])
    })

    it('treats a whitespace-only reason as no reason, in a chip and in a row', () => {
      const w = mountList({
        reasons: [{ reason: '   ', count: 2 }],
        otherCount: 0,
        rows: [{ time: '2026-10-27T12:00:00+03:00', item: 'Α', table: '1', waiter: 'Μαρία', reason: ' \t ', amount: 1 }],
      })
      expect(chips(w)).toEqual(['Χωρίς αιτιολογία · 2'])
      expect(part(lines(w)[0], 'sub')).toBe('1 · Μαρία · Χωρίς αιτιολογία')
      expect(w.text()).not.toMatch(/·\s*·/)
    })

    it('has no "everything else" chip when nothing was folded away', () => {
      const w = mountList({ otherCount: 0 })
      expect(chips(w)).toHaveLength(6)
      expect(w.text()).not.toContain('Όλα τα υπόλοιπα')
    })

    it('does not re-fold or re-case a chip: it prints the label as the API spelt it', () => {
      const w = mountList({ reasons: [{ reason: 'ΛΑΘΟΣ καταχώρηση', count: 4 }], otherCount: 0 })
      expect(chips(w)).toEqual(['ΛΑΘΟΣ καταχώρηση · 4'])
    })

    it('keeps a long free-text reason readable in full, and its count separate from the part that gives way', () => {
      const long = 'Ο πελάτης άλλαξε γνώμη και ζήτησε να ακυρωθεί όλη η παραγγελία του τραπεζιού'
      const w = mountList({ reasons: [{ reason: long, count: 1 }], otherCount: 0 })
      // The tooltip is the whole chip, count included; the label is what a narrow card truncates, the count is not.
      expect(w.find('[data-test="chip"]').attributes('title')).toBe(`${long} · 1`)
      expect(w.find('.bo-rep-cancels__chip-label').text()).toBe(long)
      expect(w.find('.bo-rep-cancels__chip-count').text()).toBe('· 1')
    })
  })

  describe('the rows', () => {
    it('renders one row per cancellation, newest first as handed over, each with its item and amount', () => {
      const w = mountList()
      expect(lines(w)).toHaveLength(4)
      expect(lines(w).map((r) => part(r, 'item'))).toEqual(['Καλαμαράκια τηγανητά', '2× Αναψυκτικό', 'Παϊδάκια', 'Άγνωστο είδος'])
      expect(lines(w).map((r) => part(r, 'amount'))).toEqual(['€9,50', '€5,00', '€18,00', '€1.234,50'])
    })

    it('prints the time of day exactly as the API wrote it, with the date under it', () => {
      const w = mountList()
      expect(lines(w).map((r) => part(r, 'time'))).toEqual(['21:40', '00:35', '19:50', '14:20'])
      expect(lines(w).map((r) => part(r, 'date'))).toEqual(['27/10', '27/10', '26/10', '26/10'])
    })

    it('keeps each row\'s verbatim reason, while the chip beside it shows the folded form', () => {
      const w = mountList()
      expect(part(lines(w)[1], 'sub')).toContain('ΛΑΘΟΣ ΚΑΤΑΧΩΡΗΣΗ')
      expect(part(lines(w)[2], 'sub')).toContain('Εξαντλήθηκε')
      // The chip is a different spelling of the same group and the row did not borrow it.
      expect(chips(mountList({ reasons: [{ reason: 'Λάθος καταχώρηση', count: 2 }], otherCount: 0 }))).toEqual(['Λάθος καταχώρηση · 2'])
      expect(part(lines(w)[1], 'sub')).not.toContain('Λάθος καταχώρηση')
    })

    it('says the table, the waiter and the reason on the second line, joined', () => {
      const w = mountList()
      expect(part(lines(w)[0], 'sub')).toBe('7 · Μαρία · Άργησε')
    })

    it('keeps the two absent waiters apart: "" is a waiter who was deleted, null is an order nobody keyed', () => {
      const w = mountList()
      expect(part(lines(w)[1], 'sub')).toBe('3 · Διαγραμμένος σερβιτόρος · ΛΑΘΟΣ ΚΑΤΑΧΩΡΗΣΗ')
      expect(part(lines(w)[2], 'sub')).toBe('12 · Χωρίς σερβιτόρο · Εξαντλήθηκε')
    })

    it('never invents an id for a deleted waiter: these rows have none', () => {
      const w = mountList()
      expect(part(lines(w)[1], 'sub')).not.toContain('#')
      expect(w.text()).not.toContain('#')
    })

    it('says "no table" for an order with none, and "no reason" for an empty reason', () => {
      const w = mountList()
      expect(part(lines(w)[3], 'sub')).toBe('Χωρίς τραπέζι · Νίκος · Χωρίς αιτιολογία')
    })

    it('does not use a table name where a waiter belongs, nor the reverse, when both are numeric-looking', () => {
      const w = mountList({ rows: [{ time: '2026-10-27T12:00:00+03:00', item: 'Α', table: '12', waiter: '31', reason: 'Χ', amount: 1 }] })
      expect(part(lines(w)[0], 'sub')).toBe('12 · 31 · Χ')
    })
  })

  describe('the landmarks', () => {
    it('names the scrolling list differently from the section around it, so two landmarks never share a name', () => {
      const w = mountList()
      const section = w.find('section').attributes('aria-label')
      const region = w.find('[role="region"]')
      expect(section).toBe('Ακυρώσεις μετά την αποστολή')
      expect(region.attributes('aria-label')).toBe('Λίστα ακυρώσεων')
      expect(region.attributes('aria-label')).not.toBe(section)
      expect(region.attributes('tabindex')).toBe('0')
    })
  })

  describe('the cap', () => {
    it('says "200 of 3.001" when the API sent only the newest 200 of 3.001', () => {
      const w = mountList({ rows: bulk(200), totalCount: 3001 })
      expect(lines(w)).toHaveLength(200)
      expect(w.find('[data-test="capped"]').text()).toBe('Εμφανίζονται οι 200 πιο πρόσφατες από 3.001')
    })

    it('says nothing when the list is the whole story, at any length, including exactly 200', () => {
      expect(mountList({ rows: bulk(200), totalCount: 200 }).find('[data-test="capped"]').exists()).toBe(false)
      expect(mountList().find('[data-test="capped"]').exists()).toBe(false)
    })

    it('says so for a list one short of whole', () => {
      const w = mountList({ rows: bulk(5), totalCount: 6 })
      expect(w.find('[data-test="capped"]').text()).toBe('Εμφανίζονται οι 5 πιο πρόσφατες από 6')
    })

    it('is a visible line, not a tooltip', () => {
      const w = mountList({ rows: bulk(200), totalCount: 3001 })
      expect(w.find('[data-test="capped"]').attributes('title')).toBeUndefined()
      expect(w.find('[data-test="capped"]').element.tagName).toBe('P')
    })
  })

  describe('when there is nothing to list', () => {
    it('renders the empty state, with no chips, no rows and no cap notice', () => {
      const w = mountList({ rows: [], reasons: [], otherCount: 0, totalCount: 0, summary: '0 είδη · €0,00' })
      expect(w.find('[data-test="empty"]').text()).toBe('Καμία ακύρωση σε αυτή την περίοδο')
      expect(lines(w)).toHaveLength(0)
      expect(chips(w)).toHaveLength(0)
      expect(w.find('[data-test="capped"]').exists()).toBe(false)
      expect(w.find('[data-test="summary"]').text()).toBe('0 είδη · €0,00')
    })
  })
})
