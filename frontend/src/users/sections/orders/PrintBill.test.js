import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import PrintBill from './PrintBill.vue'
import { boardFixture, orderFixture, twoFamilyOrder } from './fixtures.js'

const nb = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const all = (w, id) => w.findAll(`[data-testid="${id}"]`)
const printersBoard = () => boardFixture({ printers: [{ id: 1, name: 'Κουζίνα', isReceiptPrinter: false }, { id: 2, name: 'Receipts', isReceiptPrinter: true }, { id: 4, name: 'Ταμείο', isReceiptPrinter: true }] })

let mounted
function open(order = twoFamilyOrder(), extra = {}) {
  mounted = mount(PrintBill, {
    props: {
      order,
      board: printersBoard(),
      write: vi.fn(async () => ({ ok: true, data: order })),
      printBill: vi.fn(async (models, { copies, onFirstQueued }) => {
        if (onFirstQueued) onFirstQueued()
        return { queued: models.length * copies, failed: 0 }
      }),
      ...extra,
    },
    attachTo: document.body,
  })
  return mounted
}
afterEach(() => { mounted?.unmount(); vi.restoreAllMocks(); window.localStorage.clear() })
const label = (w) => nb(tid(w, 'bill-print').text())

describe('PrintBill: what to print', () => {
  it('header from the payload; per family by default when several families have items', () => {
    const w = open()
    expect(nb(tid(w, 'bill-kicker').text())).toBe('Τραπέζι 5 · σύνολο 40,50 € · πληρώθηκαν 26,50 €')
    expect(tid(w, 'mode-family').attributes('aria-selected')).toBe('true')
    expect(nb(tid(w, 'mode-family').text())).toBe('Ανά οικογένεια · 2')
    expect(all(w, 'family-row')).toHaveLength(2)
    expect(all(w, 'family-chip').map((c) => nb(c.text()))).toEqual(['Πληρώθηκε', 'Μένουν 14,00 €'])
    expect(tid(w, 'opt-group').exists()).toBe(false) // one-ticket option only
    expect(label(w)).toBe('Εκτύπωση 2 δελτίων · Receipts')
  })

  it('a single family: one ticket, no per-family tab, no grouping option', () => {
    const w = open(orderFixture())
    expect(tid(w, 'mode-family').exists()).toBe(false)
    expect(tid(w, 'opt-group').exists()).toBe(false)
    expect(label(w)).toBe('Εκτύπωση 1 δελτίου · Receipts')
  })

  it('ticks drive the ticket count × copies; none ticked disables Print and says why', async () => {
    const w = open()
    await tid(w, 'copies-more').trigger('click')
    expect(label(w)).toBe('Εκτύπωση 4 δελτίων · Receipts')
    await all(w, 'family-tick')[0].setValue(false)
    expect(label(w)).toBe('Εκτύπωση 2 δελτίων · Receipts')
    expect(nb(tid(w, 'toggle-all').text())).toBe('Επιλογή όλων')
    await tid(w, 'toggle-all').trigger('click')
    expect(label(w)).toBe('Εκτύπωση 4 δελτίων · Receipts')
    expect(nb(tid(w, 'toggle-all').text())).toBe('Καμία')
    await tid(w, 'toggle-all').trigger('click')
    expect(label(w)).toBe('Διαλέξτε οικογένεια για εκτύπωση')
    expect(tid(w, 'bill-print').attributes('disabled')).toBeDefined()
    expect(tid(w, 'no-tickets').text()).toBe('Διαλέξτε τουλάχιστον μία οικογένεια για εκτύπωση.')
  })

  it('copies stay within 1–3 (the steppers disable at the ends)', async () => {
    const w = open(orderFixture())
    expect(tid(w, 'copies-less').attributes('disabled')).toBeDefined()
    await tid(w, 'copies-more').trigger('click')
    await tid(w, 'copies-more').trigger('click')
    expect(tid(w, 'copies').text()).toBe('3')
    expect(tid(w, 'copies-more').attributes('disabled')).toBeDefined()
    expect(label(w)).toBe('Εκτύπωση 3 δελτίων · Receipts')
  })

  it('the preview pages through the tickets; one ticket shows the grouping option and family subtotals', async () => {
    const w = open()
    expect(nb(tid(w, 'pager').text())).toBe('Δελτίο 1 από 2')
    expect(nb(tid(w, 'ticket-title').text())).toBe('Τραπέζι 5 · Οικογένεια A')
    expect(tid(w, 'pager-prev').attributes('disabled')).toBeDefined()
    await tid(w, 'pager-next').trigger('click')
    expect(nb(tid(w, 'ticket-title').text())).toBe('Τραπέζι 5 · Οικογένεια B')
    await tid(w, 'mode-one').trigger('click')
    expect(tid(w, 'pager').exists()).toBe(false)
    expect(tid(w, 'opt-group').exists()).toBe(true)
    expect(all(w, 'ticket-subtotal')).toHaveLength(2)
    await tid(w, 'group-tick').setValue(false)
    expect(all(w, 'ticket-subtotal')).toHaveLength(0)
    expect(all(w, 'ticket-payment')).toHaveLength(2)
    await tid(w, 'payments-tick').setValue(false)
    expect(all(w, 'ticket-payment')).toHaveLength(0)
    expect(tid(w, 'ticket-topay').exists()).toBe(false)
  })
})

describe('PrintBill: printers', () => {
  it('receipt printers only, names only; the first is preselected; a pick is remembered', async () => {
    const w = open()
    expect(all(w, 'printer').map((p) => nb(p.text()))).toEqual(['Receipts', 'Ταμείο'])
    expect(all(w, 'printer')[0].attributes('aria-pressed')).toBe('true')
    await all(w, 'printer')[1].trigger('click')
    expect(label(w)).toBe('Εκτύπωση 2 δελτίων · Ταμείο')
    w.unmount()
    const v = open()
    expect(all(v, 'printer')[1].attributes('aria-pressed')).toBe('true')
  })

  it('storage that throws does not break the picker', () => {
    vi.spyOn(Storage.prototype, 'getItem').mockImplementation(() => { throw new Error('blocked') })
    const w = open()
    expect(all(w, 'printer')[0].attributes('aria-pressed')).toBe('true')
    expect(label(w)).toBe('Εκτύπωση 2 δελτίων · Receipts')
  })

  it('no receipt printer: an explanation and a disabled button that says why', () => {
    const w = open(twoFamilyOrder(), { board: boardFixture({ printers: [{ id: 1, name: 'Κουζίνα', isReceiptPrinter: false }] }) })
    expect(tid(w, 'no-printer').exists()).toBe(true)
    expect(label(w)).toBe('Δεν υπάρχει εκτυπωτής λογαριασμών')
    expect(tid(w, 'bill-print').attributes('disabled')).toBeDefined()
  })
})

describe('PrintBill: printing', () => {
  it('queues the tickets × copies to the chosen printer, stamps bill-printed once, and shows the done state', async () => {
    const write = vi.fn(async () => ({ ok: true, data: twoFamilyOrder() }))
    const printBill = vi.fn(async (models, { copies, onFirstQueued }) => {
      onFirstQueued()
      return { queued: models.length * copies, failed: 0 }
    })
    const w = open(twoFamilyOrder(), { write, printBill })
    await tid(w, 'copies-more').trigger('click')
    await tid(w, 'bill-print').trigger('click')
    await flushPromises()
    const [models, opts] = printBill.mock.calls[0]
    expect(models.map((m) => m.title)).toEqual(['Τραπέζι 5 · Οικογένεια A', 'Τραπέζι 5 · Οικογένεια B'])
    expect(opts.printerId).toBe(2)
    expect(opts.copies).toBe(2)
    expect(write).toHaveBeenCalledTimes(1)
    expect(write).toHaveBeenCalledWith('post', '/orders/5/bill-printed')
    expect(nb(tid(w, 'bill-done-title').text())).toBe('4 δελτία μπήκαν στην ουρά εκτύπωσης')
    expect(nb(tid(w, 'bill-done-text').text())).toBe('Χωριστοί λογαριασμοί για τις οικογένειες A και B, στον εκτυπωτή Receipts.')
    await tid(w, 'bill-take-payment').trigger('click')
    expect(w.emitted('view')).toEqual([['pay']])
    await tid(w, 'bill-back-table').trigger('click')
    expect(w.emitted('back')).toHaveLength(1)
    await tid(w, 'bill-again').trigger('click')
    expect(tid(w, 'bill-done').exists()).toBe(false)
  })

  it('one ticket: "One bill for Table X"', async () => {
    const w = open(orderFixture())
    await tid(w, 'bill-print').trigger('click')
    await flushPromises()
    expect(nb(tid(w, 'bill-done-title').text())).toBe('1 δελτίο μπήκε στην ουρά εκτύπωσης')
    expect(nb(tid(w, 'bill-done-text').text())).toBe('Ένας λογαριασμός για το τραπέζι 7, στον εκτυπωτή Receipts.')
  })

  it('nothing queued: no done state, no stamp (the failures list carries Print again)', async () => {
    const write = vi.fn()
    const printBill = vi.fn(async () => ({ queued: 0, failed: 1 }))
    const w = open(orderFixture(), { write, printBill })
    await tid(w, 'bill-print').trigger('click')
    await flushPromises()
    expect(tid(w, 'bill-done').exists()).toBe(false)
    expect(write).not.toHaveBeenCalled()
  })
})
