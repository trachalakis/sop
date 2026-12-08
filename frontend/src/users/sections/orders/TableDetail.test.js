import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import TableDetail from './TableDetail.vue'
import { orderFixture, line, iso } from './fixtures.js'

const open = (order = orderFixture(), extra = {}) => mount(TableDetail, { props: { order, ...extra } })
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const lines = (w) => w.findAll('[data-testid="line"]')
const norm = (s) => s.replace(/\s+/g, ' ').trim()

describe('TableDetail', () => {
  it('header: seated time and elapsed from serverNow, the table name as a button, rounds and items', () => {
    const w = open()
    expect(tid(w, 'kicker').text()).toBe('κάθισαν 20:05 · 1ω 10λ')
    expect(tid(w, 'move-table').text()).toBe('Τραπέζι 7')
    expect(tid(w, 'order-count').text()).toBe('2 γύροι · 13 είδη')
    expect(tid(w, 'booking').exists()).toBe(false)
    expect(tid(w, 'chips').exists()).toBe(false) // phone
  })

  it('shows the linked booking', () => {
    const w = open(orderFixture({ reservation: { id: 5, name: 'Παππάς', time: '21:00' } }))
    expect(tid(w, 'booking').text()).toBe('Κράτηση: Παππάς · 21:00')
  })

  it('the held banner lists held lines and since when; Fire all emits every held id', async () => {
    const w = open()
    expect(tid(w, 'held-banner').text()).toContain('4 είδη σε αναμονή')
    expect(tid(w, 'held-list').text()).toBe('2× Γλυκό ημέρας · 2× Παγωτό, δύο μπάλες · από 20:48')
    await tid(w, 'fire-all').trigger('click')
    expect(w.emitted('fire')[0]).toEqual([[7, 8]])
  })

  it('a per-line Fire emits that line only', async () => {
    const w = open()
    const fires = w.findAll('[data-testid="fire"]')
    expect(fires).toHaveLength(2)
    expect(fires[0].attributes('aria-label')).toBe('Στείλε τώρα 2 Γλυκό ημέρας')
    await fires[1].trigger('click')
    expect(w.emitted('fire')[0]).toEqual([[8]])
  })

  it('a wholly cancelled line: struck, its original count, the cancelled pill, no pencil', () => {
    const w = open()
    const ln = lines(w)[3]
    expect(ln.classes()).toContain('ord-line--off')
    expect(ln.find('.ord-line__qty').text()).toBe('1×')
    expect(ln.find('[data-testid="cancelled-pill"]').text()).toBe('Ακυρώθηκε · Άργησε πολύ · Μαρία 20:40')
    expect(norm(ln.find('.ord-line__total').text())).toMatch(/^9,50\s?€$/)
    expect(ln.find('[data-testid="change-line"]').exists()).toBe(false)
  })

  it('a partly cancelled line: live quantity, a muted note, a pencil', () => {
    const w = open()
    const ln = lines(w)[2]
    expect(ln.classes()).not.toContain('ord-line--off')
    expect(ln.find('[data-testid="part-cancelled"]').text()).toBe('1 ακυρώθηκε · Λάθος παραγγελία')
    expect(ln.find('[data-testid="change-line"]').exists()).toBe(true)
  })

  it('options and note under the name; discount and on-the-house notes; no pill on a plain sent line', () => {
    const w = open()
    expect(lines(w)[1].find('[data-testid="line-sub"]').text()).toBe('Χωρίς κρεμμύδι, σάλτσα στο πλάι')
    expect(lines(w)[1].find('.ord-pill').exists()).toBe(false)
    expect(norm(lines(w)[4].find('[data-testid="discount"]').text())).toMatch(/^έκπτωση −2,00\s?€$/)
    expect(lines(w)[5].find('[data-testid="discount"]').text()).toBe('κέρασμα')
  })

  it('the pencil emits change-line with the line and its round', async () => {
    const w = open()
    await lines(w)[0].find('[data-testid="change-line"]').trigger('click')
    expect(w.emitted('change-line')[0][0].id).toBe(1)
    expect(w.emitted('change-line')[0][1]).toEqual({ id: 31, number: 1, sentAt: '2026-12-08T20:12:00+02:00' })
  })

  it('round headers and the round note; a number-0 round has no header', () => {
    const base = orderFixture()
    const w = open({ ...base, rounds: [{ id: 0, number: 0, sentAt: iso(20, 5), by: null, note: '', lines: [line(99, 'Παλιό')] }, ...base.rounds] })
    const rounds = w.findAll('[data-testid="round"]')
    expect(rounds[0].find('.ord-round__head').exists()).toBe(false)
    expect(rounds[1].find('.ord-round__title').text()).toBe('Γύρος 1')
    expect(rounds[1].find('.ord-round__time').text()).toBe('στάλθηκε 20:12 · Μαρία')
    expect(rounds[2].find('[data-testid="round-note"]').text()).toBe('μετά το κυρίως')
    expect(tid(w, 'order-count').text()).toBe('2 γύροι · 13 είδη')
  })

  it('payment card: total, paid, still to pay, the list', () => {
    const w = open()
    expect(norm(tid(w, 'pay-total').text())).toMatch(/^84,00\s?€$/)
    expect(norm(tid(w, 'pay-paid').text())).toMatch(/^30,00\s?€$/)
    expect(norm(tid(w, 'pay-due').text())).toMatch(/^54,00\s?€$/)
    const rows = w.findAll('[data-testid="payment-row"]')
    expect(rows).toHaveLength(2)
    expect(norm(rows[0].text())).toMatch(/^Κάρτα\s?21:14\s?20,00\s?€$/)
    expect(norm(rows[1].text())).toContain('Οικογένεια A')
  })

  it('a negative due says how much to give back', () => {
    const w = open(orderFixture({ total: 2000, paid: 2500, due: -500 }))
    expect(tid(w, 'pay-due').exists()).toBe(false)
    expect(norm(tid(w, 'pay-back').text())).toMatch(/^5,00\s?€$/)
    expect(w.text()).toContain('Να επιστραφούν')
  })

  it('toolbar and table name are events', async () => {
    const w = open()
    await tid(w, 'add-items').trigger('click')
    await tid(w, 'take-payment').trigger('click')
    await tid(w, 'print-bill').trigger('click')
    expect(w.emitted('view')).toEqual([['menu'], ['pay'], ['bill']])
    await tid(w, 'move-table').trigger('click')
    expect(w.emitted('move-table')).toHaveLength(1)
  })

  it('guests: emits the new pair; the minus that would leave nobody is disabled', async () => {
    const w = open(orderFixture({ adults: 1, children: 0 }))
    expect(w.find('[data-testid="counter-adults"] [data-testid="less"]').attributes('disabled')).toBeDefined()
    await w.find('[data-testid="counter-children"] [data-testid="more"]').trigger('click')
    expect(w.emitted('guests')[0]).toEqual([{ adults: 1, children: 1 }])
  })

  it('tablet: the status chips row', () => {
    const w = open(orderFixture(), { wide: true })
    const chips = w.findAll('.ord-chip').map((c) => c.text())
    expect(chips).toEqual(['Παρήγγειλαν', 'Πληρώθηκε μέρος', '4 είδη σε αναμονή'])
    expect(tid(w, 'back').exists()).toBe(false)
  })

  it('lists the tickets that did not reach the queue; Print again retries that one; reprint emits the round', async () => {
    const retry = vi.fn()
    const w = open(orderFixture(), { printFailures: [{ id: 1, printerName: 'Κουζίνα', busy: false, retry }] })
    expect(tid(w, 'print-failures').text()).toContain('Εκτυπωτής Κουζίνα')
    await tid(w, 'print-again').trigger('click')
    expect(retry).toHaveBeenCalledTimes(1)
    await tid(w, 'print-dismiss').trigger('click')
    expect(w.emitted('dismiss-failure')[0]).toEqual([1])
    await w.findAll('[data-testid="reprint"]')[0].trigger('click')
    expect(w.emitted('reprint')[0]).toEqual([31])
    expect(tid(open(), 'print-failures').exists()).toBe(false)
  })
})

describe('TableDetail: close the table', () => {
  it('a Close table action appears only once nothing is owed (an empty table too)', () => {
    const closeTable = vi.fn()
    expect(tid(open(orderFixture(), { closeTable }), 'close-table').exists()).toBe(false)
    expect(tid(open(orderFixture({ paid: 8400, due: 0 }), { closeTable }), 'close-table').text()).toBe('Κλείσιμο τραπεζιού')
    expect(tid(open(orderFixture({ total: 0, paid: 0, due: 0, rounds: [], payments: [] }), { closeTable }), 'close-table').exists()).toBe(true)
    expect(tid(open(orderFixture({ paid: 8400, due: 0 })), 'close-table').exists()).toBe(false) // nothing wired
  })

  it('calls the close and shows a refusal inline', async () => {
    const closeTable = vi.fn(async () => ({ ok: false, message: 'Υπάρχει 1 είδος σε αναμονή — στείλτε το ή ακυρώστε το πριν κλείσετε το τραπέζι.' }))
    const w = open(orderFixture({ paid: 8400, due: 0 }), { closeTable })
    await tid(w, 'close-table').trigger('click')
    await flushPromises()
    expect(closeTable).toHaveBeenCalledTimes(1)
    expect(tid(w, 'close-error').text()).toBe('Υπάρχει 1 είδος σε αναμονή — στείλτε το ή ακυρώστε το πριν κλείσετε το τραπέζι.')
  })
})
