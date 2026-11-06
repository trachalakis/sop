import { describe, it, expect } from 'vitest'
import { mount } from '@vue/test-utils'
import OrderCart from './OrderCart.vue'
import { menuFixture } from './fixtures.js'
import { addToCart } from './menu.js'

const items = Object.fromEntries(menuFixture().flatMap((s) => s.items).map((i) => [i.id, i]))
const lines = addToCart(addToCart([], items[10], { quantity: 2, notes: 'κομμένο', extras: [{ name: 'Ψωμάκι', price: 0.5 }] }), items[20], {})
const open = (props = {}) => mount(OrderCart, { props: { lines, ...props } })
const tid = (w, id) => w.find(`[data-testid="${id}"]`)

describe('OrderCart', () => {
  it('lists lines with their options and line price, and the total', () => {
    const w = open()
    const rows = w.findAll('[data-testid="cart-line"]')
    expect(rows).toHaveLength(2)
    expect(rows[0].text()).toContain('Γύρος χοιρινός')
    expect(rows[0].find('[data-testid="cart-line-opts"]').text()).toBe('Ψωμάκι, «κομμένο»')
    expect(rows[0].find('[data-testid="line-price"]').text()).toMatch(/^15,00\s?€$/)
    expect(tid(w, 'cart-total').text()).toMatch(/^17,00\s?€$/)
  })

  it('offers only the two payment modes, pay-at-pickup selected by default, and explains it', async () => {
    const w = open({ payMode: 'later' })
    expect(w.findAll('[role="radio"]')).toHaveLength(2)
    expect(tid(w, 'pay-later').attributes('aria-checked')).toBe('true')
    expect(tid(w, 'pay-later-hint').text()).toMatch(/πληρώνει 17,00\s?€ όταν παραλάβει/)
    await tid(w, 'pay-now').trigger('click')
    expect(w.emitted('update:payMode')).toEqual([['now']])
  })

  it('the place button names the way it is paid', async () => {
    const later = open({ payMode: 'later' })
    expect(tid(later, 'place').text()).toBe('Καταχώρηση · εκτύπωση δελτίου')
    const now = open({ payMode: 'now' })
    expect(tid(now, 'place').text()).toMatch(/^Καταχώρηση και είσπραξη 17,00\s?€$/)
    expect(tid(now, 'pay-later-hint').exists()).toBe(false)
  })

  it('emits steps and place; place is disabled when empty or while placing', async () => {
    const w = open()
    await w.findAll('[data-testid="line-more"]')[1].trigger('click')
    await w.findAll('[data-testid="line-less"]')[0].trigger('click')
    await tid(w, 'place').trigger('click')
    expect(w.emitted('more')[0][0].menuItem.id).toBe(20)
    expect(w.emitted('less')[0][0].menuItem.id).toBe(10)
    expect(w.emitted('place')).toHaveLength(1)
    expect(open({ lines: [] }).find('[data-testid="place"]').attributes('disabled')).toBeDefined()
    expect(open({ placing: true }).find('[data-testid="place"]').attributes('disabled')).toBeDefined()
  })

  it('the kitchen note is a model, and an error shows', async () => {
    const w = open({ error: 'Αποτυχία' })
    await tid(w, 'kitchen-note').setValue('χωρίς αλάτι')
    expect(w.emitted('update:notes')).toEqual([['χωρίς αλάτι']])
    expect(tid(w, 'place-error').text()).toBe('Αποτυχία')
  })
})
