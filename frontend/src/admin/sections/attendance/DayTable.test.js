import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import DayTable from './DayTable.vue'
import { emptyPayload, payload, pastPayload, row } from './fixtures.js'

const mountTable = (p = payload()) => mount(DayTable, { props: { rows: p.rows, totals: p.totals } })
const rows = (w) => w.findAll('[data-test="row"]')
const cell = (row, name) => row.find(`[data-test="${name}"]`).text()
const flags = (r) => r.findAll('[data-test="flag"]').map((c) => c.text())

describe('DayTable', () => {
  it('prints one row per shift, in the order the payload gives', () => {
    const w = mountTable()
    expect(rows(w)).toHaveLength(5)
    expect(rows(w).map((r) => cell(r, 'name'))).toEqual(['Ελένη Μαρινάκη', 'Μαρία Παπαδάκη', 'Μαρία Παπαδάκη', 'Κώστας Αντωνίου', 'Νίκος Τζανάκης'])
  })

  it('shows in, out, hours and pay off the payload, in Greek', () => {
    const w = mountTable()
    const finished = rows(w)[3]
    expect(cell(finished, 'in')).toBe('11:30')
    expect(cell(finished, 'out')).toBe('15:40')
    expect(cell(finished, 'hours')).toBe('4ω 10λ')
    expect(cell(finished, 'pay')).toBe('€27,08')
    expect(cell(finished, 'rate')).toBe('€6,50/ώρα')
    expect(cell(finished, 'initials')).toBe('ΚΑ')
    expect(cell(finished, 'sub')).toBe('Σερβιτόρος')
  })

  it('draws a running shift with no check-out, hours counted so far and the pay it has accrued', () => {
    const run = rows(mountTable())[0]
    expect(cell(run, 'out')).toBe('—')
    expect(cell(run, 'hours')).toBe('11ω 38λ')
    expect(cell(run, 'pay')).toBe('€98,88')
  })

  it('labels the three statuses with their own chip', () => {
    const w = mountTable(pastPayload())
    // no_checkout first, then finished
    expect(cell(rows(w)[0], 'chip')).toBe('Χωρίς αποχώρηση')
    expect(rows(w)[0].find('[data-test="chip"]').classes()).toContain('is-missing')
    expect(cell(rows(w)[1], 'chip')).toBe('Ολοκληρώθηκε')
    expect(rows(w)[1].find('[data-test="chip"]').classes()).toContain('is-finished')
    const live = mountTable()
    expect(cell(rows(live)[0], 'chip')).toBe('Στη βάρδια')
    expect(rows(live)[0].find('[data-test="chip"]').classes()).toContain('is-running')
  })

  it('shows hours and pay as a dash for a shift nobody ended, and counts neither', () => {
    const w = mountTable(pastPayload())
    const forgotten = rows(w)[0]
    expect(cell(forgotten, 'out')).toBe('—')
    expect(cell(forgotten, 'hours')).toBe('—')
    expect(cell(forgotten, 'pay')).toBe('—')
    expect(forgotten.classes()).toContain('is-missing')
  })

  it('marks a check-out after midnight with +1', () => {
    const w = mountTable()
    expect(cell(rows(w)[4], 'out')).toBe('00:35 +1')
    expect(cell(rows(w)[3], 'out')).not.toContain('+1')
  })

  it('prints the split-shift sub-line and the day total on the rate line', () => {
    const w = mountTable()
    expect(cell(rows(w)[1], 'sub')).toBe('Σερβιτόρος · δεύτερη βάρδια')
    expect(cell(rows(w)[2], 'sub')).toBe('Σερβιτόρος · πρώτη βάρδια')
    expect(cell(rows(w)[1], 'rate')).toBe('€6,50/ώρα · €50,38 σήμερα')
    expect(cell(rows(w)[2], 'rate')).toBe('€6,50/ώρα · €50,38 σήμερα')
    expect(cell(rows(w)[0], 'rate')).toBe('€8,50/ώρα')
  })

  it('reads the totals row off totals, not off the rows', () => {
    const p = payload()
    p.totals = { ...p.totals, minutes: 1000, pay: 111.11 }
    const w = mountTable(p)
    expect(w.find('[data-test="total-label"]').text()).toBe('4 άτομα · 5 βάρδιες')
    expect(w.find('[data-test="total-hours"]').text()).toBe('16ω 40λ')
    expect(w.find('[data-test="total-pay"]').text()).toBe('€111,11')
    expect(w.find('[data-test="total-note"]').text()).toBe('περιλαμβάνει 2 ανοιχτές βάρδιες')
  })

  it('says what the totals leave out: a forgotten shift, or that everything is closed', () => {
    expect(mountTable(pastPayload()).find('[data-test="total-note"]').text()).toBe('1 βάρδια χωρίς αποχώρηση δεν μετράει')
    const closed = pastPayload()
    closed.totals = { ...closed.totals, missingCount: 0 }
    expect(mountTable(closed).find('[data-test="total-note"]').text()).toBe('όλες οι βάρδιες έχουν κλείσει')
  })

  it('counts the shifts in the header', () => {
    expect(mountTable().find('[data-test="rows-count"]').text()).toBe('5 βάρδιες')
  })

  it('shows the empty state, and no totals row, when nobody checked in', () => {
    const w = mountTable(emptyPayload())
    expect(rows(w)).toHaveLength(0)
    expect(w.find('[data-test="empty"]').text()).toContain('Κανείς δεν έκανε προσέλευση')
    expect(w.find('[data-test="total-label"]').exists()).toBe(false)
  })

  it('gives every shift row an edit and a delete control, labelled with the person and time', () => {
    const w = mountTable()
    expect(w.findAll('[data-test="edit"]')).toHaveLength(5)
    expect(w.findAll('[data-test="delete"]')).toHaveLength(5)
    const first = rows(w)[0]
    expect(first.find('[data-test="edit"]').attributes('aria-label')).toBe('Επεξεργασία · Ελένη Μαρινάκη 10:02')
    expect(first.find('[data-test="delete"]').attributes('aria-label')).toBe('Διαγραφή · Ελένη Μαρινάκη 10:02')
  })

  it('renders one amber chip per flag in the row, with the shared Timesheets copy', () => {
    const p = payload({
      rows: [
        row({ scanId: 1, flags: ['over12', 'multiple'] }),
        row({ scanId: 2, name: 'Clean Person', flags: [] }),
        row({ scanId: 3, name: 'Low Rate', flags: ['no_rate'] }),
      ],
    })
    const w = mountTable(p)
    expect(flags(rows(w)[0])).toEqual(['Πάνω από 12ω', 'Πολλαπλές βάρδιες'])
    expect(rows(w)[0].findAll('[data-test="flag"]')[0].classes()).toContain('bo-chip--amber')
    expect(flags(rows(w)[2])).toEqual(['Χωρίς ωρομίσθιο'])
  })

  it('shows no flag chip on a clean row', () => {
    const w = mountTable()
    // The live payload's first row (Ελένη, on shift) is clean; the split rows carry «Πολλαπλές βάρδιες».
    expect(flags(rows(w)[0])).toEqual([])
    expect(flags(rows(w)[1])).toEqual(['Πολλαπλές βάρδιες'])
  })

  it('reads each flag label off the payload string: under1 and wrong too', () => {
    const p = payload({ rows: [row({ scanId: 1, flags: ['under1'] }), row({ scanId: 2, flags: ['wrong'] })] })
    const w = mountTable(p)
    expect(flags(rows(w)[0])).toEqual(['Κάτω από 1ω'])
    expect(flags(rows(w)[1])).toEqual(['Λάθος καταγραφή'])
  })

  it('emits the row\'s scan id, and nothing else, when a control is used', async () => {
    const w = mountTable()
    await rows(w)[3].find('[data-test="edit"]').trigger('click')
    await rows(w)[4].find('[data-test="delete"]').trigger('click')
    expect(w.emitted('edit')).toEqual([[2]])
    expect(w.emitted('delete')).toEqual([[3]])
  })
})
