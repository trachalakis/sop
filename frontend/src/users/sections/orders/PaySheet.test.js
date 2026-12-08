import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import PaySheet from './PaySheet.vue'

const nb = (s) => s.replace(/ /g, ' ').replace(/\s+/g, ' ').trim()
const tid = (w, id) => w.find(`[data-testid="${id}"]`)
const ok = (data = {}) => vi.fn(async () => ({ ok: true, data: { id: 5, rounds: [], change: null, paymentId: 9, ...data } }))

function open(scope = { kind: 'table', due: 1400 }, write = ok(), extra = {}) {
  return mount(PaySheet, { props: { orderId: 5, scope, expectedDue: 1400, write, ...extra } })
}
const confirm = (w) => nb(tid(w, 'sheet-confirm').text())

describe('PaySheet: copy and states', () => {
  it('a family: kicker, title, the full amount, cash first and its tender required', async () => {
    const w = open({ kind: 'family', n: 2, label: 'B', due: 1400 })
    expect(nb(tid(w, 'sheet-kicker').text())).toBe('Οικογένεια B · χρωστά 14,00 €')
    expect(nb(tid(w, 'sheet-title').text())).toBe('Πληρωμή 14,00 €')
    expect(nb(tid(w, 'sheet-amount').text())).toBe('14,00 €')
    expect(tid(w, 'method-cash').attributes('aria-pressed')).toBe('true')
    expect(confirm(w)).toBe('Διαλέξτε πόσα μετρητά δόθηκαν')
    expect(tid(w, 'sheet-confirm').attributes('disabled')).toBeDefined()
    expect(nb(tid(w, 'change').text())).toBe('—')
    expect(w.findAll('[data-testid="tender"]').map((b) => nb(b.text()))).toEqual(['Ακριβώς 14,00 €', '15,00 €', '20,00 €', '50,00 €'])
  })

  it('picking a tender shows the change and enables Take …; None drops "print receipt"', async () => {
    const w = open()
    await w.findAll('[data-testid="tender"]')[2].trigger('click') // 20 €
    expect(nb(tid(w, 'change').text())).toBe('6,00 €')
    expect(confirm(w)).toBe('Είσπραξη 14,00 € με μετρητά · εκτύπωση απόδειξης')
    expect(tid(w, 'sheet-confirm').attributes('disabled')).toBeUndefined()
    await tid(w, 'receipt-none').trigger('click')
    expect(confirm(w)).toBe('Είσπραξη 14,00 € με μετρητά')
  })

  it('card and other need no tender; changing the method resets it', async () => {
    const w = open()
    await w.findAll('[data-testid="tender"]')[1].trigger('click')
    await tid(w, 'method-card').trigger('click')
    expect(tid(w, 'cash').exists()).toBe(false)
    expect(confirm(w)).toBe('Είσπραξη 14,00 € με κάρτα · εκτύπωση απόδειξης')
    await tid(w, 'method-other').trigger('click')
    expect(confirm(w)).toBe('Είσπραξη 14,00 € με άλλο τρόπο · εκτύπωση απόδειξης')
    await tid(w, 'method-cash').trigger('click')
    expect(w.findAll('[data-testid="tender"]').every((b) => b.attributes('aria-pressed') === 'false')).toBe(true)
    expect(confirm(w)).toBe('Διαλέξτε πόσα μετρητά δόθηκαν')
  })

  it('part of it: a euros field (comma or dot), the rest that stays, invalid amounts named; typing resets the tender', async () => {
    const w = open()
    await w.findAll('[data-testid="tender"]')[0].trigger('click')
    await tid(w, 'toggle-partial').trigger('click')
    expect(nb(tid(w, 'toggle-partial').text())).toBe('Πληρωμή όλου του 14,00 €')
    expect(tid(w, 'amount-input').element.value).toBe('14,00')
    await tid(w, 'amount-input').setValue('10,5')
    expect(nb(tid(w, 'partial-note').text())).toBe('3,50 € θα μείνουν στον λογαριασμό')
    expect(confirm(w)).toBe('Διαλέξτε πόσα μετρητά δόθηκαν')
    expect(w.findAll('[data-testid="tender"]').map((b) => nb(b.text()))[0]).toBe('Ακριβώς 10,50 €')
    await tid(w, 'amount-input').setValue('15')
    expect(nb(tid(w, 'partial-note').text())).toBe('Γράψτε ποσό έως 14,00 €')
    expect(confirm(w)).toBe('Γράψτε ένα έγκυρο ποσό')
    await tid(w, 'amount-input').setValue('abc')
    expect(confirm(w)).toBe('Γράψτε ένα έγκυρο ποσό')
    await tid(w, 'amount-input').setValue('0')
    expect(tid(w, 'sheet-confirm').attributes('disabled')).toBeDefined()
  })

  it('a share is paid whole: no "part of it"', () => {
    const w = open({ kind: 'share', index: 2, count: 3, amount: 466 })
    expect(tid(w, 'toggle-partial').exists()).toBe(false)
    expect(nb(tid(w, 'sheet-kicker').text())).toBe('Μερίδιο 2 από 3 · χρωστά 4,66 €')
  })
})

describe('PaySheet: the request', () => {
  it('a family: integer cents, family, expectedDue, tendered for cash', async () => {
    const write = ok({ change: 600 })
    const w = open({ kind: 'family', n: 2, label: 'B', due: 1400 }, write)
    await w.findAll('[data-testid="tender"]')[2].trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('post', '/orders/5/payments', { amount: 1400, method: 'cash', expectedDue: 1400, family: 2, tendered: 2000 })
    const [{ amount, receipt }] = w.emitted('paid')[0]
    expect(amount).toBe(1400)
    expect(receipt).toBe(true)
  })

  it('a part payment by card: the typed cents, no tendered, no family / share for the table', async () => {
    const write = ok()
    const w = open({ kind: 'table', due: 1400 }, write)
    await tid(w, 'toggle-partial').trigger('click')
    await tid(w, 'amount-input').setValue('12.34')
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'receipt-none').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await flushPromises()
    const body = write.mock.calls[0][2]
    expect(body).toEqual({ amount: 1234, method: 'card', expectedDue: 1400 })
    expect(Number.isInteger(body.amount)).toBe(true)
    expect(w.emitted('paid')[0][0].receipt).toBe(false)
  })

  it('a share sends {index, count} and the share amount, never family', async () => {
    const write = ok()
    const w = open({ kind: 'share', index: 1, count: 2, amount: 700 }, write)
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await flushPromises()
    expect(write.mock.calls[0][2]).toEqual({ amount: 700, method: 'card', expectedDue: 1400, share: { index: 1, count: 2 } })
  })

  it('the button is disabled while the request runs (no double charge)', async () => {
    let release
    const write = vi.fn(() => new Promise((r) => { release = r }))
    const w = open({ kind: 'table', due: 1400 }, write)
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    expect(write).toHaveBeenCalledTimes(1)
    expect(tid(w, 'sheet-confirm').attributes('disabled')).toBeDefined()
    expect(confirm(w)).toBe('Καταχώριση…')
    release({ ok: true, data: { id: 5, rounds: [] } })
    await flushPromises()
  })

  it('a 422 is said inline with the field sentence', async () => {
    const write = vi.fn(async () => ({ ok: false, status: 422, code: 'validation', message: 'Μη έγκυρο ποσό', fields: { amount: 'Το ποσό πρέπει να είναι από 0,01 έως 14,00 €' } }))
    const w = open({ kind: 'table', due: 1400 }, write)
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await flushPromises()
    expect(tid(w, 'sheet-error').text()).toBe('Το ποσό πρέπει να είναι από 0,01 έως 14,00 €')
    expect(w.emitted('paid')).toBeUndefined()
  })

  it('409 changed → changed; 409 closed → gone', async () => {
    const changed = vi.fn(async () => ({ ok: false, status: 409, code: 'changed', message: 'Ο λογαριασμός άλλαξε', fields: {} }))
    const w = open({ kind: 'table', due: 1400 }, changed)
    await tid(w, 'method-card').trigger('click')
    await tid(w, 'sheet-confirm').trigger('click')
    await flushPromises()
    expect(w.emitted('changed')).toEqual([['Ο λογαριασμός άλλαξε']])

    const closed = vi.fn(async () => ({ ok: false, status: 409, code: 'closed', message: 'Το τραπέζι έχει ήδη κλείσει', fields: {} }))
    const v = open({ kind: 'table', due: 1400 }, closed)
    await tid(v, 'method-card').trigger('click')
    await tid(v, 'sheet-confirm').trigger('click')
    await flushPromises()
    expect(v.emitted('gone')).toEqual([['Το τραπέζι έχει ήδη κλείσει']])
  })
})
