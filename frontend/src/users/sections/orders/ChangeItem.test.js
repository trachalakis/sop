import { describe, it, expect, vi } from 'vitest'
import { mount, flushPromises } from '@vue/test-utils'
import ChangeItem from './ChangeItem.vue'
import { boardFixture, orderFixture, line, iso } from './fixtures.js'

const nb = (s) => s.replace(/ /g, ' ')
const tid = (w, id) => w.find(`[data-testid="${id}"]`)

// A table whose lines are self-consistent (total = unit × quantity − discount).
function order(lines = {}) {
  const o = orderFixture()
  o.rounds = [
    { id: 31, number: 1, sentAt: iso(20, 12), by: 'Μαρία', note: '', lines: [line(1, 'Ψωμί & ντιπ', { quantity: 2, unit: 450, total: 900 })] },
    {
      id: 32, number: 2, sentAt: iso(20, 48), by: 'Μαρία', note: '',
      lines: [
        line(5, 'Κρασί χύμα', { quantity: 2, unit: 450, total: 700, discount: 200 }),
        line(7, 'Γλυκό ημέρας', { quantity: 2, unit: 500, total: 1000, held: true }),
        line(9, 'Μουσακάς', { quantity: 1, unit: 1200, total: 1200 }),
        line(10, 'Νερό 1L', { quantity: 1, unit: 200, total: 0, discount: 200, onTheHouse: true }),
      ],
    },
  ]
  o.families = [{ n: 1, label: 'A' }, { n: 2, label: 'B' }]
  for (const r of o.rounds) for (const l of r.lines) if (lines[l.id]) Object.assign(l, lines[l.id])
  return o
}

/** Mount over `o`; `answer` is what write resolves (a function of the call, or a value). A successful answer that
 * carries an order payload is applied to the prop, as useOrders.write applies it to `order`. */
function open(lineId, { o = order(), wide = false, answer, board = boardFixture() } = {}) {
  const roundOf = o.rounds.find((r) => r.lines.some((l) => l.id === lineId))
  let w
  const write = vi.fn(async (method, path, body) => {
    const out = typeof answer === 'function' ? answer(method, path, body) : answer || { ok: true, data: o }
    if (out.ok && out.data && Array.isArray(out.data.rounds)) await w.setProps({ order: out.data })
    return out
  })
  w = mount(ChangeItem, { props: { order: o, lineId, round: { number: roundOf.number, sentAt: roundOf.sentAt }, board, wide, write } })
  return { w, write }
}
const reasonInputs = (w) => w.findAll('[data-testid="ci-reason"] input')

describe('ChangeItem: header', () => {
  it('phone: round, time, on hold; the name; unit each · N sent; a close button', () => {
    const { w } = open(7)
    expect(nb(tid(w, 'ci-kicker').text())).toBe('Γύρος 2 · στάλθηκε 20:48 · Σε αναμονή')
    expect(w.find('h2').text()).toBe('Γλυκό ημέρας')
    expect(nb(tid(w, 'ci-sub').text())).toBe('5,00 € το ένα · 2 στάλθηκαν')
    expect(tid(w, 'ci-close').attributes('aria-label')).toBe('Κλείσιμο χωρίς αλλαγές')
    expect(w.find('.ord-ci__grip').exists()).toBe(true)
  })
  it('tablet: a centred dialog whose kicker names the table; not held → no "on hold"', () => {
    const { w } = open(9, { wide: true })
    expect(w.find('.ord-ci--wide').exists()).toBe(true)
    expect(w.find('.ord-ci__grip').exists()).toBe(false)
    expect(nb(tid(w, 'ci-kicker').text())).toBe('Τραπέζι 7 · Γύρος 2 · στάλθηκε 20:48')
  })
  it('close emits close', async () => {
    const { w } = open(9)
    await tid(w, 'ci-close').trigger('click')
    expect(w.emitted('close')).toHaveLength(1)
  })
})

describe('ChangeItem: quantity', () => {
  it('the stepper opens AT the sent quantity; Confirm is disabled with no change', () => {
    const { w } = open(7)
    expect(tid(w, 'ci-qty').text()).toBe('2')
    expect(tid(w, 'ci-summary').text()).toBe('Καμία αλλαγή')
    expect(tid(w, 'ci-confirm').attributes('disabled')).toBeDefined()
    expect(tid(w, 'ci-confirm').text()).toBe('Επιβεβαίωση αλλαγής')
  })

  it('down: reasons appear; Confirm says why until one is picked; sends the Greek reason text', async () => {
    const { w, write } = open(1)
    expect(tid(w, 'ci-reasons').exists()).toBe(false)
    await tid(w, 'ci-less').trigger('click')
    expect(tid(w, 'ci-reasons').exists()).toBe(true)
    expect(reasonInputs(w)).toHaveLength(6)
    expect(tid(w, 'ci-confirm').text()).toBe('Διαλέξτε λόγο για να συνεχίσετε')
    expect(tid(w, 'ci-confirm').attributes('disabled')).toBeDefined()
    await reasonInputs(w)[2].trigger('change')
    expect(tid(w, 'ci-confirm').text()).toBe('Ακύρωση 1 · Άργησε πολύ')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('put', '/lines/1/quantity', { quantity: 1, expected: 2, reason: 'Άργησε πολύ' })
    expect(w.emitted('toast')[0][0]).toEqual({ text: '1× Ψωμί & ντιπ ακυρώθηκαν · Άργησε πολύ', tone: 'info' })
    expect(w.emitted('close')).toBeTruthy()
  })

  it('"Other" needs its text, which is sent trimmed instead of the label', async () => {
    const { w, write } = open(1)
    await tid(w, 'ci-cancel-all').trigger('click')
    expect(tid(w, 'ci-qty').text()).toBe('0')
    await reasonInputs(w)[5].trigger('change')
    expect(tid(w, 'ci-other').exists()).toBe(true)
    expect(tid(w, 'ci-confirm').text()).toBe('Περιγράψτε τον λόγο για να συνεχίσετε')
    expect(tid(w, 'ci-confirm').attributes('disabled')).toBeDefined()
    await tid(w, 'ci-other').setValue('  έπεσε κάτω ')
    expect(tid(w, 'ci-confirm').text()).toBe('Ακύρωση 2 · έπεσε κάτω')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('put', '/lines/1/quantity', { quantity: 0, expected: 2, reason: 'έπεσε κάτω' })
  })

  it('"Cancel all N" sets 0; the summary says all of them leave the bill', async () => {
    const { w } = open(1)
    expect(tid(w, 'ci-cancel-all').text()).toBe('Ακύρωση και των 2')
    await tid(w, 'ci-cancel-all').trigger('click')
    expect(nb(tid(w, 'ci-summary').text())).toBe('Και τα 2 θα ακυρωθούν και θα φύγουν από τον λογαριασμό (−9,00 €)')
    expect(tid(w, 'ci-less').attributes('disabled')).toBeDefined()
  })

  it('up on a held line: no reason, "(on hold)", sends no reason, toast "added on hold", no extra ticket', async () => {
    const o = order()
    const after = order({ 7: { quantity: 3, total: 1500 } })
    const { w, write } = open(7, { o, answer: { ok: true, data: after } })
    await tid(w, 'ci-more').trigger('click')
    expect(tid(w, 'ci-reasons').exists()).toBe(false)
    expect(nb(tid(w, 'ci-summary').text())).toBe('1 ακόμα θα προστεθεί, σε αναμονή όπως τα υπόλοιπα · +5,00 €')
    expect(tid(w, 'ci-confirm').text()).toBe('Προσθήκη 1 ακόμα (σε αναμονή)')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('put', '/lines/7/quantity', { quantity: 3, expected: 2 })
    expect(w.emitted('extra')).toBeUndefined()
    expect(w.emitted('toast')[0][0].text).toBe('1× Γλυκό ημέρας προστέθηκαν σε αναμονή')
    expect(w.emitted('close')).toBeTruthy()
  })

  it('up on a sent line: a printLineId answer asks for the extra units (EXTRA) with the right quantity', async () => {
    const after = { ...order({ 9: { quantity: 3, total: 3600 } }), printLineId: 9, printQuantity: 2 }
    const { w } = open(9, { answer: { ok: true, data: after } })
    await tid(w, 'ci-more').trigger('click')
    await tid(w, 'ci-more').trigger('click')
    expect(nb(tid(w, 'ci-summary').text())).toBe('2 ακόμα θα προστεθούν, στέλνονται τώρα στην κουζίνα · +24,00 €')
    expect(tid(w, 'ci-confirm').text()).toBe('Προσθήκη 2 ακόμα')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(w.emitted('extra')[0][0]).toEqual({ lineId: 9, quantity: 2 })
    expect(w.emitted('toast')[0][0].text).toBe('2× Μουσακάς προστέθηκαν')
  })

  it('the stepper stops at 99', async () => {
    const { w } = open(9, { o: order({ 9: { quantity: 98, total: 117600 } }) })
    await tid(w, 'ci-more').trigger('click')
    expect(tid(w, 'ci-qty').text()).toBe('99')
    expect(tid(w, 'ci-more').attributes('disabled')).toBeDefined()
  })

  it('the discount warning shows only on a discounted line whose quantity differs', async () => {
    const plain = open(9).w
    await tid(plain, 'ci-more').trigger('click')
    expect(tid(plain, 'ci-discount-warn').exists()).toBe(false)
    const { w } = open(5)
    expect(tid(w, 'ci-discount-warn').exists()).toBe(false)
    await tid(w, 'ci-more').trigger('click')
    expect(nb(tid(w, 'ci-discount-warn').text())).toBe('Η έκπτωση (−2,00 €) θα αφαιρεθεί')
    await tid(w, 'ci-less').trigger('click')
    expect(tid(w, 'ci-discount-warn').exists()).toBe(false)
  })

  it('a 409 changed toasts the server sentence, re-reads and closes', async () => {
    const { w } = open(9, { answer: { ok: false, status: 409, code: 'changed', message: 'Η γραμμή άλλαξε', fields: {} } })
    await tid(w, 'ci-more').trigger('click')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(w.emitted('toast')[0][0]).toEqual({ text: 'Η γραμμή άλλαξε', tone: 'error' })
    expect(w.emitted('refresh')).toHaveLength(1)
    expect(w.emitted('close')).toHaveLength(1)
  })

  it('a 422 on the reason lands under the reasons and keeps the sheet open', async () => {
    const { w } = open(9, { answer: { ok: false, status: 422, code: 'validation', message: 'x', fields: { reason: 'Απαιτείται λόγος' } } })
    await tid(w, 'ci-less').trigger('click')
    await reasonInputs(w)[0].trigger('change')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(tid(w, 'ci-error-reason').text()).toBe('Απαιτείται λόγος')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('a poll that changes the line under the sheet does not move `expected`', async () => {
    const { w, write } = open(9)
    await w.setProps({ order: order({ 9: { quantity: 3, total: 3600 } }) })
    await tid(w, 'ci-more').trigger('click')
    await tid(w, 'ci-confirm').trigger('click')
    await flushPromises()
    expect(write.mock.calls[0][2]).toEqual({ quantity: 2, expected: 1 })
  })

  it('the line vanishing (moved elsewhere) closes the sheet', async () => {
    const { w } = open(9)
    const o = order()
    o.rounds[1].lines = o.rounds[1].lines.filter((l) => l.id !== 9)
    await w.setProps({ order: o })
    expect(w.emitted('close')).toBeTruthy()
  })
})

describe('ChangeItem: discount', () => {
  it('states: none, −€x, on the house', () => {
    expect(nb(tid(open(9).w, 'ci-discount-state').text())).toBe('· Χωρίς έκπτωση')
    expect(nb(tid(open(5).w, 'ci-discount-state').text())).toBe('· Έκπτωση −2,00 €')
    expect(nb(tid(open(10).w, 'ci-discount-state').text())).toBe('· Κέρασμα')
  })

  it('"2,50" and "2.50" both send 250 cents; the sheet stays open and reflects the line', async () => {
    for (const typed of ['2,50', '2.50']) {
      const after = order({ 9: { total: 950, discount: 250 } })
      const { w, write } = open(9, { answer: { ok: true, data: after } })
      expect(tid(w, 'ci-apply').attributes('disabled')).toBeDefined()
      await tid(w, 'ci-amount').setValue(typed)
      expect(tid(w, 'ci-apply').text()).toBe('Εφαρμογή έκπτωσης')
      await tid(w, 'ci-apply').trigger('click')
      await flushPromises()
      expect(write).toHaveBeenCalledWith('put', '/lines/9/discount', { amount: 250 })
      expect(w.emitted('close')).toBeUndefined()
      expect(nb(tid(w, 'ci-discount-state').text())).toBe('· Έκπτωση −2,50 €')
      expect(tid(w, 'ci-amount').element.value).toBe('')
      expect(tid(w, 'ci-remove-discount').exists()).toBe(true)
    }
  })

  it('over the undiscounted line total: disabled, and the button says the limit', async () => {
    const { w, write } = open(5) // 2 × 4,50 = 9,00 before its discount
    await tid(w, 'ci-amount').setValue('9,01')
    expect(tid(w, 'ci-apply').attributes('disabled')).toBeDefined()
    expect(nb(tid(w, 'ci-apply').text())).toBe('Δώστε ποσό έως 9,00 €')
    await tid(w, 'ci-amount').setValue('9,00')
    expect(tid(w, 'ci-apply').attributes('disabled')).toBeUndefined()
    await tid(w, 'ci-amount').setValue('abc')
    expect(tid(w, 'ci-apply').attributes('disabled')).toBeDefined()
    expect(write).not.toHaveBeenCalled()
  })

  it('a 422 on the amount lands under the field', async () => {
    const { w } = open(9, { answer: { ok: false, status: 422, code: 'validation', message: 'x', fields: { amount: 'Έως 1200 λεπτά' } } })
    await tid(w, 'ci-amount').setValue('5')
    await tid(w, 'ci-apply').trigger('click')
    await flushPromises()
    expect(tid(w, 'ci-error-amount').text()).toBe('Έως 1200 λεπτά')
  })

  it('on the house sends {onTheHouse:true}; remove sends {amount:0}', async () => {
    const a = open(9)
    expect(a.w.find('[data-testid="ci-remove-discount"]').exists()).toBe(false)
    await tid(a.w, 'ci-house').trigger('click')
    await flushPromises()
    expect(a.write).toHaveBeenCalledWith('put', '/lines/9/discount', { onTheHouse: true })

    const b = open(5)
    await tid(b.w, 'ci-remove-discount').trigger('click')
    await flushPromises()
    expect(b.write).toHaveBeenCalledWith('put', '/lines/5/discount', { amount: 0 })

    expect(open(10).w.find('[data-testid="ci-house"]').exists()).toBe(false)
  })
})

describe('ChangeItem: charged to', () => {
  it('a chip per family, the line\'s pressed; a tap sends {family} and the selection follows the payload', async () => {
    const after = order({ 9: { family: 2 } })
    const { w, write } = open(9, { answer: { ok: true, data: after } })
    expect(tid(w, 'ci-family-1').attributes('aria-pressed')).toBe('true')
    expect(tid(w, 'ci-family-2').attributes('aria-pressed')).toBe('false')
    expect(tid(w, 'ci-family-2').text()).toBe('B')
    await tid(w, 'ci-family-2').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('put', '/lines/9/family', { family: 2 })
    expect(tid(w, 'ci-family-2').attributes('aria-pressed')).toBe('true')
    expect(w.emitted('close')).toBeUndefined()
  })

  it('the selected chip sends nothing; "+" sends the next unused number', async () => {
    const { w, write } = open(9)
    await tid(w, 'ci-family-1').trigger('click')
    expect(write).not.toHaveBeenCalled()
    await tid(w, 'ci-family-add').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('put', '/lines/9/family', { family: 3 })
  })
})

describe('ChangeItem: move', () => {
  const toMove = async (w) => { await tid(w, 'ci-to-move').trigger('click') }

  it('lists the other OPEN tables only — never the current one, never a free one', async () => {
    const { w } = open(9)
    await toMove(w)
    const tiles = w.findAll('[data-testid="ci-target"]')
    expect(tiles.map((x) => x.find('.ord-ci__tilename').text())).toEqual(['2', '3', '8', '9'])
    expect(tiles.map((x) => nb(x.find('.ord-ci__tilesub').text()))).toEqual([
      'Κάθισαν · χωρίς παραγγελία', 'Παρήγγειλαν · 38,50 €', 'Ζήτησαν λογαριασμό · 46,00 €', 'Κάθισαν · χωρίς παραγγελία',
    ])
    expect(w.text()).not.toContain('Ελεύθερ')
  })

  it('an empty state when no other table is open', async () => {
    const { w } = open(9, { board: boardFixture({ orders: [boardFixture().orders[2]] }) })
    await toMove(w)
    expect(tid(w, 'ci-no-targets').text()).toBe('Δεν υπάρχει άλλο ανοιχτό τραπέζι.')
    expect(tid(w, 'ci-move-go').attributes('disabled')).toBeDefined()
  })

  it('no stepper for a single unit; Pick a table until one is picked; body {quantity, targetOrderId}', async () => {
    const { w, write } = open(9, { answer: () => ({ ok: true, data: order(), }) })
    await toMove(w)
    expect(tid(w, 'ci-move-stepper').exists()).toBe(false)
    expect(tid(w, 'ci-move-go').text()).toBe('Διαλέξτε τραπέζι')
    expect(tid(w, 'ci-move-go').attributes('disabled')).toBeDefined()
    await w.findAll('[data-testid="ci-target"]')[1].trigger('click')
    expect(w.findAll('[data-testid="ci-target"]')[1].attributes('aria-pressed')).toBe('true')
    expect(nb(tid(w, 'ci-move-summary').text())).toBe('Τραπέζι 7: 84,00 € → 72,00 € · Τραπέζι 3: 38,50 € → 50,50 €')
    expect(tid(w, 'ci-move-go').text()).toBe('Μεταφορά 1 στο τραπέζι 3')
    await tid(w, 'ci-move-go').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('post', '/lines/9/move', { quantity: 1, targetOrderId: 3 })
    expect(w.emitted('toast')[0][0]).toEqual({ text: '1× Μουσακάς μεταφέρθηκαν στο τραπέζι 3', tone: 'info' })
    expect(w.emitted('close')).toBeTruthy()
  })

  it('stepper 1…quantity, default all, "N of M"; a held line stays on hold', async () => {
    const { w, write } = open(7)
    await toMove(w)
    expect(nb(tid(w, 'ci-move-qty').text())).toBe('2 από 2')
    expect(tid(w, 'ci-move-more').attributes('disabled')).toBeDefined()
    await tid(w, 'ci-move-less').trigger('click')
    expect(nb(tid(w, 'ci-move-qty').text())).toBe('1 από 2')
    expect(tid(w, 'ci-move-less').attributes('disabled')).toBeDefined()
    await w.findAll('[data-testid="ci-target"]')[0].trigger('click')
    expect(nb(tid(w, 'ci-move-summary').text())).toBe('Τραπέζι 7: 84,00 € → 79,00 € · Τραπέζι 2: 0,00 € → 5,00 € · μένει σε αναμονή')
    await tid(w, 'ci-move-go').trigger('click')
    await flushPromises()
    expect(write).toHaveBeenCalledWith('post', '/lines/7/move', { quantity: 1, targetOrderId: 2 })
    expect(w.emitted('toast')[0][0].text).toBe('1× Γλυκό ημέρας μεταφέρθηκαν στο τραπέζι 2 · μένει σε αναμονή')
  })

  it('a discounted line moves whole: below the full quantity the button is disabled and says so', async () => {
    const { w } = open(5)
    await toMove(w)
    await w.findAll('[data-testid="ci-target"]')[0].trigger('click')
    expect(tid(w, 'ci-move-go').attributes('disabled')).toBeUndefined()
    expect(nb(tid(w, 'ci-move-summary').text())).toBe('Τραπέζι 7: 84,00 € → 77,00 € · Τραπέζι 2: 0,00 € → 7,00 €')
    await tid(w, 'ci-move-less').trigger('click')
    expect(tid(w, 'ci-move-go').attributes('disabled')).toBeDefined()
    expect(tid(w, 'ci-move-go').text()).toBe('Μια γραμμή με έκπτωση μεταφέρεται ολόκληρη')
  })

  it('Back returns to the change mode', async () => {
    const { w } = open(9)
    await toMove(w)
    expect(tid(w, 'ci-move').exists()).toBe(true)
    await tid(w, 'ci-back').trigger('click')
    expect(tid(w, 'ci-move').exists()).toBe(false)
    expect(tid(w, 'ci-qty').exists()).toBe(true)
  })

  it('a 422 from the move lands inline', async () => {
    const { w } = open(9, { answer: { ok: false, status: 422, code: 'validation', message: 'x', fields: { quantity: 'Έως 1' } } })
    await toMove(w)
    await w.findAll('[data-testid="ci-target"]')[0].trigger('click')
    await tid(w, 'ci-move-go').trigger('click')
    await flushPromises()
    expect(tid(w, 'ci-error-move').text()).toBe('Έως 1')
    expect(w.emitted('close')).toBeUndefined()
  })
})
