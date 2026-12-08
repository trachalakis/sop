import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import PaymentView from './PaymentView.vue'
import { boardFixture, orderFixture, twoFamilyOrder } from './fixtures.js'

const nb = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const all = (w, id) => w.findAll(`[data-testid="${id}"]`)
/** The text of an element's leaf elements joined by spaces (cells sit side by side without whitespace). */
const leaves = (el) => nb([...(el.element || el).querySelectorAll('*')].filter((e) => !e.children.length && e.textContent.trim()).map((e) => e.textContent).join(' '))

let mounted
function open(order = twoFamilyOrder(), extra = {}) {
  const props = {
    order,
    board: boardFixture(),
    write: vi.fn(async () => ({ ok: true, data: order })),
    printBill: vi.fn(async () => ({ queued: 1, failed: 0 })),
    closeTable: vi.fn(async () => ({ ok: true })),
    ...extra,
  }
  mounted = mount(PaymentView, { props, attachTo: document.body })
  return mounted
}
afterEach(() => { mounted?.unmount(); window.localStorage.clear() })

describe('PaymentView: header and tabs', () => {
  it('kicker, title and the three payload figures', () => {
    const w = open()
    expect(nb(tid(w, 'pay-kicker').text())).toBe('Τραπέζι 5 · 3 ενήλικες · 1 παιδί')
    expect(nb(tid(w, 'fig-total').text())).toBe('40,50 €')
    expect(nb(tid(w, 'fig-paid').text())).toBe('26,50 €')
    expect(nb(tid(w, 'fig-due').text())).toBe('14,00 €')
  })

  it('an over-paid table says how much to give back', () => {
    const w = open(twoFamilyOrder({ paid: 4550, due: -500 }))
    expect(leaves(tid(w, 'fig-due').element.parentElement)).toBe('Να επιστραφούν 5,00 €')
  })

  it('several families open on By family (with the count); a single family on Whole table', () => {
    const w = open()
    expect(tid(w, 'tab-family').attributes('aria-selected')).toBe('true')
    expect(nb(tid(w, 'tab-family').text())).toBe('Ανά οικογένεια · 2')
    const v = open(orderFixture())
    expect(tid(v, 'tab-whole').attributes('aria-selected')).toBe('true')
    expect(tid(v, 'whole-card').exists()).toBe(true)
  })

  it('the tablet adds the seated time, and an idle hint in the right-hand panel', () => {
    const w = open(twoFamilyOrder(), { wide: true })
    expect(nb(tid(w, 'pay-kicker').text())).toBe('Τραπέζι 5 · 3 ενήλικες · 1 παιδί · κάθισαν 20:05')
    expect(tid(w, 'pay-idle').text()).toContain('Διαλέξτε λογαριασμό για πληρωμή')
  })
})

describe('PaymentView: by family', () => {
  it('cards from the payload: chips Paid / Due / Empty, sub-lines, Pay only where something is due', () => {
    const o = twoFamilyOrder()
    o.families = [...o.families, { n: 3, label: 'C', total: 0, paid: 0, due: 0, itemCount: 0 }]
    const w = open(o)
    const cards = all(w, 'family-card')
    expect(cards).toHaveLength(3)
    expect(all(w, 'family-chip').map((c) => nb(c.text()))).toEqual(['Πληρώθηκε', 'Μένουν 14,00 €', 'Κενή'])
    expect(all(w, 'family-sub').map((c) => nb(c.text()))).toEqual(['5 είδη · Κάρτα 20,00 €, Μετρητά 6,50 €', '3 είδη', 'Δεν υπάρχουν είδη ακόμα'])
    expect(cards[0].find('[data-testid="family-pay"]').exists()).toBe(false)
    expect(cards[0].find('[data-testid="family-receipt"]').exists()).toBe(true)
    expect(nb(cards[1].find('[data-testid="family-pay"]').text())).toBe('Πληρωμή 14,00 €')
    expect(cards[2].find('[data-testid="family-pay"]').exists()).toBe(false)
    expect(cards[2].find('[data-testid="family-receipt"]').exists()).toBe(false)
  })

  it('part paid reads "paid so far" (what is settled); a family settled by table money says so', () => {
    const o = twoFamilyOrder({ families: [{ n: 1, label: 'A', total: 2650, paid: 0, due: 0, itemCount: 5 }, { n: 2, label: 'B', total: 1400, paid: 400, due: 1000, itemCount: 3 }], payments: [] })
    const w = open(o)
    expect(all(w, 'family-sub').map((c) => nb(c.text()))).toEqual(['5 είδη · πληρώθηκε με το τραπέζι', '3 είδη · πληρώθηκαν 4,00 € μέχρι τώρα'])
  })

  it('Items expands that family\'s live lines', async () => {
    const w = open()
    const card = all(w, 'family-card')[0]
    await card.find('[data-testid="family-items"]').trigger('click')
    expect(card.find('[data-testid="family-items"]').attributes('aria-expanded')).toBe('true')
    expect(card.find('[data-testid="family-lines"]').findAll('.ord-pv__item').map(leaves)).toEqual([
      '1× Κοτόπουλο σχάρας 13,00 €', '1× Κρασί χύμα 4,50 €', '1× Νερό 1L 0,00 €', '2× Κρασί χύμα 9,00 €',
    ])
  })

  it('"Pay everything remaining" only when more than one family owes', () => {
    expect(tid(open(), 'pay-all').exists()).toBe(false)
    const o = twoFamilyOrder({ due: 3000, families: [{ n: 1, label: 'A', total: 2650, paid: 1050, due: 1600, itemCount: 5 }, { n: 2, label: 'B', total: 1400, paid: 0, due: 1400, itemCount: 3 }] })
    const w = open(o)
    expect(nb(tid(w, 'pay-all').text())).toBe('Πληρωμή όλου του υπολοίπου · 30,00 €')
  })

  it('a family Pay opens the sheet for that family\'s due', async () => {
    const w = open()
    await tid(w, 'family-pay').trigger('click')
    expect(nb(tid(w, 'sheet-kicker').text())).toBe('Οικογένεια B · χρωστά 14,00 €')
  })

  it('Print receipt queues that family\'s ticket with its payments, on the bill printer', async () => {
    const printBill = vi.fn(async () => ({ queued: 1, failed: 0 }))
    const w = open(twoFamilyOrder(), { printBill })
    await tid(w, 'family-receipt').trigger('click')
    await flushPromises()
    const [models, opts] = printBill.mock.calls[0]
    expect(models.map((m) => m.title)).toEqual(['Τραπέζι 5 · Οικογένεια A'])
    expect(models[0].payments).toHaveLength(2)
    expect(opts).toEqual({ printerId: 2, copies: 1 })
    expect(opts.onFirstQueued).toBeUndefined()
    expect(w.emitted('toast')[0][0]).toEqual({ text: 'Η απόδειξη της οικογένειας A μπήκε στην ουρά εκτύπωσης', tone: 'info' })
  })
})

describe('PaymentView: whole table and the even split', () => {
  const whole = async (o = orderFixture()) => {
    const w = open(o)
    if (tid(w, 'tab-whole').attributes('aria-selected') !== 'true') await tid(w, 'tab-whole').trigger('click')
    return w
  }

  it('Pay the due; "Split evenly" is one tap to a two-way split', async () => {
    const w = await whole()
    expect(nb(tid(w, 'pay-table').text())).toBe('Πληρωμή 54,00 €')
    expect(all(w, 'share-row')).toHaveLength(0)
    await tid(w, 'split-start').trigger('click')
    expect(all(w, 'share-amount').map((s) => nb(s.text()))).toEqual(['27,00 €', '27,00 €'])
    expect(nb(tid(w, 'split-count').text())).toBe('2 άτομα')
    expect(tid(w, 'split-less').attributes('disabled')).toBeDefined()
    await tid(w, 'split-more').trigger('click')
    expect(all(w, 'share-amount').map((s) => nb(s.text()))).toEqual(['18,00 €', '18,00 €', '18,00 €'])
  })

  it('the first share of a fresh split sends {index, count} with the calculator amount', async () => {
    const o = orderFixture({ due: 1000 })
    const write = vi.fn(async () => ({ ok: true, data: { ...o, paymentId: 9, change: null } }))
    const w = open(o, { write })
    await tid(w, 'split-start').trigger('click')
    await tid(w, 'split-more').trigger('click') // 3 ways: 333, 333, 334
    await all(w, 'share-pay')[2].trigger('click')
    expect(nb(tid(w, 'sheet-kicker').text())).toBe('Μερίδιο 3 από 3 · χρωστά 3,34 €')
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('post', '/orders/7/payments', { amount: 334, method: 'card', expectedDue: 1000, share: { index: 3, count: 3 } })
  })

  it('an active split locks the stepper and drives the rows; paid shares read Paid', async () => {
    const o = orderFixture({ due: 3600, split: { count: 3, base: 5400, shares: [1800, 1800, 1800], paidIndexes: [1] } })
    const w = await whole(o)
    expect(tid(w, 'split-start').exists()).toBe(false)
    expect(nb(tid(w, 'split-count').text())).toBe('3 άτομα')
    expect(tid(w, 'split-less').attributes('disabled')).toBeDefined()
    expect(tid(w, 'split-more').attributes('disabled')).toBeDefined()
    const rows = all(w, 'share-row')
    expect(rows).toHaveLength(3)
    expect(rows[0].find('[data-testid="share-paid"]').exists()).toBe(true)
    expect(rows[0].find('[data-testid="share-pay"]').exists()).toBe(false)
    expect(nb(tid(w, 'split-note').text())).toBe('54,00 € μοιρασμένα σε 3. Ο αριθμός ατόμων αλλάζει ξανά όταν πληρωθούν αυτά τα μερίδια ή αλλάξει ο λογαριασμός.')
    await rows[1].find('[data-testid="share-pay"]').trigger('click')
    expect(nb(tid(w, 'sheet-kicker').text())).toBe('Μερίδιο 2 από 3 · χρωστά 18,00 €')
  })

  it('a paid-up table reads "Paid in full" and offers no Pay', async () => {
    const w = await whole(orderFixture({ paid: 8400, due: 0 }))
    expect(tid(w, 'pay-table').exists()).toBe(false)
    expect(tid(w, 'paid-in-full').exists()).toBe(true)
  })
})

describe('PaymentView: after a payment', () => {
  it('a 409 changed closes the sheet, toasts and asks for a re-read', async () => {
    const write = vi.fn(async () => ({ ok: false, status: 409, code: 'changed', message: 'x', fields: {} }))
    const w = open(twoFamilyOrder(), { write })
    await tid(w, 'family-pay').trigger('click')
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await flushPromises()
    expect(tid(w, 'pay-sheet').exists()).toBe(false)
    expect(w.emitted('refresh')).toHaveLength(1)
    expect(w.emitted('toast')[0][0].text).toBe('Ο λογαριασμός άλλαξε στο μεταξύ — δείτε τον ξανά πριν πληρώσετε.')
  })

  it('done: the change to give back, what is still due, and the receipt queued (a family ticket)', async () => {
    const before = twoFamilyOrder()
    const after = twoFamilyOrder({ paid: 3650, due: 400 })
    const write = vi.fn(async () => ({ ok: true, data: { ...after, paymentId: 9, change: 1000 } }))
    const printBill = vi.fn(async () => ({ queued: 1, failed: 0 }))
    const w = open(before, { write, printBill })
    await tid(w, 'family-pay').trigger('click')
    await tid(w, 'toggle-partial').trigger('click')
    await tid(w, 'amount-input').setValue('10')
    await w.findAll('[data-testid="tender"]')[2].trigger('click') // 20 €
    await tid(w, 'sheet-confirm').trigger('click')
    await w.setProps({ order: after }) // the app applies the write's answer
    await flushPromises()
    expect(nb(tid(w, 'done-title').text())).toBe('Η οικογένεια B πλήρωσε 10,00 €')
    expect(nb(tid(w, 'done-text').text())).toBe('Δώστε ρέστα 10,00 €. Μένουν 4,00 € για το τραπέζι 5. Η απόδειξη μπήκε στην ουρά εκτύπωσης.')
    expect(tid(w, 'done-close').exists()).toBe(false)
    expect(nb(tid(w, 'done-back').text())).toBe('Πίσω στους λογαριασμούς')
    const [models] = printBill.mock.calls[0]
    expect(models.map((m) => m.title)).toEqual(['Τραπέζι 5 · Οικογένεια B'])
  })

  it('done at paid in full: no change line, Close and "Stay"; no receipt asked → no print', async () => {
    const after = twoFamilyOrder({ paid: 4050, due: 0 })
    const write = vi.fn(async () => ({ ok: true, data: { ...after, paymentId: 9, change: null } }))
    const printBill = vi.fn()
    const closeTable = vi.fn(async () => ({ ok: true }))
    const w = open(twoFamilyOrder(), { write, printBill, closeTable })
    await tid(w, 'tab-whole').trigger('click')
    await tid(w, 'pay-table').trigger('click')
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'receipt-none').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await w.setProps({ order: after })
    await flushPromises()
    expect(nb(tid(w, 'done-title').text())).toBe('Το τραπέζι 5 πλήρωσε 14,00 €')
    expect(nb(tid(w, 'done-text').text())).toBe('Το τραπέζι 5 εξοφλήθηκε.')
    expect(printBill).not.toHaveBeenCalled()
    expect(nb(tid(w, 'done-back').text())).toBe('Παραμονή σε αυτό το τραπέζι')
    await tid(w, 'done-close').trigger('click')
    expect(closeTable).toHaveBeenCalledTimes(1)
  })

  it('a receipt with no bill printer says so; the payment stands', async () => {
    const write = vi.fn(async () => ({ ok: true, data: { ...twoFamilyOrder(), paymentId: 9, change: null } }))
    const printBill = vi.fn()
    const w = open(twoFamilyOrder(), { write, printBill, board: boardFixture({ printers: [{ id: 1, name: 'Κουζίνα', isReceiptPrinter: false }] }) })
    await tid(w, 'family-pay').trigger('click')
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await flushPromises()
    expect(printBill).not.toHaveBeenCalled()
    expect(tid(w, 'done-text').text()).toContain('Δεν υπάρχει εκτυπωτής λογαριασμών')
  })
})

describe('PaymentView: payments so far and closing', () => {
  it('lists payments with who and when; empty copy', () => {
    const w = open()
    expect(all(w, 'payment').map(leaves)).toEqual(['Κάρτα · Οικογένεια A 21:04 20,00 €', 'Μετρητά · Οικογένεια A 21:06 6,50 €'])
    expect(tid(open(twoFamilyOrder({ payments: [], paid: 0 })), 'no-payments').text()).toBe('Δεν έχει πληρωθεί τίποτα ακόμα.')
  })

  it('remove asks first, then DELETEs; Keep backs out', async () => {
    const write = vi.fn(async () => ({ ok: true, data: twoFamilyOrder() }))
    const w = open(twoFamilyOrder(), { write })
    expect(tid(w, 'remove-payment').attributes('aria-label')).toBe('Αφαίρεση αυτής της πληρωμής')
    await tid(w, 'remove-payment').trigger('click')
    expect(nb(tid(w, 'remove-ask').text())).toBe('Να αφαιρεθεί αυτή η πληρωμή των 20,00 €;')
    await tid(w, 'remove-no').trigger('click')
    expect(tid(w, 'remove-ask').exists()).toBe(false)
    expect(write).not.toHaveBeenCalled()
    await tid(w, 'remove-payment').trigger('click')
    await tid(w, 'remove-yes').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('delete', '/payments/71')
  })

  it('the close link only once nothing is owed (also an empty table)', () => {
    expect(tid(open(), 'close-link').exists()).toBe(false)
    expect(nb(tid(open(twoFamilyOrder({ due: 0, paid: 4050 })), 'close-link').text())).toBe('Κλείσιμο τραπεζιού 5 · ελεύθερο για τους επόμενους')
    expect(tid(open(orderFixture({ total: 0, paid: 0, due: 0, payments: [] })), 'close-link').exists()).toBe(true)
  })

  it('a refused close is said inline', async () => {
    const closeTable = vi.fn(async () => ({ ok: false, message: 'Υπάρχουν 2 είδη σε αναμονή — στείλτε τα ή ακυρώστε τα πριν κλείσετε το τραπέζι.' }))
    const w = open(twoFamilyOrder({ due: 0, paid: 4050 }), { closeTable })
    await tid(w, 'close-link').trigger('click')
    await flushPromises()
    expect(tid(w, 'close-error').text()).toBe('Υπάρχουν 2 είδη σε αναμονή — στείλτε τα ή ακυρώστε τα πριν κλείσετε το τραπέζι.')
  })
})
