import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import PlacedView from './PlacedView.vue'
import { menuFixture } from './fixtures.js'
import { addToCart } from './menu.js'

const items = Object.fromEntries(menuFixture().flatMap((s) => s.items).map((i) => [i.id, i]))
const lines = addToCart(addToCart([], items[10], { quantity: 2, extras: [{ name: 'Πίτα', price: 0 }] }), items[20], {})
const placed = (extra = {}) => ({ ticketNumber: 7, markAsPaid: false, notes: '', lines, total: 16, printed: true, ...extra })
const open = (p) => mount(PlacedView, { props: { placed: p } })
const tid = (w, id) => w.find(`[data-testid="${id}"]`)

describe('PlacedView', () => {
  it('pay at pickup: the numbered customer ticket, the amount still owed and the hand-over note', () => {
    const w = open(placed())
    expect(tid(w, 'placed-title').text()).toBe('Παραγγελία #7')
    expect(tid(w, 'placed-ticket').exists()).toBe(true)
    expect(tid(w, 'ticket-number').text()).toBe('7')
    expect(tid(w, 'placed-ticket').text()).toMatch(/ΠΡΟΣ ΠΛΗΡΩΜΗ 16,00/)
    expect(tid(w, 'placed-note').text()).toMatch(/πληρώνει 16,00\s?€ όταν παραλάβει/)
    const cells = w.findAll('[data-testid="placed-row"]').map((r) => r.findAll('span').map((c) => c.text().replace(/\s/g, ' ')))
    expect(cells).toEqual([['2×', 'Γύρος χοιρινός', '14,00 €'], ['1×', 'Cola', '2,00 €']])
  })

  it('paid now: no customer ticket, a paid line', () => {
    const w = open(placed({ markAsPaid: true }))
    expect(tid(w, 'placed-ticket').exists()).toBe(false)
    expect(w.text()).toContain('Πληρώθηκε')
    expect(tid(w, 'placed-note').text()).toContain('η απόδειξη τυπώθηκε')
  })

  it('when nothing was queued, still placed, and says to print it from the list', () => {
    const w = open(placed({ printed: false }))
    expect(tid(w, 'placed-not-printed').exists()).toBe(true)
    expect(tid(w, 'placed-printed').exists()).toBe(false)
  })

  it('carries the kitchen note and offers both ways on', async () => {
    const w = open(placed({ notes: 'χωρίς αλάτι' }))
    expect(tid(w, 'placed-note').text()).toContain('Σημείωση: χωρίς αλάτι')
    await tid(w, 'placed-back').trigger('click')
    await tid(w, 'placed-again').trigger('click')
    expect(w.emitted('back')).toHaveLength(1)
    expect(w.emitted('again')).toHaveLength(1)
  })
})
