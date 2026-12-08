import { describe, it, expect, vi } from 'vitest'
import { drawBill, mergeLines, ticketsFor } from './billTicket.js'
import { twoFamilyOrder, orderFixture, line, iso } from './fixtures.js'

const nb = (s) => String(s).replace(/ /g, ' ')
const lines = (ticket) => ticket.blocks.flatMap((b) => b.lines)

describe('billTicket.mergeLines', () => {
  it('merges per item + unit price in first-appearance order, summing quantities and server totals', () => {
    const merged = mergeLines([
      line(1, 'Κρασί', { itemId: 9, unit: 450, quantity: 1, total: 450 }),
      line(2, 'Ψωμί', { itemId: 8, unit: 200, quantity: 1, total: 200 }),
      line(3, 'Κρασί', { itemId: 9, unit: 450, quantity: 2, total: 700 }), // discounted: the server's total is kept
      line(4, 'Κρασί', { itemId: 9, unit: 500, quantity: 1, total: 500 }), // another price: its own row
    ])
    expect(merged).toEqual([
      { qty: 3, name: 'Κρασί', total: 1150 },
      { qty: 1, name: 'Ψωμί', total: 200 },
      { qty: 1, name: 'Κρασί', total: 500 },
    ])
  })
})

describe('billTicket.ticketsFor: one ticket', () => {
  it('the whole table, cancelled and zero-priced lines skipped, totals from the payload', () => {
    const [t] = ticketsFor(twoFamilyOrder(), { mode: 'one', groupByFamily: false, showPayments: false })
    expect(t.title).toBe('Τραπέζι 5')
    expect(t.guestsLine).toBe('3 ενήλικες · 1 παιδί')
    expect(t.date).toBe('8 Δεκ 2026')
    expect(t.time).toBe('21:15')
    expect(t.waiter).toBe('Μαρία Παπαδάκη')
    expect(t.blocks).toHaveLength(1)
    expect(t.blocks[0].heading).toBeNull()
    expect(lines(t)).toEqual([
      { qty: 1, name: 'Κοτόπουλο σχάρας', total: 1300 },
      { qty: 3, name: 'Κρασί χύμα', total: 1350 },
      { qty: 2, name: 'Ψωμί & ντιπ', total: 900 },
      { qty: 1, name: 'Γλυκό ημέρας', total: 500 },
    ])
    expect(t.total).toBe(4050)
    expect(t.payments).toEqual([])
    expect(t.toPay).toBeNull()
    expect(t.footer).toEqual(['Ευχαριστούμε', 'Δεν αποτελεί απόδειξη'])
  })

  it('grouped by family: a heading and a subtotal (the payload\'s family total) under each', () => {
    const [t] = ticketsFor(twoFamilyOrder(), { mode: 'one', groupByFamily: true, showPayments: false })
    expect(t.blocks.map((b) => b.heading)).toEqual(['Οικογένεια A', 'Οικογένεια B'])
    expect(t.blocks.map((b) => b.subtotal)).toEqual([2650, 1400])
    expect(t.blocks[0].subtotalLabel).toBe('Σύνολο οικογένειας A')
    expect(t.blocks[0].lines.map((l) => l.qty)).toEqual([1, 3])
  })

  it('a single family is never grouped', () => {
    const [t] = ticketsFor(orderFixture(), { mode: 'one', groupByFamily: true, showPayments: false })
    expect(t.blocks).toHaveLength(1)
    expect(t.blocks[0].heading).toBeNull()
  })

  it('payments shown: every table payment, then TO PAY = the table due', () => {
    const [t] = ticketsFor(twoFamilyOrder(), { mode: 'one', showPayments: true })
    expect(t.payments).toEqual([
      { label: 'Κάρτα', time: '21:04', amount: 2000 },
      { label: 'Μετρητά', time: '21:06', amount: 650 },
    ])
    expect(t.toPay).toBe(1400)
  })

  it('PAID IN FULL: a due at or below zero', () => {
    const [t] = ticketsFor(twoFamilyOrder({ due: 0, paid: 4050 }), { mode: 'one', showPayments: true })
    expect(t.toPay).toBe(0)
  })
})

describe('billTicket.ticketsFor: per family', () => {
  it('one ticket per chosen family, in the table\'s order, with only that family\'s lines and payments', () => {
    const tickets = ticketsFor(twoFamilyOrder(), { mode: 'family', familyNs: [2, 1], showPayments: true })
    expect(tickets.map((t) => t.title)).toEqual(['Τραπέζι 5 · Οικογένεια A', 'Τραπέζι 5 · Οικογένεια B'])
    const [a, b] = tickets
    expect(a.guestsLine).toBe('')
    expect(lines(a)).toEqual([{ qty: 1, name: 'Κοτόπουλο σχάρας', total: 1300 }, { qty: 3, name: 'Κρασί χύμα', total: 1350 }])
    expect(a.total).toBe(2650)
    expect(a.payments.map((p) => p.amount)).toEqual([2000, 650])
    expect(a.toPay).toBe(0) // PAID IN FULL
    expect(lines(b)).toEqual([{ qty: 2, name: 'Ψωμί & ντιπ', total: 900 }, { qty: 1, name: 'Γλυκό ημέρας', total: 500 }])
    expect(b.total).toBe(1400)
    expect(b.payments).toEqual([])
    expect(b.toPay).toBeNull() // nothing paid, nothing settled: the block would only repeat the total
  })

  it('a family settled by table money says so (its due from the payload), with no payments of its own', () => {
    const o = twoFamilyOrder({ families: [{ n: 1, label: 'A', total: 2650, paid: 2650, due: 0, itemCount: 5 }, { n: 2, label: 'B', total: 1400, paid: 0, due: 0, itemCount: 3 }] })
    const [b] = ticketsFor(o, { mode: 'family', familyNs: [2], showPayments: true })
    expect(b.payments).toEqual([])
    expect(b.toPay).toBe(0)
  })

  it('a family left out is not printed', () => {
    expect(ticketsFor(twoFamilyOrder(), { mode: 'family', familyNs: [] })).toEqual([])
  })
})

describe('billTicket.drawBill', () => {
  function fakeCtx() {
    const texts = []
    return {
      texts,
      canvas: { height: 100 },
      measureText: (s) => ({ width: String(s).length * 12 }),
      fillText: vi.fn((s) => texts.push(nb(s))),
      fillRect: vi.fn(),
      beginPath: vi.fn(), moveTo: vi.fn(), lineTo: vi.fn(), stroke: vi.fn(),
    }
  }

  it('paints the site name, the heading, every line, the total, payments, the balance and the footer; grows the canvas', () => {
    const ctx = fakeCtx()
    const [model] = ticketsFor(twoFamilyOrder(), { mode: 'one', groupByFamily: true, showPayments: true })
    const height = drawBill(ctx, model, { siteName: 'Ταβέρνα Δοκιμή' })
    expect(height).toBeGreaterThan(400)
    expect(ctx.canvas.height).toBeGreaterThanOrEqual(height)
    expect(ctx.texts).toEqual(expect.arrayContaining([
      'Ταβέρνα Δοκιμή', 'ΛΟΓΑΡΙΑΣΜΟΣ', 'Τραπέζι 5', 'Οικογένεια A', '3×', 'Κρασί χύμα', '13,50 €',
      'ΣΥΝΟΛΟ', '40,50 €', 'ΠΛΗΡΩΘΗΚΕ · Κάρτα 21:04', '−20,00 €', 'ΥΠΟΛΟΙΠΟ', '14,00 €', 'Ευχαριστούμε', 'Δεν αποτελεί απόδειξη',
    ]))
  })

  it('a settled ticket reads ΕΞΟΦΛΗΘΗΚΕ', () => {
    const ctx = fakeCtx()
    const [model] = ticketsFor(twoFamilyOrder(), { mode: 'family', familyNs: [1], showPayments: true })
    drawBill(ctx, model)
    expect(ctx.texts).toContain('ΕΞΟΦΛΗΘΗΚΕ')
    expect(ctx.texts).not.toContain('ΥΠΟΛΟΙΠΟ')
  })
})

it('the date is the payload\'s Athens day, not the device\'s', () => {
  const [t] = ticketsFor(twoFamilyOrder({ serverNow: iso(23, 30).replace('2026-12-08', '2026-12-31') }), { mode: 'one' })
  expect(t.date).toBe('31 Δεκ 2026')
})
